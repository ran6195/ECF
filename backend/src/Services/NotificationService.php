<?php

declare(strict_types=1);

namespace Ecf\Services;

use Ecf\Models\Form;
use Ecf\Models\Submission;
use Ecf\Support\Env;
use Ecf\Support\FileTypes;

/**
 * Costruisce e invia le email legate a un form:
 *  - notifica ai destinatari configurati (riepilogo campi + Reply-To opzionale)
 *  - autoresponder di conferma all'utente che ha compilato il form
 *  - email di test dall'admin per verificare SMTP e deliverability
 *
 * I metodi build*() sono puri (senza I/O) per facilitare i test unitari.
 */
final class NotificationService
{
    public const DEFAULT_NOTIFY_SUBJECT = 'Nuova richiesta da {form_name}';
    public const DEFAULT_AUTORESPONDER_SUBJECT = 'Abbiamo ricevuto la tua richiesta — {form_name}';

    private MailerService $mailer;

    public function __construct(?MailerService $mailer = null)
    {
        $this->mailer = $mailer ?? new MailerService();
    }

    /**
     * Invia la notifica ai destinatari del form per una submission.
     *
     * @throws \RuntimeException
     */
    public function sendNotification(Form $form, Submission $submission): void
    {
        $recipients = is_array($form->notify_recipients) ? $form->notify_recipients : [];
        if ($recipients === []) {
            throw new \RuntimeException('Nessun destinatario configurato per la notifica.');
        }

        $submittedAt = $submission->created_at
            ? $submission->created_at->format('d/m/Y H:i')
            : date('d/m/Y H:i');

        // File caricati: allegati se in totale stanno sotto la soglia, altrimenti
        // link firmati a scadenza (email troppo pesanti finiscono in spam o
        // vengono rifiutate dai server di posta).
        $files = $submission->exists ? $submission->files()->get() : collect();
        $totalBytes = (int) $files->sum('size');
        $attach = $totalBytes <= FileTypes::EMAIL_ATTACH_MAX_BYTES;
        $storage = new FileStorage();

        $fileInfo = [];
        $attachments = [];
        foreach ($files as $file) {
            $fileInfo[] = [
                'field_key' => $file->field_key,
                'name' => $file->original_name,
                'url' => $attach ? null : FileStorage::signedUrl($file),
            ];
            if ($attach) {
                $attachments[] = [
                    'path' => $storage->absolutePath($file->stored_path),
                    'name' => $file->original_name,
                    'mime' => $file->mime,
                ];
            }
        }

        $message = $this->buildNotification(
            $form,
            is_array($submission->payload) ? $submission->payload : [],
            $submission->source_url,
            $submittedAt,
            $fileInfo
        );

        $this->mailer->send(
            $recipients,
            $message['subject'],
            $message['html'],
            $message['text'],
            $message['reply_to'],
            $attachments,
            $message['cc'],
            $message['bcc'],
            $message['from_email'],
            $message['from_name']
        );
    }

    /**
     * Invia l'email di conferma (autoresponder) all'utente che ha compilato il form.
     *
     * @throws \RuntimeException
     */
    public function sendAutoresponder(Form $form, Submission $submission): void
    {
        $message = $this->buildAutoresponder(
            $form,
            is_array($submission->payload) ? $submission->payload : []
        );

        $this->mailer->send(
            $message['to'],
            $message['subject'],
            $message['html'],
            $message['text'],
            $message['reply_to'],
            [],
            [],
            [],
            $message['from_email'],
            $message['from_name']
        );
    }

