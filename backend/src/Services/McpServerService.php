<?php

declare(strict_types=1);

namespace Ecf\Services;

use Ecf\Models\ApiKey;
use Ecf\Models\AuditLog;
use Ecf\Models\Form;
use Ecf\Models\Project;
use Ecf\Models\Submission;
use Illuminate\Database\Eloquent\Builder;

/**
 * Server MCP (Model Context Protocol) stateless su Streamable HTTP (JSON-RPC 2.0).
 *
 * Progettato per girare nativamente dentro PHP 8.1+ / Slim 4 su hosting gestito
 * (es. Aruba) sullo stesso dominio dell'app (`POST https://ecf.edysma.com/mcp`),
 * senza daemon aggiuntivi e riutilizzando gli scope granulari delle Chiavi API:
 * - `tools/list` e `resources/list` mostrano solo i tool/risorse consentiti dagli scope della chiave;
 * - `tools/call` e `resources/read` verificano nuovamente lo scope richiesto e riusano
 *   `FormDefinitionService`, `ApiSchemaService`, `FormRenderer` e `Auditor`.
 */
final class McpServerService
{
    public const SERVER_NAME = 'ecf-mcp';
    public const SERVER_VERSION = '1.0.0';
    public const SUPPORTED_PROTOCOL_VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05'];
    public const DEFAULT_PROTOCOL_VERSION = '2025-11-25';

