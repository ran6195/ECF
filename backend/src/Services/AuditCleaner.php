<?php

declare(strict_types=1);

namespace Ecf\Services;

use Psr\Http\Message\UploadedFileInterface;

/**
 * Funzioni di sanificazione, mascheramento segreti e normalizzazione per
 * il registro attività (audit_logs).
 */
final class AuditCleaner
{
    public const MASK = '•••';
    public const MAX_STRING_LEN = 2000;
    public const MAX_DEPTH = 3;

    /** Chiavi sensibili i cui valori non vuoti vengono sostituiti con •••. */
    private const SENSITIVE_KEY_PATTERN = '/password|token|secret|signature|api_key|apikey|recovery_code|authorization|cookie|key_hash|g-recaptcha-response/i';

    /** Identificativi tecnici non segreti esclusi dal mascheramento. */
    private const SAFE_METADATA_KEYS = [
        'api_key_id',
        'api_key_prefix',
        'token_version',
    ];

    /** Chiavi tecniche da rimuovere dall'input HTTP registrato. */
    private const STRIPPED_INPUT_KEYS = [
        '_token',
        '_csrf',
        'csrf_token',
        '_ecf_hp',
    ];

    /** Parametri query da rimuovere sempre dall'URL registrato. */
    private const SENSITIVE_QUERY_PARAMS = [
        'token',
        'signature',
        'sig',
        'code',
        'state',
        'api_key',
        'apikey',
        'secret',
        'password',
        'access_token',
        'refresh_token',
    ];

    /**
     * Ripulisce ricorsivamente input, valori prima/dopo o argomenti CLI:
     * - maschera le chiavi sensibili (vuoti/null restano tali);
     * - tronca stringhe oltre 2000 caratteri;
     * - sostituisce annidamenti oltre 3 livelli con "[…]";
     * - dei file caricati conserva solo il nome;
     * - converte gli oggetti in stringa o nome della classe.
     */
    public static function clean(mixed $value, int $depth = 0, ?string $keyName = null): mixed
    {
        if ($keyName !== null && self::isSensitiveKey($keyName)) {
            if ($value === null || $value === '') {
                return $value;
            }
            return self::MASK;
        }

        if ($value === null || is_bool($value) || is_int($value) || is_float($value)) {
            return $value;
        }

        if (is_string($value)) {
            return self::truncateString($value);
        }

        if ($value instanceof UploadedFileInterface) {
            return $value->getClientFilename() ?: '[file]';
        }

        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }

        if (is_object($value)) {
            if ($value instanceof \Stringable || method_exists($value, '__toString')) {
                return self::truncateString((string) $value);
            }
            return get_class($value);
        }

        if (is_array($value)) {
            if ($depth >= self::MAX_DEPTH) {
                return '[…]';
            }

            $out = [];
            foreach ($value as $k => $v) {
                $kStr = is_string($k) ? $k : null;
                $out[$k] = self::clean($v, $depth + 1, $kStr);
            }

            return $out;
        }

        return gettype($value);
    }

    /**
     * Ripulisce il body di una richiesta HTTP rimuovendo chiavi tecniche/CSRF
     * prima di applicare clean().
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function cleanInput(array $input): array
    {
        $filtered = [];
        foreach ($input as $k => $v) {
            if (is_string($k) && in_array(strtolower($k), self::STRIPPED_INPUT_KEYS, true)) {
                continue;
            }
            $filtered[$k] = $v;
        }

        $cleaned = self::clean($filtered, 0);

        return is_array($cleaned) ? $cleaned : [];
    }

    /**
     * Ricostruisce path + query rimuovendo token, firme e parametri OAuth sensibili.
     */
    public static function cleanUrl(string $path, string $query = ''): string
    {
        $path = $path !== '' ? $path : '/';
        if (trim($query) === '') {
            return mb_substr($path, 0, 500);
        }

        parse_str($query, $params);
        if (!is_array($params) || $params === []) {
            return mb_substr($path, 0, 500);
        }

        $safe = [];
        foreach ($params as $k => $v) {
            $lower = strtolower((string) $k);
            if (in_array($lower, self::SENSITIVE_QUERY_PARAMS, true) || self::isSensitiveKey((string) $k)) {
                continue;
            }
            $safe[$k] = $v;
        }

        if ($safe === []) {
            return mb_substr($path, 0, 500);
        }

        $rebuilt = $path . '?' . http_build_query($safe);

        return mb_substr($rebuilt, 0, 500);
    }

    /**
     * Mappa lo status HTTP sull'outcome standard del registro attività.
     */
    public static function outcomeFromStatus(int $status): string
    {
        if ($status >= 500) {
            return 'error';
        }

        return match ($status) {
            401, 403 => 'denied',
            404 => 'not_found',
            419 => 'expired',
            422 => 'invalid',
            429 => 'throttled',
            default => $status >= 400 ? 'error' : 'ok',
        };
    }

    public static function isSensitiveKey(string $key): bool
    {
        if (in_array(strtolower($key), self::SAFE_METADATA_KEYS, true)) {
            return false;
        }

        return preg_match(self::SENSITIVE_KEY_PATTERN, $key) === 1;
    }

    /**
     * Genera un ULID di 26 caratteri (ordinabile cronologicamente) per request_id.
     */
    public static function ulid(): string
    {
        $alphabet = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
        $ms = (int) floor(microtime(true) * 1000);

        $timeChars = '';
        for ($i = 9; $i >= 0; $i--) {
            $timeChars = $alphabet[$ms & 31] . $timeChars;
            $ms >>= 5;
        }

        $bytes = random_bytes(10);
        $bits = '';
        for ($i = 0; $i < 10; $i++) {
            $bits .= str_pad(decbin(ord($bytes[$i])), 8, '0', STR_PAD_LEFT);
        }

        $randChars = '';
        for ($i = 0; $i < 16; $i++) {
            $chunk = substr($bits, $i * 5, 5);
            $randChars .= $alphabet[bindec($chunk)];
        }

        return $timeChars . $randChars;
    }

    /**
     * Formatta un timestamp UNIX float (microtime(true)) in DATETIME(3) nel fuso Europe/Rome.
     */
    public static function formatTimestamp(?float $microtime = null): string
    {
        $ts = $microtime ?? microtime(true);
        $sec = (int) floor($ts);
        $ms = (int) round(($ts - $sec) * 1000);
        if ($ms >= 1000) {
            $sec++;
            $ms = 0;
        }

        $dt = (new \DateTimeImmutable('@' . $sec))
            ->setTimezone(new \DateTimeZone('Europe/Rome'));

        return $dt->format('Y-m-d H:i:s') . '.' . str_pad((string) $ms, 3, '0', STR_PAD_LEFT);
    }

    private static function truncateString(string $s): string
    {
        if (mb_strlen($s) <= self::MAX_STRING_LEN) {
            return $s;
        }

        return mb_substr($s, 0, self::MAX_STRING_LEN) . '… [troncato]';
    }
}
