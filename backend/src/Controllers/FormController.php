<?php

declare(strict_types=1);

namespace Ecf\Controllers;

use Ecf\Models\Form;
use Ecf\Models\FormField;
use Ecf\Models\Project;
use Ecf\Models\User;
use Ecf\Services\Auditor;
use Ecf\Services\FileStorage;
use Ecf\Services\FormDefinitionService;
use Ecf\Services\FormRenderer;
use Ecf\Services\ProjectService;
use Ecf\Support\FieldIcons;
use Ecf\Support\GoogleFonts;
use Ecf\Support\Response;
use Illuminate\Database\Capsule\Manager as DB;
use Illuminate\Database\Eloquent\Collection;
use Psr\Http\Message\ResponseInterface as Response7;
use Psr\Http\Message\ServerRequestInterface as Request;

final class FormController
{
    private const FIELD_TYPES = FormDefinitionService::FIELD_TYPES;
    private const STATUSES = FormDefinitionService::STATUSES;

    /** GET /api/forms → lista con conteggio submission. */
    public function index(Request $request, Response7 $response): Response7
    {
        /** @var \Ecf\Models\User|null $user */
        $user = $request->getAttribute('user');
        $allowed = $user?->restrictedFormIds();

        $query = $request->getQueryParams();
        $projectFilter = isset($query['project_id']) ? trim((string) $query['project_id']) : '';

        $projectNames = [];
        try {
            $projectNames = Project::pluck('name', 'id')->all();
        } catch (\Illuminate\Database\QueryException) {
            // Schema di test isolato privo di tabella `projects`.
        }

        $forms = Form::withCount('submissions')
            // Viewer/Editor con form/progetti assegnati vedono solo quelli.
            ->when($allowed !== null, fn ($q) => $q->whereIn('id', $allowed !== [] ? $allowed : [-1]))
            ->when($projectFilter === 'none', fn ($q) => $q->whereNull('project_id'))
            ->when($projectFilter !== '' && ctype_digit($projectFilter) && (int) $projectFilter > 0, fn ($q) => $q->where('project_id', (int) $projectFilter))
            ->orderByDesc('id')
            ->get()
            ->map(function (Form $f) use ($projectNames): array {
                $pid = $f->project_id !== null ? (int) $f->project_id : null;

                return [
                    'id' => $f->id,
                    'project_id' => $pid,
                    'project_name' => $pid !== null ? ($projectNames[$pid] ?? null) : null,
                    'uuid' => $f->uuid,
                    'name' => $f->name,
                    'status' => $f->status,
                    'allowed_origins' => $f->allowed_origins,
                    'notify_active' => $f->notifyActive(),
                    'brevo_active' => $f->brevoActive(),
                    'warnings' => $f->operationalWarnings(),
                    'submissions_count' => $f->submissions_count,
                    'created_at' => optional($f->created_at)->toDateTimeString(),
                ];
            });

        return Response::success($response, $forms);
    }

    /** GET /api/forms/{id} → dettaglio + fields[]. */
    public function show(Request $request, Response7 $response, array $args): Response7
    {
        $form = Form::with('fields')->find((int) $args['id']);

        if ($form === null) {
            return Response::error($response, 'Form non trovato.', 404);
        }

        $includeSecrets = $this->canViewSecrets($request);

        return Response::success($response, $this->serialize($form, $includeSecrets));
    }