    /**
     * Elabora un singolo messaggio JSON-RPC 2.0.
     * Ritorna `null` per le notifiche (messaggi senza `id`, cui corrisponde HTTP 202 vuoto).
     *
     * @param array<string, mixed> $message
     * @return array<string, mixed>|null
     */
    public function handleMessage(array $message, ApiKey $apiKey, string $appUrl): ?array
    {
        $hasId = array_key_exists('id', $message);
        $id = $message['id'] ?? null;
        $jsonrpc = $message['jsonrpc'] ?? null;
        $method = $message['method'] ?? null;

        if ($jsonrpc !== '2.0' || !is_string($method) || $method === '') {
            return $this->jsonRpcError($id, -32600, 'Richiesta JSON-RPC 2.0 non valida.');
        }

        $params = is_array($message['params'] ?? null) ? $message['params'] : [];

        // Notifiche client (es. notifications/initialized, notifications/cancelled): nessuna risposta JSON-RPC.
        if (!$hasId || str_starts_with($method, 'notifications/')) {
            return null;
        }

        try {
            return match ($method) {
                'initialize' => $this->jsonRpcResult($id, $this->handleInitialize($params)),
                'ping' => $this->jsonRpcResult($id, (object) []),
                'tools/list' => $this->jsonRpcResult($id, ['tools' => $this->listTools($apiKey)]),
                'tools/call' => $this->jsonRpcResult($id, $this->callTool($params, $apiKey, $appUrl)),
                'resources/list' => $this->jsonRpcResult($id, ['resources' => $this->listResources($apiKey)]),
                'resources/templates/list' => $this->jsonRpcResult($id, ['resourceTemplates' => []]),
                'resources/read' => $this->handleReadResource($id, $params, $apiKey, $appUrl),
                default => $this->jsonRpcError($id, -32601, "Metodo MCP non supportato: {$method}"),
            };
        } catch (\Throwable $e) {
            error_log('[ECF MCP] Errore interno in ' . $method . ': ' . $e->getMessage());
            return $this->jsonRpcError($id, -32603, 'Errore interno del server MCP.');
        }
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function handleInitialize(array $params): array
    {
        $requested = is_string($params['protocolVersion'] ?? null) ? $params['protocolVersion'] : '';
        $version = in_array($requested, self::SUPPORTED_PROTOCOL_VERSIONS, true)
            ? $requested
            : self::DEFAULT_PROTOCOL_VERSION;

        return [
            'protocolVersion' => $version,
            'capabilities' => [
                'tools' => ['listChanged' => false],
                'resources' => ['subscribe' => false, 'listChanged' => false],
            ],
            'serverInfo' => [
                'name' => self::SERVER_NAME,
                'title' => 'ECF — Edysma Centralized Forms',
                'version' => self::SERVER_VERSION,
            ],
            'instructions' => 'Server MCP di ECF (Edysma Centralized Forms). Chiama `get_schema` prima di creare o modificare un form per ottenere tipi di campo, icone, Google Fonts e token di tema validi.',
        ];
    }

    /**
     * Elenco dei tool MCP visibili per gli scope della Chiave API corrente.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listTools(ApiKey $apiKey): array
    {
        $out = [];
        foreach ($this->toolDefinitions() as $def) {
            if (!$apiKey->hasScope($def['scope'])) {
                continue;
            }
            $out[] = [
                'name' => $def['name'],
                'description' => $def['description'],
                'inputSchema' => $def['inputSchema'],
                'annotations' => $def['annotations'],
            ];
        }

        return $out;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listResources(ApiKey $apiKey): array
    {
        if (!$apiKey->hasScope('forms:read')) {
            return [];
        }

        return [
            [
                'uri' => 'ecf://schema',
                'name' => 'Schema dinamico ECF',
                'description' => 'Tipi di campo, regole di validazione, icone, Google Fonts, token di tema ed esempio di payload valido.',
                'mimeType' => 'application/json',
            ],
            [
                'uri' => 'ecf://forms',
                'name' => 'Elenco form ECF',
                'description' => 'Indice sintetico di tutti i form presenti in ECF (ID, UUID, progetto, nome, stato, conteggio submission).',
                'mimeType' => 'application/json',
            ],
            [
                'uri' => 'ecf://projects',
                'name' => 'Elenco progetti ECF',
                'description' => 'Indice dei progetti/clienti con default CORS, destinatari notifica e conteggio form.',
                'mimeType' => 'application/json',
            ],
        ];
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function handleReadResource(mixed $id, array $params, ApiKey $apiKey, string $appUrl): array
    {
        $uri = is_string($params['uri'] ?? null) ? trim($params['uri']) : '';
        if ($uri === '') {
            return $this->jsonRpcError($id, -32602, 'Parametro "uri" obbligatorio.');
        }
        if (!$apiKey->hasScope('forms:read')) {
            return $this->jsonRpcError($id, -32602, "Permesso insufficiente: serve lo scope 'forms:read'.");
        }

        if ($uri === 'ecf://schema') {
            $data = (new ApiSchemaService())->schema($appUrl);
            return $this->jsonRpcResult($id, [
                'contents' => [[
                    'uri' => 'ecf://schema',
                    'mimeType' => 'application/json',
                    'text' => (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT),
                ]],
            ]);
        }

        if ($uri === 'ecf://forms') {
            $forms = Form::withCount('submissions')->orderByDesc('id')->get()->map(fn (Form $f) => [
                'id' => $f->id,
                'project_id' => $f->project_id !== null ? (int) $f->project_id : null,
                'uuid' => $f->uuid,
                'name' => $f->name,
                'status' => $f->status,
                'submissions_count' => (int) ($f->submissions_count ?? 0),
            ])->values()->all();

            return $this->jsonRpcResult($id, [
                'contents' => [[
                    'uri' => 'ecf://forms',
                    'mimeType' => 'application/json',
                    'text' => (string) json_encode(['forms' => $forms], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT),
                ]],
            ]);
        }

        if ($uri === 'ecf://projects') {
            $projects = (new ProjectService())->listWithStats(null);

            return $this->jsonRpcResult($id, [
                'contents' => [[
                    'uri' => 'ecf://projects',
                    'mimeType' => 'application/json',
                    'text' => (string) json_encode(['projects' => $projects], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT),
                ]],
            ]);
        }

        return $this->jsonRpcError($id, -32602, "Risorsa MCP non trovata: {$uri}");
    }

    /**
     * Esegue il tool MCP richiesto verificando lo scope della Chiave API.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function callTool(array $params, ApiKey $apiKey, string $appUrl): array
    {
        $name = is_string($params['name'] ?? null) ? trim($params['name']) : '';
        $args = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];

        $def = null;
        foreach ($this->toolDefinitions() as $candidate) {
            if ($candidate['name'] === $name) {
                $def = $candidate;
                break;
            }
        }

        if ($def === null) {
            return $this->toolError("Tool MCP sconosciuto: '{$name}'.");
        }

        if (!$apiKey->hasScope($def['scope'])) {
            return $this->toolError("Permesso insufficiente: la chiave API non dispone dello scope '{$def['scope']}'.");
        }

        return match ($name) {
            'get_schema' => $this->toolSuccess((new ApiSchemaService())->schema($appUrl)),
            'list_projects' => $this->toolListProjects(),
            'create_project' => $this->toolCreateProject($args),
            'update_project' => $this->toolUpdateProject($args),
            'delete_project' => $this->toolDeleteProject($args),
            'list_forms' => $this->toolListForms($args, $appUrl),
            'get_form' => $this->toolGetForm($args, $appUrl),
            'create_form' => $this->toolCreateForm($args, $apiKey, $appUrl),
            'update_form' => $this->toolUpdateForm($args, $apiKey, $appUrl),
            'duplicate_form' => $this->toolDuplicateForm($args, $appUrl),
            'preview_form' => $this->toolPreviewForm($args),
            'delete_form' => $this->toolDeleteForm($args),
            'list_form_submissions' => $this->toolListFormSubmissions($args),
            'list_all_submissions' => $this->toolListAllSubmissions($args),
            'list_audit_logs' => $this->toolListAuditLogs($args),
            default => $this->toolError("Tool MCP non implementato: '{$name}'."),
        };
    }

    // --- Implementazione tool --------------------------------------------

    /** @return array<string, mixed> */
    private function toolListProjects(): array
    {
        return $this->toolSuccess(['items' => (new ProjectService())->listWithStats(null)]);
    }

    /** @param array<string, mixed> $args */
    private function toolCreateProject(array $args): array
    {
        $service = new ProjectService();
        $errors = $service->validate($args, false);
        if ($errors !== []) {
            return $this->toolError('Errore di validazione.', ['errors' => $errors]);
        }

        $project = new Project($service->extractAttributes($args, false));
        $project->save();

        return $this->toolSuccess($service->serialize($project, [
            'forms_count' => 0,
            'active_forms_count' => 0,
            'submissions_count' => 0,
        ]));
    }

    /** @param array<string, mixed> $args */
    private function toolUpdateProject(array $args): array
    {
        $id = isset($args['id']) && is_numeric($args['id']) ? (int) $args['id'] : 0;
        $project = $id > 0 ? Project::find($id) : null;
        if ($project === null) {
            return $this->toolError("Progetto non trovato: '{$id}'.");
        }

        $patch = $args;
        unset($patch['id']);

        $service = new ProjectService();
        $errors = $service->validate($patch, true);
        if ($errors !== []) {
            return $this->toolError('Errore di validazione.', ['errors' => $errors]);
        }

        $project->fill($service->extractAttributes($patch, true));
        $project->save();

        $forms = $project->forms()->withCount('submissions')->get(['id', 'status']);

        return $this->toolSuccess($service->serialize($project, [
            'forms_count' => $forms->count(),
            'active_forms_count' => $forms->where('status', 'active')->count(),
            'submissions_count' => (int) $forms->sum('submissions_count'),
        ]));
    }

    /** @param array<string, mixed> $args */
    private function toolDeleteProject(array $args): array
    {
        $id = isset($args['id']) && is_numeric($args['id']) ? (int) $args['id'] : 0;
        $project = $id > 0 ? Project::find($id) : null;
        if ($project === null) {
            return $this->toolError("Progetto non trovato: '{$id}'.");
        }

        $name = $project->name;
        $detached = (new ProjectService())->deleteAndDetachForms($project);

        return $this->toolSuccess([
            'deleted' => true,
            'id' => $id,
            'name' => $name,
            'detached_forms' => $detached,
        ]);
    }

    /** @param array<string, mixed> $args */
    private function toolListForms(array $args, string $appUrl): array
    {
        $page = max(1, (int) ($args['page'] ?? 1));
        $perPage = min(100, max(1, (int) ($args['per_page'] ?? 25)));
        $status = is_string($args['status'] ?? null) ? trim($args['status']) : '';
        $search = is_string($args['q'] ?? null) ? trim($args['q']) : '';
        $projectFilter = array_key_exists('project_id', $args) && $args['project_id'] !== null
            ? trim((string) $args['project_id'])
            : '';

        if ($status !== '' && !in_array($status, FormDefinitionService::STATUSES, true)) {
            return $this->toolError('Stato non valido. Valori ammessi: ' . implode(', ', FormDefinitionService::STATUSES));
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
            $builder->where(function (Builder $q) use ($like) {
                $q->where('name', 'like', $like)->orWhere('description', 'like', $like);
            });
        }

        $total = (clone $builder)->count();
        $service = new FormDefinitionService();
        $items = $builder->forPage($page, $perPage)->get()->map(function (Form $f) use ($service, $appUrl) {
            $serialized = $service->serializeForApi($f, $appUrl, false);
            $serialized['submissions_count'] = (int) ($f->submissions_count ?? 0);
            return $serialized;
        })->values()->all();

        return $this->toolSuccess([
            'items' => $items,
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'last_page' => (int) ceil($total / $perPage) ?: 1,
            ],
        ]);
    }

