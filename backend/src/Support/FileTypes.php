<?php

declare(strict_types=1);

namespace Ecf\Support;

/**
 * Elenco chiuso dei formati accettati dai campi di tipo "file" e limiti globali.
 *
 * Il tipo reale di un file è determinato dal contenuto (magic bytes via finfo),
 * mai dall'estensione o dal Content-Type dichiarato dal browser: entrambi sono
 * sotto il controllo di chi invia.
 */
final class FileTypes
{
    /** Dimensione massima del singolo file ricevuto (dopo il ridimensionamento lato client). */
    public const MAX_FILE_BYTES = 5 * 1024 * 1024;

    /** Somma massima dei file di una singola submission. */
    public const MAX_TOTAL_BYTES = 20 * 1024 * 1024;

    /** Numero massimo di file per singolo campo (validation.max_files). */
    public const MAX_FILES_PER_FIELD = 10;

    /** Oltre questa soglia la notifica email usa link firmati al posto degli allegati. */
    public const EMAIL_ATTACH_MAX_BYTES = 10 * 1024 * 1024;

    /** Lato lungo massimo delle immagini dopo la ricodifica (client e server). */
    public const IMAGE_MAX_SIDE = 1920;

    /** Formati accettati se il campo non specifica validation.accept. */
    public const DEFAULT_ACCEPT = ['jpg', 'png', 'gif', 'webp', 'pdf'];