    /** POST /api/forms → crea form + fields. */
    public function store(Request $request, Response7 $response): Response7
    {
        $body = (array) ($request->getParsedBody() ?? []);
        $canPublish = $this->canPublish($request);
        $canViewSecrets = $this->canViewSecrets($request);

        $requestedStatus = (string) ($body['status'] ?? 'draft');
        if (!$canPublish && $requestedStatus !== 'draft') {
            return Response::error(
                $response,
                'Solo Admin e Super Admin possono pubblicare o disattivare un form. Salvalo come Bozza.',
                403
            );
        }

        if (!$canViewSecrets) {
            $body['recaptcha_enabled'] = false;
            $body['recaptcha_site_key'] = null;
            $body['recaptcha_secret_key'] = null;
            $body['brevo_enabled'] = false;
            $body['brevo_api_key'] = null;
            $body['brevo_list_id'] = null;
            $body['brevo_field_mapping'] = null;
        }

        $projectId = $this->nullableInt($body['project_id'] ?? null);
        if ($projectId !== null) {
            $project = Project::find($projectId);
            if ($project !== null) {
                $body = (new ProjectService())->applyDefaultsToNewFormPayload($body, $project);
            }
        }

        $errors = $this->validateFormBody($body);
        if ($errors !== []) {
            return Response::validationError($response, $errors);
        }

        $form = new Form([
            'project_id' => $projectId,
            'uuid' => $this->uuid(),
            'name' => trim((string) $body['name']),
            'description' => $this->nullableStr($body['description'] ?? null),
            'success_message' => $this->nullableStr($body['success_message'] ?? null),
            'redirect_url' => $this->normalizeUrl($body['redirect_url'] ?? null),
            'allowed_origins' => $this->normalizeOrigins($body['allowed_origins'] ?? null),
            'style' => $this->normalizeStyle($body['style'] ?? null),
            'recaptcha_enabled' => !empty($body['recaptcha_enabled']),
            'recaptcha_site_key' => $this->nullableStr($body['recaptcha_site_key'] ?? null),
            'recaptcha_secret_key' => $this->nullableStr($body['recaptcha_secret_key'] ?? null),
            'brevo_enabled' => !empty($body['brevo_enabled']),
            'brevo_api_key' => $this->nullableStr($body['brevo_api_key'] ?? null),
            'brevo_list_id' => $this->nullableInt($body['brevo_list_id'] ?? null),
            'brevo_field_mapping' => $this->normalizeBrevoMapping($body['brevo_field_mapping'] ?? null, (array) ($body['fields'] ?? [])),
            'notify_enabled' => !empty($body['notify_enabled']),
            'notify_recipients' => $this->normalizeEmailList($body['notify_recipients'] ?? null),
            'notify_cc' => $this->normalizeEmailList($body['notify_cc'] ?? null),
            'notify_bcc' => $this->normalizeEmailList($body['notify_bcc'] ?? null),
            'notify_from_name' => $this->normalizeHeaderName($body['notify_from_name'] ?? null),
            'notify_from_email' => $this->normalizeSingleEmail($body['notify_from_email'] ?? null),
            'notify_subject' => $this->nullableStr($body['notify_subject'] ?? null),
            'notify_reply_to_field' => $this->normalizeEmailFieldKey($body['notify_reply_to_field'] ?? null, (array) ($body['fields'] ?? [])),
            'notify_body' => $this->nullableStr($body['notify_body'] ?? null),
            'autoresponder_enabled' => !empty($body['autoresponder_enabled']),
            'autoresponder_email_field' => $this->normalizeEmailFieldKey($body['autoresponder_email_field'] ?? null, (array) ($body['fields'] ?? [])),
            'autoresponder_from_name' => $this->normalizeHeaderName($body['autoresponder_from_name'] ?? null),
            'autoresponder_from_email' => $this->normalizeSingleEmail($body['autoresponder_from_email'] ?? null),
            'autoresponder_reply_to' => $this->normalizeSingleEmail($body['autoresponder_reply_to'] ?? null),
            'autoresponder_subject' => $this->nullableStr($body['autoresponder_subject'] ?? null),
            'autoresponder_body' => $this->nullableStr($body['autoresponder_body'] ?? null),
            'spam_alert_enabled' => array_key_exists('spam_alert_enabled', $body) ? !empty($body['spam_alert_enabled']) : Form::SPAM_ALERT_DEFAULT_ENABLED,
            'spam_alert_threshold' => $this->boundedInt($body['spam_alert_threshold'] ?? null, 1, 1000, Form::SPAM_ALERT_DEFAULT_THRESHOLD),
            'spam_alert_window_minutes' => $this->boundedInt($body['spam_alert_window_minutes'] ?? null, 1, 1440, Form::SPAM_ALERT_DEFAULT_WINDOW_MINUTES),
            'spam_alert_cooldown_minutes' => $this->boundedInt($body['spam_alert_cooldown_minutes'] ?? null, 1, 1440, Form::SPAM_ALERT_DEFAULT_COOLDOWN_MINUTES),
            'spam_alert_recipients' => $this->normalizeEmailList($body['spam_alert_recipients'] ?? null),
            'file_retention_months' => FormDefinitionService::normalizeRetentionMonths($body['file_retention_months'] ?? null),
            'status' => $body['status'] ?? 'draft',
        ]);
        $form->save();

        Auditor::instance()->setFormId($form->id);
        if ($form->status === 'active') {
            Auditor::instance()->record('publish', 'form.published', [
                'form_id' => $form->id,
                'subject_type' => 'form',
                'subject_id' => $form->id,
                'subject_label' => $form->auditLabel(),
                'outcome' => 'ok',
            ]);
        }

        $this->syncFields($form, (array) ($body['fields'] ?? []));

        return Response::success($response, $this->serialize($form->fresh('fields'), $canViewSecrets), 'Form creato.', 201);
    }