    /**
     * Invia un'email di test per verificare la configurazione SMTP dall'admin.
     * Se il form ha un mittente personalizzato (notifica o autoresponder), lo usa
     * per verificare subito che il server SMTP lo accetti.
     *
     * @throws \RuntimeException
     */
    public function sendTest(Form $form, string $recipient): void
    {
        $recipient = trim($recipient);
        if ($recipient === '' || filter_var($recipient, FILTER_VALIDATE_EMAIL) === false) {
            throw new \RuntimeException('Indirizzo email di test non valido.');
        }

        $host = trim((string) Env::get('MAIL_HOST', ''));
        $port = Env::int('MAIL_PORT', 465);
        $now = date('d/m/Y H:i:s');

        $fromEmail = $this->cleanEmail($form->notify_from_email) ?? $this->cleanEmail($form->autoresponder_from_email);
        $fromName = $this->cleanHeaderName($form->notify_from_name) ?? $this->cleanHeaderName($form->autoresponder_from_name);
        $effectiveFromEmail = $fromEmail ?? MailerService::fromAddress();
        $effectiveFromName = $fromName ?? MailerService::fromName();
        $senderDisplay = $effectiveFromName !== '' ? "{$effectiveFromName} <{$effectiveFromEmail}>" : $effectiveFromEmail;

        $subject = '[Test ECF] Verifica posta in uscita — ' . $this->stripNewlines($form->name);
        $formNameEsc = $this->e($form->name);
        $hostEsc = $this->e($host . ':' . $port);
        $senderEsc = $this->e($senderDisplay);
        $nowEsc = $this->e($now);

        $innerHtml = <<<HTML
          <p style="margin:0 0 12px;">Questa è un'email di test inviata da <strong>ECF — Edysma Centralized Forms</strong> per verificare la configurazione della posta in uscita.</p>
          <p style="margin:0 0 12px;"><strong>Form:</strong> {$formNameEsc}<br>
          <strong>Mittente:</strong> {$senderEsc}<br>
          <strong>Server SMTP:</strong> {$hostEsc}<br>
          <strong>Data/ora:</strong> {$nowEsc}</p>
          <p style="margin:0;color:#4b5563;font-size:13px;">Se leggi questo messaggio, l'invio SMTP funziona correttamente.</p>
        HTML;

        $html = $this->wrapHtml('Test posta in uscita', $innerHtml);
        $text = "Questa è un'email di test inviata da ECF — Edysma Centralized Forms.\n\n"
            . "Form: {$form->name}\n"
            . "Mittente: {$senderDisplay}\n"
            . "Server SMTP: {$host}:{$port}\n"
            . "Data/ora: {$now}\n\n"
            . "Se leggi questo messaggio, l'invio SMTP funziona correttamente.\n";

        $this->mailer->send($recipient, $subject, $html, $text, null, [], [], [], $fromEmail, $fromName);
    }

