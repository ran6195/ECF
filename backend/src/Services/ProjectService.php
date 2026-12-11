<?php

declare(strict_types=1);

namespace Ecf\Services;

use Ecf\Models\Form;
use Ecf\Models\Project;
use Ecf\Models\User;
use Illuminate\Database\Capsule\Manager as DB;

/**
 * Logica condivisa per i Progetti (validazione, normalizzazione, serializzazione,
 * visibilità RBAC e precompilazione default su nuovi form) riusata da
 * ProjectController, ApiV1Controller e McpServerService.
 */
final class ProjectService
{
    /**
     * Valida il payload di creazione/modifica di un progetto.
     *
     * @param array<string, mixed> $body
     * @param bool $partial true per PATCH (campi omessi non validati)
     * @return array<string, string[]>
     */
    public function validate(array $body, bool $partial = false): array
    {
        $errors = [];

        if (!$partial || array_key_exists('name', $body)) {
            $name = is_string($body['name'] ?? null) ? trim($body['name']) : '';
            if ($name === '') {
                $errors['name'][] = 'Il nome del progetto è obbligatorio.';
            } elseif (mb_strlen($name) > 190) {
                $errors['name'][] = 'Il nome del progetto non può superare i 190 caratteri.';
            }
        }

        if (array_key_exists('description', $body) && $body['description'] !== null && !is_string($body['description'])) {
            $errors['description'][] = 'La descrizione deve essere una stringa o null.';
        }

        if (array_key_exists('default_allowed_origins', $body) && $body['default_allowed_origins'] !== null) {
            if (!is_array($body['default_allowed_origins'])) {
                $errors['default_allowed_origins'][] = 'Deve essere un elenco di origini (es. ["https://esempio.it"]) oppure null.';
            } else {
                foreach ($body['default_allowed_origins'] as $idx => $origin) {
                    $clean = trim((string) $origin);
                    if ($clean === '') {
                        continue;
                    }
                    if ($this->normalizeOrigin($clean) === null) {
                        $errors["default_allowed_origins.{$idx}"][] = "Origine non valida '{$clean}' (usa http:// o https://, es. https://tuosito.it).";
                    }
                }
            }
        }

        foreach (['default_notify_recipients', 'default_notify_cc', 'default_notify_bcc'] as $listField) {
            if (array_key_exists($listField, $body) && $body[$listField] !== null) {
                if (!is_array($body[$listField])) {
                    $errors[$listField][] = 'Deve essere un elenco di indirizzi email oppure null.';
                } else {
                    foreach ($body[$listField] as $idx => $email) {
                        $clean = trim((string) $email);
                        if ($clean === '') {
                            continue;
                        }
                        if (filter_var($clean, FILTER_VALIDATE_EMAIL) === false) {
                            $errors["{$listField}.{$idx}"][] = "Indirizzo email non valido: '{$clean}'.";
                        }
                    }
                }
            }
        }

        foreach (['default_notify_from_name', 'default_autoresponder_from_name'] as $nameField) {
            if (array_key_exists($nameField, $body) && $body[$nameField] !== null) {
                if (!is_string($body[$nameField])) {
                    $errors[$nameField][] = 'Il nome mittente deve essere una stringa o null.';
                } elseif (mb_strlen(trim($body[$nameField])) > 190) {
                    $errors[$nameField][] = 'Il nome mittente non può superare i 190 caratteri.';
                }
            }
        }

        foreach (['default_notify_from_email', 'default_autoresponder_from_email', 'default_autoresponder_reply_to'] as $emailField) {
            if (array_key_exists($emailField, $body) && $body[$emailField] !== null) {
                if (!is_string($body[$emailField])) {
                    $errors[$emailField][] = 'Deve essere un indirizzo email valido o null.';
                } else {
                    $clean = trim($body[$emailField]);
                    if ($clean !== '' && (mb_strlen($clean) > 190 || filter_var($clean, FILTER_VALIDATE_EMAIL) === false)) {
                        $errors[$emailField][] = "Indirizzo email non valido: '{$clean}'.";
                    }
                }
            }
        }

        return $errors;
    }