    /** PUT /api/forms/{id} → aggiorna form e sincronizza i fields. */
    public function update(Request $request, Response7 $response, array $args): Response7
    {
        $form = Form::find((int) $args['id']);
        if ($form === null) {
            return Response::error($response, 'Form non trovato.', 404);
        }

        $body = (array) ($request->getParsedBody() ?? []);
        $canPublish = $this->canPublish($request);
        $canViewSecrets = $this->canViewSecrets($request);

        $requestedStatus = (string) ($body['status'] ?? $form->status);
        if (!$canPublish && $requestedStatus !== $form->status) {
            return Response::error(
                $response,
                'Solo Admin e Super Admin possono cambiare lo stato di pubblicazione del form.',
                403
            );
        }

        // Un Editor non vede i segreti (reCAPTCHA secret / Brevo API key): preserviamo
        // i valori già salvati su DB così una modifica ai campi non azzera le integrazioni.
        if (!$canViewSecrets) {
            $body['recaptcha_enabled'] = $form->recaptcha_enabled;
            $body['recaptcha_site_key'] = $form->recaptcha_site_key;
            $body['recaptcha_secret_key'] = $form->recaptcha_secret_key;
            $body['brevo_enabled'] = $form->brevo_enabled;
            $body['brevo_api_key'] = $form->brevo_api_key;
            $body['brevo_list_id'] = $form->brevo_list_id;
            $body['brevo_field_mapping'] = $form->brevo_field_mapping;
        }

        $errors = $this->validateFormBody($body);
        if ($errors !== []) {
            return Response::validationError($response, $errors);
        }

        $previousStatus = $form->status;
        $projectId = array_key_exists('project_id', $body)
            ? $this->nullableInt($body['project_id'])
            : $form->project_id;

        $form->fill([
            'project_id' => $projectId,
            'name' => trim((string) $body['name']),
            'description' => $this->nullableStr($body['description'] ?? null),
            'success_message' => $this->nullableStr($body['success_message'] ?? null),
            'redirect_url' => $this->normalizeUrl($body['redirect_url'] ?? null),
            'allowed_origins' => $this->normalizeOrigins($body['allowed_origins'] ?? null),
            'style' => $this->normalizeStyle($body['style'] ?? null),
            'recaptcha_enabled' => !empty($body['recaptcha_enabled']),
            'recaptcha_site_key' => $this->nullableStr($body['recaptcha_site_key'] ?? null),
            'recaptcha_secret_key' => $this->nullableStr($body['recaptcha_secret_key'] ?? null),
            'brevo_enabled' => !empty($body['brevo_enabled']),
            'brevo_api_key' => $this->nullableStr($body['brevo_api_key'] ?? null),
            'brevo_list_id' => $this->nullableInt($body['brevo_list_id'] ?? null),
            'brevo_field_mapping' => $this->normalizeBrevoMapping($body['brevo_field_mapping'] ?? null, (array) ($body['fields'] ?? [])),
            'notify_enabled' => !empty($body['notify_enabled']),
            'notify_recipients' => $this->normalizeEmailList($body['notify_recipients'] ?? null),
            'notify_cc' => $this->normalizeEmailList($body['notify_cc'] ?? null),
            'notify_bcc' => $this->normalizeEmailList($body['notify_bcc'] ?? null),
            'notify_from_name' => $this->normalizeHeaderName($body['notify_from_name'] ?? null),
            'notify_from_email' => $this->normalizeSingleEmail($body['notify_from_email'] ?? null),
            'notify_subject' => $this->nullableStr($body['notify_subject'] ?? null),
            'notify_reply_to_field' => $this->normalizeEmailFieldKey($body['notify_reply_to_field'] ?? null, (array) ($body['fields'] ?? [])),
            'notify_body' => $this->nullableStr($body['notify_body'] ?? null),
            'autoresponder_enabled' => !empty($body['autoresponder_enabled']),
            'autoresponder_email_field' => $this->normalizeEmailFieldKey($body['autoresponder_email_field'] ?? null, (array) ($body['fields'] ?? [])),
            'autoresponder_from_name' => $this->normalizeHeaderName($body['autoresponder_from_name'] ?? null),
            'autoresponder_from_email' => $this->normalizeSingleEmail($body['autoresponder_from_email'] ?? null),
            'autoresponder_reply_to' => $this->normalizeSingleEmail($body['autoresponder_reply_to'] ?? null),
            'autoresponder_subject' => $this->nullableStr($body['autoresponder_subject'] ?? null),
            'autoresponder_body' => $this->nullableStr($body['autoresponder_body'] ?? null),
            'spam_alert_enabled' => array_key_exists('spam_alert_enabled', $body) ? !empty($body['spam_alert_enabled']) : (bool) ($form->spam_alert_enabled ?? Form::SPAM_ALERT_DEFAULT_ENABLED),
            'spam_alert_threshold' => $this->boundedInt($body['spam_alert_threshold'] ?? $form->spam_alert_threshold, 1, 1000, Form::SPAM_ALERT_DEFAULT_THRESHOLD),
            'spam_alert_window_minutes' => $this->boundedInt($body['spam_alert_window_minutes'] ?? $form->spam_alert_window_minutes, 1, 1440, Form::SPAM_ALERT_DEFAULT_WINDOW_MINUTES),
            'spam_alert_cooldown_minutes' => $this->boundedInt($body['spam_alert_cooldown_minutes'] ?? $form->spam_alert_cooldown_minutes, 1, 1440, Form::SPAM_ALERT_DEFAULT_COOLDOWN_MINUTES),
            'spam_alert_recipients' => array_key_exists('spam_alert_recipients', $body) ? $this->normalizeEmailList($body['spam_alert_recipients']) : $form->spam_alert_recipients,
            'file_retention_months' => array_key_exists('file_retention_months', $body) ? FormDefinitionService::normalizeRetentionMonths($body['file_retention_months']) : $form->file_retention_months,
            'status' => $body['status'] ?? $form->status,
        ]);
        $form->save();

        if ($previousStatus !== $form->status) {
            Auditor::instance()->record(
                'publish',
                $form->status === 'active' ? 'form.published' : 'form.unpublished',
                [
                    'form_id' => $form->id,
                    'subject_type' => 'form',
                    'subject_id' => $form->id,
                    'subject_label' => $form->auditLabel(),
                    'outcome' => 'ok',
                    'properties' => ['from' => $previousStatus, 'to' => $form->status],
                ]
            );
        }

        $this->syncFields($form, (array) ($body['fields'] ?? []));

        return Response::success($response, $this->serialize($form->fresh('fields'), $canViewSecrets), 'Form aggiornato.');
    }

    /**
     * PATCH /api/forms/{id}/status → cambia solo lo stato del form (draft/active/disabled)
     * senza toccare campi, stile o segreti. Usato es. dalla modale di eliminazione per
     * offrire la disabilitazione sicura al posto della cancellazione definitiva.
     */
    public function updateStatus(Request $request, Response7 $response, array $args): Response7
    {
        $form = Form::find((int) $args['id']);
        if ($form === null) {
            return Response::error($response, 'Form non trovato.', 404);
        }

        $body = (array) ($request->getParsedBody() ?? []);
        $nextStatus = isset($body['status']) ? trim((string) $body['status']) : '';
        if (!in_array($nextStatus, self::STATUSES, true)) {
            return Response::validationError($response, [
                'status' => ['Stato non valido. Valori ammessi: ' . implode(', ', self::STATUSES) . '.'],
            ]);
        }

        $previousStatus = (string) $form->status;
        if ($previousStatus !== $nextStatus) {
            $form->status = $nextStatus;
            $form->save();

            Auditor::instance()->record(
                'publish',
                $form->status === 'active' ? 'form.published' : 'form.unpublished',
                [
                    'form_id' => $form->id,
                    'subject_type' => 'form',
                    'subject_id' => $form->id,
                    'subject_label' => $form->auditLabel(),
                    'outcome' => 'ok',
                    'properties' => ['from' => $previousStatus, 'to' => $form->status],
                ]
            );
        }

        return Response::success($response, [
            'id' => $form->id,
            'status' => $form->status,
            'warnings' => $form->operationalWarnings(),
        ], 'Stato del form aggiornato.');
    }

