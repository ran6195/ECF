<?php

declare(strict_types=1);

namespace Ecf\Controllers;

use Ecf\Models\ApiKey;
use Ecf\Models\User;
use Ecf\Services\Auditor;
use Ecf\Support\Response;
use Psr\Http\Message\ResponseInterface as Response7;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Gestione (protetta da JWT) delle chiavi API e MCP per `/api/v1/*` e `/mcp`.
 *
 * Regole RBAC:
 * - `super_admin`: vede, crea (anche intestate ad altri Admin), modifica gli scope
 *   (es. concede/revoca `audit:read` su una singola chiave) e revoca/elimina qualunque chiave.
 * - `admin`: vede, crea e revoca/elimina solo le proprie chiavi (`user_id = actor.id`).
 *   Di default non può assegnare lo scope `audit:read`, a meno che un Super Admin
 *   gli abbia abilitato `users.can_view_audit_logs`.
 */
final class ApiKeyController
{
    /** GET /api/api-keys → lista chiavi accessibili all'attore e catalogo scope consentiti. */
    public function index(Request $request, Response7 $response): Response7
    {
        /** @var User $actor */
        $actor = $request->getAttribute('user');

        $query = ApiKey::with('owner')->orderByDesc('id');
        if (!$actor->isSuperAdmin()) {
            $query->where('user_id', $actor->id);
        }

        $keys = $query
            ->get()
            ->map(fn (ApiKey $k) => $this->serialize($k, $actor))
            ->values();

        $allowedScopeKeys = $actor->assignableApiScopes();
        $availableScopes = array_intersect_key(ApiKey::SCOPES, array_flip($allowedScopeKeys));

        $payload = [
            'items' => $keys,
            'available_scopes' => $availableScopes,
            'all_scopes' => ApiKey::SCOPES,
            'default_scopes' => array_values(array_intersect(ApiKey::DEFAULT_SCOPES, $allowedScopeKeys)),
            'can_manage_all' => $actor->isSuperAdmin(),
        ];

        if ($actor->isSuperAdmin()) {
            $payload['owners'] = User::whereIn('role', [User::ROLE_SUPER_ADMIN, User::ROLE_ADMIN])
                ->where('is_active', true)
                ->get()
                ->sort(function (User $a, User $b): int {
                    $cmp = $b->roleRank() <=> $a->roleRank();
                    if ($cmp !== 0) {
                        return $cmp;
                    }

                    return strcmp((string) ($a->name ?: $a->email), (string) ($b->name ?: $b->email));
                })
                ->values()
                ->map(static fn (User $u): array => [
                    'id' => $u->id,
                    'name' => $u->name,
                    'email' => $u->email,
                    'role' => $u->normalizedRole(),
                    'role_label' => User::ROLE_LABELS[$u->normalizedRole()] ?? $u->normalizedRole(),
                    'audit_logs_granted' => $u->normalizedRole() === User::ROLE_ADMIN && (bool) $u->can_view_audit_logs,
                ]);
        }

        return Response::success($response, $payload);
    }