    /** @param array<string, mixed> $args */
    private function toolGetForm(array $args, string $appUrl): array
    {
        $identifier = trim((string) ($args['identifier'] ?? ''));
        $form = $this->findForm($identifier, true);
        if ($form === null) {
            return $this->toolError("Form non trovato: '{$identifier}'.");
        }

        Auditor::instance()->setFormId($form->id);

        return $this->toolSuccess((new FormDefinitionService())->serializeForApi($form, $appUrl, true));
    }

    /** @param array<string, mixed> $args */
    private function toolCreateForm(array $args, ApiKey $apiKey, string $appUrl): array
    {
        $requestedStatus = is_string($args['status'] ?? null) ? $args['status'] : 'draft';
        if ($requestedStatus !== 'draft' && !$apiKey->hasScope('forms:publish')) {
            return $this->toolError("Permesso insufficiente: per creare un form con status '{$requestedStatus}' serve lo scope 'forms:publish' (oppure crea in 'draft').");
        }

        if (isset($args['project_id']) && is_numeric($args['project_id']) && (int) $args['project_id'] > 0) {
            $project = Project::find((int) $args['project_id']);
            if ($project !== null) {
                $args = (new ProjectService())->applyDefaultsToNewFormPayload($args, $project);
            }
        }

        $service = new FormDefinitionService();
        $errors = $service->validateStrict($args);
        if ($errors !== []) {
            return $this->toolError('Errore di validazione.', ['errors' => $errors]);
        }

        $attrs = $service->extractFormAttributes($args, 'draft');
        $attrs['uuid'] = $service->generateUuid();

        $form = new Form($attrs);
        $form->save();

        Auditor::instance()->setFormId($form->id);
        $service->syncFields($form, is_array($args['fields'] ?? null) ? array_values($args['fields']) : []);

        if ($form->status === 'active') {
            Auditor::instance()->record('publish', 'form.published', [
                'form_id' => $form->id,
                'subject_type' => 'form',
                'subject_id' => $form->id,
                'subject_label' => $form->name,
                'outcome' => 'ok',
                'properties' => ['from_status' => null, 'to_status' => 'active'],
            ]);
        }

        return $this->toolSuccess($service->serializeForApi($form->fresh('fields'), $appUrl, true));
    }