    /**
     * PATCH /api/forms/{id}/project → sposta un form in un altro progetto (o in "Senza progetto" con null)
     * senza toccare campi, stile o segreti. Usato dal drag & drop in FormsList.
     */
    public function updateProject(Request $request, Response7 $response, array $args): Response7
    {
        $form = Form::find((int) $args['id']);
        if ($form === null) {
            return Response::error($response, 'Form non trovato.', 404);
        }

        $body = (array) ($request->getParsedBody() ?? []);
        $rawProjectId = $body['project_id'] ?? null;
        $projectId = null;
        $projectName = null;

        if ($rawProjectId !== null && $rawProjectId !== '') {
            $parsed = $this->nullableInt($rawProjectId);
            if ($parsed === null || $parsed < 1) {
                return Response::validationError($response, [
                    'project_id' => ['ID progetto non valido.'],
                ]);
            }
            $project = Project::find($parsed);
            if ($project === null) {
                return Response::validationError($response, [
                    'project_id' => ['Il progetto selezionato non esiste.'],
                ]);
            }
            $projectId = (int) $project->id;
            $projectName = $project->name;
        }

        if ($form->project_id !== $projectId) {
            $form->project_id = $projectId;
            $form->save();
        }

        return Response::success($response, [
            'id' => $form->id,
            'project_id' => $projectId,
            'project_name' => $projectName,
        ], $projectName !== null ? "Form spostato nel progetto «{$projectName}»." : 'Form spostato in «Senza progetto».');
    }

    /** DELETE /api/forms/{id}. */
    public function destroy(Request $request, Response7 $response, array $args): Response7
    {
        $form = Form::find((int) $args['id']);
        if ($form === null) {
            return Response::error($response, 'Form non trovato.', 404);
        }

        $formId = (int) $form->id;
        $form->delete(); // FK CASCADE rimuove fields e submissions
        // Il CASCADE del DB rimuove i record submission_files, non i file su disco.
        (new FileStorage())->deleteFormFiles($formId);

        return Response::success($response, null, 'Form eliminato.');
    }

    /**
     * POST /api/forms/{id}/duplicate → clona form + fields. Il duplicato nasce
     * sempre in stato "draft" con un nuovo uuid, indipendentemente dall'originale.
     */
    public function duplicate(Request $request, Response7 $response, array $args): Response7
    {
        $original = Form::with('fields')->find((int) $args['id']);
        if ($original === null) {
            return Response::error($response, 'Form non trovato.', 404);
        }

        $copy = $original->replicate();
        $copy->uuid = $this->uuid();
        $copy->name = $original->name . ' (copia)';
        $copy->status = 'draft';
        $copy->save();

        foreach ($original->fields as $field) {
            $clone = $field->replicate();
            $clone->form_id = $copy->id;
            $clone->save();
        }

        Auditor::instance()->record('action', 'form.duplicated', [
            'form_id' => $copy->id,
            'subject_type' => 'form',
            'subject_id' => $copy->id,
            'subject_label' => $copy->auditLabel(),
            'outcome' => 'ok',
            'properties' => ['source_form_id' => $original->id, 'source_form_name' => $original->name],
        ]);

        return Response::success($response, $this->serialize($copy->fresh('fields'), $this->canViewSecrets($request)), 'Form duplicato.', 201);
    }

    /**
     * POST /api/forms/preview → rende l'HTML del form (senza salvarlo) usando
     * lo stesso FormRenderer della produzione. Serve all'anteprima live dell'admin.
     */
    public function preview(Request $request, Response7 $response): Response7
    {
        $body = (array) ($request->getParsedBody() ?? []);

        $form = new Form([
            'uuid' => 'preview',
            'name' => trim((string) ($body['name'] ?? 'Anteprima')),
            'description' => $this->nullableStr($body['description'] ?? null),
            'style' => $this->normalizeStyle($body['style'] ?? null),
        ]);

        // Costruisce i campi in memoria (non tocca il DB).
        $fields = new Collection();
        foreach (array_values((array) ($body['fields'] ?? [])) as $i => $raw) {
            $type = in_array($raw['type'] ?? '', self::FIELD_TYPES, true) ? $raw['type'] : 'text';
            $fields->push(new FormField(array_merge([
                'key' => $this->slugKey((string) ($raw['key'] ?? ''), $i),
                'label' => trim((string) ($raw['label'] ?? '')),
                'type' => $type,
                'required' => $type === 'privacy_consent' ? true : !empty($raw['required']),
                'placeholder' => $this->nullableStr($raw['placeholder'] ?? null),
                'options' => $this->normalizeOptions($raw['options'] ?? null),
                'validation' => $this->normalizeValidation($raw['validation'] ?? null),
                'content' => FormDefinitionService::normalizeContent((string) $type, $raw['content'] ?? null),
                'help' => FormDefinitionService::normalizeHelp((string) $type, $raw['help'] ?? null),
                'sort_order' => $i,
            ], FormDefinitionService::sectionOverrides((string) $type))));
        }
        $form->setRelation('fields', $fields);

        $html = (new FormRenderer())->render($form);

        return Response::success($response, ['html' => $html]);
    }

    // --- Helpers ---------------------------------------------------------

