<?php

declare(strict_types=1);

namespace Ecf\Services;

use Ecf\Models\AuditLog;
use Ecf\Models\Form;
use Ecf\Models\User;
use Ecf\Support\Env;

/**
 * Traccia i tentativi di spam intercettati dall'honeypot nel Registro attività
 * (categoria `security`, azione `submission.spam_honeypot`) e invia un'email
 * di avviso ai Super Admin attivi quando un form supera una soglia di tentativi
 * nella finestra temporale configurata, con cooldown persistente su DB.
 *
 * Ogni errore di DB o SMTP viene catturato in silenzio così il silent-drop
 * HTTP 200 verso il bot non viene mai alterato.
 */
final class SpamAlertService
{
    public const SPAM_ACTION = 'submission.spam_honeypot';
    public const ALERT_ACTION = 'spam.alert_sent';

    public const DEFAULT_THRESHOLD = 5;
    public const DEFAULT_WINDOW_MINUTES = 60;
    public const DEFAULT_COOLDOWN_MINUTES = 60;

    /** @var (callable(string[], string, string, string): void)|null */
    private $sender;

    private ?int $thresholdOverride;
    private ?int $windowMinutesOverride;
    private ?int $cooldownMinutesOverride;

    /**
     * @param (callable(string[], string, string, string): void)|null $sender
     */
    public function __construct(
        ?callable $sender = null,
        ?int $threshold = null,
        ?int $windowMinutes = null,
        ?int $cooldownMinutes = null
    ) {
        $this->sender = $sender;
        $this->thresholdOverride = $threshold;
        $this->windowMinutesOverride = $windowMinutes;
        $this->cooldownMinutesOverride = $cooldownMinutes;
    }

    /**
     * Registra il tentativo di spam honeypot nel Registro attività (sopprimendo
     * la voce HTTP generica `ok` del middleware) e, se la soglia oraria viene
     * raggiunta fuori cooldown, invia un avviso email ai Super Admin attivi.
     *
     * @param array<string, mixed> $rawInput
     * @return bool true se è stato inviato un avviso email in questa chiamata
     */
    public function handleHoneypotBlocked(
        Form $form,
        ?string $ip,
        ?string $sourceUrl,
        string $honeypotValue,
        array $rawInput = [],
        ?string $url = null,
        ?\DateTimeInterface $now = null
    ): bool {
        $auditor = Auditor::instance();
        // Evita che AuditMiddleware aggiunga una seconda voce `action` con esito `ok` (HTTP 200).
        $auditor->skipHttpLog();

        $properties = [
            'reason' => 'honeypot',
            'honeypot_value' => mb_substr(trim($honeypotValue), 0, 200),
            'recaptcha_enabled' => (bool) $form->recaptchaActive(),
        ];
        if ($sourceUrl !== null && $sourceUrl !== '') {
            $properties['source_url'] = $sourceUrl;
        }
        $cleanInput = AuditCleaner::cleanInput($rawInput);
        if ($cleanInput !== []) {
            $properties['input'] = $cleanInput;
        }

        $createdAt = $now !== null
            ? \DateTimeImmutable::createFromInterface($now)->format('Y-m-d H:i:s.v')
            : AuditCleaner::formatTimestamp();

        $auditor->record('security', self::SPAM_ACTION, [
            'created_at' => $createdAt,
            'form_id' => $form->id,
            'subject_type' => 'form',
            'subject_id' => $form->id,
            'subject_label' => $form->auditLabel(),
            'method' => 'POST',
            'url' => $url,
            'status' => 200,
            'outcome' => 'denied',
            'properties' => $properties,
        ]);

        return $this->notifyIfThresholdReached($form, $ip, $sourceUrl, $now);
    }

