<?php

declare(strict_types=1);

namespace Ecf\Controllers;

use Ecf\Models\ApiIdempotencyKey;
use Ecf\Models\ApiKey;
use Ecf\Models\Form;
use Ecf\Models\Project;
use Ecf\Models\Submission;
use Ecf\Services\ApiSchemaService;
use Ecf\Services\Auditor;
use Ecf\Services\FileStorage;
use Ecf\Services\FormDefinitionService;
use Ecf\Services\FormRenderer;
use Ecf\Services\ProjectService;
use Ecf\Support\Env;
use Ecf\Support\Response;
use Psr\Http\Message\ResponseInterface as Response7;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Interfaccia RESTful v1 (/api/v1/*) pensata per agenti AI e automazioni:
 * - autenticazione tramite API Key con scope granulari (ApiKeyMiddleware),
 * - validazione strict senza scarti silenziosi (FormDefinitionService),
 * - discovery dinamica di schema e OpenAPI 3.1 (ApiSchemaService),
 * - supporto a PATCH parziale, Idempotency-Key e lookup per ID o UUID,
 * - segreti (reCAPTCHA secret, Brevo API key) sempre mascherati in lettura.
 */
final class ApiV1Controller
{
    /** GET /api/v1/schema → schema compatto AI-friendly (pubblico). */
    public function schema(Request $request, Response7 $response): Response7
    {
        $schema = (new ApiSchemaService())->schema($this->appUrl($request));

        return Response::success($response, $schema);
    }

    /** GET /api/v1/openapi.json → specifica OpenAPI 3.1 (pubblica, JSON puro). */
    public function openApi(Request $request, Response7 $response): Response7
    {
        $spec = (new ApiSchemaService())->openApi($this->appUrl($request));
        $response->getBody()->write((string) json_encode($spec, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));

        return $response
            ->withHeader('Content-Type', 'application/json; charset=utf-8')
            ->withStatus(200);
    }

    /** GET /api/v1/projects → elenco progetti con conteggi (scope: forms:read). */
    public function listProjects(Request $request, Response7 $response): Response7
    {
        $items = (new ProjectService())->listWithStats(null);

        return Response::success($response, ['items' => $items]);
    }

    /** GET /api/v1/projects/{id} → dettaglio singolo progetto (scope: forms:read). */
    public function getProject(Request $request, Response7 $response, array $args): Response7
    {
        $project = Project::find((int) $args['id']);
        if ($project === null) {
            return Response::error($response, 'Progetto non trovato.', 404);
        }

        $forms = $project->forms()->withCount('submissions')->get();
        $service = new ProjectService();
        $data = $service->serialize($project, [
            'forms_count' => $forms->count(),
            'active_forms_count' => $forms->where('status', 'active')->count(),
            'submissions_count' => (int) $forms->sum('submissions_count'),
        ]);
        $data['forms'] = $forms->map(fn (Form $f) => [
            'id' => $f->id,
            'uuid' => $f->uuid,
            'name' => $f->name,
            'status' => $f->status,
            'submissions_count' => (int) ($f->submissions_count ?? 0),
        ])->values();

        return Response::success($response, $data);
    }

    /** POST /api/v1/projects → crea un progetto (scope: forms:write). */
    public function createProject(Request $request, Response7 $response): Response7
    {
        $body = $this->parsedJsonBody($request);
        if ($body === null) {
            return Response::error($response, 'Body JSON non valido o mancante.', 400);
        }

        $service = new ProjectService();
        $errors = $service->validate($body, false);
        if ($errors !== []) {
            return Response::validationError($response, $errors);
        }

        $project = new Project($service->extractAttributes($body, false));
        $project->save();

        return Response::success(
            $response,
            $service->serialize($project, ['forms_count' => 0, 'active_forms_count' => 0, 'submissions_count' => 0]),
            'Progetto creato.',
            201
        );
    }

    /** PATCH /api/v1/projects/{id} → modifica parziale progetto (scope: forms:write). */
    public function patchProject(Request $request, Response7 $response, array $args): Response7
    {
        $project = Project::find((int) $args['id']);
        if ($project === null) {
            return Response::error($response, 'Progetto non trovato.', 404);
        }

        $body = $this->parsedJsonBody($request);
        if ($body === null) {
            return Response::error($response, 'Body JSON non valido o mancante.', 400);
        }

        $service = new ProjectService();
        $errors = $service->validate($body, true);
        if ($errors !== []) {
            return Response::validationError($response, $errors);
        }

        $project->fill($service->extractAttributes($body, true));
        $project->save();

        $forms = $project->forms()->withCount('submissions')->get(['id', 'status']);

        return Response::success(
            $response,
            $service->serialize($project, [
                'forms_count' => $forms->count(),
                'active_forms_count' => $forms->where('status', 'active')->count(),
                'submissions_count' => (int) $forms->sum('submissions_count'),
            ]),
            'Progetto aggiornato.'
        );
    }

    /** DELETE /api/v1/projects/{id} → elimina il progetto scollegando i form (scope: forms:delete). */
    public function deleteProject(Request $request, Response7 $response, array $args): Response7
    {
        $project = Project::find((int) $args['id']);
        if ($project === null) {
            return Response::error($response, 'Progetto non trovato.', 404);
        }

        $detached = (new ProjectService())->deleteAndDetachForms($project);

        return Response::success($response, [
            'deleted' => true,
            'id' => (int) $args['id'],
            'detached_forms' => $detached,
        ], 'Progetto eliminato.');
    }

    /** GET /api/v1/forms → lista paginata e filtrabile (scope: forms:read). */
    public function listForms(Request $request, Response7 $response): Response7
    {
        $query = $request->getQueryParams();
        $page = max(1, (int) ($query['page'] ?? 1));
        $perPage = min(100, max(1, (int) ($query['per_page'] ?? 25)));
        $status = isset($query['status']) ? trim((string) $query['status']) : '';
        $search = isset($query['q']) ? trim((string) $query['q']) : '';
        $projectFilter = isset($query['project_id']) ? trim((string) $query['project_id']) : '';

        if ($status !== '' && !in_array($status, FormDefinitionService::STATUSES, true)) {
            return Response::validationError($response, [
                'status' => ['Stato non valido. Valori ammessi: ' . implode(', ', FormDefinitionService::STATUSES) . '.'],
            ]);
        }

        $builder = Form::withCount('submissions')->orderByDesc('id');
        if ($status !== '') {
            $builder->where('status', $status);
        }
        if ($projectFilter === 'none') {
            $builder->whereNull('project_id');
        } elseif ($projectFilter !== '' && ctype_digit($projectFilter) && (int) $projectFilter > 0) {
            $builder->where('project_id', (int) $projectFilter);
        }
        if ($search !== '') {
            $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $search) . '%';
            $builder->where(function ($q) use ($like) {
                $q->where('name', 'like', $like)->orWhere('description', 'like', $like);
            });
        }

        $total = (clone $builder)->count();
        $appUrl = $this->appUrl($request);
        $service = new FormDefinitionService();

        $items = $builder->forPage($page, $perPage)->get()->map(function (Form $f) use ($service, $appUrl) {
            $serialized = $service->serializeForApi($f, $appUrl, false);
            $serialized['submissions_count'] = (int) ($f->submissions_count ?? 0);
            return $serialized;
        })->values();

        return Response::success($response, [
            'items' => $items,
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'last_page' => (int) ceil($total / $perPage) ?: 1,
            ],
        ]);
    }

    /** GET /api/v1/forms/{identifier} → dettaglio completo per ID o UUID (scope: forms:read). */
    public function getForm(Request $request, Response7 $response, array $args): Response7
    {
        $form = $this->findForm((string) $args['identifier'], true);
        if ($form === null) {
            return Response::error($response, 'Form non trovato.', 404);
        }

        Auditor::instance()->setFormId($form->id);
        $data = (new FormDefinitionService())->serializeForApi($form, $this->appUrl($request), true);

        return Response::success($response, $data);
    }

    /**
     * POST /api/v1/forms → crea un form completo (scope: forms:write; forms:publish se status != draft).
     * Supporta l'header opzionale Idempotency-Key.
     */
    public function createForm(Request $request, Response7 $response): Response7
    {
        $body = $this->parsedJsonBody($request);
        if ($body === null) {
            return Response::error($response, 'Body JSON non valido o mancante.', 400);
        }

        /** @var ApiKey $apiKey */
        $apiKey = $request->getAttribute('api_key');

        // Gestione Idempotency-Key (evita duplicati se l'agente ripete la richiesta dopo un timeout).
        $idempotencyKey = trim($request->getHeaderLine('Idempotency-Key'));
        $requestHash = '';
        if ($idempotencyKey !== '') {
            if (mb_strlen($idempotencyKey) > 128) {
                return Response::validationError($response, [
                    'Idempotency-Key' => ['L\'header Idempotency-Key non può superare i 128 caratteri.'],
                ]);
            }
            $requestHash = hash('sha256', (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $existingIdem = ApiIdempotencyKey::where('api_key_id', $apiKey->id)
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($existingIdem !== null) {
                if (!hash_equals($existingIdem->request_hash, $requestHash)) {
                    return Response::error(
                        $response,
                        'Idempotency-Key già utilizzata con un payload diverso.',
                        409
                    );
                }
                if ($existingIdem->form_id !== null) {
                    $existingForm = Form::with('fields')->find($existingIdem->form_id);
                    if ($existingForm !== null) {
                        $data = (new FormDefinitionService())->serializeForApi($existingForm, $this->appUrl($request), true);
                        return Response::success($response, $data, 'Form già creato (risposta idempotente).', 200)
                            ->withHeader('Idempotent-Replayed', 'true');
                    }
                }
            }
        }

        $requestedStatus = is_string($body['status'] ?? null) ? $body['status'] : 'draft';
        if ($requestedStatus !== 'draft' && !$apiKey->hasScope('forms:publish')) {
            return Response::error(
                $response,
                "Permesso insufficiente: per creare un form con status '{$requestedStatus}' serve lo scope 'forms:publish' (oppure crea in 'draft').",
                403
            );
        }

        // Se il form nasce in un progetto, precompila i default del progetto
        // per i campi non esplicitamente specificati nel payload.
        if (isset($body['project_id']) && is_numeric($body['project_id']) && (int) $body['project_id'] > 0) {
            $project = Project::find((int) $body['project_id']);
            if ($project !== null) {
                $body = (new ProjectService())->applyDefaultsToNewFormPayload($body, $project);
            }
        }

        $service = new FormDefinitionService();
        $errors = $service->validateStrict($body);
        if ($errors !== []) {
            return Response::validationError($response, $errors);
        }

        $attrs = $service->extractFormAttributes($body, 'draft');
        $attrs['uuid'] = $service->generateUuid();

        $form = new Form($attrs);
        $form->save();

        Auditor::instance()->setFormId($form->id);
        $service->syncFields($form, is_array($body['fields'] ?? null) ? array_values($body['fields']) : []);

        if ($form->status === 'active') {
            Auditor::instance()->record('publish', 'form.published', [
                'form_id' => $form->id,
                'subject_type' => 'form',
                'subject_id' => (string) $form->id,
                'subject_label' => $form->name,
                'outcome' => 'ok',
                'properties' => ['from_status' => null, 'to_status' => 'active'],
            ]);
        }

        if ($idempotencyKey !== '') {
            ApiIdempotencyKey::updateOrCreate(
                ['api_key_id' => $apiKey->id, 'idempotency_key' => $idempotencyKey],
                ['request_hash' => $requestHash, 'form_id' => $form->id]
            );
        }

        $data = $service->serializeForApi($form->fresh('fields'), $this->appUrl($request), true);

        return Response::success($response, $data, 'Form creato.', 201);
    }

    /**
     * PATCH /api/v1/forms/{identifier} → aggiornamento parziale sicuro (scope: forms:write).
     * Richiede forms:publish se si cambia lo stato da/verso active o disabled.
     */
    public function patchForm(Request $request, Response7 $response, array $args): Response7
    {
        $form = $this->findForm((string) $args['identifier'], true);
        if ($form === null) {
            return Response::error($response, 'Form non trovato.', 404);
        }

        Auditor::instance()->setFormId($form->id);

        $patch = $this->parsedJsonBody($request);
        if ($patch === null) {
            return Response::error($response, 'Body JSON non valido o mancante.', 400);
        }

        /** @var ApiKey $apiKey */
        $apiKey = $request->getAttribute('api_key');

        if (array_key_exists('status', $patch) && $patch['status'] !== $form->status) {
            if ($patch['status'] !== 'draft' && !$apiKey->hasScope('forms:publish')) {
                return Response::error(
                    $response,
                    "Permesso insufficiente: per cambiare status in '{$patch['status']}' serve lo scope 'forms:publish'.",
                    403
                );
            }
            if ($form->status === 'active' && !$apiKey->hasScope('forms:publish')) {
                return Response::error(
                    $response,
                    "Permesso insufficiente: per modificare lo stato di un form già attivo serve lo scope 'forms:publish'.",
                    403
                );
            }
        }

        $service = new FormDefinitionService();
        $merged = $service->mergePatchPayload($form, $patch);
        $errors = $service->validateStrict($merged);
        if ($errors !== []) {
            return Response::validationError($response, $errors);
        }

        $previousStatus = (string) $form->status;
        $form->fill($service->extractFormAttributes($merged, $form->status));
        $form->save();

        if ($previousStatus !== $form->status && ($form->status === 'active' || $previousStatus === 'active')) {
            Auditor::instance()->record(
                'publish',
                $form->status === 'active' ? 'form.published' : 'form.unpublished',
                [
                    'form_id' => $form->id,
                    'subject_type' => 'form',
                    'subject_id' => (string) $form->id,
                    'subject_label' => $form->name,
                    'outcome' => 'ok',
                    'properties' => ['from_status' => $previousStatus, 'to_status' => $form->status],
                ]
            );
        }

        if (array_key_exists('fields', $patch)) {
            $service->syncFields($form, is_array($merged['fields'] ?? null) ? array_values($merged['fields']) : []);
        }

        $data = $service->serializeForApi($form->fresh('fields'), $this->appUrl($request), true);

        return Response::success($response, $data, 'Form aggiornato.');
    }

    /**
     * POST /api/v1/forms/{identifier}/duplicate → duplica un form in stato draft (scope: forms:write).
     */
    public function duplicateForm(Request $request, Response7 $response, array $args): Response7
    {
        $original = $this->findForm((string) $args['identifier'], true);
        if ($original === null) {
            return Response::error($response, 'Form non trovato.', 404);
        }

        Auditor::instance()->setFormId($original->id);

        $body = (array) ($request->getParsedBody() ?? []);
        $customName = isset($body['name']) && is_string($body['name']) ? trim($body['name']) : '';
        if ($customName !== '' && mb_strlen($customName) > 190) {
            return Response::validationError($response, ['name' => ['Il nome non può superare i 190 caratteri.']]);
        }

        $service = new FormDefinitionService();

        $copy = $original->replicate();
        $copy->uuid = $service->generateUuid();
        $copy->name = $customName !== '' ? $customName : ($original->name . ' (copia)');
        $copy->status = 'draft';
        $copy->save();

        foreach ($original->fields as $field) {
            $clone = $field->replicate();
            $clone->form_id = $copy->id;
            $clone->save();
        }

        foreach ($original->brevoAttributes as $attr) {
            $cloneAttr = $attr->replicate();
            $cloneAttr->form_id = $copy->id;
            $cloneAttr->save();
        }

        Auditor::instance()->record('action', 'form.duplicated', [
            'form_id' => $copy->id,
            'subject_type' => 'form',
            'subject_id' => (string) $copy->id,
            'subject_label' => $copy->name,
            'outcome' => 'ok',
            'properties' => [
                'source_form_id' => $original->id,
                'source_form_name' => $original->name,
            ],
        ]);

        $data = $service->serializeForApi($copy->fresh('fields'), $this->appUrl($request), true);

        return Response::success($response, $data, 'Form duplicato in bozza.', 201);
    }

    /**
     * POST /api/v1/forms/preview → dry-run: valida strict e rende l'HTML senza salvare (scope: forms:read).
     */
    public function previewForm(Request $request, Response7 $response): Response7
    {
        $body = $this->parsedJsonBody($request);
        if ($body === null) {
            return Response::error($response, 'Body JSON non valido o mancante.', 400);
        }

        // Se il form nasce in un progetto, precompila i default del progetto
        // per i campi non esplicitamente specificati nel payload.
        if (isset($body['project_id']) && is_numeric($body['project_id']) && (int) $body['project_id'] > 0) {
            $project = Project::find((int) $body['project_id']);
            if ($project !== null) {
                $body = (new ProjectService())->applyDefaultsToNewFormPayload($body, $project);
            }
        }

        $service = new FormDefinitionService();
        $errors = $service->validateStrict($body);
        if ($errors !== []) {
            return Response::validationError($response, $errors);
        }

        $form = $service->buildInMemoryForm($body);
        $html = (new FormRenderer())->render($form);

        return Response::success($response, [
            'valid' => true,
            'fields_count' => $form->fields->count(),
            'html' => $html,
        ]);
    }

    /** DELETE /api/v1/forms/{identifier} → elimina definitivamente il form (scope: forms:delete). */
    public function deleteForm(Request $request, Response7 $response, array $args): Response7
    {
        $form = $this->findForm((string) $args['identifier'], false);
        if ($form === null) {
            return Response::error($response, 'Form non trovato.', 404);
        }

        Auditor::instance()->setFormId($form->id);

        $id = $form->id;
        $uuid = $form->uuid;
        $form->delete();
        // Il CASCADE del DB rimuove i record submission_files, non i file su disco.
        (new FileStorage())->deleteFormFiles((int) $id);

        return Response::success($response, ['id' => $id, 'uuid' => $uuid], 'Form eliminato.');
    }

    /** GET /api/v1/forms/{identifier}/submissions → lista paginata (scope: submissions:read). */
    public function listSubmissions(Request $request, Response7 $response, array $args): Response7
    {
        $form = $this->findForm((string) $args['identifier'], true);
        if ($form === null) {
            return Response::error($response, 'Form non trovato.', 404);
        }

        Auditor::instance()->setFormId($form->id);
        $query = $request->getQueryParams();
        $page = max(1, (int) ($query['page'] ?? 1));
        $perPage = min(100, max(1, (int) ($query['per_page'] ?? 20)));

        $total = $form->submissions()->count();
        $items = $form->submissions()
            ->with('files')
            ->orderByDesc('id')
            ->forPage($page, $perPage)
            ->get()
            ->map(fn (Submission $s) => [
                'id' => $s->id,
                'payload' => $s->payload,
                'source_url' => $s->source_url,
                'ip' => $s->ip,
                'brevo_synced_at' => optional($s->brevo_synced_at)->toIso8601String(),
                'brevo_sync_error' => $s->brevo_sync_error,
                'notify_sent_at' => optional($s->notify_sent_at)->toIso8601String(),
                'notify_error' => $s->notify_error,
                'autoresponder_sent_at' => optional($s->autoresponder_sent_at)->toIso8601String(),
                'autoresponder_error' => $s->autoresponder_error,
                'files' => FileStorage::apiFiles($s),
                'created_at' => optional($s->created_at)->toIso8601String(),
            ])
            ->values();

        return Response::success($response, [
            'form' => ['id' => $form->id, 'uuid' => $form->uuid, 'name' => $form->name],
            'items' => $items,
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'last_page' => (int) ceil($total / $perPage) ?: 1,
            ],
        ]);
    }

    // --- Helper interni --------------------------------------------------

    /** Cerca un form per ID numerico oppure per UUID pubblico. */
    private function findForm(string $identifier, bool $withFields): ?Form
    {
        $identifier = trim($identifier);
        if ($identifier === '') {
            return null;
        }

        $query = $withFields ? Form::with('fields') : Form::query();

        if (ctype_digit($identifier)) {
            return $query->find((int) $identifier);
        }

        return $query->where('uuid', $identifier)->first();
    }

    /** @return array<string, mixed>|null */
    private function parsedJsonBody(Request $request): ?array
    {
        $parsed = $request->getParsedBody();
        if (is_array($parsed)) {
            return $parsed;
        }

        $raw = (string) $request->getBody();
        if (trim($raw) === '') {
            return null;
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : null;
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

        return $authority !== '' ? "{$scheme}://{$authority}" : 'http://localhost:8080';
    }
}