    /** POST /api/api-keys → genera una nuova chiave (il token in chiaro è restituito solo qui). */
    public function store(Request $request, Response7 $response): Response7
    {
        /** @var User $actor */
        $actor = $request->getAttribute('user');
        $body = (array) ($request->getParsedBody() ?? []);
        $errors = [];

        $name = trim((string) ($body['name'] ?? ''));
        if ($name === '') {
            $errors['name'][] = 'Il nome della chiave è obbligatorio.';
        } elseif (mb_strlen($name) > 190) {
            $errors['name'][] = 'Il nome non può superare i 190 caratteri.';
        }

        $allowedScopes = $actor->assignableApiScopes();
        $rawScopes = array_key_exists('scopes', $body)
            ? $body['scopes']
            : array_values(array_intersect(ApiKey::DEFAULT_SCOPES, $allowedScopes));

        $sanitizedScopes = ApiKey::sanitizeScopes($rawScopes);
        $forbiddenScopes = array_values(array_diff($sanitizedScopes, $allowedScopes));
        if ($forbiddenScopes !== []) {
            $errors['scopes'][] = 'Non disponi dei permessi per assegnare gli scope: ' . implode(', ', $forbiddenScopes) . '.';
        }

        $scopes = array_values(array_intersect($sanitizedScopes, $allowedScopes));
        if ($scopes === [] && empty($errors['scopes'])) {
            $errors['scopes'][] = 'Seleziona almeno uno scope valido (' . implode(', ', $allowedScopes) . ').';
        }

        // Intestatario della chiave: per gli Admin è sempre sé stesso;
        // il Super Admin può opzionalmente intestarla a un altro Admin/Super Admin attivo.
        $ownerId = $actor->id;
        if ($actor->isSuperAdmin() && isset($body['user_id']) && $body['user_id'] !== '' && $body['user_id'] !== null) {
            $requestedOwnerId = (int) $body['user_id'];
            $owner = User::find($requestedOwnerId);
            if ($owner === null || !$owner->is_active || !$owner->canManageApiKeys()) {
                $errors['user_id'][] = 'Intestatario non valido: seleziona un Admin o Super Admin attivo.';
            } else {
                $ownerId = $owner->id;
            }
        }

        $expiresAt = null;
        if (isset($body['expires_in_days']) && $body['expires_in_days'] !== '' && $body['expires_in_days'] !== null) {
            $days = (int) $body['expires_in_days'];
            if ($days < 1 || $days > 3650) {
                $errors['expires_in_days'][] = 'La scadenza in giorni deve essere compresa tra 1 e 3650.';
            } else {
                $expiresAt = date('Y-m-d H:i:s', time() + ($days * 86400));
            }
        } elseif (isset($body['expires_at']) && is_string($body['expires_at']) && trim($body['expires_at']) !== '') {
            $ts = strtotime(trim($body['expires_at']));
            if ($ts === false || $ts <= time()) {
                $errors['expires_at'][] = 'La data di scadenza deve essere valida e futura.';
            } else {
                $expiresAt = date('Y-m-d H:i:s', $ts);
            }
        }

        if ($errors !== []) {
            return Response::validationError($response, $errors);
        }

        $generated = ApiKey::generate();

        $key = new ApiKey([
            'user_id' => $ownerId,
            'name' => $name,
            'key_prefix' => $generated['prefix'],
            'key_hash' => $generated['hash'],
            'scopes' => $scopes,
            'expires_at' => $expiresAt,
        ]);
        // Evita la doppia voce `api_key.created` (change da Auditable + access esplicito):
        // la creazione di una chiave è registrata una sola volta come evento `access`.
        Auditor::instance()->withoutAuditing(static fn () => $key->save());
        $key->load('owner');

        Auditor::instance()->record('access', 'api_key.created', [
            'subject_type' => 'api_key',
            'subject_id' => $key->id,
            'subject_label' => $key->auditLabel(),
            'outcome' => 'ok',
            'properties' => [
                'scopes' => $scopes,
                'owner_user_id' => $ownerId,
                'key_prefix' => $key->key_prefix,
                'expires_at' => $expiresAt,
            ],
        ]);

        $data = $this->serialize($key, $actor);
        $data['token'] = $generated['plain'];

        return Response::success(
            $response,
            $data,
            'Chiave API creata. Copiala ora: non sarà più mostrabile in seguito.',
            201
        );
    }