    /**
     * Sincronizza i campi: crea i nuovi, aggiorna gli esistenti, elimina i mancanti.
     * @param array<int, array<string, mixed>> $incoming
     */
    private function syncFields(Form $form, array $incoming): void
    {
        DB::connection()->transaction(function () use ($form, $incoming) {
            $existingIds = $form->fields()->pluck('id')->all();

            // Cancella PRIMA i campi non più presenti: così le loro `key` si
            // liberano e un nuovo campo può riusarle senza violare UNIQUE(form_id,key).
            $incomingIds = [];
            foreach ($incoming as $raw) {
                $id = isset($raw['id']) ? (int) $raw['id'] : 0;
                if ($id > 0 && in_array($id, $existingIds, true)) {
                    $incomingIds[] = $id;
                }
            }
            $toDelete = array_diff($existingIds, $incomingIds);
            if ($toDelete !== []) {
                // Cancellazione record per record così scatta l'hook Auditable di FormField.
                FormField::whereIn('id', $toDelete)->get()->each->delete();
            }

            foreach (array_values($incoming) as $index => $raw) {
                $type = in_array($raw['type'] ?? '', self::FIELD_TYPES, true) ? $raw['type'] : 'text';
                $data = [
                    'key' => $this->slugKey((string) ($raw['key'] ?? ''), $index),
                    'label' => trim((string) ($raw['label'] ?? '')),
                    'type' => $type,
                    // La checkbox privacy è sempre obbligatoria: non ci si fida del client.
                    'required' => $type === 'privacy_consent' ? true : !empty($raw['required']),
                    'placeholder' => $this->nullableStr($raw['placeholder'] ?? null),
                    'options' => $this->normalizeOptions($raw['options'] ?? null),
                    'validation' => $this->normalizeValidation($raw['validation'] ?? null),
                    'content' => FormDefinitionService::normalizeContent((string) $type, $raw['content'] ?? null),
                'help' => FormDefinitionService::normalizeHelp((string) $type, $raw['help'] ?? null),
                    'sort_order' => isset($raw['sort_order']) ? (int) $raw['sort_order'] : $index,
                ];
                $data = FormDefinitionService::sectionOverrides((string) $type) + $data;

                $id = isset($raw['id']) ? (int) $raw['id'] : 0;
                if ($id > 0 && in_array($id, $existingIds, true)) {
                    $form->fields()->find($id)->update($data);
                } else {
                    $data['form_id'] = $form->id;
                    FormField::create($data);
                }
            }
        });
    }

    private function canPublish(Request $request): bool
    {
        $user = $request->getAttribute('user');
        return !($user instanceof User) || $user->canPublishForms();
    }

    private function canViewSecrets(Request $request): bool
    {
        $user = $request->getAttribute('user');
        return !($user instanceof User) || $user->canViewSecrets();
    }

    private function serialize(Form $form, bool $includeSecrets = true): array
    {
        return [
            'id' => $form->id,
            'project_id' => $form->project_id !== null ? (int) $form->project_id : null,
            'uuid' => $form->uuid,
            'name' => $form->name,
            'description' => $form->description,
            'success_message' => $form->success_message,
            'redirect_url' => $form->redirect_url,
            'allowed_origins' => $form->allowed_origins,
            'style' => $form->style,
            'recaptcha_enabled' => $form->recaptcha_enabled,
            'recaptcha_site_key' => $form->recaptcha_site_key,
            'recaptcha_secret_key' => $includeSecrets ? $form->recaptcha_secret_key : null,
            'brevo_enabled' => $form->brevo_enabled,
            'brevo_api_key' => $includeSecrets ? $form->brevo_api_key : null,
            'brevo_list_id' => $form->brevo_list_id,
            'brevo_field_mapping' => $form->brevo_field_mapping,
            'notify_enabled' => $form->notify_enabled,
            'notify_recipients' => $form->notify_recipients,
            'notify_cc' => $form->notify_cc,
            'notify_bcc' => $form->notify_bcc,
            'notify_from_name' => $form->notify_from_name,
            'notify_from_email' => $form->notify_from_email,
            'notify_subject' => $form->notify_subject,
            'notify_reply_to_field' => $form->notify_reply_to_field,
            'notify_body' => $form->notify_body,
            'autoresponder_enabled' => $form->autoresponder_enabled,
            'autoresponder_email_field' => $form->autoresponder_email_field,
            'autoresponder_from_name' => $form->autoresponder_from_name,
            'autoresponder_from_email' => $form->autoresponder_from_email,
            'autoresponder_reply_to' => $form->autoresponder_reply_to,
            'autoresponder_subject' => $form->autoresponder_subject,
            'autoresponder_body' => $form->autoresponder_body,
            'spam_alert_enabled' => $form->spam_alert_enabled === null ? Form::SPAM_ALERT_DEFAULT_ENABLED : (bool) $form->spam_alert_enabled,
            'spam_alert_threshold' => (int) ($form->spam_alert_threshold ?: Form::SPAM_ALERT_DEFAULT_THRESHOLD),
            'spam_alert_window_minutes' => (int) ($form->spam_alert_window_minutes ?: Form::SPAM_ALERT_DEFAULT_WINDOW_MINUTES),
            'spam_alert_cooldown_minutes' => (int) ($form->spam_alert_cooldown_minutes ?: Form::SPAM_ALERT_DEFAULT_COOLDOWN_MINUTES),
            'spam_alert_recipients' => $form->spam_alert_recipients,
            'file_retention_months' => $form->file_retention_months,
            'status' => $form->status,
            'fields' => $form->fields->map(fn (FormField $f) => [
                'id' => $f->id,
                'key' => $f->key,
                'label' => $f->label,
                'type' => $f->type,
                'required' => $f->required,
                'placeholder' => $f->placeholder,
                'options' => $f->options,
                'validation' => $f->validation,
                'content' => $f->content,
                'help' => $f->help,
                'sort_order' => $f->sort_order,
            ])->values(),
        ];
    }

