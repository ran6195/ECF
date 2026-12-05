<?php

declare(strict_types=1);

namespace Ecf\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Traccia le richieste idempotenti su POST /api/v1/forms (header Idempotency-Key),
 * così un agente AI che ripete una chiamata dopo un timeout riceve lo stesso form
 * invece di crearne un duplicato.
 *
 * @property int $id
 * @property int $api_key_id
 * @property string $idempotency_key
 * @property string $request_hash
 * @property int|null $form_id
 * @property \Carbon\Carbon|null $created_at
 */
class ApiIdempotencyKey extends Model
{
    protected $table = 'api_idempotency_keys';

    public $timestamps = false;

    protected $fillable = [
        'api_key_id',
        'idempotency_key',
        'request_hash',
        'form_id',
    ];

    protected $casts = [
        'api_key_id' => 'integer',
        'form_id' => 'integer',
        'created_at' => 'datetime',
    ];
}
