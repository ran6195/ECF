<?php

declare(strict_types=1);

namespace Ecf\Models;

use Ecf\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Utente del pannello ECF con gerarchia RBAC a 4 livelli (Opzione A — team interno):
 * super_admin > admin > editor > viewer.
 *
 * @property int $id
 * @property string $email
 * @property string|null $name
 * @property string $password_hash
 * @property string $role
 * @property bool $is_active
 * @property bool $can_view_audit_logs
 * @property int|null $parent_id
 * @property int $token_version
 * @property \Carbon\Carbon|null $last_login_at
 */
class User extends Model
{
    use Auditable;

    public const ROLE_SUPER_ADMIN = 'super_admin';
    public const ROLE_ADMIN = 'admin';
    public const ROLE_EDITOR = 'editor';
    public const ROLE_VIEWER = 'viewer';

    public const ROLES = [
        self::ROLE_SUPER_ADMIN,
        self::ROLE_ADMIN,
        self::ROLE_EDITOR,
        self::ROLE_VIEWER,
    ];

    /** @var array<string, int> Ordinamento gerarchico dei ruoli */
    public const ROLE_RANK = [
        self::ROLE_VIEWER => 10,
        self::ROLE_EDITOR => 20,
        self::ROLE_ADMIN => 30,
        self::ROLE_SUPER_ADMIN => 40,
    ];

    /** @var array<string, string> Etichette leggibili per la UI */
    public const ROLE_LABELS = [
        self::ROLE_SUPER_ADMIN => 'Super Admin',
        self::ROLE_ADMIN => 'Admin',
        self::ROLE_EDITOR => 'Editor',
        self::ROLE_VIEWER => 'Viewer',
    ];

    protected $table = 'users';

    protected $dateFormat = 'Y-m-d H:i:s';

    protected $fillable = [
        'email',
        'name',
        'password_hash',
        'role',
        'is_active',
        'can_view_audit_logs',
        'parent_id',
        'token_version',
        'last_login_at',
    ];

    // Non esporre mai l'hash nelle serializzazioni JSON.
    protected $hidden = [
        'password_hash',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'can_view_audit_logs' => 'boolean',
        'parent_id' => 'integer',
        'token_version' => 'integer',
        'last_login_at' => 'datetime',
    ];

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /** Form assegnati (tabella form_user): limitano l'accesso dei soli Viewer/Editor. */
    public function forms(): BelongsToMany
    {
        return $this->belongsToMany(Form::class, 'form_user', 'user_id', 'form_id');
    }

    /** Progetti assegnati (tabella project_user): abilitano l'accesso a tutti i form del progetto. */
    public function projects(): BelongsToMany
    {
        return $this->belongsToMany(Project::class, 'project_user', 'user_id', 'project_id');
    }

    /** @var list<int>|null cache per richiesta degli ID form assegnati */
    private ?array $assignedFormIdsCache = null;

    /** @var list<int>|null cache per richiesta degli ID progetti assegnati */
    private ?array $assignedProjectIdsCache = null;

    /** @return list<int> ID dei form assegnati, ordinati (vuoto = nessuna assegnazione). */
    public function assignedFormIds(): array
    {
        if ($this->assignedFormIdsCache === null) {
            $ids = $this->relationLoaded('forms')
                ? $this->getRelation('forms')->pluck('id')->all()
                : ($this->exists ? $this->forms()->pluck('forms.id')->all() : []);
            $this->setAssignedFormIds($ids);
        }

        return $this->assignedFormIdsCache;
    }

    /** @param iterable<int|string> $ids */
    public function setAssignedFormIds(iterable $ids): void
    {
        $clean = [];
        foreach ($ids as $id) {
            $clean[(int) $id] = (int) $id;
        }
        ksort($clean);
        $this->assignedFormIdsCache = array_values($clean);
    }

    /** @return list<int> ID dei progetti assegnati, ordinati (vuoto = nessuna assegnazione). */
    public function assignedProjectIds(): array
    {
        if ($this->assignedProjectIdsCache === null) {
            $ids = [];
            if ($this->relationLoaded('projects')) {
                $ids = $this->getRelation('projects')->pluck('id')->all();
            } elseif ($this->exists) {
                try {
                    $ids = $this->projects()->pluck('projects.id')->all();
                } catch (\Illuminate\Database\QueryException) {
                    // Compatibilità con suite di test SQLite isolate che non creano `project_user`.
                    $ids = [];
                }
            }
            $this->setAssignedProjectIds($ids);
        }

        return $this->assignedProjectIdsCache;
    }

