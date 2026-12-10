<?php

declare(strict_types=1);

namespace Ecf\Services;

use Ecf\Models\Form;
use Ecf\Models\FormField;
use Ecf\Models\Submission;
use Illuminate\Database\Capsule\Manager as DB;

/**
 * Importazione storica di submission (da CSV/JSON esportati da vecchi form, es. Joomla!).
 *
 * Scelte progettuali:
 * - Modalità storica permissiva: non rifiuta righe prive di campi oggi obbligatori
 *   (es. `privacy_consent`) e consente di conservare eventuali colonne extra nel JSON `payload`.
 * - Puro salvataggio storico: NON invia mai notifiche email, autoresponder o sincronizzazioni Brevo.
 * - Preserva la data originale `created_at` (supportando formati MySQL, ISO-8601, IT dd/mm/yyyy, Unix).
 * - Deduplicazione opzionale sia contro il DB esistente sia all'interno dello stesso batch.
 */
final class SubmissionImportService
{
    public const MAX_ROWS = 5000;
    private const INSERT_CHUNK_SIZE = 200;

    /**
     * Valida e importa un batch di righe nel form indicato.
     *
     * @param array<int, array<string, mixed>> $rows
     * @param array<string, string> $mapping mappa colonna_sorgente => destinazione:
     *        `field:<key>`, `extra:<slug>`, `meta:created_at`, `meta:source_url`,
     *        `meta:ip`, `meta:user_agent`, `ignore`
     * @return array{imported: int, skipped_duplicates: int, skipped_empty: int, total_received: int}
     * @throws \InvalidArgumentException se righe o mapping non sono validi
     */
    public function import(
        Form $form,
        array $rows,
        array $mapping,
        bool $skipDuplicates = true,
        ?string $filename = null,
        ?string $format = null
    ): array {
        $totalReceived = count($rows);
        if ($totalReceived === 0) {
            throw new \InvalidArgumentException('Nessuna riga da importare.');
        }
        if ($totalReceived > self::MAX_ROWS) {
            throw new \InvalidArgumentException('Superato il limite massimo di ' . self::MAX_ROWS . ' righe per singola importazione.');
        }

        // Indicizza i campi reali del form per normalizzazione di tipo (es. checkbox / privacy_consent).
        /** @var array<string, FormField> $fieldsByKey */
        $fieldsByKey = [];
        foreach ($form->fields as $field) {
            if ($field->isInput()) {
                $fieldsByKey[$field->key] = $field;
            }
        }

        // Verifica che almeno una colonna mappi un campo o una chiave extra nel payload.
        $hasPayloadTarget = false;
        $hasCreatedAtMapping = false;
        $normalizedMapping = [];
        foreach ($mapping as $sourceCol => $target) {
            $col = (string) $sourceCol;
            $t = trim((string) $target);
            if ($t === '' || $t === 'ignore') {
                continue;
            }
            $normalizedMapping[$col] = $t;
            if (str_starts_with($t, 'field:') || str_starts_with($t, 'extra:')) {
                $hasPayloadTarget = true;
            } elseif ($t === 'meta:created_at') {
                $hasCreatedAtMapping = true;
            }
        }

        if (!$hasPayloadTarget) {
            throw new \InvalidArgumentException('Mappa almeno una colonna verso un campo del form o un campo extra del payload.');
        }

        $nowStr = (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Rome')))->format('Y-m-d H:i:s');

        // Carica le impronte esistenti se la deduplicazione è attiva.
        // Manteniamo sia l'impronta con data (usata quando la riga CSV ha una data valida)
        // sia quella sul solo payload (usata se `meta:created_at` non è mappato o se una
        // specifica riga ha data vuota/non valida, evitando di includere `$nowStr` nell'hash).
        /** @var array<string, true> $seenWithDate */
        $seenWithDate = [];
        /** @var array<string, true> $seenPayloadOnly */
        $seenPayloadOnly = [];
        if ($skipDuplicates) {
            $existing = Submission::where('form_id', $form->id)->get(['payload', 'created_at']);
            foreach ($existing as $sub) {
                $payloadArr = is_array($sub->payload) ? $sub->payload : [];
                $seenPayloadOnly[$this->fingerprint($payloadArr, null)] = true;
                if ($hasCreatedAtMapping && $sub->created_at !== null) {
                    $createdStr = $sub->created_at->format('Y-m-d H:i:s');
                    $seenWithDate[$this->fingerprint($payloadArr, $createdStr)] = true;
                }
            }
        }

        $toInsert = [];
        $skippedDuplicates = 0;
        $skippedEmpty = 0;

        foreach ($rows as $row) {
            if (!is_array($row)) {
                $skippedEmpty++;
                continue;
            }

            $payload = [];
            $sourceUrl = null;
            $ip = null;
            $userAgent = null;
            $createdAt = null;
            $hasAnyPayloadValue = false;

            foreach ($normalizedMapping as $sourceCol => $target) {
                if (!array_key_exists($sourceCol, $row)) {
                    continue;
                }
                $raw = $row[$sourceCol];

                if (str_starts_with($target, 'field:')) {
                    $key = substr($target, 6);
                    if ($key === '') {
                        continue;
                    }
                    $field = $fieldsByKey[$key] ?? null;
                    $val = $this->normalizeFieldValue($raw, $field);
                    $payload[$key] = $val;
                    if (!$this->isEmptyValue($val)) {
                        $hasAnyPayloadValue = true;
                    }
                } elseif (str_starts_with($target, 'extra:')) {
                    $extraKey = $this->slugKey(substr($target, 6));
                    if ($extraKey === '') {
                        continue;
                    }
                    $val = $this->normalizeGenericValue($raw);
                    if (!$this->isEmptyValue($val)) {
                        $payload[$extraKey] = $val;
                        $hasAnyPayloadValue = true;
                    }
                } elseif ($target === 'meta:created_at') {
                    $parsedDate = self::parseDate($raw);
                    if ($parsedDate !== null) {
                        $createdAt = $parsedDate;
                    }
                } elseif ($target === 'meta:source_url') {
                    $s = $this->trimStr($raw, 500);
                    if ($s !== null) {
                        $sourceUrl = $s;
                    }
                } elseif ($target === 'meta:ip') {
                    $s = $this->trimStr($raw, 45);
                    if ($s !== null) {
                        $ip = $s;
                    }
                } elseif ($target === 'meta:user_agent') {
                    $s = $this->trimStr($raw, 255);
                    if ($s !== null) {
                        $userAgent = $s;
                    }
                }
            }

            if (!$hasAnyPayloadValue) {
                $skippedEmpty++;
                continue;
            }

            $effectiveCreatedAt = $createdAt ?? $nowStr;

            if ($skipDuplicates) {
                $useDateFingerprint = $hasCreatedAtMapping && $createdAt !== null;
                $fpDate = $useDateFingerprint ? $this->fingerprint($payload, $createdAt) : null;
                $fpPayload = $this->fingerprint($payload, null);

                if (($useDateFingerprint && isset($seenWithDate[$fpDate])) || (!$useDateFingerprint && isset($seenPayloadOnly[$fpPayload]))) {
                    $skippedDuplicates++;
                    continue;
                }

                if ($fpDate !== null) {
                    $seenWithDate[$fpDate] = true;
                }
                $seenPayloadOnly[$fpPayload] = true;
            }

            $toInsert[] = [
                'form_id' => $form->id,
                'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'source_url' => $sourceUrl,
                'ip' => $ip,
                'user_agent' => $userAgent,
                'is_imported' => 1,
                'created_at' => $effectiveCreatedAt,
            ];
        }

        if ($toInsert !== []) {
            DB::connection()->transaction(function () use ($toInsert): void {
                foreach (array_chunk($toInsert, self::INSERT_CHUNK_SIZE) as $chunk) {
                    DB::table('submissions')->insert($chunk);
                }
            });
        }

        $importedCount = count($toInsert);

        Auditor::instance()->record('action', 'submissions.imported', [
            'form_id' => $form->id,
            'subject_type' => 'form',
            'subject_id' => $form->id,
            'subject_label' => $form->auditLabel(),
            'outcome' => 'ok',
            'properties' => [
                'imported' => $importedCount,
                'skipped_duplicates' => $skippedDuplicates,
                'skipped_empty' => $skippedEmpty,
                'total_received' => $totalReceived,
                'skip_duplicates' => $skipDuplicates,
                'format' => $format ?: 'unknown',
                'filename' => $filename ? mb_substr($filename, 0, 190) : null,
            ],
        ]);

        return [
            'imported' => $importedCount,
            'skipped_duplicates' => $skippedDuplicates,
            'skipped_empty' => $skippedEmpty,
            'total_received' => $totalReceived,
        ];
    }

    /**
     * Interpreta i formati data più comuni da Joomla!, phpMyAdmin, Excel e JSON
     * restituendo `Y-m-d H:i:s` in Europe/Rome (oppure null se non valida).
     */
    public static function parseDate(mixed $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        $tz = new \DateTimeZone('Europe/Rome');

        if (is_int($raw) || (is_string($raw) && preg_match('/^\d{9,13}$/', trim($raw)) === 1)) {
            $ts = (int) trim((string) $raw);
            // Timestamp in millisecondi (es. JS Date.now()) → secondi.
            if ($ts > 9999999999) {
                $ts = (int) floor($ts / 1000);
            }
            if ($ts > 0) {
                return (new \DateTimeImmutable('@' . $ts))->setTimezone($tz)->format('Y-m-d H:i:s');
            }
            return null;
        }

        $str = trim((string) $raw);
        if ($str === '' || $str === '0000-00-00 00:00:00' || $str === '0000-00-00') {
            return null;
        }

        $formats = [
            'Y-m-d H:i:s',
            'Y-m-d H:i',
            'Y-m-d',
            'd/m/Y H:i:s',
            'd/m/Y H:i',
            'd/m/Y, H:i:s',
            'd/m/Y, H:i',
            'd/m/Y',
            'd-m-Y H:i:s',
            'd-m-Y H:i',
            'd-m-Y',
            'd.m.Y H:i:s',
            'd.m.Y H:i',
            'd.m.Y',
            'Y/m/d H:i:s',
            'Y/m/d',
        ];

        foreach ($formats as $fmt) {
            $dt = \DateTimeImmutable::createFromFormat('!' . $fmt, $str, $tz);
            if ($dt !== false) {
                $errors = \DateTimeImmutable::getLastErrors();
                if ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0)) {
                    return $dt->format('Y-m-d H:i:s');
                }
            }
        }

