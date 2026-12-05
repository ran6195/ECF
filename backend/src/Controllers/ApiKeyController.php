<?php

declare(strict_types=1);

namespace Ecf\Controllers;

use Ecf\Models\ApiKey;
use Ecf\Services\Auditor;
use Ecf\Support\Response;
use Psr\Http\Message\ResponseInterface as Response7;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Gestione admin (protetta da JWT) delle chiavi API per /api/v1/*.
 */
final class ApiKeyController
{
    /** GET /api/api-keys → lista chiavi e catalogo degli scope disponibili. */
    public function index(Request $request, Response7 $response): Response7
    {
        $keys = ApiKey::orderByDesc('id')
            ->get()
            ->map(fn (ApiKey $k) => $this->serialize($k))
            ->values();

        return Response::success($response, [
            'items' => $keys,
            'available_scopes' => ApiKey::SCOPES,
            'default_scopes' => ApiKey::DEFAULT_SCOPES,
        ]);
    }

    /** POST /api/api-keys → genera una nuova chiave (il token in chiaro è restituito solo qui). */
    public function store(Request $request, Response7 $response): Response7
    {
        $body = (array) ($request->getParsedBody() ?? []);
        $errors = [];

        $name = trim((string) ($body['name'] ?? ''));
        if ($name === '') {
            $errors['name'][] = 'Il nome della chiave è obbligatorio.';
        } elseif (mb_strlen($name) > 190) {
            $errors['name'][] = 'Il nome non può superare i 190 caratteri.';
        }

        $rawScopes = array_key_exists('scopes', $body) ? $body['scopes'] : ApiKey::DEFAULT_SCOPES;
        $scopes = ApiKey::sanitizeScopes($rawScopes);
        if ($scopes === []) {
            $errors['scopes'][] = 'Seleziona almeno uno scope valido (' . implode(', ', array_keys(ApiKey::SCOPES)) . ').';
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
            'name' => $name,
            'key_prefix' => $generated['prefix'],
            'key_hash' => $generated['hash'],
            'scopes' => $scopes,
            'expires_at' => $expiresAt,
        ]);
        $key->save();

        Auditor::instance()->record('access', 'api_key.created', [
            'subject_type' => 'api_key',
            'subject_id' => $key->id,
            'subject_label' => $key->auditLabel(),
            'outcome' => 'ok',
            'properties' => ['scopes' => $scopes],
        ]);

        $data = $this->serialize($key);
        $data['token'] = $generated['plain'];

        return Response::success(
            $response,
            $data,
            'Chiave API creata. Copiala ora: non sarà più mostrabile in seguito.',
            201
        );
    }

    /**
     * DELETE /api/api-keys/{id} → revoca la chiave (o la elimina se già revocata e ?purge=1).
     */
    public function destroy(Request $request, Response7 $response, array $args): Response7
    {
        $key = ApiKey::find((int) $args['id']);
        if ($key === null) {
            return Response::error($response, 'Chiave API non trovata.', 404);
        }

        $query = $request->getQueryParams();
        $purge = !empty($query['purge']);

        if ($purge && $key->revoked_at !== null) {
            $id = $key->id;
            $label = $key->auditLabel();
            $key->delete();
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
            $key->save();
            Auditor::instance()->record('access', 'api_key.revoked', [
                'subject_type' => 'api_key',
                'subject_id' => $key->id,
                'subject_label' => $key->auditLabel(),
                'outcome' => 'ok',
            ]);
        }

        return Response::success($response, $this->serialize($key), 'Chiave API revocata.');
    }

    /** @return array<string, mixed> */
    private function serialize(ApiKey $key): array
    {
        return [
            'id' => $key->id,
            'name' => $key->name,
            'key_prefix' => $key->key_prefix,
            'scopes' => $key->scopes ?? [],
            'active' => $key->isActive(),
            'expires_at' => optional($key->expires_at)->toDateTimeString(),
            'last_used_at' => optional($key->last_used_at)->toDateTimeString(),
            'revoked_at' => optional($key->revoked_at)->toDateTimeString(),
            'created_at' => optional($key->created_at)->toDateTimeString(),
        ];
    }
}
