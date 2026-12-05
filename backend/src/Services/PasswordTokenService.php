<?php

declare(strict_types=1);

namespace Ecf\Services;

use Ecf\Models\PasswordToken;
use Ecf\Models\User;
use Ecf\Support\Env;

/**
 * Crea token monouso di invito o recupero password e invia l'email tramite
 * MailerService (SMTP Aruba già configurato in app/.env).
 */
final class PasswordTokenService
{
    private const INVITE_TTL_SECONDS = 86400; // 24 ore
    private const RESET_TTL_SECONDS = 3600;   // 1 ora

    public function __construct(private readonly ?MailerService $mailer = null)
    {
    }

    /**
     * Genera un token monouso, invalida eventuali token precedenti dello stesso
     * utente e invia l'email con il link di impostazione/reset password.
     *
     * @throws \RuntimeException se SMTP non configurato o invio fallito
     */
    public function sendLink(User $user, string $purpose, ?string $appUrl = null): string
    {
        $ttl = $purpose === PasswordToken::PURPOSE_INVITE
            ? self::INVITE_TTL_SECONDS
            : self::RESET_TTL_SECONDS;

        // Invalida eventuali token precedenti non ancora usati per lo stesso utente.
        PasswordToken::where('user_id', $user->id)
            ->whereNull('used_at')
            ->update(['used_at' => date('Y-m-d H:i:s')]);

        $generated = PasswordToken::generate();
        $token = new PasswordToken([
            'user_id' => $user->id,
            'token_hash' => $generated['hash'],
            'purpose' => $purpose,
            'expires_at' => date('Y-m-d H:i:s', time() + $ttl),
        ]);
        $token->save();

        $base = rtrim($appUrl ?: (string) Env::get('APP_URL', 'http://localhost:5173'), '/');
        $link = $base . '/#/reset-password?token=' . urlencode($generated['plain']);

        $isInvite = $purpose === PasswordToken::PURPOSE_INVITE;
        $greeting = $user->name ? 'Ciao ' . $user->name . ',' : 'Ciao,';
        $roleLabel = User::ROLE_LABELS[$user->normalizedRole()] ?? $user->normalizedRole();
        $validity = $isInvite ? '24 ore' : '60 minuti';

        $subject = $isInvite
            ? 'Invito al pannello ECF — Imposta la tua password'
            : 'ECF — Recupero password';

        $intro = $isInvite
            ? "è stato creato il tuo account su ECF (Edysma Centralized Forms) con il ruolo {$roleLabel}. Clicca il pulsante qui sotto per scegliere la tua password e accedere:"
            : 'abbiamo ricevuto una richiesta di recupero password per il tuo account ECF. Clicca il pulsante qui sotto per impostare una nuova password:';

        $cta = $isInvite ? 'Imposta password' : 'Reimposta password';

        $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $html = <<<HTML
<!DOCTYPE html>
<html lang="it">
<body style="margin:0;padding:24px;background:#f4f7fa;font-family:'Segoe UI',system-ui,-apple-system,sans-serif;color:#15202b;">
  <div style="max-width:540px;margin:0 auto;background:#ffffff;border:1px solid #dbe2ea;border-radius:6px;padding:26px 28px;">
    <h2 style="margin:0 0 12px;color:#2d4156;font-size:18px;">ECF · Edysma Centralized Forms</h2>
    <p style="margin:0 0 12px;font-size:14.5px;line-height:1.55;">{$e($greeting)}</p>
    <p style="margin:0 0 20px;font-size:14.5px;line-height:1.55;">{$e($intro)}</p>
    <p style="margin:0 0 20px;">
      <a href="{$e($link)}" style="display:inline-block;background:#2a68a1;color:#ffffff;text-decoration:none;font-weight:600;font-size:14px;padding:10px 18px;border-radius:6px;">{$e($cta)}</a>
    </p>
    <p style="margin:0 0 8px;font-size:12.5px;color:#5a6675;">
      Il link è valido per {$e($validity)} e può essere usato una sola volta. Se non hai richiesto questa operazione puoi ignorare questa email.
    </p>
    <p style="margin:0;font-size:12px;color:#7b8592;word-break:break-all;">{$e($link)}</p>
  </div>
</body>
</html>
HTML;

        $text = "{$greeting}\n\n{$intro}\n\n{$link}\n\n"
            . "Il link è valido per {$validity} e può essere usato una sola volta.";

        ($this->mailer ?? new MailerService())->send($user->email, $subject, $html, $text);

        return $link;
    }
}
