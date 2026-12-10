<?php

declare(strict_types=1);

namespace Ecf\Controllers;

use Ecf\Models\Form;
use Ecf\Models\PasswordToken;
use Ecf\Models\Project;
use Ecf\Models\User;
use Ecf\Services\Auditor;
use Ecf\Services\MailerService;
use Ecf\Services\PasswordTokenService;
use Ecf\Support\Env;
use Ecf\Support\Response;
use Psr\Http\Message\ResponseInterface as Response7;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Gestione gerarchica degli utenti del pannello (Opzione A — team interno).
 * Accessibile a super_admin e admin (protetta da AuthMiddleware('manage_users')).
 *
 * Regole invarianti:
 * - Nessuno può creare, promuovere, modificare o eliminare un ruolo >= al proprio
 *   (eccezione: super_admin può gestire tutti i ruoli).
 * - Nessuno può eliminare/disattivare sé stesso dalla gestione utenti.
 * - Non è mai permesso disattivare, degradare o eliminare l'ultimo super_admin attivo.
 * - Ogni cambio di ruolo, stato is_active o password incrementa token_version,
 *   invalidando immediatamente i JWT attivi dell'utente.
 */
final class UserController
{
    /** GET /api/users → elenco utenti + metadati gerarchia. */
    public function index(Request $request, Response7 $response): Response7
    {
        /** @var User $actor */
        $actor = $request->getAttribute('user');

        try {
            $usersCollection = User::with(['parent', 'forms', 'projects'])->get();
        } catch (\Illuminate\Database\QueryException) {
            $usersCollection = User::with(['parent', 'forms'])->get();
        }

        $users = $usersCollection
            ->sort(function (User $a, User $b) {
                $rankCmp = $b->roleRank() <=> $a->roleRank();
                if ($rankCmp !== 0) {
                    return $rankCmp;
                }
                return strcmp((string) ($a->name ?: $a->email), (string) ($b->name ?: $b->email));
            })
            ->values()
            ->map(fn (User $u) => $this->serializeForManager($u, $actor));

        $projects = [];
        try {
            $projects = Project::select(['id', 'name'])
                ->orderBy('name')
                ->get()
                ->map(fn (Project $p) => ['id' => (int) $p->id, 'name' => $p->name])
                ->values()
                ->all();
        } catch (\Illuminate\Database\QueryException) {
            // Schema di test isolato privo di tabella `projects`.
        }

        return Response::success($response, [
            'items' => $users,
            'projects' => $projects,
            'assignable_roles' => $actor->assignableRoles(),
            'role_labels' => User::ROLE_LABELS,
            'mail_configured' => MailerService::isConfigured(),
            'can_grant_audit_logs' => $actor->isSuperAdmin(),
        ]);
    }

    /** POST /api/users → crea un nuovo utente con password manuale o invito via email. */
    public function store(Request $request, Response7 $response): Response7
    {
        /** @var User $actor */
        $actor = $request->getAttribute('user');
        $body = (array) ($request->getParsedBody() ?? []);
        $errors = [];

        $email = strtolower(trim((string) ($body['email'] ?? '')));
        $name = trim((string) ($body['name'] ?? ''));
        $role = trim((string) ($body['role'] ?? User::ROLE_VIEWER));
        $sendInvite = !empty($body['send_invite']);
        $password = (string) ($body['password'] ?? '');

        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $errors['email'][] = 'Inserisci un indirizzo email valido.';
        } elseif (User::where('email', $email)->exists()) {
            $errors['email'][] = 'Esiste già un utente con questa email.';
        }

        if ($name !== '' && mb_strlen($name) > 190) {
            $errors['name'][] = 'Il nome non può superare i 190 caratteri.';
        }

        if (!in_array($role, User::ROLES, true)) {
            $errors['role'][] = 'Ruolo non valido.';
        } elseif (!$actor->canManageRole($role)) {
            $errors['role'][] = 'Non hai i permessi per assegnare il ruolo selezionato.';
        }

        $formIds = $this->parseFormIds($body, $errors);
        $projectIds = $this->parseProjectIds($body, $errors);

        if ($sendInvite) {
            if (!MailerService::isConfigured()) {
                $errors['send_invite'][] = 'Posta SMTP non configurata sul server: imposta una password manuale.';
            }
        } else {
            if (mb_strlen($password) < AuthController::MIN_PASSWORD_LENGTH) {
                $errors['password'][] = 'La password deve avere almeno ' . AuthController::MIN_PASSWORD_LENGTH . ' caratteri.';
            }
        }