    /**
     * Costruisce oggetto, corpo HTML/testo e Reply-To per la notifica.
     *
     * @param array<string, mixed> $payload
     * @param array<int, array{field_key: string, name: string, url: ?string}> $files
     *        file della submission; con url valorizzato vengono resi come link
     *        (modalità "link firmati"), altrimenti si intendono allegati.
     * @return array{subject: string, html: string, text: string, reply_to: ?string, cc: string[], bcc: string[], from_email: ?string, from_name: ?string}
     */
    public function buildNotification(
        Form $form,
        array $payload,
        ?string $sourceUrl = null,
        ?string $submittedAt = null,
        array $files = []
    ): array {
        $payload = $this->displayPayload($form, $payload);
        $subjectTpl = is_string($form->notify_subject) && trim($form->notify_subject) !== ''
            ? $form->notify_subject
            : self::DEFAULT_NOTIFY_SUBJECT;
        $subject = $this->stripNewlines($this->interpolate($subjectTpl, $form, $payload, false));

        $replyTo = null;
        $replyField = is_string($form->notify_reply_to_field) ? trim($form->notify_reply_to_field) : '';
        if ($replyField !== '') {
            $candidate = trim((string) ($this->lookupPayloadValue($payload, $replyField) ?? ''));
            if ($candidate !== '' && filter_var($candidate, FILTER_VALIDATE_EMAIL) !== false) {
                $replyTo = $candidate;
            }
        }

        $customBodyTpl = is_string($form->notify_body) ? trim($form->notify_body) : '';
        $hasCustomBody = $customBodyTpl !== '';

        if ($hasCustomBody) {
            $rendered = $this->renderCustomBody($customBodyTpl, $form, $payload, $files);
            $hasSummary = $rendered['has_summary'];
        } else {
            $tableHtml = $this->renderSummaryTableHtml($form, $payload, $files);
            $summaryText = $this->renderSummaryText($form, $payload, $files);
            $hasSummary = true;
        }

        $metaPartsHtml = [];
        $metaPartsText = [];
        if ($files !== []) {
            $linked = array_values(array_filter($files, static fn (array $f) => !empty($f['url'])));
            if ($linked !== []) {
                $until = date('d/m/Y', time() + FileStorage::SIGNED_LINK_TTL);
                if ($hasSummary) {
                    $metaPartsHtml[] = '<strong>File:</strong> ' . $this->e("scaricabili dai link sopra fino al {$until}, poi dal pannello ECF");
                    $metaPartsText[] = "File: scaricabili dai link sopra fino al {$until}, poi dal pannello ECF";
                } else {
                    // Senza {riepilogo} i link firmati non compaiono nel corpo: li includiamo
                    // nel footer così i destinatari non perdono l'accesso ai file caricati.
                    $linksHtml = implode(', ', array_map(
                        fn (array $f) => '<a href="' . $this->e((string) $f['url']) . '" style="color:#4f46e5;">' . $this->e((string) $f['name']) . '</a>',
                        $linked
                    ));
                    $metaPartsHtml[] = '<strong>File:</strong> ' . $linksHtml . ' ' . $this->e("(scaricabili fino al {$until}, poi dal pannello ECF)");
                    $linksText = implode("\n  ", array_map(
                        static fn (array $f) => (string) $f['name'] . ' — ' . (string) $f['url'],
                        $linked
                    ));
                    $metaPartsText[] = "File (scaricabili fino al {$until}, poi dal pannello ECF):\n  {$linksText}";
                }
            } else {
                $metaPartsHtml[] = '<strong>File:</strong> ' . $this->e(count($files) . ' allegati a questa email');
                $metaPartsText[] = 'File: ' . count($files) . ' allegati a questa email';
            }
        }
        if ($submittedAt !== null && $submittedAt !== '') {
            $metaPartsHtml[] = '<strong>Data:</strong> ' . $this->e($submittedAt);
            $metaPartsText[] = 'Data: ' . $submittedAt;
        }
        if ($sourceUrl !== null && $sourceUrl !== '') {
            $metaPartsHtml[] = '<strong>Pagina:</strong> ' . $this->e($sourceUrl);
            $metaPartsText[] = 'Pagina: ' . $sourceUrl;
        }
        $metaHtml = $metaPartsHtml !== []
            ? '<p style="margin:18px 0 0;padding-top:12px;border-top:1px solid #e5e7eb;color:#6b7280;font-size:12px;line-height:1.6;">' . implode('<br>', $metaPartsHtml) . '</p>'
            : '';

        if ($hasCustomBody) {
            $html = $this->wrapHtml($form->name, $rendered['html'] . $metaHtml);
            $text = $rendered['text'];
            if ($metaPartsText !== []) {
                $text = rtrim($text) . "\n\n" . str_repeat('-', 40) . "\n" . implode("\n", $metaPartsText) . "\n";
            }
        } else {
            $introHtml = '<p style="margin:0 0 16px;color:#374151;">È stata ricevuta una nuova compilazione per il form <strong>' . $this->e($form->name) . '</strong>:</p>';
            $html = $this->wrapHtml($form->name, $introHtml . $tableHtml . $metaHtml);

            $text = "Nuova compilazione ricevuta per: {$form->name}\n"
                . str_repeat('-', 40) . "\n"
                . $summaryText;
            if ($metaPartsText !== []) {
                $text .= "\n" . str_repeat('-', 40) . "\n" . implode("\n", $metaPartsText) . "\n";
            }
        }

        $toSet = $this->emailSet(is_array($form->notify_recipients) ? $form->notify_recipients : []);
        $cc = $this->deduplicatedEmails(is_array($form->notify_cc) ? $form->notify_cc : [], $toSet);
        $bcc = $this->deduplicatedEmails(is_array($form->notify_bcc) ? $form->notify_bcc : [], $toSet);

        return [
            'subject' => $subject,
            'html' => $html,
            'text' => $text,
            'reply_to' => $replyTo,
            'cc' => $cc,
            'bcc' => $bcc,
            'from_email' => $this->cleanEmail($form->notify_from_email),
            'from_name' => $this->cleanHeaderName($form->notify_from_name),
        ];
    }