    /** @return array<string, string[]> */
    private function validateFormBody(array $body): array
    {
        $errors = [];

        if (trim((string) ($body['name'] ?? '')) === '') {
            $errors['name'][] = 'Il nome è obbligatorio.';
        }

        if (array_key_exists('project_id', $body) && $body['project_id'] !== null && $body['project_id'] !== '') {
            $pid = $this->nullableInt($body['project_id']);
            if ($pid === null || $pid < 1 || !Project::where('id', $pid)->exists()) {
                $errors['project_id'][] = 'Il progetto selezionato non esiste.';
            }
        }

        $status = $body['status'] ?? 'draft';
        if (!in_array($status, self::STATUSES, true)) {
            $errors['status'][] = 'Stato non valido.';
        }

        $redirectUrl = trim((string) ($body['redirect_url'] ?? ''));
        if ($redirectUrl !== '' && $this->normalizeUrl($redirectUrl) === null) {
            $errors['redirect_url'][] = 'URL non valida (deve iniziare con http:// o https://).';
        }

        // reCAPTCHA: le chiavi sono legate al dominio registrato su Google, quindi
        // se attivo è necessario sapere su quali origini il form verrà usato.
        if (!empty($body['recaptcha_enabled'])) {
            if (trim((string) ($body['recaptcha_site_key'] ?? '')) === '') {
                $errors['recaptcha_site_key'][] = 'Site key obbligatoria quando reCAPTCHA è attivo.';
            }
            if (trim((string) ($body['recaptcha_secret_key'] ?? '')) === '') {
                $errors['recaptcha_secret_key'][] = 'Secret key obbligatoria quando reCAPTCHA è attivo.';
            }
            if ($this->normalizeOrigins($body['allowed_origins'] ?? null) === null) {
                $errors['allowed_origins'][] = 'Origini autorizzate obbligatorie quando reCAPTCHA è attivo (la site key è valida solo per i domini registrati).';
            }
        }

        $incomingFields = (array) ($body['fields'] ?? []);

        // Brevo: se attivo, chiave/lista/mappatura email sono obbligatorie. Il
        // controllo resta indipendente dal "test connessione" della UI (come per
        // reCAPTCHA, il salvataggio richiede solo che i campi siano presenti).
        if (!empty($body['brevo_enabled'])) {
            if (trim((string) ($body['brevo_api_key'] ?? '')) === '') {
                $errors['brevo_api_key'][] = 'La chiave API Brevo è obbligatoria quando l\'integrazione è attiva.';
            }
            if ($this->nullableInt($body['brevo_list_id'] ?? null) === null) {
                $errors['brevo_list_id'][] = 'L\'ID della lista Brevo è obbligatorio quando l\'integrazione è attiva.';
            }
            $mapping = $this->normalizeBrevoMapping($body['brevo_field_mapping'] ?? null, $incomingFields);
            $emailFieldKey = $mapping['EMAIL'] ?? null;
            $emailField = null;
            foreach ($incomingFields as $i => $f) {
                if ($this->slugKey((string) ($f['key'] ?? ''), (int) $i) === $emailFieldKey) {
                    $emailField = $f;
                    break;
                }
            }
            if ($emailFieldKey === null || $emailField === null || ($emailField['type'] ?? '') !== 'email') {
                $errors['brevo_field_mapping.EMAIL'][] = 'Seleziona un campo di tipo Email da usare come contatto Brevo.';
            }
        }

        // Notifiche email ai destinatari: controlla sintassi di tutti gli indirizzi
        // inseriti e richiede almeno un destinatario valido quando attiva.
        $rawRecipients = is_array($body['notify_recipients'] ?? null) ? $body['notify_recipients'] : [];
        $invalidRecipients = [];
        foreach ($rawRecipients as $r) {
            $addr = trim((string) $r);
            if ($addr !== '' && filter_var($addr, FILTER_VALIDATE_EMAIL) === false) {
                $invalidRecipients[] = $addr;
            }
        }
        if ($invalidRecipients !== []) {
            $errors['notify_recipients'][] = 'Indirizzi email non validi: ' . implode(', ', $invalidRecipients);
        } elseif (!empty($body['notify_enabled']) && $this->normalizeEmailList($rawRecipients) === null) {
            $errors['notify_recipients'][] = 'Inserisci almeno un indirizzo email destinatario valido.';
        }

        foreach (['notify_cc', 'notify_bcc'] as $listField) {
            $rawList = is_array($body[$listField] ?? null) ? $body[$listField] : [];
            $invalidList = [];
            foreach ($rawList as $r) {
                $addr = trim((string) $r);
                if ($addr !== '' && filter_var($addr, FILTER_VALIDATE_EMAIL) === false) {
                    $invalidList[] = $addr;
                }
            }
            if ($invalidList !== []) {
                $errors[$listField][] = 'Indirizzi email non validi: ' . implode(', ', $invalidList);
            }
        }

        foreach (['notify_from_name', 'autoresponder_from_name'] as $nameField) {
            if (array_key_exists($nameField, $body) && $body[$nameField] !== null) {
                $val = trim((string) $body[$nameField]);
                if (mb_strlen($val) > 190) {
                    $errors[$nameField][] = 'Il nome mittente non può superare i 190 caratteri.';
                }
            }
        }

        foreach (['notify_from_email', 'autoresponder_from_email', 'autoresponder_reply_to'] as $emailField) {
            if (array_key_exists($emailField, $body) && $body[$emailField] !== null) {
                $val = trim((string) $body[$emailField]);
                if ($val !== '' && (mb_strlen($val) > 190 || filter_var($val, FILTER_VALIDATE_EMAIL) === false)) {
                    $errors[$emailField][] = "Indirizzo email non valido: {$val}";
                }
            }
        }

        // Autoresponder: richiede campo di tipo Email e testo del messaggio.
        if (!empty($body['autoresponder_enabled'])) {
            $autoEmailKey = $this->normalizeEmailFieldKey($body['autoresponder_email_field'] ?? null, $incomingFields);
            if ($autoEmailKey === null) {
                $errors['autoresponder_email_field'][] = 'Seleziona un campo di tipo Email del form a cui inviare la conferma.';
            }
            if (trim((string) ($body['autoresponder_body'] ?? '')) === '') {
                $errors['autoresponder_body'][] = 'Il testo dell\'email di conferma è obbligatorio.';
            }
        }

        // Avvisi anti-spam (honeypot): soglia, finestra, cooldown e destinatari opzionali.
        if (array_key_exists('spam_alert_threshold', $body) && $body['spam_alert_threshold'] !== null && $body['spam_alert_threshold'] !== '') {
            if (!is_numeric($body['spam_alert_threshold']) || (int) $body['spam_alert_threshold'] < 1 || (int) $body['spam_alert_threshold'] > 1000) {
                $errors['spam_alert_threshold'][] = 'La soglia deve essere un numero intero tra 1 e 1000.';
            }
        }
        if (array_key_exists('spam_alert_window_minutes', $body) && $body['spam_alert_window_minutes'] !== null && $body['spam_alert_window_minutes'] !== '') {
            if (!is_numeric($body['spam_alert_window_minutes']) || (int) $body['spam_alert_window_minutes'] < 1 || (int) $body['spam_alert_window_minutes'] > 1440) {
                $errors['spam_alert_window_minutes'][] = 'La finestra temporale deve essere tra 1 e 1440 minuti (24 ore).';
            }
        }
        if (array_key_exists('spam_alert_cooldown_minutes', $body) && $body['spam_alert_cooldown_minutes'] !== null && $body['spam_alert_cooldown_minutes'] !== '') {
            if (!is_numeric($body['spam_alert_cooldown_minutes']) || (int) $body['spam_alert_cooldown_minutes'] < 1 || (int) $body['spam_alert_cooldown_minutes'] > 1440) {
                $errors['spam_alert_cooldown_minutes'][] = 'Il cooldown deve essere tra 1 e 1440 minuti (24 ore).';
            }
        }
        $rawSpamRecipients = is_array($body['spam_alert_recipients'] ?? null) ? $body['spam_alert_recipients'] : [];
        $invalidSpamRecipients = [];
        foreach ($rawSpamRecipients as $r) {
            $addr = trim((string) $r);
            if ($addr !== '' && filter_var($addr, FILTER_VALIDATE_EMAIL) === false) {
                $invalidSpamRecipients[] = $addr;
            }
        }
        if ($invalidSpamRecipients !== []) {
            $errors['spam_alert_recipients'][] = 'Indirizzi email non validi: ' . implode(', ', $invalidSpamRecipients);
        }

        $keys = [];
        foreach ((array) ($body['fields'] ?? []) as $i => $f) {
            $label = trim((string) ($f['label'] ?? ''));
            if (($f['type'] ?? '') === 'section') {
                // Una sezione può essere solo testo: serve almeno titolo o contenuto.
                if ($label === '' && trim((string) ($f['content'] ?? '')) === '') {
                    $errors["fields.$i.label"][] = 'Inserisci almeno il titolo o il testo della sezione.';
                }
            } elseif ($label === '') {
                $errors["fields.$i.label"][] = 'La label è obbligatoria.';
            }
            $key = $this->slugKey((string) ($f['key'] ?? ''), (int) $i);
            if (in_array($key, $keys, true)) {
                $errors["fields.$i.key"][] = "Chiave duplicata: $key";
            }
            $keys[] = $key;

            if (($f['type'] ?? '') === 'privacy_consent') {
                $linkUrl = (array) ($f['validation'] ?? []);
                if (FormDefinitionService::normalizePrivacyLinkUrl($linkUrl['link_url'] ?? null) === null) {
                    $errors["fields.$i.link_url"][] = 'Il link alla pagina privacy è obbligatorio e deve essere una URL http(s) valida o un percorso relativo (es. /privacy.html).';
                }
            }
        }

        return $errors;
    }

