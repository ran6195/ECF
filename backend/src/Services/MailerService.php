<?php

declare(strict_types=1);

namespace Ecf\Services;

use Ecf\Support\Env;
use PHPMailer\PHPMailer\Exception as PhpMailerException;
use PHPMailer\PHPMailer\PHPMailer;

/**
 * Wrapper SMTP su PHPMailer configurato tramite variabili d'ambiente MAIL_*.
 * Gli errori vengono propagati come RuntimeException leggibili (come BrevoService),
 * così il chiamante può registrarli sulla submission o mostrarli nel test admin.
 */
final class MailerService
{
    public static function isConfigured(): bool
    {
        $host = trim((string) Env::get('MAIL_HOST', ''));
        $from = self::fromAddress();

        return $host !== '' && $from !== '' && filter_var($from, FILTER_VALIDATE_EMAIL) !== false;
    }

    public static function fromAddress(): string
    {
        $from = trim((string) Env::get('MAIL_FROM_ADDRESS', ''));
        if ($from !== '') {
            return $from;
        }

        return trim((string) Env::get('MAIL_USERNAME', ''));
    }

    public static function fromName(): string
    {
        $name = trim((string) Env::get('MAIL_FROM_NAME', 'ECF Forms'));

        return $name !== '' ? $name : 'ECF Forms';
    }

    /**
     * Invia un'email HTML (+ fallback testo puro) tramite SMTP.
     *
     * @param string|string[] $recipients uno o più indirizzi email destinatari (To)
     * @param array<int, array{path: string, name: string, mime?: string}> $attachments
     * @param string[] $cc destinatari in copia conoscenza (CC), deduplicati rispetto a To
     * @param string[] $bcc destinatari in copia nascosta (BCC), deduplicati rispetto a To e CC
     * @param ?string $fromAddress indirizzo mittente personalizzato (fallback: MAIL_FROM_ADDRESS)
     * @param ?string $fromName nome mittente personalizzato (fallback: MAIL_FROM_NAME)
     * @throws \RuntimeException se SMTP non configurato o invio fallito
     */
    public function send(
        string|array $recipients,
        string $subject,
        string $htmlBody,
        string $textBody,
        ?string $replyTo = null,
        array $attachments = [],
        array $cc = [],
        array $bcc = [],
        ?string $fromAddress = null,
        ?string $fromName = null
    ): void {
        if (!self::isConfigured()) {
            throw new \RuntimeException('Posta in uscita non configurata sul server (verifica MAIL_HOST e MAIL_FROM_ADDRESS in app/.env).');
        }

        $toList = is_array($recipients) ? $recipients : [$recipients];
        $validTo = [];
        $seen = [];
        foreach ($toList as $addr) {
            $clean = trim((string) preg_replace('/[\r\n]+/', '', (string) $addr));
            if ($clean === '' || filter_var($clean, FILTER_VALIDATE_EMAIL) === false) {
                continue;
            }
            $lower = strtolower($clean);
            if (!isset($seen[$lower])) {
                $seen[$lower] = true;
                $validTo[] = $clean;
            }
        }
        if ($validTo === []) {
            throw new \RuntimeException('Nessun indirizzo destinatario valido.');
        }

        $validCc = [];
        foreach ($cc as $addr) {
            $clean = trim((string) preg_replace('/[\r\n]+/', '', (string) $addr));
            if ($clean === '' || filter_var($clean, FILTER_VALIDATE_EMAIL) === false) {
                continue;
            }
            $lower = strtolower($clean);
            if (!isset($seen[$lower])) {
                $seen[$lower] = true;
                $validCc[] = $clean;
            }
        }

        $validBcc = [];
        foreach ($bcc as $addr) {
            $clean = trim((string) preg_replace('/[\r\n]+/', '', (string) $addr));
            if ($clean === '' || filter_var($clean, FILTER_VALIDATE_EMAIL) === false) {
                continue;
            }
            $lower = strtolower($clean);
            if (!isset($seen[$lower])) {
                $seen[$lower] = true;
                $validBcc[] = $clean;
            }
        }

        $host = trim((string) Env::get('MAIL_HOST', ''));
        $port = Env::int('MAIL_PORT', 465);
        $encryption = strtolower(trim((string) Env::get('MAIL_ENCRYPTION', 'ssl')));
        $username = trim((string) Env::get('MAIL_USERNAME', ''));
        $password = (string) Env::get('MAIL_PASSWORD', '');

        $customFromAddress = $fromAddress !== null
            ? trim((string) preg_replace('/[\r\n]+/', '', $fromAddress))
            : '';
        $resolvedFromAddress = ($customFromAddress !== '' && filter_var($customFromAddress, FILTER_VALIDATE_EMAIL) !== false)
            ? $customFromAddress
            : self::fromAddress();

        $customFromName = $fromName !== null
            ? trim((string) preg_replace('/[\r\n]+/', ' ', $fromName))
            : '';
        $resolvedFromName = $customFromName !== '' ? $customFromName : self::fromName();

        $mail = new PHPMailer(true);

        try {
            $mail->isSMTP();
            $mail->Host = $host;
            $mail->Port = $port;
            $mail->Timeout = 8;
            $mail->CharSet = PHPMailer::CHARSET_UTF8;
            $mail->Encoding = PHPMailer::ENCODING_BASE64;

            if ($username !== '') {
                $mail->SMTPAuth = true;
                $mail->Username = $username;
                $mail->Password = $password;
            } else {
                $mail->SMTPAuth = false;
            }

            if ($encryption === 'ssl' || $encryption === 'smtps') {
                $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
            } elseif ($encryption === 'tls' || $encryption === 'starttls') {
                $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
            } else {
                $mail->SMTPSecure = '';
                $mail->SMTPAutoTLS = false;
            }

            $mail->setFrom($resolvedFromAddress, $resolvedFromName);

            foreach ($validTo as $addr) {
                $mail->addAddress($addr);
            }
            foreach ($validCc as $addr) {
                $mail->addCC($addr);
            }
            foreach ($validBcc as $addr) {
                $mail->addBCC($addr);
            }

            if ($replyTo !== null) {
                $replyTo = trim((string) preg_replace('/[\r\n]+/', '', $replyTo));
                if ($replyTo !== '' && filter_var($replyTo, FILTER_VALIDATE_EMAIL) !== false) {
                    $mail->addReplyTo($replyTo);
                }
            }

            // Rimuove CR/LF dall'oggetto per prevenire header injection.
            $safeSubject = trim((string) preg_replace('/[\r\n]+/', ' ', $subject));

            $mail->isHTML(true);
            $mail->Subject = $safeSubject;
            $mail->Body = $htmlBody;
            $mail->AltBody = $textBody;

            // Allegati: [{path, name, mime}]. Un file mancante su disco non deve
            // bloccare la notifica (i dati della submission arrivano comunque).
            foreach ($attachments as $att) {
                $path = (string) ($att['path'] ?? '');
                if ($path !== '' && is_file($path)) {
                    $mail->addAttachment($path, (string) ($att['name'] ?? basename($path)), PHPMailer::ENCODING_BASE64, (string) ($att['mime'] ?? ''));
                }
            }

            $mail->send();
        } catch (PhpMailerException $e) {
            $detail = trim($mail->ErrorInfo) !== '' ? $mail->ErrorInfo : $e->getMessage();
            throw new \RuntimeException('Errore invio SMTP: ' . $detail, 0, $e);
        }
    }
}