    /**
     * Costruisce destinatario, oggetto, mittente, Reply-To e corpo HTML/testo per l'autoresponder.
     *
     * @param array<string, mixed> $payload
     * @return array{to: string, subject: string, html: string, text: string, from_email: ?string, from_name: ?string, reply_to: ?string}
     * @throws \RuntimeException se manca un indirizzo email valido nel payload
     */
    public function buildAutoresponder(Form $form, array $payload): array
    {
        $payload = $this->displayPayload($form, $payload);
        $emailKey = is_string($form->autoresponder_email_field) ? trim($form->autoresponder_email_field) : '';
        $rawEmail = $emailKey !== '' ? $this->lookupPayloadValue($payload, $emailKey) : null;
        $to = is_string($rawEmail) ? trim($rawEmail) : '';

        if ($to === '' || filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
            throw new \RuntimeException('Indirizzo email destinatario non disponibile per l\'autoresponder.');
        }

        $subjectTpl = is_string($form->autoresponder_subject) && trim($form->autoresponder_subject) !== ''
            ? $form->autoresponder_subject
            : self::DEFAULT_AUTORESPONDER_SUBJECT;
        $subject = $this->stripNewlines($this->interpolate($subjectTpl, $form, $payload, false));

        $rendered = $this->renderCustomBody((string) ($form->autoresponder_body ?? ''), $form, $payload);
        $html = $this->wrapHtml($form->name, $rendered['html']);

        return [
            'to' => $to,
            'subject' => $subject,
            'html' => $html,
            'text' => $rendered['text'],
            'from_email' => $this->cleanEmail($form->autoresponder_from_email),
            'from_name' => $this->cleanHeaderName($form->autoresponder_from_name),
            'reply_to' => $this->cleanEmail($form->autoresponder_reply_to),
        ];
    }

    /**
     * Renderizza un corpo email personalizzato (usato da notifica e autoresponder).
     * Supporta `{form_name}`, `{chiave_campo}` e il segnaposto speciale `{riepilogo}`
     * (anche `{Riepilogo}`, `{ riepilogo }`, `{{riepilogo}}`).
     * Tutto il testo è escapato prima della sostituzione così l'input utente non può iniettare HTML.
     *
     * @param array<string, mixed> $payload
     * @param array<int, array{field_key: string, name: string, url: ?string}> $files
     * @return array{html: string, text: string, has_summary: bool}
     */
    private function renderCustomBody(string $bodyTpl, Form $form, array $payload, array $files = []): array
    {
        $summaryPattern = '/(?:\{\{\s*riepilogo\s*\}\}|\{\s*riepilogo\s*\})/i';
        $summaryMarker = '__ECF_SUMMARY_' . bin2hex(random_bytes(8)) . '__';
        $hasSummary = preg_match($summaryPattern, $bodyTpl) === 1;
        $bodyForHtml = $hasSummary ? (string) preg_replace($summaryPattern, $summaryMarker, $bodyTpl) : $bodyTpl;

        $escapedBody = $this->interpolate($this->e($bodyForHtml), $form, $payload, true);
        $formattedHtml = '<div style="color:#1f2937;font-size:15px;line-height:1.6;">' . nl2br($escapedBody, false) . '</div>';
        if ($hasSummary) {
            $tableHtml = '<div style="margin:16px 0;">' . $this->renderSummaryTableHtml($form, $payload, $files) . '</div>';
            $formattedHtml = str_replace($summaryMarker, $tableHtml, $formattedHtml);
        }

        $bodyForText = $hasSummary ? (string) preg_replace($summaryPattern, $summaryMarker, $bodyTpl) : $bodyTpl;
        $textBody = $this->interpolate($bodyForText, $form, $payload, false);
        if ($hasSummary) {
            $textBody = str_replace($summaryMarker, "\n" . $this->renderSummaryText($form, $payload, $files), $textBody);
        }

        return [
            'html' => $formattedHtml,
            'text' => $textBody,
            'has_summary' => $hasSummary,
        ];
    }