    private function normalizeOrigins(mixed $value): ?array
    {
        if (!is_array($value)) {
            return null;
        }

        $clean = array_values(array_filter(array_map(
            fn ($o) => trim((string) $o),
            $value
        ), fn ($o) => $o !== ''));

        return $clean === [] ? null : $clean;
    }

    /**
     * Normalizza un elenco di indirizzi email (trim, dedup case-insensitive, solo validi).
     */
    private function normalizeEmailList(mixed $value): ?array
    {
        if (!is_array($value)) {
            return null;
        }

        $out = [];
        $seen = [];
        foreach ($value as $item) {
            $email = trim((string) $item);
            if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                continue;
            }
            $lower = strtolower($email);
            if (isset($seen[$lower])) {
                continue;
            }
            $seen[$lower] = true;
            $out[] = $email;
        }

        return $out === [] ? null : $out;
    }

    private function normalizeSingleEmail(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $email = strtolower(trim((string) preg_replace('/[\r\n]+/', '', $value)));

        return ($email !== '' && mb_strlen($email) <= 190 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false)
            ? $email
            : null;
    }

    private function normalizeHeaderName(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $clean = trim((string) preg_replace('/[\r\n]+/', ' ', $value));

        return $clean !== '' ? mb_substr($clean, 0, 190) : null;
    }

    /**
     * Restituisce la key solo se corrisponde a un campo di tipo `email` presente nel form.
     * @param array<int, array<string, mixed>> $incomingFields
     */
    private function normalizeEmailFieldKey(mixed $value, array $incomingFields): ?string
    {
        $raw = is_string($value) ? trim($value) : '';
        if ($raw === '') {
            return null;
        }

        // Normalizza anche il target: evita che una key digitata con maiuscole/spazi
        // (es. "Email") venga scartata prima della slugificazione del campo.
        $target = trim((string) preg_replace('/[^a-z0-9_]+/', '_', strtolower($raw)), '_');
        if ($target === '') {
            return null;
        }

        foreach ($incomingFields as $i => $f) {
            if (($f['type'] ?? '') === 'email' && $this->slugKey((string) ($f['key'] ?? ''), (int) $i) === $target) {
                return $target;
            }
        }

        return null;
    }

    /**
     * Normalizza lo stile del form: { theme: {token:valore}, customCss: string }.
     * Tiene solo i token di tema conosciuti e ripulisce il CSS personalizzato.
     */
    private function normalizeStyle(mixed $value): ?array
    {
        if (!is_array($value)) {
            return null;
        }

        // submitBg e googleFont non sono in THEME_DEFAULTS (nessun default fisso):
        // vanno aggiunti esplicitamente alla whitelist, non tramite array_keys().
        $allowedTokens = [...array_keys(Form::THEME_DEFAULTS), 'submitBg', 'googleFont'];
        $theme = [];
        $rawTheme = is_array($value['theme'] ?? null) ? $value['theme'] : [];
        foreach ($allowedTokens as $token) {
            $v = $rawTheme[$token] ?? null;
            if (is_string($v) && trim($v) !== '') {
                // Niente caratteri che possano spezzare il CSS.
                $clean = trim(str_replace([';', '{', '}', '<', '>'], '', $v));
                // La larghezza accetta solo una lunghezza CSS semplice (px/% o "none").
                if ($token === 'maxWidth' && !preg_match('/^(\d{1,4}(px|%)|none)$/', $clean)) {
                    continue;
                }
                // La posizione accetta solo i tre allineamenti previsti.
                if ($token === 'align' && !in_array($clean, ['left', 'center', 'right'], true)) {
                    continue;
                }
                // Il font Google deve esistere nell'elenco noto: serve a costruire
                // l'URL del foglio di stile, un nome arbitrario non andrebbe bene.
                if ($token === 'googleFont' && !GoogleFonts::isValid($clean)) {
                    continue;
                }
                $theme[$token] = $clean;
            }
        }

        $customCss = is_string($value['customCss'] ?? null) ? trim($value['customCss']) : '';
        // Taglia a una lunghezza ragionevole per sicurezza.
        $customCss = mb_substr($customCss, 0, 20000);

        $out = [];
        if ($theme !== []) {
            $out['theme'] = $theme;
        }
        if ($customCss !== '') {
            $out['customCss'] = $customCss;
        }

        return $out === [] ? null : $out;
    }

    /**
     * Normalizza la mappatura Brevo: { "NOME_ATTRIBUTO_BREVO": "key_campo_form" }.
     * Tiene solo le voci con chiave non vuota e il cui valore corrisponde a una
     * `key` tra i campi inviati in questo stesso salvataggio (scarta il resto
     * in silenzio, come normalizeOptions()/normalizeStyle()).
     *
     * @param array<int, array<string, mixed>> $incomingFields
     */
    private function normalizeBrevoMapping(mixed $value, array $incomingFields): ?array
    {
        if (!is_array($value)) {
            return null;
        }

        $validKeys = [];
        foreach ($incomingFields as $i => $f) {
            // I campi file non hanno un valore sensato da sincronizzare su Brevo.
            if (in_array($f['type'] ?? '', ['file', 'section'], true)) {
                continue;
            }
            $validKeys[] = $this->slugKey((string) ($f['key'] ?? ''), (int) $i);
        }

        $out = [];
        foreach ($value as $attr => $fieldKey) {
            $attr = trim((string) $attr);
            $fieldKey = trim((string) preg_replace('/[^a-z0-9_]+/', '_', strtolower(trim((string) $fieldKey))), '_');
            if ($attr !== '' && $fieldKey !== '' && in_array($fieldKey, $validKeys, true)) {
                $out[$attr] = $fieldKey;
            }
        }

        return $out === [] ? null : $out;
    }

    private function nullableInt(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        return is_numeric($value) ? (int) $value : null;
    }

    private function boundedInt(mixed $value, int $min, int $max, int $default): int
    {
        if ($value === null || $value === '' || !is_numeric($value)) {
            return $default;
        }

        return max($min, min($max, (int) $value));
    }

    private function normalizeOptions(mixed $value): ?array
    {
        if (!is_array($value) || $value === []) {
            return null;
        }

        $out = [];
        foreach ($value as $opt) {
            if (is_array($opt)) {
                $v = trim((string) ($opt['value'] ?? $opt['label'] ?? ''));
                $l = trim((string) ($opt['label'] ?? $opt['value'] ?? ''));
            } else {
                $v = $l = trim((string) $opt);
            }
            if ($v !== '' || $l !== '') {
                $out[] = ['value' => $v, 'label' => $l];
            }
        }

        return $out === [] ? null : $out;
    }

    private function normalizeValidation(mixed $value): ?array
    {
        return FormDefinitionService::normalizeValidationRules($value);
    }

    private function slugKey(string $key, int $index): string
    {
        $key = strtolower(trim($key));
        $key = preg_replace('/[^a-z0-9_]+/', '_', $key) ?? '';
        $key = trim($key, '_');

        return $key !== '' ? $key : 'field_' . ($index + 1);
    }

    private function nullableStr(mixed $value): ?string
    {
        $value = is_string($value) ? trim($value) : null;

        return $value === '' ? null : $value;
    }

    /**
     * Valida un URL assoluto http/https. Ritorna null se vuoto o non valido.
     * Lo scheme è controllato esplicitamente: embed.js farà `window.location.href`
     * con questo valore senza altri controlli, quindi uno scheme come "javascript:"
     * diventerebbe XSS eseguito sul sito ospite ad ogni submit riuscito.
     */
    private function normalizeUrl(mixed $value): ?string
    {
        $url = is_string($value) ? trim($value) : '';
        if ($url === '') {
            return null;
        }

        if (filter_var($url, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        $scheme = parse_url($url, PHP_URL_SCHEME);
        if (!in_array($scheme, ['http', 'https'], true)) {
            return null;
        }

        return $url;
    }

    private function uuid(): string
    {
        $data = random_bytes(16);
        $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
        $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }
}
