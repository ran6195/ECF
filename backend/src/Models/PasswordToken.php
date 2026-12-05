<?php

declare(strict_types=1);

namespace Ecf\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Token monouso (salvato solo come hash SHA-256) per inviti nuovi utenti (24h)
 * e recupero password dimenticata (60m).
 *
 * @property int $id
 * @property int $user_id
 * @property string $token_hash
 * @property string $purpose
 * @property \Carbon\Carbon $expires_at
 * @property \Carbon\Carbon|null $used_at
 */
class PasswordToken extends Model
{
    public const PURPOSE_INVITE = 'invite';
    public const PURPOSE_RESET = 'reset';

    protected $table = 'password_tokens';

    protected $dateFormat = 'Y-m-d H:i:s';

    public $timestamps = false;

    protected $fillable = [
        'user_id',
        'token_hash',
        'purpose',
        'expires_at',
        'used_at',
    ];

    protected $casts = [
        'user_id' => 'integer',
        'expires_at' => 'datetime',
        'used_at' => 'datetime',
        'created_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return array{plain: string, hash: string} */
    public static function generate(): array
    {
        $plain = bin2hex(random_bytes(32));

        return [
            'plain' => $plain,
            'hash' => self::hashToken($plain),
        ];
    }

    public static function hashToken(string $plain): string
    {
        return hash('sha256', trim($plain));
    }

    public function isValid(?int $nowTs = null): bool
    {
        if ($this->used_at !== null) {
            return false;
        }

        $now = $nowTs ?? time();

        return $this->expires_at !== null && $this->expires_at->getTimestamp() > $now;
    }
}
