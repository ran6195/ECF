<?php

declare(strict_types=1);

namespace Ecf\Models;

use Ecf\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Progetto (cliente o sito) per raggruppare i form, fornire default riutilizzabili
 * (domini CORS e destinatari notifica) e assegnare permessi a Viewer/Editor in blocco.
 *
 * @property int $id
 * @property string $name
 * @property string|null $description
 * @property array<int, string>|null $default_allowed_origins
 * @property array<int, string>|null $default_notify_recipients
 */
class Project extends Model
{
    use Auditable;

    protected $table = 'projects';

    protected $fillable = [
        'name',
        'description',
        'default_allowed_origins',
        'default_notify_recipients',
    ];

    protected $casts = [
        'default_allowed_origins' => 'array',
        'default_notify_recipients' => 'array',
    ];

    public function forms(): HasMany
    {
        return $this->hasMany(Form::class)->orderByDesc('id');
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'project_user', 'project_id', 'user_id');
    }

    public function auditType(): string
    {
        return 'project';
    }

    public function auditLabel(): ?string
    {
        return $this->name ?: null;
    }
}