    /**
     * token => mime reali ammessi (da finfo), estensioni per l'attributo HTML
     * accept, etichetta leggibile.
     *
     * @var array<string, array{mimes: string[], ext: string[], label: string, image: bool}>
     */
    public const TYPES = [
        'jpg' => ['mimes' => ['image/jpeg', 'image/pjpeg'], 'ext' => ['.jpg', '.jpeg'], 'label' => 'JPG', 'image' => true],
        'png' => ['mimes' => ['image/png'], 'ext' => ['.png'], 'label' => 'PNG', 'image' => true],
        'gif' => ['mimes' => ['image/gif'], 'ext' => ['.gif'], 'label' => 'GIF', 'image' => true],
        'webp' => ['mimes' => ['image/webp'], 'ext' => ['.webp'], 'label' => 'WEBP', 'image' => true],
        'pdf' => ['mimes' => ['application/pdf'], 'ext' => ['.pdf'], 'label' => 'PDF', 'image' => false],
        'doc' => ['mimes' => ['application/msword', 'application/vnd.ms-office', 'application/x-ole-storage', 'application/CDFV2'], 'ext' => ['.doc'], 'label' => 'DOC', 'image' => false],
        'docx' => ['mimes' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document'], 'ext' => ['.docx'], 'label' => 'DOCX', 'image' => false],
        'xls' => ['mimes' => ['application/vnd.ms-excel', 'application/vnd.ms-office', 'application/x-ole-storage', 'application/CDFV2'], 'ext' => ['.xls'], 'label' => 'XLS', 'image' => false],
        'xlsx' => ['mimes' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'], 'ext' => ['.xlsx'], 'label' => 'XLSX', 'image' => false],
    ];

    /** Mime canonico salvato e usato nei download per ciascun token. */
    private const CANONICAL_MIME = [
        'jpg' => 'image/jpeg',
        'png' => 'image/png',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'pdf' => 'application/pdf',
        'doc' => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xls' => 'application/vnd.ms-excel',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    ];

    /** @return string[] */
    public static function tokens(): array
    {
        return array_keys(self::TYPES);
    }

    public static function isValidToken(string $token): bool
    {
        return isset(self::TYPES[$token]);
    }

    public static function isImage(string $token): bool
    {
        return (self::TYPES[$token]['image'] ?? false) === true;
    }

    public static function canonicalMime(string $token): string
    {
        return self::CANONICAL_MIME[$token] ?? 'application/octet-stream';
    }

    /**
     * Formati effettivi di un campo: validation.accept ripulito, oppure i default.
     *
     * @param array<string, mixed>|null $rules
     * @return string[]
     */
    public static function acceptFor(?array $rules): array
    {
        $raw = $rules['accept'] ?? null;
        if (!is_array($raw)) {
            return self::DEFAULT_ACCEPT;
        }
        $out = array_values(array_unique(array_filter(
            array_map(static fn ($t) => strtolower(trim((string) $t)), $raw),
            static fn (string $t) => self::isValidToken($t)
        )));

        return $out === [] ? self::DEFAULT_ACCEPT : $out;
    }

    /** @param array<string, mixed>|null $rules */
    public static function maxFilesFor(?array $rules): int
    {
        $n = (int) ($rules['max_files'] ?? 1);

        return max(1, min(self::MAX_FILES_PER_FIELD, $n));
    }

    /**
     * Valore per l'attributo HTML accept (estensioni + mime): solo UX, il
     * controllo vero è detect() lato server.
     *
     * @param string[] $tokens
     */
    public static function htmlAccept(array $tokens): string
    {
        $parts = [];
        foreach ($tokens as $t) {
            if (!isset(self::TYPES[$t])) {
                continue;
            }
            foreach (self::TYPES[$t]['ext'] as $ext) {
                $parts[] = $ext;
            }
            $parts[] = self::CANONICAL_MIME[$t];
        }

        return implode(',', array_values(array_unique($parts)));
    }

    /** @param string[] $tokens */
    public static function labels(array $tokens): string
    {
        return implode(', ', array_map(static fn (string $t) => self::TYPES[$t]['label'] ?? strtoupper($t), $tokens));
    }

    /**
     * Determina il formato reale del file dal contenuto, restringendo la scelta
     * ai token ammessi. Ritorna null se il contenuto non corrisponde a nessuno.
     *
     * I formati Office "vecchi" (doc/xls) condividono lo stesso contenitore OLE:
     * si disambiguano con l'estensione dichiarata. I formati OOXML (docx/xlsx)
     * sono zip: alcune versioni di libmagic li riportano come application/zip,
     * quindi in quel caso si controlla la struttura interna dell'archivio.
     *
     * @param string[] $allowed
     */
    public static function detect(string $path, string $originalName, array $allowed): ?string
    {
        if (!is_file($path)) {
            return null;
        }

        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = (string) $finfo->file($path);
        $ext = strtolower((string) pathinfo($originalName, PATHINFO_EXTENSION));

        $candidates = [];
        foreach ($allowed as $token) {
            if (isset(self::TYPES[$token]) && in_array($mime, self::TYPES[$token]['mimes'], true)) {
                $candidates[] = $token;
            }
        }

        if (count($candidates) > 1) {
            // Contenitore OLE condiviso (doc/xls): decide l'estensione dichiarata.
            foreach ($candidates as $token) {
                if (in_array('.' . $ext, self::TYPES[$token]['ext'], true)) {
                    return $token;
                }
            }

            return null;
        }
        if (count($candidates) === 1) {
            return $candidates[0];
        }

        if (in_array($mime, ['application/zip', 'application/octet-stream'], true)) {
            foreach (['docx' => 'word/', 'xlsx' => 'xl/'] as $token => $prefix) {
                if (in_array($token, $allowed, true) && $ext === $token && self::zipHasEntryPrefix($path, $prefix)) {
                    return $token;
                }
            }
        }

        return null;
    }

    private static function zipHasEntryPrefix(string $path, string $prefix): bool
    {
        if (!class_exists(\ZipArchive::class)) {
            return false;
        }
        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            return false;
        }
        $found = $zip->locateName('[Content_Types].xml') !== false;
        if ($found) {
            $found = false;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                if (str_starts_with((string) $zip->getNameIndex($i), $prefix)) {
                    $found = true;
                    break;
                }
            }
        }
        $zip->close();

        return $found;
    }

    /**
     * Nome originale ripulito per salvataggio, email e download: niente
     * percorsi, caratteri di controllo o caratteri riservati dei filesystem.
     */
    public static function sanitizeName(string $name): string
    {
        $name = str_replace('\\', '/', $name);
        $name = basename($name);
        $name = (string) preg_replace('/[\x00-\x1F\x7F]/u', '', $name);
        $name = (string) preg_replace('/[\/:*?"<>|]+/u', '_', $name);
        $name = trim($name, " .\t");
        if ($name === '') {
            $name = 'file';
        }
        if (mb_strlen($name) > 150) {
            $ext = (string) pathinfo($name, PATHINFO_EXTENSION);
            $base = mb_substr((string) pathinfo($name, PATHINFO_FILENAME), 0, 140);
            $name = $ext !== '' ? $base . '.' . mb_substr($ext, 0, 8) : $base;
        }

        return $name;
    }

    public static function humanSize(int $bytes): string
    {
        if ($bytes >= 1024 * 1024) {
            return number_format($bytes / (1024 * 1024), 1, ',', '.') . ' MB';
        }

        return max(1, (int) round($bytes / 1024)) . ' KB';
    }
}