    /**
     * Estrae gli attributi normalizzati pronti per fill() su Project.
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public function extractAttributes(array $body, bool $partial = false): array
    {
        $attrs = [];

        if (!$partial || array_key_exists('name', $body)) {
            $attrs['name'] = trim((string) ($body['name'] ?? ''));
        }
        if (!$partial || array_key_exists('description', $body)) {
            $desc = is_string($body['description'] ?? null) ? trim($body['description']) : '';
            $attrs['description'] = $desc !== '' ? $desc : null;
        }
        if (!$partial || array_key_exists('default_allowed_origins', $body)) {
            $attrs['default_allowed_origins'] = $this->normalizeOrigins($body['default_allowed_origins'] ?? null);
        }
        if (!$partial || array_key_exists('default_notify_recipients', $body)) {
            $attrs['default_notify_recipients'] = $this->normalizeEmailList($body['default_notify_recipients'] ?? null);
        }
        if (!$partial || array_key_exists('default_notify_cc', $body)) {
            $attrs['default_notify_cc'] = $this->normalizeEmailList($body['default_notify_cc'] ?? null);
        }
        if (!$partial || array_key_exists('default_notify_bcc', $body)) {
            $attrs['default_notify_bcc'] = $this->normalizeEmailList($body['default_notify_bcc'] ?? null);
        }
        if (!$partial || array_key_exists('default_notify_from_name', $body)) {
            $attrs['default_notify_from_name'] = $this->normalizeHeaderName($body['default_notify_from_name'] ?? null);
        }
        if (!$partial || array_key_exists('default_notify_from_email', $body)) {
            $attrs['default_notify_from_email'] = $this->normalizeSingleEmail($body['default_notify_from_email'] ?? null);
        }
        if (!$partial || array_key_exists('default_autoresponder_from_name', $body)) {
            $attrs['default_autoresponder_from_name'] = $this->normalizeHeaderName($body['default_autoresponder_from_name'] ?? null);
        }
        if (!$partial || array_key_exists('default_autoresponder_from_email', $body)) {
            $attrs['default_autoresponder_from_email'] = $this->normalizeSingleEmail($body['default_autoresponder_from_email'] ?? null);
        }
        if (!$partial || array_key_exists('default_autoresponder_reply_to', $body)) {
            $attrs['default_autoresponder_reply_to'] = $this->normalizeSingleEmail($body['default_autoresponder_reply_to'] ?? null);
        }

        return $attrs;
    }

    /**
     * Precompila su un payload di creazione form i default del progetto
     * (solo per i campi non esplicitamente forniti dal chiamante).
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function applyDefaultsToNewFormPayload(array $payload, Project $project): array
    {
        $origins = is_array($project->default_allowed_origins) ? $project->default_allowed_origins : [];
        if ($origins !== [] && (!array_key_exists('allowed_origins', $payload) || $payload['allowed_origins'] === null || $payload['allowed_origins'] === [])) {
            $payload['allowed_origins'] = $origins;
        }

        $recipients = is_array($project->default_notify_recipients) ? $project->default_notify_recipients : [];
        if ($recipients !== [] && (!array_key_exists('notify_recipients', $payload) || $payload['notify_recipients'] === null || $payload['notify_recipients'] === [])) {
            $payload['notify_recipients'] = $recipients;
            // Se il chiamante non ha esplicitamente spento le notifiche, le abilitiamo insieme ai destinatari di default.
            if (!array_key_exists('notify_enabled', $payload)) {
                $payload['notify_enabled'] = true;
            }
        }

        $cc = is_array($project->default_notify_cc) ? $project->default_notify_cc : [];
        if ($cc !== [] && (!array_key_exists('notify_cc', $payload) || $payload['notify_cc'] === null || $payload['notify_cc'] === [])) {
            $payload['notify_cc'] = $cc;
        }

        $bcc = is_array($project->default_notify_bcc) ? $project->default_notify_bcc : [];
        if ($bcc !== [] && (!array_key_exists('notify_bcc', $payload) || $payload['notify_bcc'] === null || $payload['notify_bcc'] === [])) {
            $payload['notify_bcc'] = $bcc;
        }

        $scalarMap = [
            'default_notify_from_name' => 'notify_from_name',
            'default_notify_from_email' => 'notify_from_email',
            'default_autoresponder_from_name' => 'autoresponder_from_name',
            'default_autoresponder_from_email' => 'autoresponder_from_email',
            'default_autoresponder_reply_to' => 'autoresponder_reply_to',
        ];
        foreach ($scalarMap as $projKey => $formKey) {
            $val = is_string($project->{$projKey} ?? null) ? trim((string) $project->{$projKey}) : '';
            if ($val !== '' && (!array_key_exists($formKey, $payload) || $payload[$formKey] === null || trim((string) $payload[$formKey]) === '')) {
                $payload[$formKey] = $val;
            }
        }

        return $payload;
    }

    /**
     * Restituisce i progetti visibili all'utente (tutti per Admin/Super Admin o utenti
     * non ristretti; per Viewer/Editor ristretti solo i progetti assegnati o che
     * contengono almeno un form a loro accessibile) con conteggi aggregati.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listWithStats(?User $user = null): array
    {
        $allowedFormIds = $user?->restrictedFormIds();
        $assignedProjectIds = ($user !== null && $user->canBeRestrictedToForms())
            ? $user->assignedProjectIds()
            : [];

        $query = Project::query()->orderBy('name')->orderBy('id');

        if ($allowedFormIds !== null) {
            $formProjectIds = $allowedFormIds !== []
                ? Form::whereIn('id', $allowedFormIds)->whereNotNull('project_id')->distinct()->pluck('project_id')->all()
                : [];
            $visibleProjectIds = array_values(array_unique(array_map('intval', array_merge($assignedProjectIds, $formProjectIds))));
            if ($visibleProjectIds === []) {
                return [];
            }
            $query->whereIn('id', $visibleProjectIds);
        }

        $projects = $query->get();
        if ($projects->isEmpty()) {
            return [];
        }

        $projectIds = $projects->pluck('id')->all();

        $formsQuery = Form::whereIn('project_id', $projectIds);
        if ($allowedFormIds !== null) {
            $formsQuery->whereIn('id', $allowedFormIds !== [] ? $allowedFormIds : [-1]);
        }
        $forms = $formsQuery->withCount('submissions')->get(['id', 'project_id', 'status']);

        $statsByProject = [];
        foreach ($forms as $f) {
            $pid = (int) $f->project_id;
            if (!isset($statsByProject[$pid])) {
                $statsByProject[$pid] = ['forms_count' => 0, 'active_forms_count' => 0, 'submissions_count' => 0];
            }
            $statsByProject[$pid]['forms_count']++;
            if ($f->status === 'active') {
                $statsByProject[$pid]['active_forms_count']++;
            }
            $statsByProject[$pid]['submissions_count'] += (int) ($f->submissions_count ?? 0);
        }

        return $projects->map(function (Project $p) use ($statsByProject): array {
            $stats = $statsByProject[(int) $p->id] ?? ['forms_count' => 0, 'active_forms_count' => 0, 'submissions_count' => 0];

            return $this->serialize($p, $stats);
        })->values()->all();
    }

    /**
     * @param array{forms_count?: int, active_forms_count?: int, submissions_count?: int} $stats
     * @return array<string, mixed>
     */
    public function serialize(Project $project, array $stats = []): array
    {
        $data = [
            'id' => (int) $project->id,
            'name' => $project->name,
            'description' => $project->description,
            'default_allowed_origins' => $project->default_allowed_origins,
            'default_notify_recipients' => $project->default_notify_recipients,
            'default_notify_cc' => $project->default_notify_cc,
            'default_notify_bcc' => $project->default_notify_bcc,
            'default_notify_from_name' => $project->default_notify_from_name,
            'default_notify_from_email' => $project->default_notify_from_email,
            'default_autoresponder_from_name' => $project->default_autoresponder_from_name,
            'default_autoresponder_from_email' => $project->default_autoresponder_from_email,
            'default_autoresponder_reply_to' => $project->default_autoresponder_reply_to,
            'created_at' => optional($project->created_at)->toDateTimeString(),
            'updated_at' => optional($project->updated_at)->toDateTimeString(),
        ];

        if ($stats !== []) {
            $data['forms_count'] = (int) ($stats['forms_count'] ?? 0);
            $data['active_forms_count'] = (int) ($stats['active_forms_count'] ?? 0);
            $data['submissions_count'] = (int) ($stats['submissions_count'] ?? 0);
        }

        return $data;
    }