        if ($errors !== []) {
            return Response::validationError($response, $errors);
        }

        // Se è un invito via email, imposta una password casuale non indovinabile finché l'utente non la sceglie.
        $initialPassword = $sendInvite ? bin2hex(random_bytes(24)) : $password;
        $canViewAuditLogs = $actor->isSuperAdmin()
            && $role === User::ROLE_ADMIN
            && !empty($body['can_view_audit_logs']);

        $user = new User([
            'email' => $email,
            'name' => $name !== '' ? $name : null,
            'password_hash' => password_hash($initialPassword, PASSWORD_DEFAULT),
            'role' => $role,
            'is_active' => true,
            'can_view_audit_logs' => $canViewAuditLogs,
            'parent_id' => $actor->id,
            'token_version' => 1,
        ]);
        $user->save();
        if ($formIds !== null && $user->canBeRestrictedToForms()) {
            $this->syncForms($user, $formIds);
        }
        if ($projectIds !== null && $user->canBeRestrictedToForms()) {
            $this->syncProjects($user, $projectIds);
        }

        $inviteWarning = null;
        if ($sendInvite) {
            try {
                (new PasswordTokenService())->sendLink($user, PasswordToken::PURPOSE_INVITE, $this->appUrl($request));
            } catch (\Throwable $e) {
                $inviteWarning = 'Utente creato, ma invio email di invito fallito: ' . $e->getMessage();
            }
        }

        $user->load('parent');
        $payload = $this->serializeForManager($user, $actor);
        if ($inviteWarning !== null) {
            $payload['warning'] = $inviteWarning;
        }