    /**
     * PATCH /api/api-keys/{id} → modifica gli scope (e opzionalmente il nome) di una chiave attiva.
     * Riservato ai Super Admin (es. per concedere o revocare `audit:read` sulla chiave di un Admin
     * senza dover rigenerare il token).
     */
    public function update(Request $request, Response7 $response, array $args): Response7
    {
        /** @var User $actor */
        $actor = $request->getAttribute('user');
        if (!$actor->isSuperAdmin()) {
            return Response::error(
                $response,
                'Solo un Super Admin può modificare i permessi di una chiave API esistente.',
                403
            );
        }

        $key = ApiKey::with('owner')->find((int) $args['id']);
        if ($key === null) {
            return Response::error($response, 'Chiave API non trovata.', 404);
        }

        if ($key->revoked_at !== null) {
            return Response::error($response, 'Impossibile modificare una chiave API già revocata.', 422);
        }

        $body = (array) ($request->getParsedBody() ?? []);
        $errors = [];

        if (array_key_exists('name', $body)) {
            $name = trim((string) $body['name']);
            if ($name === '') {
                $errors['name'][] = 'Il nome della chiave è obbligatorio.';
            } elseif (mb_strlen($name) > 190) {
                $errors['name'][] = 'Il nome non può superare i 190 caratteri.';
            }
        }

        $newScopes = null;
        if (array_key_exists('scopes', $body)) {
            $rawScopes = $body['scopes'];
            if (!is_array($rawScopes)) {
                $errors['scopes'][] = 'Gli scope devono essere un elenco valido.';
            } else {
                $knownScopes = array_keys(ApiKey::SCOPES);
                $unknown = [];
                foreach ($rawScopes as $item) {
                    $s = trim((string) $item);
                    if ($s !== '' && !in_array($s, $knownScopes, true)) {
                        $unknown[] = $s;
                    }
                }
                if ($unknown !== []) {
                    $errors['scopes'][] = 'Scope non riconosciuti: ' . implode(', ', $unknown) . '.';
                } else {
                    $sanitized = ApiKey::sanitizeScopes($rawScopes);
                    if ($sanitized === []) {
                        $errors['scopes'][] = 'Seleziona almeno uno scope valido.';
                    } else {
                        $newScopes = $sanitized;
                    }
                }
            }
        }

        if ($errors !== []) {
            return Response::validationError($response, $errors);
        }

        if (array_key_exists('name', $body)) {
            $key->name = trim((string) $body['name']);
        }
        if ($newScopes !== null) {
            $key->scopes = $newScopes;
        }

        $key->save();
        $key->load('owner');

        return Response::success($response, $this->serialize($key, $actor), 'Permessi chiave API aggiornati.');
    }

    /**
     * DELETE /api/api-keys/{id} → revoca la chiave (o la elimina se già revocata e ?purge=1).
     */
    public function destroy(Request $request, Response7 $response, array $args): Response7
    {
        /** @var User $actor */
        $actor = $request->getAttribute('user');
        $key = ApiKey::find((int) $args['id']);
        if ($key === null) {
            return Response::error($response, 'Chiave API non trovata.', 404);
        }

        if (!$key->canBeManagedBy($actor)) {
            return Response::error($response, 'Non hai i permessi per gestire questa chiave API.', 403);
        }

        $query = $request->getQueryParams();
        $purge = !empty($query['purge']);

        if ($purge && $key->revoked_at !== null) {
            $id = $key->id;
            $label = $key->auditLabel();
            Auditor::instance()->withoutAuditing(static fn () => $key->delete());
            Auditor::instance()->record('access', 'api_key.deleted', [
                'subject_type' => 'api_key',
                'subject_id' => $id,
                'subject_label' => $label,
                'outcome' => 'ok',
            ]);
            return Response::success($response, null, 'Chiave API eliminata definitivamente.');
        }

        if ($key->revoked_at === null) {
            $key->revoked_at = date('Y-m-d H:i:s');
            Auditor::instance()->withoutAuditing(static fn () => $key->save());
            Auditor::instance()->record('access', 'api_key.revoked', [
                'subject_type' => 'api_key',
                'subject_id' => $key->id,
                'subject_label' => $key->auditLabel(),
                'outcome' => 'ok',
            ]);
        }

        $key->load('owner');

        return Response::success($response, $this->serialize($key, $actor), 'Chiave API revocata.');
    }

    /** @return array<string, mixed> */
    private function serialize(ApiKey $key, User $actor): array
    {
        $owner = $key->owner;

        return [
            'id' => $key->id,
            'user_id' => $key->user_id,
            'owner' => $owner !== null ? [
                'id' => $owner->id,
                'name' => $owner->name,
                'email' => $owner->email,
                'role' => $owner->normalizedRole(),
                'role_label' => User::ROLE_LABELS[$owner->normalizedRole()] ?? $owner->normalizedRole(),
            ] : null,
            'name' => $key->name,
            'key_prefix' => $key->key_prefix,
            'scopes' => $key->scopes ?? [],
            'active' => $key->isActive(),
            'can_edit_scopes' => $actor->isSuperAdmin() && $key->revoked_at === null,
            'expires_at' => optional($key->expires_at)->toDateTimeString(),
            'last_used_at' => optional($key->last_used_at)->toDateTimeString(),
            'revoked_at' => optional($key->revoked_at)->toDateTimeString(),
            'created_at' => optional($key->created_at)->toDateTimeString(),
        ];
    }
}