    /** @param iterable<int|string> $ids */
    public function setAssignedProjectIds(iterable $ids): void
    {
        $clean = [];
        foreach ($ids as $id) {
            $clean[(int) $id] = (int) $id;
        }
        ksort($clean);
        $this->assignedProjectIdsCache = array_values($clean);
    }

    /** Le assegnazioni hanno effetto solo sotto il ruolo Admin. */
    public function canBeRestrictedToForms(): bool
    {
        return !$this->hasAtLeast(self::ROLE_ADMIN);
    }

    /**
     * ID dei form a cui l'utente è limitato (unione dei form dei progetti assegnati
     * e degli eventuali form assegnati singolarmente), oppure null se vede tutti i form
     * (Admin/Super Admin, o Viewer/Editor senza alcuna assegnazione: retrocompatibile).
     *
     * @return list<int>|null
     */
    public function restrictedFormIds(): ?array
    {
        if (!$this->canBeRestrictedToForms()) {
            return null;
        }
        $formIds = $this->assignedFormIds();
        $projectIds = $this->assignedProjectIds();

        if ($formIds === [] && $projectIds === []) {
            return null;
        }

        $union = $formIds;
        if ($projectIds !== []) {
            try {
                $projectFormIds = Form::whereIn('project_id', $projectIds)->pluck('id')->all();
                foreach ($projectFormIds as $fid) {
                    $union[] = (int) $fid;
                }
            } catch (\Illuminate\Database\QueryException) {
                // Schema isolato privo di `forms.project_id`.
            }
        }

        $union = array_values(array_unique(array_map('intval', $union)));
        sort($union);

        return $union;
    }

    public function canAccessForm(int $formId): bool
    {
        $ids = $this->restrictedFormIds();

        return $ids === null || in_array($formId, $ids, true);
    }

    public function verifyPassword(string $plain): bool
    {
        return password_verify($plain, (string) $this->password_hash);
    }

    public function normalizedRole(): string
    {
        $role = (string) ($this->role ?: self::ROLE_VIEWER);

        return array_key_exists($role, self::ROLE_RANK) ? $role : self::ROLE_VIEWER;
    }

    public function roleRank(?string $role = null): int
    {
        $target = $role ?? $this->normalizedRole();

        return self::ROLE_RANK[$target] ?? 0;
    }

    public function hasAtLeast(string $minRole): bool
    {
        return $this->roleRank() >= $this->roleRank($minRole);
    }

    public function isSuperAdmin(): bool
    {
        return $this->normalizedRole() === self::ROLE_SUPER_ADMIN;
    }

    /** Può accedere alla sezione Utenti e gestire ruoli subordinati. */
    public function canManageUsers(): bool
    {
        return $this->hasAtLeast(self::ROLE_ADMIN);
    }

    public function canManageProjects(): bool
    {
        return $this->hasAtLeast(self::ROLE_ADMIN);
    }

    /**
     * Regola di non-escalation sui ruoli:
     * - super_admin può assegnare qualunque ruolo (inclusi altri super_admin/admin);
     * - admin può assegnare solo ruoli strettamente inferiori (editor, viewer);
     * - editor e viewer non possono gestire utenti.
     */
    public function canManageRole(string $targetRole): bool
    {
        if (!array_key_exists($targetRole, self::ROLE_RANK)) {
            return false;
        }
        if ($this->isSuperAdmin()) {
            return true;
        }
        if ($this->normalizedRole() === self::ROLE_ADMIN) {
            return $this->roleRank($targetRole) < $this->roleRank();
        }

        return false;
    }

    /**
     * Verifica se l'attore può modificare/disattivare/eliminare un altro utente.
     * Nessuno può gestire sé stesso tramite la vista Utenti (usa il profilo).
     */
    public function canManageUser(self $target): bool
    {
        if ($this->id !== null && $target->id !== null && (int) $this->id === (int) $target->id) {
            return false;
        }

        return $this->canManageRole($target->normalizedRole());
    }

    /** @return string[] Elenco dei ruoli che questo utente può creare/assegnare. */
    public function assignableRoles(): array
    {
        return array_values(array_filter(
            self::ROLES,
            fn (string $r) => $this->canManageRole($r)
        ));
    }

    public function canEditForms(): bool
    {
        return $this->hasAtLeast(self::ROLE_EDITOR);
    }

    public function canPublishForms(): bool
    {
        return $this->hasAtLeast(self::ROLE_ADMIN);
    }

    public function canDeleteForms(): bool
    {
        return $this->hasAtLeast(self::ROLE_ADMIN);
    }

    public function canViewSecrets(): bool
    {
        return $this->hasAtLeast(self::ROLE_ADMIN);
    }