    /**
     * Sostituisce `{form_name}` e `{chiave_campo}` in un singolo passaggio
     * (evita doppia espansione se l'utente inserisce `{...}` in un campo).
     *
     * Tollera varianti comuni nei template: maiuscole/minuscole (`{Nome}`),
     * spazi interni (`{ nome }`), doppie graffe (`{{nome}}`) e, come fallback,
     * la label normalizzata del campo quando non combacia con la sua `key`.
     *
     * @param array<string, mixed> $payload
     */
    /**
     * Solo per le email: le date (salvate e esportate in ISO YYYY-MM-DD) sono
     * mostrate nel formato italiano GG/MM/AAAA, sia nel riepilogo sia nei segnaposto.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function displayPayload(Form $form, array $payload): array
    {
        foreach ($form->fields as $field) {
            $value = $payload[$field->key] ?? null;
            if ($field->type === 'date' && is_string($value)
                && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) === 1) {
                $payload[$field->key] = "{$m[3]}/{$m[2]}/{$m[1]}";
            }
        }

        return $payload;
    }

    private function interpolate(string $template, Form $form, array $payload, bool $escapeHtml): string
    {
        // Indice normalizzato delle chiavi del payload (case-insensitive + slug).
        $normalizedPayload = [];
        foreach ($payload as $k => $v) {
            $kStr = (string) $k;
            $lower = strtolower($kStr);
            if (!array_key_exists($lower, $normalizedPayload)) {
                $normalizedPayload[$lower] = $v;
            }
            $slug = $this->normalizeToken($kStr);
            if ($slug !== '' && !array_key_exists($slug, $normalizedPayload)) {
                $normalizedPayload[$slug] = $v;
            }
        }

        // Fallback sulle label dei campi del form (es. label "Nome" con key "first_name").
        $labelToValue = [];
        foreach ($form->fields as $field) {
            $labelSlug = $this->normalizeToken((string) $field->label);
            if ($labelSlug === '' || array_key_exists($labelSlug, $labelToValue)) {
                continue;
            }
            $fieldKey = (string) $field->key;
            if (array_key_exists($fieldKey, $payload)) {
                $labelToValue[$labelSlug] = $payload[$fieldKey];
            } else {
                $fieldKeySlug = $this->normalizeToken($fieldKey);
                if ($fieldKeySlug !== '' && array_key_exists($fieldKeySlug, $normalizedPayload)) {
                    $labelToValue[$labelSlug] = $normalizedPayload[$fieldKeySlug];
                }
            }
        }

        return (string) preg_replace_callback(
            '/(?:\{\{\s*([a-zA-Z0-9_\-]+)\s*\}\}|\{\s*([a-zA-Z0-9_\-]+)\s*\})/',
            function (array $m) use ($form, $payload, $normalizedPayload, $labelToValue, $escapeHtml): string {
                $rawToken = $m[1] !== '' ? $m[1] : $m[2];
                $lower = strtolower($rawToken);
                $slug = $this->normalizeToken($rawToken);

                if ($slug === 'form_name') {
                    $val = (string) $form->name;
                } elseif (array_key_exists($rawToken, $payload)) {
                    $val = $this->formatValue($payload[$rawToken]);
                } elseif (array_key_exists($lower, $normalizedPayload)) {
                    $val = $this->formatValue($normalizedPayload[$lower]);
                } elseif ($slug !== '' && array_key_exists($slug, $normalizedPayload)) {
                    $val = $this->formatValue($normalizedPayload[$slug]);
                } elseif ($slug !== '' && array_key_exists($slug, $labelToValue)) {
                    $val = $this->formatValue($labelToValue[$slug]);
                } else {
                    // Token non trovato (es. testo libero): lo lascia intatto.
                    return $m[0];
                }

                return $escapeHtml ? $this->e($val) : $val;
            },
            $template
        );
    }

    /**
     * Cerca una chiave nel payload con fallback case-insensitive/slug.
     *
     * @param array<string, mixed> $payload
     */
    private function lookupPayloadValue(array $payload, string $key): mixed
    {
        if (array_key_exists($key, $payload)) {
            return $payload[$key];
        }

        $targetSlug = $this->normalizeToken($key);
        if ($targetSlug === '') {
            return null;
        }

        foreach ($payload as $k => $v) {
            if ($this->normalizeToken((string) $k) === $targetSlug) {
                return $v;
            }
        }

        return null;
    }

