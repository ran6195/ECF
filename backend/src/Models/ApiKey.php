<?php

declare(strict_types=1);

namespace Ecf\Models;

use Ecf\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;

/**
 * Chiave API machine-to-machine per /api/v1/* (es. agenti AI e automazioni).
 * Il token in chiaro ha prefisso `ecf_` e non viene mai persistito: nel DB
 * resta solo l'hash SHA-256 (`key_hash`) e un prefisso breve (`key_prefix`)
 * per riconoscerlo nella lista admin.
 *
 * @property int $id
 * @property string $name
 * @property string $key_prefix
 * @property string $key_hash
 * @property array<int, string> $scopes
 * @property \Carbon\Carbon|null $expires_at
 * @property \Carbon\Carbon|null $last_used_at
 * @property \Carbon\Carbon|null $revoked_at
 */
class ApiKey extends Model
{
    use Auditable;

    public const PREFIX = 'ecf_';

    /** @var array<string, string> scope => descrizione leggibile */
    public const SCOPES = [
        'forms:read' => 'Legge lista, dettaglio e anteprima dei form.',
        'forms:write' => 'Crea, modifica e duplica form (di default in bozza se manca forms:publish).',
        'forms:publish' => 'Consente di cambiare lo stato di un form in active o disabled.',
        'forms:delete' => 'Consente di eliminare definitivamente un form.',
        'submissions:read' => 'Legge le submission raccolte dai form (live e importate).',
        'audit:read' => 'Consulta il Registro attività e i log anti-spam (consigliato solo per chiavi amministrative).',
    ];

    /** Default prudente per agenti AI: lettura + creazione/modifica in bozza. */
    public const DEFAULT_SCOPES = ['forms:read', 'forms:write'];

    protected $table = 'api_keys';

    protected $dateFormat = 'Y-m-d H:i:s';

    protected $fillable = [
        'name',
        'key_prefix',
        'key_hash',
        'scopes',
        'expires_at',
        'last_used_at',
        'revoked_at',
    ];

    protected $hidden = ['key_hash'];

    protected $casts = [
        'scopes' => 'array',
        'expires_at' => 'datetime',
        'last_used_at' => 'datetime',
        'revoked_at' => 'datetime',
    ];

    /**
     * Genera una nuova coppia (token in chiaro, prefisso visibile, hash SHA-256).
     * 24 byte casuali = 192 bit di entropia (48 caratteri hex + prefisso `ecf_`).
     *
     * @return array{plain: string, prefix: string, hash: string}
     */
    public static function generate(): array
    {
        $plain = self::PREFIX . bin2hex(random_bytes(24));

        return [
            'plain' => $plain,
            'prefix' => substr($plain, 0, 12),
            'hash' => self::hashKey($plain),
        ];
    }

    public static function hashKey(string $plain): string
    {
        return hash('sha256', trim($plain));
    }

    /**
     * True se la chiave non è stata revocata e non è scaduta.
     */
    public function isActive(?int $nowTs = null): bool
    {
        if ($this->revoked_at !== null) {
            return false;
        }

        if ($this->expires_at !== null) {
            $now = $nowTs ?? time();
            if ($this->expires_at->getTimestamp() <= $now) {
                return false;
            }
        }

        return true;
    }

    public function hasScope(string $scope): bool
    {
        $scopes = is_array($this->scopes) ? $this->scopes : [];

        return in_array($scope, $scopes, true);
    }

    /**
     * Filtra un array di scope tenendo solo quelli noti e deduplicandoli.
     *
     * @param mixed $raw
     * @return string[]
     */
    public static function sanitizeScopes(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $allowed = array_keys(self::SCOPES);
        $out = [];
        foreach ($raw as $item) {
            $s = trim((string) $item);
            if ($s !== '' && in_array($s, $allowed, true) && !in_array($s, $out, true)) {
                $out[] = $s;
            }
        }

        return $out;
    }

    public function auditType(): string
    {
        return 'api_key';
    }

    public function auditLabel(): ?string
    {
        return $this->name ? "{$this->name} ({$this->key_prefix}…)" : $this->key_prefix;
    }

    /** @return string[] */
    public function auditExcludedFields(): array
    {
        return ['key_hash', 'last_used_at'];
    }
}