    /**
     * Elimina il progetto scollegando prima in modo esplicito i suoi form
     * (compatibile sia con MySQL ON DELETE SET NULL sia con SQLite in-memory).
     *
     * @return int numero di form spostati in "Senza progetto"
     */
    public function deleteAndDetachForms(Project $project): int
    {
        return DB::connection()->transaction(function () use ($project): int {
            $detached = Form::where('project_id', $project->id)->update(['project_id' => null]);
            $project->delete();

            return (int) $detached;
        });
    }

    /** @return string[]|null */
    public function normalizeOrigins(mixed $raw): ?array
    {
        if (!is_array($raw)) {
            return null;
        }
        $clean = [];
        foreach ($raw as $item) {
            $s = trim((string) $item);
            if ($s === '') {
                continue;
            }
            $normalized = $this->normalizeOrigin($s);
            if ($normalized !== null && !in_array($normalized, $clean, true)) {
                $clean[] = $normalized;
            }
        }

        return $clean !== [] ? $clean : null;
    }

    /** @return string[]|null */
    public function normalizeEmailList(mixed $raw): ?array
    {
        if (!is_array($raw)) {
            return null;
        }
        $clean = [];
        foreach ($raw as $item) {
            $email = strtolower(trim((string) $item));
            if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false && !in_array($email, $clean, true)) {
                $clean[] = $email;
            }
        }

        return $clean !== [] ? $clean : null;
    }

    public function normalizeSingleEmail(mixed $raw): ?string
    {
        if (!is_string($raw)) {
            return null;
        }
        $email = strtolower(trim((string) preg_replace('/[\r\n]+/', '', $raw)));

        return ($email !== '' && mb_strlen($email) <= 190 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false)
            ? $email
            : null;
    }

    public function normalizeHeaderName(mixed $raw): ?string
    {
        if (!is_string($raw)) {
            return null;
        }
        $clean = trim((string) preg_replace('/[\r\n]+/', ' ', $raw));

        return $clean !== '' ? mb_substr($clean, 0, 190) : null;
    }

    private function normalizeOrigin(string $raw): ?string
    {
        $trimmed = rtrim(trim($raw), '/');
        if ($trimmed === '') {
            return null;
        }
        $parts = parse_url($trimmed);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return null;
        }
        $scheme = strtolower($parts['scheme']);
        if (!in_array($scheme, ['http', 'https'], true)) {
            return null;
        }
        $origin = $scheme . '://' . strtolower($parts['host']);
        if (!empty($parts['port'])) {
            $origin .= ':' . (int) $parts['port'];
        }

        return $origin;
    }
}