        // ISO-8601 o altri formati standard (es. 2024-03-15T10:30:00Z, +01:00).
        try {
            $dt = new \DateTimeImmutable($str, $tz);
            return $dt->setTimezone($tz)->format('Y-m-d H:i:s');
        } catch (\Throwable) {
            return null;
        }
    }

    private function normalizeFieldValue(mixed $raw, ?FormField $field): mixed
    {
        if ($field !== null && in_array($field->type, ['checkbox', 'privacy_consent'], true)) {
            if (is_array($raw)) {
                return array_values(array_filter(array_map(fn ($v) => trim((string) $v), $raw), fn ($v) => $v !== ''));
            }
            if (is_bool($raw)) {
                return $raw ? ['1'] : [];
            }
            $str = trim((string) ($raw ?? ''));
            if ($str === '') {
                return [];
            }
            $lower = strtolower($str);
            if ($field->type === 'privacy_consent') {
                return in_array($lower, ['0', 'false', 'no', 'n', 'non accettata'], true) ? [] : ['1'];
            }
            // Checkbox multipli esportati come "Opzione A, Opzione B" o "Opzione A; Opzione B".
            $parts = preg_split('/\s*[,;]\s*/', $str) ?: [];
            return array_values(array_filter($parts, fn ($v) => $v !== ''));
        }

        return $this->normalizeGenericValue($raw);
    }

    private function normalizeGenericValue(mixed $raw): mixed
    {
        if ($raw === null) {
            return '';
        }
        if (is_bool($raw)) {
            return $raw ? '1' : '';
        }
        if (is_array($raw)) {
            return array_values(array_map(fn ($v) => is_scalar($v) ? trim((string) $v) : json_encode($v, JSON_UNESCAPED_UNICODE), $raw));
        }

        return trim((string) $raw);
    }

    private function isEmptyValue(mixed $val): bool
    {
        if ($val === null || $val === '') {
            return true;
        }
        if (is_array($val)) {
            return $val === [];
        }

        return false;
    }

    /**
     * Impronta canonica deterministica per rilevare duplicati (chiavi ordinate, valori trimmati).
     *
     * @param array<string, mixed> $payload
     */
    private function fingerprint(array $payload, ?string $createdAt): string
    {
        $clean = [];
        foreach ($payload as $k => $v) {
            if ($this->isEmptyValue($v)) {
                continue;
            }
            if (is_array($v)) {
                $norm = array_values(array_map(
                    static fn ($x) => is_scalar($x)
                        ? mb_strtolower(trim((string) $x))
                        : mb_strtolower((string) json_encode($x, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
                    $v
                ));
                sort($norm);
                $clean[(string) $k] = $norm;
            } else {
                $clean[(string) $k] = mb_strtolower(trim((string) $v));
            }
        }
        ksort($clean);

        return hash('sha256', ($createdAt ?? '') . '|' . json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private function slugKey(string $raw): string
    {
        $key = strtolower(trim($raw));
        $key = (string) preg_replace('/[^a-z0-9_]+/', '_', $key);

        return trim($key, '_');
    }

    private function trimStr(mixed $value, int $max): ?string
    {
        if ($value === null || is_array($value)) {
            return null;
        }
        $s = trim((string) $value);
        if ($s === '') {
            return null;
        }

        return mb_substr($s, 0, $max);
    }
}