    /**
     * Normalizza un token o una label in slug ASCII minuscolo (`Nome e Cognome` → `nome_e_cognome`).
     */
    private function normalizeToken(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }

        $value = strtr($value, [
            'à' => 'a', 'á' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'À' => 'a', 'Á' => 'a', 'Â' => 'a', 'Ä' => 'a',
            'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e', 'È' => 'e', 'É' => 'e', 'Ê' => 'e', 'Ë' => 'e',
            'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i', 'Ì' => 'i', 'Í' => 'i', 'Î' => 'i', 'Ï' => 'i',
            'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o', 'Ò' => 'o', 'Ó' => 'o', 'Ô' => 'o', 'Ö' => 'o',
            'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u', 'Ù' => 'u', 'Ú' => 'u', 'Û' => 'u', 'Ü' => 'u',
        ]);
        $value = strtolower($value);
        $value = (string) preg_replace('/[^a-z0-9_]+/', '_', $value);

        return trim($value, '_');
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<int, array{field_key: string, name: string, url: ?string}> $files
     * @return array<int, array{label: string, value: string, links?: array<int, array{name: string, url: string}>}>
     */
    private function summaryRows(Form $form, array $payload, array $files = []): array
    {
        $rows = [];
        $seen = [];

        foreach ($form->fields as $field) {
            $key = $field->key;
            $seen[$key] = true;
            if (!$field->isInput()) {
                continue; // le sezioni non compaiono nel riepilogo
            }
            $raw = $payload[$key] ?? '';
            if ($field->type === 'privacy_consent') {
                $formatted = !empty($raw) ? 'Accettata' : 'Non accettata';
            } else {
                $formatted = $this->formatValue($raw);
            }
            $row = ['label' => $field->label ?: $key, 'value' => $formatted];
            if ($field->type === 'file') {
                $links = [];
                foreach ($files as $f) {
                    if (($f['field_key'] ?? null) === $key && !empty($f['url'])) {
                        $links[] = ['name' => (string) $f['name'], 'url' => (string) $f['url']];
                    }
                }
                if ($links !== []) {
                    $row['links'] = $links;
                }
            }
            $rows[] = $row;
        }

        // Eventuali chiavi residue nel payload non più presenti nei campi correnti.
        foreach ($payload as $key => $raw) {
            if (isset($seen[$key])) {
                continue;
            }
            $rows[] = ['label' => (string) $key, 'value' => $this->formatValue($raw)];
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<int, array{field_key: string, name: string, url: ?string}> $files
     */
    private function renderSummaryTableHtml(Form $form, array $payload, array $files = []): string
    {
        $rowsHtml = '';
        foreach ($this->summaryRows($form, $payload, $files) as $row) {
            $labelEsc = $this->e($row['label']);
            if (!empty($row['links'])) {
                $valEsc = implode('<br>', array_map(
                    fn (array $l) => '<a href="' . $this->e($l['url']) . '" style="color:#4f46e5;">' . $this->e($l['name']) . '</a>',
                    $row['links']
                ));
            } else {
                $valEsc = $row['value'] !== ''
                    ? nl2br($this->e($row['value']), false)
                    : '<span style="color:#9ca3af;">—</span>';
            }
            $rowsHtml .= <<<HTML
              <tr>
                <th align="left" valign="top" style="padding:10px 12px;border-bottom:1px solid #e5e7eb;background:#f9fafb;color:#374151;font-size:13px;font-weight:600;width:34%;">{$labelEsc}</th>
                <td valign="top" style="padding:10px 12px;border-bottom:1px solid #e5e7eb;color:#111827;font-size:14px;">{$valEsc}</td>
              </tr>
            HTML;
        }

        return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;border:1px solid #e5e7eb;border-radius:6px;overflow:hidden;">'
            . $rowsHtml
            . '</table>';
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<int, array{field_key: string, name: string, url: ?string}> $files
     */
    private function renderSummaryText(Form $form, array $payload, array $files = []): string
    {
        $lines = [];
        foreach ($this->summaryRows($form, $payload, $files) as $row) {
            $val = $row['value'] !== '' ? $row['value'] : '—';
            if (!empty($row['links'])) {
                $val = implode("\n  ", array_map(static fn (array $l) => $l['name'] . ' — ' . $l['url'], $row['links']));
            }
            $lines[] = $row['label'] . ': ' . $val;
        }

        return implode("\n", $lines) . "\n";
    }

    private function wrapHtml(string $title, string $innerHtml): string
    {
        $titleEsc = $this->e($title);

        return <<<HTML
        <!doctype html>
        <html lang="it">
        <head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head>
        <body style="margin:0;padding:24px 12px;background:#f3f4f6;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#111827;">
          <table role="presentation" width="100%" cellpadding="0" cellspacing="0">
            <tr>
              <td align="center">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px;background:#ffffff;border:1px solid #e5e7eb;border-radius:10px;overflow:hidden;">
                  <tr>
                    <td style="padding:20px 24px;border-bottom:1px solid #e5e7eb;background:#f9fafb;">
                      <h1 style="margin:0;font-size:18px;font-weight:700;color:#111827;">{$titleEsc}</h1>
                    </td>
                  </tr>
                  <tr>
                    <td style="padding:24px;">
                      {$innerHtml}
                    </td>
                  </tr>
                </table>
              </td>
            </tr>
          </table>
        </body>
        </html>
        HTML;
    }

    private function formatValue(mixed $value): string
    {
        if (is_array($value)) {
            return implode(', ', array_map('strval', $value));
        }

        return trim((string) ($value ?? ''));
    }

    private function stripNewlines(string $value): string
    {
        return trim((string) preg_replace('/[\r\n]+/', ' ', $value));
    }

    private function cleanHeaderName(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $clean = $this->stripNewlines($value);

        return $clean !== '' ? $clean : null;
    }

    private function cleanEmail(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $clean = trim((string) preg_replace('/[\r\n]+/', '', $value));

        return ($clean !== '' && filter_var($clean, FILTER_VALIDATE_EMAIL) !== false) ? $clean : null;
    }

    /**
     * @param array<int, mixed> $list
     * @return array<string, bool>
     */
    private function emailSet(array $list): array
    {
        $set = [];
        foreach ($list as $item) {
            $email = $this->cleanEmail($item);
            if ($email !== null) {
                $set[strtolower($email)] = true;
            }
        }

        return $set;
    }

    /**
     * Filtra indirizzi validi evitando duplicati (case-insensitive) rispetto a `$seen`,
     * aggiornando `$seen` sul posto così BCC evita duplicati anche rispetto a CC.
     *
     * @param array<int, mixed> $list
     * @param array<string, bool> $seen
     * @return string[]
     */
    private function deduplicatedEmails(array $list, array &$seen): array
    {
        $out = [];
        foreach ($list as $item) {
            $email = $this->cleanEmail($item);
            if ($email === null) {
                continue;
            }
            $lower = strtolower($email);
            if (isset($seen[$lower])) {
                continue;
            }
            $seen[$lower] = true;
            $out[] = $email;
        }

        return $out;
    }

    private function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