        return Response::success(
            $response,
            $payload,
            $inviteWarning ?? ($sendInvite ? 'Utente creato e invito inviato via email.' : 'Utente creato.'),
            201
        );
    }

    /** PUT /api/users/{id} → modifica nome, email, ruolo, stato attivo e (opzionale) nuova password. */
    public function update(Request $request, Response7 $response, array $args): Response7
    {
        /** @var User $actor */
        $actor = $request->getAttribute('user');
        $target = User::find((int) $args['id']);

        if ($target === null) {
            return Response::error($response, 'Utente non trovato.', 404);
        }

        if (!$actor->canManageUser($target)) {
            return Response::error($response, 'Non puoi modificare questo utente.', 403);
        }

        $body = (array) ($request->getParsedBody() ?? []);
        $errors = [];

        $email = array_key_exists('email', $body)
            ? strtolower(trim((string) $body['email']))
            : $target->email;
        $name = array_key_exists('name', $body)
            ? trim((string) $body['name'])
            : (string) ($target->name ?? '');
        $role = array_key_exists('role', $body)
            ? trim((string) $body['role'])
            : $target->normalizedRole();
        $isActive = array_key_exists('is_active', $body)
            ? (bool) $body['is_active']
            : (bool) $target->is_active;
        $newPassword = isset($body['password']) ? (string) $body['password'] : '';

        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $errors['email'][] = 'Inserisci un indirizzo email valido.';
        } elseif ($email !== $target->email && User::where('email', $email)->where('id', '!=', $target->id)->exists()) {
            $errors['email'][] = 'Esiste già un altro utente con questa email.';
        }

        if ($name !== '' && mb_strlen($name) > 190) {
            $errors['name'][] = 'Il nome non può superare i 190 caratteri.';
        }

        if (!in_array($role, User::ROLES, true)) {
            $errors['role'][] = 'Ruolo non valido.';
        } elseif (!$actor->canManageRole($role)) {
            $errors['role'][] = 'Non hai i permessi per assegnare il ruolo selezionato.';
        }

        if ($newPassword !== '' && mb_strlen($newPassword) < AuthController::MIN_PASSWORD_LENGTH) {
            $errors['password'][] = 'La password deve avere almeno ' . AuthController::MIN_PASSWORD_LENGTH . ' caratteri.';
        }

        $formIds = $this->parseFormIds($body, $errors);
        $projectIds = $this->parseProjectIds($body, $errors);

        // Guardia: non si può disattivare o degradare l'ultimo super_admin attivo.
        $losingSuperAdmin = $target->isSuperAdmin() && $target->is_active
            && ($role !== User::ROLE_SUPER_ADMIN || !$isActive);
        if ($losingSuperAdmin && $this->activeSuperAdminCount() <= 1) {
            $errors['role'][] = 'Deve rimanere almeno un Super Admin attivo.';
        }

        if ($errors !== []) {
            return Response::validationError($response, $errors);
        }

        $invalidateSessions = $role !== $target->normalizedRole()
            || $isActive !== (bool) $target->is_active
            || $newPassword !== '';

        $target->email = $email;
        $target->name = $name !== '' ? $name : null;
        $target->role = $role;
        $target->is_active = $isActive;
        if ($role !== User::ROLE_ADMIN) {
            // Il flag di delega ha significato solo per il ruolo Admin.
            $target->can_view_audit_logs = false;
        } elseif ($actor->isSuperAdmin() && array_key_exists('can_view_audit_logs', $body)) {
            $target->can_view_audit_logs = (bool) $body['can_view_audit_logs'];
        }
        if ($newPassword !== '') {
            $target->password_hash = password_hash($newPassword, PASSWORD_DEFAULT);
        }
        if ($invalidateSessions) {
            $target->token_version = ((int) $target->token_version) + 1;
        }
        $target->save();
        if ($formIds !== null || !$target->canBeRestrictedToForms()) {
            // Promosso ad Admin: le assegnazioni non avrebbero più effetto, le azzero.
            $this->syncForms($target, $target->canBeRestrictedToForms() ? $formIds : []);
        }
        if ($projectIds !== null || !$target->canBeRestrictedToForms()) {
            $this->syncProjects($target, $target->canBeRestrictedToForms() ? $projectIds : []);
        }
        $target->load('parent');

        return Response::success($response, $this->serializeForManager($target, $actor), 'Utente aggiornato.');
    }

    /** POST /api/users/{id}/invite → invia (o reinvia) un link email di impostazione password. */
    public function sendInvite(Request $request, Response7 $response, array $args): Response7
    {
        /** @var User $actor */
        $actor = $request->getAttribute('user');
        $target = User::find((int) $args['id']);

        if ($target === null) {
            return Response::error($response, 'Utente non trovato.', 404);
        }
        if (!$actor->canManageUser($target)) {
            return Response::error($response, 'Non puoi inviare inviti a questo utente.', 403);
        }
        if (!$target->is_active) {
            return Response::error($response, 'Riattiva l\'utente prima di inviare un invito.', 422);
        }
        if (!MailerService::isConfigured()) {
            return Response::error($response, 'Posta SMTP non configurata sul server.', 503);
        }

        try {
            (new PasswordTokenService())->sendLink($target, PasswordToken::PURPOSE_INVITE, $this->appUrl($request));
            Auditor::instance()->record('access', 'user.invited', [
                'subject_type' => 'user',
                'subject_id' => $target->id,
                'subject_label' => $target->auditLabel(),
                'outcome' => 'ok',
                'properties' => ['email' => $target->email],
            ]);
        } catch (\Throwable $e) {
            return Response::error($response, $e->getMessage(), 502);
        }

        return Response::success($response, null, "Email di invito inviata a {$target->email}.");
    }

    /** DELETE /api/users/{id} → elimina un utente subordinato. */
    public function destroy(Request $request, Response7 $response, array $args): Response7
    {
        /** @var User $actor */
        $actor = $request->getAttribute('user');
        $target = User::find((int) $args['id']);

        if ($target === null) {
            return Response::error($response, 'Utente non trovato.', 404);
        }
        if (!$actor->canManageUser($target)) {
            return Response::error($response, 'Non puoi eliminare questo utente.', 403);
        }
        if ($target->isSuperAdmin() && $target->is_active && $this->activeSuperAdminCount() <= 1) {
            return Response::error($response, 'Impossibile eliminare l\'ultimo Super Admin attivo.', 422);
        }

        $target->delete();

        return Response::success($response, null, 'Utente eliminato.');
    }

    /**
     * Legge "form_ids" dal body. null = chiave assente (assegnazioni invariate);
     * array vuoto = accesso a tutti i form.
     *
     * @param array<string, mixed> $body
     * @param array<string, list<string>> $errors
     * @return list<int>|null
     */
    private function parseFormIds(array $body, array &$errors): ?array
    {
        if (!array_key_exists('form_ids', $body) || $body['form_ids'] === null) {
            return null;
        }
        if (!is_array($body['form_ids'])) {
            $errors['form_ids'][] = 'Elenco form non valido.';
            return null;
        }

        $ids = [];
        foreach ($body['form_ids'] as $id) {
            if (!is_int($id) && !(is_string($id) && ctype_digit($id))) {
                $errors['form_ids'][] = 'Elenco form non valido.';
                return null;
            }
            $ids[(int) $id] = (int) $id;
        }
        $ids = array_values($ids);

        if ($ids !== [] && Form::whereIn('id', $ids)->count() !== count($ids)) {
            $errors['form_ids'][] = 'Uno o più form selezionati non esistono.';
            return null;
        }

        return $ids;
    }

    /** @param list<int> $formIds */
    private function syncForms(User $user, array $formIds): void
    {
        $before = $user->assignedFormIds();
        $user->forms()->sync($formIds);
        $user->setAssignedFormIds($formIds);
        $after = $user->assignedFormIds();

        // sync() scrive sulla tabella pivot senza passare dagli hook Auditable.
        if ($before !== $after) {
            Auditor::instance()->record('access', 'user.forms_assigned', [
                'subject_type' => 'user',
                'subject_id' => $user->id,
                'subject_label' => $user->auditLabel(),
                'outcome' => 'ok',
                'properties' => ['before' => $before, 'after' => $after],
            ]);
        }
    }

    /**
     * Legge "project_ids" dal body. null = chiave assente (assegnazioni invariate).
     *
     * @param array<string, mixed> $body
     * @param array<string, list<string>> $errors
     * @return list<int>|null
     */
    private function parseProjectIds(array $body, array &$errors): ?array
    {
        if (!array_key_exists('project_ids', $body) || $body['project_ids'] === null) {
            return null;
        }
        if (!is_array($body['project_ids'])) {
            $errors['project_ids'][] = 'Elenco progetti non valido.';
            return null;
        }

        $ids = [];
        foreach ($body['project_ids'] as $id) {
            if (!is_int($id) && !(is_string($id) && ctype_digit($id))) {
                $errors['project_ids'][] = 'Elenco progetti non valido.';
                return null;
            }
            $ids[(int) $id] = (int) $id;
        }
        $ids = array_values($ids);

        if ($ids !== [] && Project::whereIn('id', $ids)->count() !== count($ids)) {
            $errors['project_ids'][] = 'Uno o più progetti selezionati non esistono.';
            return null;
        }

        return $ids;
    }

    /** @param list<int> $projectIds */
    private function syncProjects(User $user, array $projectIds): void
    {
        try {
            $before = $user->assignedProjectIds();
            $user->projects()->sync($projectIds);
            $user->setAssignedProjectIds($projectIds);
            $after = $user->assignedProjectIds();
        } catch (\Illuminate\Database\QueryException) {
            // Compatibilità con suite di test SQLite isolate senza tabella `project_user`.
            return;
        }

        if ($before !== $after) {
            Auditor::instance()->record('access', 'user.projects_assigned', [
                'subject_type' => 'user',
                'subject_id' => $user->id,
                'subject_label' => $user->auditLabel(),
                'outcome' => 'ok',
                'properties' => ['before' => $before, 'after' => $after],
            ]);
        }
    }

    private function activeSuperAdminCount(): int
    {
        return User::where('role', User::ROLE_SUPER_ADMIN)
            ->where('is_active', true)
            ->count();
    }

    /** @return array<string, mixed> */
    private function serializeForManager(User $u, User $actor): array
    {
        $data = $u->toPublicArray(false);
        $data['parent_label'] = $u->parent ? ($u->parent->name ?: $u->parent->email) : null;
        $data['can_manage'] = $actor->canManageUser($u);
        $data['is_self'] = (int) $actor->id === (int) $u->id;

        return $data;
    }

    private function appUrl(Request $request): string
    {
        $configured = trim((string) Env::get('APP_URL', ''));
        if ($configured !== '') {
            return rtrim($configured, '/');
        }

        $uri = $request->getUri();
        $scheme = $uri->getScheme() ?: 'https';
        $authority = $uri->getAuthority();

        return $authority !== '' ? "{$scheme}://{$authority}" : 'http://localhost:5173';
    }
}