    /**
     * Verifica soglia e cooldown su `audit_logs`; se superata, avvisa i destinatari configurati
     * sul form (o tutti i Super Admin attivi se non specificati).
     */
    public function notifyIfThresholdReached(
        Form $form,
        ?string $currentIp = null,
        ?string $sourceUrl = null,
        ?\DateTimeInterface $now = null
    ): bool {
        $cfg = $this->resolveConfig($form);
        if (!$cfg['enabled'] || $cfg['threshold'] <= 0) {
            return false;
        }

        try {
            $baseNow = $now !== null
                ? \DateTimeImmutable::createFromInterface($now)
                : new \DateTimeImmutable('now', new \DateTimeZone('Europe/Rome'));

            $windowStart = $baseNow->modify("-{$cfg['window_minutes']} minutes")->format('Y-m-d H:i:s.v');

            // Conta i tentativi già salvati su DB nella finestra + 1 (il tentativo corrente ancora nel buffer).
            $previousCount = AuditLog::where('form_id', $form->id)
                ->where('action', self::SPAM_ACTION)
                ->where('created_at', '>=', $windowStart)
                ->count();
            $totalCount = $previousCount + 1;

            if ($totalCount < $cfg['threshold']) {
                return false;
            }

            // Cooldown persistente su DB: evita email ripetute durante la stessa ondata di spam.
            $cooldownStart = $baseNow->modify("-{$cfg['cooldown_minutes']} minutes")->format('Y-m-d H:i:s.v');
            $alreadyAlerted = AuditLog::where('form_id', $form->id)
                ->where('action', self::ALERT_ACTION)
                ->where('outcome', 'ok')
                ->where('created_at', '>=', $cooldownStart)
                ->exists();

            if ($alreadyAlerted) {
                return false;
            }

            $recipients = $this->resolveRecipients($form);
            if ($recipients === []) {
                return false;
            }

            if ($this->sender === null && !MailerService::isConfigured()) {
                return false;
            }

            $topIps = $this->collectTopIps($form->id, $windowStart, $currentIp);
            $email = $this->buildAlertEmail($form, $totalCount, $topIps, $sourceUrl, $cfg);

            try {
                if ($this->sender !== null) {
                    ($this->sender)($recipients, $email['subject'], $email['html'], $email['text']);
                } else {
                    (new MailerService())->send($recipients, $email['subject'], $email['html'], $email['text']);
                }

                Auditor::instance()->record('security', self::ALERT_ACTION, [
                    'created_at' => $baseNow->format('Y-m-d H:i:s.v'),
                    'form_id' => $form->id,
                    'subject_type' => 'form',
                    'subject_id' => $form->id,
                    'subject_label' => $form->auditLabel(),
                    'outcome' => 'ok',
                    'properties' => [
                        'attempts' => $totalCount,
                        'window_minutes' => $cfg['window_minutes'],
                        'threshold' => $cfg['threshold'],
                        'recipients_count' => count($recipients),
                        'top_ips' => $topIps,
                    ],
                ]);

                return true;
            } catch (\Throwable $e) {
                error_log('[ECF SpamAlert] Errore invio email avviso spam: ' . $e->getMessage());
                Auditor::instance()->record('security', self::ALERT_ACTION, [
                    'created_at' => $baseNow->format('Y-m-d H:i:s.v'),
                    'form_id' => $form->id,
                    'subject_type' => 'form',
                    'subject_id' => $form->id,
                    'subject_label' => $form->auditLabel(),
                    'outcome' => 'error',
                    'properties' => [
                        'attempts' => $totalCount,
                        'window_minutes' => $cfg['window_minutes'],
                        'error' => mb_substr($e->getMessage(), 0, 300),
                    ],
                ]);

                return false;
            }
        } catch (\Throwable $e) {
            error_log('[ECF SpamAlert] Errore controllo soglia spam: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Risolve la configurazione effettiva per il form (override costruttore > DB form > .env > default 5/60/60).
     *
     * @return array{enabled: bool, threshold: int, window_minutes: int, cooldown_minutes: int}
     */
    public function resolveConfig(Form $form): array
    {
        $enabled = $form->spam_alert_enabled === null
            ? Form::SPAM_ALERT_DEFAULT_ENABLED
            : (bool) $form->spam_alert_enabled;

        $formThreshold = is_numeric($form->spam_alert_threshold) && (int) $form->spam_alert_threshold > 0
            ? (int) $form->spam_alert_threshold
            : null;
        $formWindow = is_numeric($form->spam_alert_window_minutes) && (int) $form->spam_alert_window_minutes > 0
            ? (int) $form->spam_alert_window_minutes
            : null;
        $formCooldown = is_numeric($form->spam_alert_cooldown_minutes) && (int) $form->spam_alert_cooldown_minutes > 0
            ? (int) $form->spam_alert_cooldown_minutes
            : null;

        return [
            'enabled' => $enabled,
            'threshold' => $this->thresholdOverride ?? $formThreshold ?? Env::int('SPAM_ALERT_THRESHOLD', self::DEFAULT_THRESHOLD),
            'window_minutes' => max(1, $this->windowMinutesOverride ?? $formWindow ?? Env::int('SPAM_ALERT_WINDOW_MINUTES', self::DEFAULT_WINDOW_MINUTES)),
            'cooldown_minutes' => max(1, $this->cooldownMinutesOverride ?? $formCooldown ?? Env::int('SPAM_ALERT_COOLDOWN_MINUTES', self::DEFAULT_COOLDOWN_MINUTES)),
        ];
    }

    /**
     * Costruisce oggetto, corpo HTML e testo puro dell'email di avviso spam.
     *
     * @param array<string, int> $topIps mappa IP => numero tentativi
     * @param array{enabled: bool, threshold: int, window_minutes: int, cooldown_minutes: int}|null $cfg
     * @return array{subject: string, html: string, text: string}
     */
    public function buildAlertEmail(Form $form, int $attempts, array $topIps, ?string $sourceUrl = null, ?array $cfg = null): array
    {
        $cfg ??= $this->resolveConfig($form);
        $windowMinutes = $cfg['window_minutes'];
        $threshold = $cfg['threshold'];
        $cooldownMinutes = $cfg['cooldown_minutes'];

        $formName = (string) $form->name;
        $safeName = trim((string) preg_replace('/[\r\n]+/', ' ', $formName));
        $subject = "[ECF Sicurezza] Rilevati {$attempts} tentativi di spam su \"{$safeName}\"";

        $appUrl = rtrim((string) Env::get('APP_URL', ''), '/');
        $auditLink = $appUrl !== '' ? "{$appUrl}/#/audit-logs?form_id={$form->id}&category=security" : null;
        $formLink = $appUrl !== '' ? "{$appUrl}/#/forms/{$form->id}" : null;

        $ipRowsHtml = '';
        $ipLinesText = [];
        foreach ($topIps as $ip => $cnt) {
            $ipEsc = $this->e($ip);
            $ipRowsHtml .= "<li><code>{$ipEsc}</code> — <strong>{$cnt}</strong> tentativi</li>";
            $ipLinesText[] = "- {$ip}: {$cnt} tentativi";
        }
        if ($ipRowsHtml === '') {
            $ipRowsHtml = '<li>Non disponibile</li>';
            $ipLinesText[] = '- Non disponibile';
        }

        $formNameEsc = $this->e($formName);
        $sourceEsc = $sourceUrl !== null && $sourceUrl !== '' ? $this->e($sourceUrl) : 'Non disponibile';
        $recaptchaStatus = $form->recaptchaActive() ? 'Attivo' : 'Disattivo (solo honeypot)';

        $buttonsHtml = '';
        if ($auditLink !== null && $formLink !== null) {
            $auditEsc = $this->e($auditLink);
            $formEsc = $this->e($formLink);
            $buttonsHtml = <<<HTML
              <p style="margin:20px 0 0;">
                <a href="{$auditEsc}" style="display:inline-block;padding:10px 16px;background:#2a68a1;color:#ffffff;text-decoration:none;border-radius:6px;font-weight:600;font-size:14px;margin-right:8px;">Apri Registro attività</a>
                <a href="{$formEsc}" style="display:inline-block;padding:10px 16px;background:#f3f4f6;color:#111827;text-decoration:none;border-radius:6px;border:1px solid #d1d5db;font-weight:600;font-size:14px;">Configura form</a>
              </p>
            HTML;
        }

        $html = <<<HTML
        <!doctype html>
        <html lang="it">
        <head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head>
        <body style="margin:0;padding:24px 12px;background:#f3f4f6;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#111827;">
          <table role="presentation" width="100%" cellpadding="0" cellspacing="0">
            <tr>
              <td align="center">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px;background:#ffffff;border:1px solid #e5e7eb;border-radius:10px;overflow:hidden;">
                  <tr>
                    <td style="padding:18px 24px;border-bottom:1px solid #f8e6e1;background:#fdf2f0;">
                      <h1 style="margin:0;font-size:17px;font-weight:700;color:#a3412c;">Avviso anti-spam · {$formNameEsc}</h1>
                    </td>
                  </tr>
                  <tr>
                    <td style="padding:22px 24px;font-size:14px;line-height:1.6;">
                      <p style="margin:0 0 12px;">
                        Negli ultimi <strong>{$windowMinutes} minuti</strong> l'honeypot ha bloccato
                        <strong>{$attempts} tentativi di spam</strong> sul form <strong>{$formNameEsc}</strong>
                        (soglia avviso: {$threshold}).
                      </p>
                      <p style="margin:0 0 12px;">
                        <strong>Stato reCAPTCHA v2:</strong> {$recaptchaStatus}<br>
                        <strong>Ultima pagina di origine:</strong> {$sourceEsc}
                      </p>
                      <p style="margin:0 0 6px;"><strong>Indirizzi IP rilevati nella finestra:</strong></p>
                      <ul style="margin:0 0 14px;padding-left:20px;">{$ipRowsHtml}</ul>
                      <p style="margin:0;padding:12px;background:#f8fafc;border:1px solid #e5e7eb;border-radius:6px;font-size:13px;color:#374151;">
                        <strong>Contromisure consigliate:</strong> se i tentativi continuano, attiva
                        <strong>Google reCAPTCHA v2</strong> nel tab <em>Anti-spam</em> del form
                        e limita le <strong>Origini autorizzate</strong> ai soli domini del cliente.
                      </p>
                      {$buttonsHtml}
                      <p style="margin:18px 0 0;color:#6b7280;font-size:12px;">
                        Questo avviso viene inviato al massimo una volta ogni {$cooldownMinutes} minuti per singolo form.
                      </p>
                    </td>
                  </tr>
                </table>
              </td>
            </tr>
          </table>
        </body>
        </html>
        HTML;

        $text = "AVVISO ANTI-SPAM — {$formName}\n"
            . str_repeat('-', 40) . "\n"
            . "Negli ultimi {$windowMinutes} minuti l'honeypot ha bloccato {$attempts} tentativi di spam "
            . "(soglia avviso: {$threshold}).\n\n"
            . "Stato reCAPTCHA v2: {$recaptchaStatus}\n"
            . "Ultima pagina di origine: " . ($sourceUrl ?: 'Non disponibile') . "\n\n"
            . "Indirizzi IP rilevati:\n" . implode("\n", $ipLinesText) . "\n\n"
            . "Contromisure consigliate: attiva Google reCAPTCHA v2 e imposta le Origini autorizzate sul form.\n";
        if ($auditLink !== null) {
            $text .= "\nRegistro attività: {$auditLink}\nConfigura form: {$formLink}\n";
        }

        return [
            'subject' => $subject,
            'html' => $html,
            'text' => $text,
        ];
    }

    /**
     * Destinatari dell'avviso: se il form ne specifica di personalizzati usa quelli,
     * altrimenti tutti i Super Admin attivi.
     *
     * @return string[]
     */
    private function resolveRecipients(Form $form): array
    {
        $custom = is_array($form->spam_alert_recipients) ? $form->spam_alert_recipients : [];
        if ($custom !== []) {
            $validCustom = [];
            foreach ($custom as $email) {
                $clean = trim((string) $email);
                if ($clean !== '' && filter_var($clean, FILTER_VALIDATE_EMAIL) !== false) {
                    $validCustom[] = $clean;
                }
            }
            if ($validCustom !== []) {
                return array_values(array_unique($validCustom));
            }
        }

        return $this->superAdminEmails();
    }

    /** @return string[] */
    private function superAdminEmails(): array
    {
        $emails = User::where('role', User::ROLE_SUPER_ADMIN)
            ->where('is_active', true)
            ->pluck('email')
            ->all();

        $valid = [];
        foreach ($emails as $email) {
            $clean = trim((string) $email);
            if ($clean !== '' && filter_var($clean, FILTER_VALIDATE_EMAIL) !== false) {
                $valid[] = $clean;
            }
        }

        return array_values(array_unique($valid));
    }

    /**
     * Restituisce fino a 5 IP più frequenti nella finestra temporale (includendo l'IP corrente).
     *
     * @return array<string, int>
     */
    private function collectTopIps(int $formId, string $windowStart, ?string $currentIp): array
    {
        $counts = [];
        $ips = AuditLog::where('form_id', $formId)
            ->where('action', self::SPAM_ACTION)
            ->where('created_at', '>=', $windowStart)
            ->whereNotNull('ip')
            ->pluck('ip')
            ->all();

        foreach ($ips as $ip) {
            $ipStr = trim((string) $ip);
            if ($ipStr !== '') {
                $counts[$ipStr] = ($counts[$ipStr] ?? 0) + 1;
            }
        }
        if ($currentIp !== null && trim($currentIp) !== '') {
            $cur = trim($currentIp);
            $counts[$cur] = ($counts[$cur] ?? 0) + 1;
        }

        arsort($counts);

        return array_slice($counts, 0, 5, true);
    }

    private function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