    /** @param array<string, mixed> $args */
    private function toolUpdateForm(array $args, ApiKey $apiKey, string $appUrl): array
    {
        $identifier = trim((string) ($args['identifier'] ?? ''));
        $form = $this->findForm($identifier, true);
        if ($form === null) {
            return $this->toolError("Form non trovato: '{$identifier}'.");
        }

        Auditor::instance()->setFormId($form->id);

        $patch = $args;
        unset($patch['identifier']);

        if (array_key_exists('status', $patch) && $patch['status'] !== $form->status) {
            if ($patch['status'] !== 'draft' && !$apiKey->hasScope('forms:publish')) {
                return $this->toolError("Permesso insufficiente: per cambiare status in '{$patch['status']}' serve lo scope 'forms:publish'.");
            }
            if ($form->status === 'active' && !$apiKey->hasScope('forms:publish')) {
                return $this->toolError("Permesso insufficiente: per modificare lo stato di un form attivo serve lo scope 'forms:publish'.");
            }
        }

        $service = new FormDefinitionService();
        $merged = $service->mergePatchPayload($form, $patch);
        $errors = $service->validateStrict($merged);
        if ($errors !== []) {
            return $this->toolError('Errore di validazione.', ['errors' => $errors]);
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
                    'subject_id' => $form->id,
                    'subject_label' => $form->name,
                    'outcome' => 'ok',
                    'properties' => ['from_status' => $previousStatus, 'to_status' => $form->status],
                ]
            );
        }

        if (array_key_exists('fields', $patch)) {
            $service->syncFields($form, is_array($merged['fields'] ?? null) ? array_values($merged['fields']) : []);
        }

        return $this->toolSuccess($service->serializeForApi($form->fresh('fields'), $appUrl, true));
    }

    /** @param array<string, mixed> $args */
    private function toolDuplicateForm(array $args, string $appUrl): array
    {
        $identifier = trim((string) ($args['identifier'] ?? ''));
        $original = $this->findForm($identifier, true);
        if ($original === null) {
            return $this->toolError("Form non trovato: '{$identifier}'.");
        }

        Auditor::instance()->setFormId($original->id);
        $customName = is_string($args['name'] ?? null) ? trim($args['name']) : '';
        if ($customName !== '' && mb_strlen($customName) > 190) {
            return $this->toolError('Il nome non può superare i 190 caratteri.');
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
            'subject_id' => $copy->id,
            'subject_label' => $copy->name,
            'outcome' => 'ok',
            'properties' => ['source_form_id' => $original->id, 'source_form_name' => $original->name],
        ]);

        return $this->toolSuccess($service->serializeForApi($copy->fresh('fields'), $appUrl, true));
    }

    /** @param array<string, mixed> $args */
    private function toolPreviewForm(array $args): array
    {
        if (isset($args['project_id']) && is_numeric($args['project_id']) && (int) $args['project_id'] > 0) {
            $project = Project::find((int) $args['project_id']);
            if ($project !== null) {
                $args = (new ProjectService())->applyDefaultsToNewFormPayload($args, $project);
            }
        }

        $service = new FormDefinitionService();
        $errors = $service->validateStrict($args);
        if ($errors !== []) {
            return $this->toolError('Errore di validazione.', ['errors' => $errors]);
        }

        $form = $service->buildInMemoryForm($args);
        $html = (new FormRenderer())->render($form);

        return $this->toolSuccess([
            'valid' => true,
            'fields_count' => $form->fields->count(),
            'html' => $html,
        ]);
    }

    /** @param array<string, mixed> $args */
    private function toolDeleteForm(array $args): array
    {
        $identifier = trim((string) ($args['identifier'] ?? ''));
        $form = $this->findForm($identifier, false);
        if ($form === null) {
            return $this->toolError("Form non trovato: '{$identifier}'.");
        }

        Auditor::instance()->setFormId($form->id);
        $id = $form->id;
        $uuid = $form->uuid;
        $name = $form->name;
        $form->delete();
        // Il CASCADE del DB rimuove i record submission_files, non i file su disco.
        (new FileStorage())->deleteFormFiles((int) $id);

        return $this->toolSuccess(['deleted' => true, 'id' => $id, 'uuid' => $uuid, 'name' => $name]);
    }

    /** @param array<string, mixed> $args */
    private function toolListFormSubmissions(array $args): array
    {
        $identifier = trim((string) ($args['identifier'] ?? ''));
        $form = $this->findForm($identifier, false);
        if ($form === null) {
            return $this->toolError("Form non trovato: '{$identifier}'.");
        }

        Auditor::instance()->setFormId($form->id);
        $page = max(1, (int) ($args['page'] ?? 1));
        $perPage = min(100, max(1, (int) ($args['per_page'] ?? 20)));
        $origin = is_string($args['origin'] ?? null) ? trim($args['origin']) : '';

        $builder = $form->submissions();
        if ($origin === 'live') {
            $builder->where('is_imported', false);
        } elseif ($origin === 'imported') {
            $builder->where('is_imported', true);
        }

        $total = (clone $builder)->count();
        $items = $builder
            ->with('files')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->forPage($page, $perPage)
            ->get()
            ->map(fn (Submission $s) => $this->serializeSubmission($s))
            ->values()
            ->all();

        return $this->toolSuccess([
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

    /** @param array<string, mixed> $args */
    private function toolListAllSubmissions(array $args): array
    {
        $page = max(1, (int) ($args['page'] ?? 1));
        $perPage = min(100, max(1, (int) ($args['per_page'] ?? 25)));

        $builder = Submission::query();

        if (isset($args['form_id']) && is_numeric($args['form_id']) && (int) $args['form_id'] > 0) {
            $builder->where('form_id', (int) $args['form_id']);
        }
        $origin = is_string($args['origin'] ?? null) ? trim($args['origin']) : '';
        if ($origin === 'live') {
            $builder->where('is_imported', false);
        } elseif ($origin === 'imported') {
            $builder->where('is_imported', true);
        }
        $dateFrom = is_string($args['date_from'] ?? null) ? trim($args['date_from']) : '';
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
            $builder->where('created_at', '>=', $dateFrom . ' 00:00:00');
        }
        $dateTo = is_string($args['date_to'] ?? null) ? trim($args['date_to']) : '';
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
            $builder->where('created_at', '<=', $dateTo . ' 23:59:59');
        }
        $intStatus = is_string($args['integration_status'] ?? null) ? trim($args['integration_status']) : '';
        if ($intStatus === 'errors') {
            $builder->where(function (Builder $q) {
                $q->whereNotNull('brevo_sync_error')
                    ->orWhereNotNull('notify_error')
                    ->orWhereNotNull('autoresponder_error');
            });
        } elseif ($intStatus === 'ok') {
            $builder->whereNull('brevo_sync_error')
                ->whereNull('notify_error')
                ->whereNull('autoresponder_error');
        }
        $search = is_string($args['q'] ?? null) ? trim($args['q']) : '';
        if ($search !== '') {
            $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $search) . '%';
            $builder->where(function (Builder $q) use ($like) {
                $q->where('payload', 'like', $like)
                    ->orWhere('source_url', 'like', $like)
                    ->orWhere('ip', 'like', $like);
            });
        }

        $total = (clone $builder)->count();
        $items = $builder
            ->with('form:id,uuid,name')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->forPage($page, $perPage)
            ->get()
            ->map(function (Submission $s) {
                $row = $this->serializeSubmission($s);
                $row['form'] = $s->form ? ['id' => $s->form->id, 'uuid' => $s->form->uuid, 'name' => $s->form->name] : null;
                return $row;
            })
            ->values()
            ->all();

        return $this->toolSuccess([
            'items' => $items,
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'last_page' => (int) ceil($total / $perPage) ?: 1,
            ],
        ]);
    }

    /** @param array<string, mixed> $args */
    private function toolListAuditLogs(array $args): array
    {
        $page = max(1, (int) ($args['page'] ?? 1));
        $perPage = min(100, max(1, (int) ($args['per_page'] ?? 30)));

        $builder = AuditLog::query();
        if (isset($args['form_id']) && is_numeric($args['form_id']) && (int) $args['form_id'] > 0) {
            $builder->where('form_id', (int) $args['form_id']);
        }
        $category = is_string($args['category'] ?? null) ? trim($args['category']) : '';
        if ($category !== '' && array_key_exists($category, AuditCatalog::CATEGORIES)) {
            $builder->where('category', $category);
        }
        $outcome = is_string($args['outcome'] ?? null) ? trim($args['outcome']) : '';
        if ($outcome !== '' && array_key_exists($outcome, AuditCatalog::OUTCOMES)) {
            $builder->where('outcome', $outcome);
        }
        $channel = is_string($args['channel'] ?? null) ? trim($args['channel']) : '';
        if ($channel !== '' && array_key_exists($channel, AuditCatalog::CHANNELS)) {
            $builder->where('channel', $channel);
        }
        $user = is_string($args['user'] ?? null) ? trim($args['user']) : '';
        if ($user !== '') {
            $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $user) . '%';
            $builder->where(function (Builder $q) use ($like) {
                $q->where('user_name', 'like', $like)->orWhere('user_email', 'like', $like);
            });
        }
        $ip = is_string($args['ip'] ?? null) ? trim($args['ip']) : '';
        if ($ip !== '') {
            $builder->where('ip', $ip);
        }
        $requestId = is_string($args['request_id'] ?? null) ? trim($args['request_id']) : '';
        if ($requestId !== '') {
            $builder->where('request_id', $requestId);
        }
        $dateFrom = is_string($args['date_from'] ?? null) ? trim($args['date_from']) : '';
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
            $builder->where('created_at', '>=', $dateFrom . ' 00:00:00.000');
        }
        $dateTo = is_string($args['date_to'] ?? null) ? trim($args['date_to']) : '';
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
            $builder->where('created_at', '<=', $dateTo . ' 23:59:59.999');
        }

        $total = (clone $builder)->count();
        $rows = $builder
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->forPage($page, $perPage)
            ->get();

        $formNames = Form::pluck('name', 'id')->all();
        $items = $rows->map(fn (AuditLog $r) => [
            'id' => $r->id,
            'created_at' => $r->created_at,
            'request_id' => $r->request_id,
            'channel' => $r->channel,
            'category' => $r->category,
            'category_label' => AuditCatalog::categoryLabel($r->category),
            'action' => $r->action,
            'action_label' => AuditCatalog::actionLabel($r->action),
            'outcome' => $r->outcome,
            'outcome_label' => AuditCatalog::outcomeLabel($r->outcome),
            'user_name' => $r->user_name,
            'user_email' => $r->user_email,
            'user_role' => $r->user_role,
            'form_id' => $r->form_id,
            'form_name' => $r->form_id !== null ? ($formNames[$r->form_id] ?? "Form #{$r->form_id}") : null,
            'subject_type' => $r->subject_type,
            'subject_id' => $r->subject_id,
            'subject_label' => $r->subject_label,
            'method' => $r->method,
            'url' => $r->url,
            'status' => $r->status,
            'duration_ms' => $r->duration_ms,
            'ip' => $r->ip,
            'properties' => $r->properties,
        ])->values()->all();

        return $this->toolSuccess([
            'items' => $items,
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'last_page' => (int) ceil($total / $perPage) ?: 1,
            ],
        ]);
    }

    // --- Catalogo definizioni tool MCP -----------------------------------

    /** @return array<int, array<string, mixed>> */
    private function toolDefinitions(): array
    {
        $readOnly = ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false];
        $writeSafe = ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => false];
        $destructive = ['readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => false, 'openWorldHint' => false];

        return [
            [
                'name' => 'get_schema',
                'scope' => 'forms:read',
                'description' => 'Restituisce lo schema dinamico di ECF: tipi di campo supportati, regole validation, nomi icone, Google Fonts, token di tema ed esempio di payload valido. Chiamalo prima di create_form o update_form.',
                'inputSchema' => ['type' => 'object', 'properties' => (object) [], 'additionalProperties' => false],
                'annotations' => $readOnly,
            ],
            [
                'name' => 'list_projects',
                'scope' => 'forms:read',
                'description' => 'Elenca i progetti/clienti configurati in ECF con i loro default (domini CORS e destinatari notifica) e il conteggio dei form.',
                'inputSchema' => ['type' => 'object', 'properties' => (object) [], 'additionalProperties' => false],
                'annotations' => $readOnly,
            ],
            [
                'name' => 'create_project',
                'scope' => 'forms:write',
                'description' => 'Crea un nuovo progetto (cliente/sito) con eventuali default per domini CORS e destinatari email di notifica.',
                'inputSchema' => [
                    'type' => 'object',
                    'required' => ['name'],
                    'properties' => [
                        'name' => ['type' => 'string', 'description' => 'Nome del progetto/cliente.'],
                        'description' => ['type' => ['string', 'null'], 'description' => 'Note interne opzionali.'],
                        'default_allowed_origins' => ['type' => ['array', 'null'], 'items' => ['type' => 'string'], 'description' => 'Origini CORS di default (es. ["https://www.cliente.it"]).'],
                        'default_notify_recipients' => ['type' => ['array', 'null'], 'items' => ['type' => 'string'], 'description' => 'Destinatari email di default per le notifiche.'],
                        'default_notify_cc' => ['type' => ['array', 'null'], 'items' => ['type' => 'string'], 'description' => 'Destinatari CC di default per le notifiche.'],
                        'default_notify_bcc' => ['type' => ['array', 'null'], 'items' => ['type' => 'string'], 'description' => 'Destinatari BCC di default per le notifiche.'],
                        'default_notify_from_name' => ['type' => ['string', 'null'], 'description' => 'Nome mittente di default per le notifiche.'],
                        'default_notify_from_email' => ['type' => ['string', 'null'], 'description' => 'Indirizzo mittente di default per le notifiche (autorizzato SMTP).'],
                        'default_autoresponder_from_name' => ['type' => ['string', 'null'], 'description' => 'Nome mittente di default per l\'autoresponder.'],
                        'default_autoresponder_from_email' => ['type' => ['string', 'null'], 'description' => 'Indirizzo mittente di default per l\'autoresponder (autorizzato SMTP).'],
                        'default_autoresponder_reply_to' => ['type' => ['string', 'null'], 'description' => 'Indirizzo Reply-To di default per l\'autoresponder.'],
                    ],
                ],
                'annotations' => $writeSafe,
            ],
            [
                'name' => 'update_project',
                'scope' => 'forms:write',
                'description' => 'Modifica nome, descrizione o default di un progetto esistente.',
                'inputSchema' => [
                    'type' => 'object',
                    'required' => ['id'],
                    'properties' => [
                        'id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'ID del progetto.'],
                        'name' => ['type' => 'string'],
                        'description' => ['type' => ['string', 'null']],
                        'default_allowed_origins' => ['type' => ['array', 'null'], 'items' => ['type' => 'string']],
                        'default_notify_recipients' => ['type' => ['array', 'null'], 'items' => ['type' => 'string']],
                        'default_notify_cc' => ['type' => ['array', 'null'], 'items' => ['type' => 'string']],
                        'default_notify_bcc' => ['type' => ['array', 'null'], 'items' => ['type' => 'string']],
                        'default_notify_from_name' => ['type' => ['string', 'null']],
                        'default_notify_from_email' => ['type' => ['string', 'null']],
                        'default_autoresponder_from_name' => ['type' => ['string', 'null']],
                        'default_autoresponder_from_email' => ['type' => ['string', 'null']],
                        'default_autoresponder_reply_to' => ['type' => ['string', 'null']],
                    ],
                ],
                'annotations' => $writeSafe,
            ],
            [
                'name' => 'delete_project',
                'scope' => 'forms:delete',
                'description' => 'Elimina un progetto senza eliminare i suoi form (i form collegati passano a "Senza progetto").',
                'inputSchema' => [
                    'type' => 'object',
                    'required' => ['id'],
                    'properties' => [
                        'id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'ID del progetto da eliminare.'],
                    ],
                ],
                'annotations' => $destructive,
            ],
            [
                'name' => 'list_forms',
                'scope' => 'forms:read',
                'description' => 'Elenca i form ECF con paginazione, conteggio submission e filtri per stato, progetto o ricerca testuale.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'status' => ['type' => 'string', 'enum' => FormDefinitionService::STATUSES, 'description' => 'Filtra per stato (draft, active, disabled).'],
                        'project_id' => ['type' => ['integer', 'string'], 'description' => 'Filtra per ID progetto oppure "none" per i form senza progetto.'],
                        'q' => ['type' => 'string', 'description' => 'Ricerca su nome o descrizione.'],
                        'page' => ['type' => 'integer', 'minimum' => 1, 'default' => 1],
                        'per_page' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 25],
                    ],
                ],
                'annotations' => $readOnly,
            ],
            [
                'name' => 'get_form',
                'scope' => 'forms:read',
                'description' => 'Restituisce il dettaglio completo di un form (inclusi fields[], stile, snippet embed e configurazione email/anti-spam; segreti mascherati).',
                'inputSchema' => [
                    'type' => 'object',
                    'required' => ['identifier'],
                    'properties' => [
                        'identifier' => ['type' => 'string', 'description' => 'ID numerico oppure UUID pubblico del form.'],
                    ],
                ],
                'annotations' => $readOnly,
            ],
            [
                'name' => 'create_form',
                'scope' => 'forms:write',
                'description' => 'Crea un nuovo form completo con validazione strict. Di default nasce in draft; per status=active serve anche lo scope forms:publish.',
                'inputSchema' => [
                    'type' => 'object',
                    'required' => ['name'],
                    'properties' => [
                        'project_id' => ['type' => ['integer', 'null'], 'description' => 'ID progetto opzionale: precompila allowed_origins e notify_recipients dai default del progetto se non specificati.'],
                        'name' => ['type' => 'string', 'description' => 'Nome del form.'],
                        'description' => ['type' => ['string', 'null']],
                        'status' => ['type' => 'string', 'enum' => FormDefinitionService::STATUSES, 'default' => 'draft'],
                        'success_message' => ['type' => ['string', 'null']],
                        'redirect_url' => ['type' => ['string', 'null']],
                        'allowed_origins' => ['type' => ['array', 'null'], 'items' => ['type' => 'string']],
                        'style' => ['type' => ['object', 'null']],
                        'notify_enabled' => ['type' => 'boolean'],
                        'notify_recipients' => ['type' => ['array', 'null'], 'items' => ['type' => 'string']],
                        'notify_cc' => ['type' => ['array', 'null'], 'items' => ['type' => 'string']],
                        'notify_bcc' => ['type' => ['array', 'null'], 'items' => ['type' => 'string']],
                        'notify_from_name' => ['type' => ['string', 'null']],
                        'notify_from_email' => ['type' => ['string', 'null']],
                        'notify_subject' => ['type' => ['string', 'null']],
                        'notify_reply_to_field' => ['type' => ['string', 'null']],
                        'notify_body' => ['type' => ['string', 'null']],
                        'autoresponder_enabled' => ['type' => 'boolean'],
                        'autoresponder_email_field' => ['type' => ['string', 'null']],
                        'autoresponder_from_name' => ['type' => ['string', 'null']],
                        'autoresponder_from_email' => ['type' => ['string', 'null']],
                        'autoresponder_reply_to' => ['type' => ['string', 'null']],
                        'autoresponder_subject' => ['type' => ['string', 'null']],
                        'autoresponder_body' => ['type' => ['string', 'null']],
                        'spam_alert_enabled' => ['type' => 'boolean'],
                        'spam_alert_threshold' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1000],
                        'spam_alert_window_minutes' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1440],
                        'spam_alert_cooldown_minutes' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1440],
                        'spam_alert_recipients' => ['type' => ['array', 'null'], 'items' => ['type' => 'string']],
                        'file_retention_months' => ['type' => ['integer', 'null'], 'minimum' => 1, 'maximum' => 120, 'description' => 'Mesi di conservazione dei file caricati (null = nessuna scadenza).'],
                        'fields' => ['type' => 'array', 'items' => ['type' => 'object'], 'description' => 'Elenco campi ordinati del form. Tipi e regole validation (incluso type=file con max_files/accept) in get_schema.'],
                    ],
                ],
                'annotations' => $writeSafe,
            ],
            [
                'name' => 'update_form',
                'scope' => 'forms:write',
                'description' => 'Aggiornamento parziale (PATCH) di un form per ID o UUID: preserva campi, segreti e token di stile non inviati. Per cambiare status da/verso active serve forms:publish.',
                'inputSchema' => [
                    'type' => 'object',
                    'required' => ['identifier'],
                    'properties' => [
                        'identifier' => ['type' => 'string', 'description' => 'ID numerico oppure UUID pubblico del form.'],
                        'project_id' => ['type' => ['integer', 'null'], 'description' => 'ID progetto (o null per rimuoverlo dal progetto).'],
                        'name' => ['type' => 'string'],
                        'description' => ['type' => ['string', 'null']],
                        'status' => ['type' => 'string', 'enum' => FormDefinitionService::STATUSES],
                        'success_message' => ['type' => ['string', 'null']],
                        'redirect_url' => ['type' => ['string', 'null']],
                        'allowed_origins' => ['type' => ['array', 'null'], 'items' => ['type' => 'string']],
                        'style' => ['type' => ['object', 'null']],
                        'notify_enabled' => ['type' => 'boolean'],
                        'notify_recipients' => ['type' => ['array', 'null'], 'items' => ['type' => 'string']],
                        'notify_cc' => ['type' => ['array', 'null'], 'items' => ['type' => 'string']],
                        'notify_bcc' => ['type' => ['array', 'null'], 'items' => ['type' => 'string']],
                        'notify_from_name' => ['type' => ['string', 'null']],
                        'notify_from_email' => ['type' => ['string', 'null']],
                        'notify_subject' => ['type' => ['string', 'null']],
                        'notify_reply_to_field' => ['type' => ['string', 'null']],
                        'notify_body' => ['type' => ['string', 'null']],
                        'autoresponder_enabled' => ['type' => 'boolean'],
                        'autoresponder_email_field' => ['type' => ['string', 'null']],
                        'autoresponder_from_name' => ['type' => ['string', 'null']],
                        'autoresponder_from_email' => ['type' => ['string', 'null']],
                        'autoresponder_reply_to' => ['type' => ['string', 'null']],
                        'autoresponder_subject' => ['type' => ['string', 'null']],
                        'autoresponder_body' => ['type' => ['string', 'null']],
                        'spam_alert_enabled' => ['type' => 'boolean'],
                        'spam_alert_threshold' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1000],
                        'spam_alert_window_minutes' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1440],
                        'spam_alert_cooldown_minutes' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1440],
                        'spam_alert_recipients' => ['type' => ['array', 'null'], 'items' => ['type' => 'string']],
                        'file_retention_months' => ['type' => ['integer', 'null'], 'minimum' => 1, 'maximum' => 120, 'description' => 'Mesi di conservazione dei file caricati (null = nessuna scadenza).'],
                        'fields' => ['type' => 'array', 'items' => ['type' => 'object']],
                    ],
                ],
                'annotations' => $writeSafe,
            ],
            [
                'name' => 'duplicate_form',
                'scope' => 'forms:write',
                'description' => 'Duplica un form esistente (inclusi i suoi campi) creandone una copia in stato draft con nuovo UUID.',
                'inputSchema' => [
                    'type' => 'object',
                    'required' => ['identifier'],
                    'properties' => [
                        'identifier' => ['type' => 'string', 'description' => 'ID numerico o UUID del form da duplicare.'],
                        'name' => ['type' => 'string', 'description' => 'Nome opzionale della copia.'],
                    ],
                ],
                'annotations' => $writeSafe,
            ],
            [
                'name' => 'preview_form',
                'scope' => 'forms:read',
                'description' => 'Valida strict un payload form senza salvarlo su DB e restituisce il fragment HTML renderizzato da FormRenderer.',
                'inputSchema' => [
                    'type' => 'object',
                    'required' => ['name'],
                    'properties' => [
                        'name' => ['type' => 'string'],
                        'description' => ['type' => ['string', 'null']],
                        'style' => ['type' => ['object', 'null']],
                        'fields' => ['type' => 'array', 'items' => ['type' => 'object']],
                    ],
                ],
                'annotations' => $readOnly,
            ],
            [
                'name' => 'delete_form',
                'scope' => 'forms:delete',
                'description' => 'Elimina definitivamente un form e le relative submission (azione distruttiva, richiede scope forms:delete).',
                'inputSchema' => [
                    'type' => 'object',
                    'required' => ['identifier'],
                    'properties' => [
                        'identifier' => ['type' => 'string', 'description' => 'ID numerico o UUID del form da eliminare.'],
                    ],
                ],
                'annotations' => $destructive,
            ],
            [
                'name' => 'list_form_submissions',
                'scope' => 'submissions:read',
                'description' => 'Elenca le submission di un singolo form (ID o UUID), con filtro per origine dati (live = nuovi ECF, imported = storico importato).',
                'inputSchema' => [
                    'type' => 'object',
                    'required' => ['identifier'],
                    'properties' => [
                        'identifier' => ['type' => 'string', 'description' => 'ID numerico o UUID del form.'],
                        'origin' => ['type' => 'string', 'enum' => ['live', 'imported'], 'description' => 'Filtra per origine dati (omesso = tutte).'],
                        'page' => ['type' => 'integer', 'minimum' => 1, 'default' => 1],
                        'per_page' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 20],
                    ],
                ],
                'annotations' => $readOnly,
            ],
            [
                'name' => 'list_all_submissions',
                'scope' => 'submissions:read',
                'description' => 'Elenca le submission trasversali a tutti i form, filtrabili per form_id, testo, origine (live/imported), periodo ed esito integrazioni.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'form_id' => ['type' => 'integer', 'minimum' => 1],
                        'q' => ['type' => 'string', 'description' => 'Ricerca su payload, source_url o IP.'],
                        'origin' => ['type' => 'string', 'enum' => ['live', 'imported']],
                        'integration_status' => ['type' => 'string', 'enum' => ['ok', 'errors']],
                        'date_from' => ['type' => 'string', 'description' => 'Data inizio YYYY-MM-DD.'],
                        'date_to' => ['type' => 'string', 'description' => 'Data fine YYYY-MM-DD.'],
                        'page' => ['type' => 'integer', 'minimum' => 1, 'default' => 1],
                        'per_page' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 25],
                    ],
                ],
                'annotations' => $readOnly,
            ],
            [
                'name' => 'list_audit_logs',
                'scope' => 'audit:read',
                'description' => 'Consulta il Registro attività interno e i log anti-spam (es. category="security" per i tentativi honeypot bloccati). Richiede scope audit:read.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'form_id' => ['type' => 'integer', 'minimum' => 1],
                        'category' => ['type' => 'string', 'enum' => array_keys(AuditCatalog::CATEGORIES)],
                        'outcome' => ['type' => 'string', 'enum' => array_keys(AuditCatalog::OUTCOMES)],
                        'channel' => ['type' => 'string', 'enum' => array_keys(AuditCatalog::CHANNELS)],
                        'user' => ['type' => 'string', 'description' => 'Filtro su nome o email utente.'],
                        'ip' => ['type' => 'string'],
                        'request_id' => ['type' => 'string'],
                        'date_from' => ['type' => 'string', 'description' => 'Data inizio YYYY-MM-DD.'],
                        'date_to' => ['type' => 'string', 'description' => 'Data fine YYYY-MM-DD.'],
                        'page' => ['type' => 'integer', 'minimum' => 1, 'default' => 1],
                        'per_page' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 30],
                    ],
                ],
                'annotations' => $readOnly,
            ],
        ];
    }

    // --- Helper interni --------------------------------------------------

    private function findForm(string $identifier, bool $withFields): ?Form
    {
        if ($identifier === '') {
            return null;
        }
        $query = $withFields ? Form::with('fields') : Form::query();

        return ctype_digit($identifier)
            ? $query->find((int) $identifier)
            : $query->where('uuid', $identifier)->first();
    }

    /** @return array<string, mixed> */
    private function serializeSubmission(Submission $s): array
    {
        return [
            'id' => $s->id,
            'form_id' => $s->form_id,
            'is_imported' => (bool) $s->is_imported,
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
        ];
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function toolSuccess(array $data): array
    {
        return [
            'content' => [[
                'type' => 'text',
                'text' => (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT),
            ]],
            'structuredContent' => $data,
            'isError' => false,
        ];
    }

    /**
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private function toolError(string $message, array $extra = []): array
    {
        $payload = array_merge(['error' => $message], $extra);

        return [
            'content' => [[
                'type' => 'text',
                'text' => (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT),
            ]],
            'isError' => true,
        ];
    }

    /** @return array<string, mixed> */
    private function jsonRpcResult(mixed $id, mixed $result): array
    {
        return [
            'jsonrpc' => '2.0',
            'id' => $id,
            'result' => $result,
        ];
    }

    /** @return array<string, mixed> */
    private function jsonRpcError(mixed $id, int $code, string $message): array
    {
        return [
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => [
                'code' => $code,
                'message' => $message,
            ],
        ];
    }
}