    public function canViewAllSubmissions(): bool
    {
        return $this->hasAtLeast(self::ROLE_ADMIN);
    }

    public function canManageApiKeys(): bool
    {
        return $this->hasAtLeast(self::ROLE_ADMIN);
    }

    /**
     * Accesso al Registro attività (e allo scope API/MCP `audit:read`):
     * sempre attivo per Super Admin; per gli Admin è disattivato di default
     * e può essere concesso esplicitamente da un Super Admin (`can_view_audit_logs`).
     */
    public function canViewAuditLogs(): bool
    {
        if ($this->isSuperAdmin()) {
            return true;
        }

        return $this->normalizedRole() === self::ROLE_ADMIN && (bool) $this->can_view_audit_logs;
    }

    /** La pulizia distruttiva del Registro attività resta esclusiva dei Super Admin. */
    public function canPruneAuditLogs(): bool
    {
        return $this->isSuperAdmin();
    }

    /**
     * Archiviazione (soft-delete) e ripristino delle submission di test:
     * riservato esclusivamente ai Super Admin.
     */
    public function canDeleteSubmissions(): bool
    {
        return $this->isSuperAdmin();
    }

    /**
     * Scope API/MCP che questo utente può assegnare quando genera una nuova chiave.
     * Garantisce non-escalation: un Admin senza accesso ai log non può auto-assegnarsi `audit:read`.
     *
     * @return string[]
     */
    public function assignableApiScopes(): array
    {
        if (!$this->canManageApiKeys()) {
            return [];
        }

        $all = array_keys(ApiKey::SCOPES);
        if ($this->canViewAuditLogs()) {
            return $all;
        }

        return array_values(array_filter($all, static fn (string $s): bool => $s !== 'audit:read'));
    }

    public function hasCapability(string $capability): bool
    {
        return (bool) ($this->capabilities()[$capability] ?? false);
    }

    /**
     * Mappa delle capability esposte alla SPA Vue (così la UI nasconde le azioni non ammesse,
     * mentre il backend resta sempre l'unica autorità).
     *
     * @return array<string, bool>
     */
    public function capabilities(): array
    {
        return [
            'view_forms' => true,
            'view_submissions' => true,
            'view_all_submissions' => $this->canViewAllSubmissions(),
            'delete_submissions' => $this->canDeleteSubmissions(),
            'edit_forms' => $this->canEditForms(),
            // Un utente limitato a form specifici non crea né duplica form
            // (il nuovo form non gli sarebbe assegnato).
            'create_forms' => $this->canEditForms() && $this->restrictedFormIds() === null,
            'publish_forms' => $this->canPublishForms(),
            'delete_forms' => $this->canDeleteForms(),
            'view_secrets' => $this->canViewSecrets(),
            'manage_projects' => $this->canManageProjects(),
            'manage_users' => $this->canManageUsers(),
            'manage_api_keys' => $this->canManageApiKeys(),
            'manage_all_api_keys' => $this->isSuperAdmin(),
            'view_audit_logs' => $this->canViewAuditLogs(),
            'prune_audit_logs' => $this->canPruneAuditLogs(),
        ];
    }

    /** @return array<string, mixed> */
    public function toPublicArray(bool $includeCapabilities = false): array
    {
        $role = $this->normalizedRole();
        $data = [
            'id' => $this->id,
            'email' => $this->email,
            'name' => $this->name,
            'role' => $role,
            'role_label' => self::ROLE_LABELS[$role] ?? $role,
            'is_active' => (bool) $this->is_active,
            'can_view_audit_logs' => $this->canViewAuditLogs(),
            'audit_logs_granted' => $role === self::ROLE_ADMIN && (bool) $this->can_view_audit_logs,
            'parent_id' => $this->parent_id,
            'form_ids' => $this->canBeRestrictedToForms() ? $this->assignedFormIds() : [],
            'project_ids' => $this->canBeRestrictedToForms() ? $this->assignedProjectIds() : [],
            'last_login_at' => optional($this->last_login_at)->toDateTimeString(),
            'created_at' => optional($this->created_at)->toDateTimeString(),
        ];

        if ($includeCapabilities) {
            $data['capabilities'] = $this->capabilities();
            $data['assignable_roles'] = $this->assignableRoles();
        }

        return $data;
    }

    public function auditType(): string
    {
        return 'user';
    }

    public function auditLabel(): ?string
    {
        return $this->name ? "{$this->name} ({$this->email})" : $this->email;
    }

    /** @return string[] */
    public function auditExcludedFields(): array
    {
        return ['password_hash', 'token_version', 'last_login_at'];
    }
}
