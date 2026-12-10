<?php

declare(strict_types=1);

namespace Ecf\Controllers;

use Ecf\Models\Form;
use Ecf\Models\Project;
use Ecf\Models\Submission;
use Ecf\Models\User;
use Ecf\Services\Auditor;
use Ecf\Services\SubmissionImportService;
use Ecf\Support\Response;
use Illuminate\Database\Eloquent\Builder;
use Psr\Http\Message\ResponseInterface as Response7;
use Psr\Http\Message\ServerRequestInterface as Request;

final class SubmissionController
{
    /**
     * GET /api/submissions/latest?since_id= → polling leggero (10s) per admin/super_admin.
     * Esegue un controllo O(1) su MAX(id) e carica dettagli solo se esistono nuovi invii.
     */
    public function latest(Request $request, Response7 $response): Response7
    {
        $query = $request->getQueryParams();
        $sinceId = isset($query['since_id']) && ctype_digit((string) $query['since_id'])
            ? (int) $query['since_id']
            : 0;

        // Considera solo i nuovi invii live (esclude gli import storici per non far scattare notifiche).
        $latestId = (int) (Submission::where('is_imported', false)->max('id') ?? 0);

        if ($sinceId <= 0 || $latestId <= $sinceId) {
            return Response::success($response, [
                'latest_id' => $latestId,
                'new_count' => 0,
                'items' => [],
            ]);
        }

        $newQuery = Submission::where('is_imported', false)->where('id', '>', $sinceId);
        $newCount = (clone $newQuery)->count();

        $items = $newQuery
            ->with('form:id,name')
            ->orderByDesc('id')
            ->limit(5)
            ->get()
            ->map(fn (Submission $s) => [
                'id' => $s->id,
                'form_id' => $s->form_id,
                'form_name' => $s->form?->name ?? "Form #{$s->form_id}",
                'created_at' => optional($s->created_at)->toDateTimeString(),
            ])
            ->values();

        return Response::success($response, [
            'latest_id' => $latestId,
            'new_count' => $newCount,
            'items' => $items,
        ]);
    }

    /**
     * GET /api/submissions → tutte le submission di tutti i form, filtrabili e paginabili.
     * Accessibile solo a super_admin e admin (capability: view_all_submissions).
     *
     * Query param supportati:
     * - form_id: filtra per form specifico
     * - q: ricerca testuale su payload, source_url, ip e nome form
     * - date_from / date_to: YYYY-MM-DD (estremi inclusi)
     * - integration_status: "errors" | "ok"
     * - page / per_page (max 100)
     */
    public function all(Request $request, Response7 $response): Response7
    {
        $query = $request->getQueryParams();
        $page = max(1, (int) ($query['page'] ?? 1));
        $perPage = min(100, max(1, (int) ($query['per_page'] ?? 25)));
        $canManageTrash = $this->canManageTrash($request);
        $trashedMode = $this->resolveTrashedMode($query, $canManageTrash);

        $builder = $this->filteredGlobalQuery($query, $trashedMode);
        $total = (clone $builder)->count();

        $relations = ['form:id,uuid,name,status,brevo_enabled,notify_enabled,autoresponder_enabled'];
        if ($trashedMode !== 'active') {
            $relations[] = 'deletedByUser:id,name,email';
        }

        $itemsQuery = $builder->with($relations);
        if ($trashedMode === 'only') {
            $itemsQuery->orderByDesc('deleted_at')->orderByDesc('id');
        } else {
            $itemsQuery->orderByDesc('id');
        }

        $items = $itemsQuery
            ->with('files')
            ->forPage($page, $perPage)
            ->get()
            ->map(fn (Submission $s) => $this->serializeWithForm($s))
            ->values();

        $forms = Form::select(['id', 'name', 'status', 'project_id'])
            ->orderBy('name')
            ->get()
            ->map(fn (Form $f) => [
                'id' => $f->id,
                'name' => $f->name,
                'status' => $f->status,
                'project_id' => $f->project_id !== null ? (int) $f->project_id : null,
            ])
            ->values();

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

        $payload = [
            'items' => $items,
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'last_page' => (int) ceil($total / $perPage) ?: 1,
            ],
            'forms' => $forms,
            'projects' => $projects,
        ];

        if ($canManageTrash) {
            $payload['trashed_count'] = Submission::onlyTrashed()->count();
            $payload['active_count'] = Submission::count();
        }

        return Response::success($response, $payload);
    }

    /**
     * GET /api/submissions/export → esporta in CSV piatto (una colonna per ogni campo del payload,
     * senza colonna payload_json) le submission globali con gli stessi filtri di all().
     */
    public function exportAll(Request $request, Response7 $response): Response7
    {
        $query = $request->getQueryParams();
        $trashedMode = $this->resolveTrashedMode($query, $this->canManageTrash($request));
        $baseBuilder = $this->filteredGlobalQuery($query, $trashedMode);

        // 1) Raccoglie l'unione ordinata delle chiavi payload: prima i campi definiti sui form
        //    coinvolti (nel loro sort_order), poi eventuali chiavi extra storiche importate.
        $formIds = (clone $baseBuilder)->distinct()->pluck('form_id')->filter()->values()->all();
        $payloadKeys = [];
        $seenKeys = [];

        if ($formIds !== []) {
            $formsWithFields = Form::with('fields')->whereIn('id', $formIds)->get();
            foreach ($formsWithFields as $f) {
                foreach ($f->fields as $field) {
                    if ($field->isInput() && !isset($seenKeys[$field->key])) {
                        $seenKeys[$field->key] = true;
                        $payloadKeys[] = $field->key;
                    }
                }
            }
        }

        (clone $baseBuilder)->select(['id', 'payload'])->orderBy('id')->chunk(200, function ($chunk) use (&$payloadKeys, &$seenKeys) {
            foreach ($chunk as $s) {
                $payload = is_array($s->payload) ? $s->payload : [];
                foreach (array_keys($payload) as $k) {
                    $kStr = (string) $k;
                    if ($kStr !== '' && !isset($seenKeys[$kStr])) {
                        $seenKeys[$kStr] = true;
                        $payloadKeys[] = $kStr;
                    }
                }
            }
        });

        $includeTrashedCol = $trashedMode !== 'active';
        $trailingHeaders = [
            'source_url',
            'ip',
            'brevo_synced_at',
            'brevo_sync_error',
            'notify_sent_at',
            'notify_error',
            'autoresponder_sent_at',
            'autoresponder_error',
        ];
        if ($includeTrashedCol) {
            $trailingHeaders[] = 'archiviata_il';
        }

        $headers = array_merge(
            ['id', 'form_id', 'form_name', 'origine_dati', 'created_at'],
            $payloadKeys,
            $trailingHeaders
        );

        $stream = fopen('php://temp', 'r+');
        // BOM UTF-8 per apertura corretta in Excel con caratteri accentati italiani.
        fwrite($stream, "\xEF\xBB\xBF");
        fputcsv($stream, $headers);

        $builder = (clone $baseBuilder)
            ->with('form:id,name')
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        $builder->chunk(200, function ($chunk) use ($stream, $payloadKeys, $includeTrashedCol) {
            foreach ($chunk as $s) {
                $payload = is_array($s->payload) ? $s->payload : [];
                $row = [
                    $s->id,
                    $s->form_id,
                    $s->form?->name ?? '',
                    $s->is_imported ? 'Importato' : 'Nuovo (ECF)',
                    optional($s->created_at)->toDateTimeString(),
                ];
                foreach ($payloadKeys as $key) {
                    $row[] = $this->formatCsvPayloadValue($payload[$key] ?? null);
                }
                array_push(
                    $row,
                    $s->source_url ?? '',
                    $s->ip ?? '',
                    optional($s->brevo_synced_at)->toDateTimeString() ?? '',
                    $s->brevo_sync_error ?? '',
                    optional($s->notify_sent_at)->toDateTimeString() ?? '',
                    $s->notify_error ?? '',
                    optional($s->autoresponder_sent_at)->toDateTimeString() ?? '',
                    $s->autoresponder_error ?? ''
                );
                if ($includeTrashedCol) {
                    $row[] = optional($s->deleted_at)->toDateTimeString() ?? '';
                }
                fputcsv($stream, $row);
            }
        });

        rewind($stream);
        $csv = stream_get_contents($stream);
        fclose($stream);

        $prefix = $trashedMode === 'only' ? 'submissions-archiviate-' : 'submissions-tutte-';
        $filename = $prefix . date('Y-m-d') . '.csv';
        $response->getBody()->write((string) $csv);

        return $response
            ->withHeader('Content-Type', 'text/csv; charset=utf-8')
            ->withHeader('Content-Disposition', 'attachment; filename="' . $filename . '"')
            ->withStatus(200);
    }

    /** GET /api/forms/{id}/submissions?page=&per_page=&origin=&trashed= → lista paginata. */
    public function index(Request $request, Response7 $response, array $args): Response7
    {
        $form = Form::find((int) $args['id']);
        if ($form === null) {
            return Response::error($response, 'Form non trovato.', 404);
        }

        $query = $request->getQueryParams();
        $page = max(1, (int) ($query['page'] ?? 1));
        $perPage = min(100, max(1, (int) ($query['per_page'] ?? 20)));
        $origin = trim((string) ($query['origin'] ?? ''));
        $canManageTrash = $this->canManageTrash($request);
        $trashedMode = $this->resolveTrashedMode($query, $canManageTrash);

        $allCount = $form->submissions()->count();
        $importedCount = $form->submissions()->where('is_imported', true)->count();
        $liveCount = max(0, $allCount - $importedCount);

        $builder = $form->submissions();
        if ($trashedMode === 'only') {
            $builder->onlyTrashed();
        } elseif ($trashedMode === 'with') {
            $builder->withTrashed();
        }

        if ($origin === 'live') {
            $builder->where('is_imported', false);
        } elseif ($origin === 'imported') {
            $builder->where('is_imported', true);
        }

        $total = (clone $builder)->count();
        if ($trashedMode !== 'active') {
            $builder->with('deletedByUser:id,name,email');
        }
        if ($trashedMode === 'only') {
            $builder->orderByDesc('deleted_at')->orderByDesc('id');
        } else {
            $builder->orderByDesc('created_at')->orderByDesc('id');
        }

        $items = $builder
            ->with('files')
            ->forPage($page, $perPage)
            ->get()
            ->map(fn (Submission $s) => $this->serialize($s));

        $counts = [
            'all' => $allCount,
            'live' => $liveCount,
            'imported' => $importedCount,
        ];
        if ($canManageTrash) {
            $counts['trashed'] = $form->submissions()->onlyTrashed()->count();
        }

        return Response::success($response, [
            'items' => $items,
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'last_page' => (int) ceil($total / $perPage) ?: 1,
            ],
            'counts' => $counts,
            // Le chiavi dei campi: utile all'admin per costruire le colonne e la mappatura import.
            'form_name' => $form->name,
            'fields' => $form->fields->filter(fn ($f) => $f->isInput())->map(fn ($f) => ['key' => $f->key, 'label' => $f->label, 'type' => $f->type])->values(),
            // Dice all'admin quali colonne di stato integrazioni/email mostrare.
            'brevo_enabled' => $form->brevo_enabled,
            'notify_enabled' => $form->notify_enabled,
            'autoresponder_enabled' => $form->autoresponder_enabled,
        ]);
    }

    /** GET /api/forms/{id}/submissions/export?origin=&trashed= → CSV piatto (campi form + eventuali colonne extra storiche). */
    public function export(Request $request, Response7 $response, array $args): Response7
    {
        $form = Form::with('fields')->find((int) $args['id']);
        if ($form === null) {
            return Response::error($response, 'Form non trovato.', 404);
        }

        $query = $request->getQueryParams();
        $origin = trim((string) ($query['origin'] ?? ''));
        $trashedMode = $this->resolveTrashedMode($query, $this->canManageTrash($request));

        $baseBuilder = $form->submissions();
        if ($trashedMode === 'only') {
            $baseBuilder->onlyTrashed();
        } elseif ($trashedMode === 'with') {
            $baseBuilder->withTrashed();
        }
        if ($origin === 'live') {
            $baseBuilder->where('is_imported', false);
        } elseif ($origin === 'imported') {
            $baseBuilder->where('is_imported', true);
        }

        $fieldKeys = $form->fields->filter(fn ($f) => $f->isInput())->pluck('key')->all();
        $seenKeys = array_fill_keys($fieldKeys, true);

        // Aggiunge in coda eventuali chiavi extra presenti nei payload importati storicamente.
        (clone $baseBuilder)->select(['id', 'payload'])->orderBy('id')->chunk(200, function ($chunk) use (&$fieldKeys, &$seenKeys) {
            foreach ($chunk as $s) {
                $payload = is_array($s->payload) ? $s->payload : [];
                foreach (array_keys($payload) as $k) {
                    $kStr = (string) $k;
                    if ($kStr !== '' && !isset($seenKeys[$kStr])) {
                        $seenKeys[$kStr] = true;
                        $fieldKeys[] = $kStr;
                    }
                }
            }
        });

        $includeTrashedCol = $trashedMode !== 'active';
        $trailing = ['source_url', 'ip'];
        if ($includeTrashedCol) {
            $trailing[] = 'archiviata_il';
        }
        $headers = array_merge(['id', 'origine_dati', 'created_at'], $fieldKeys, $trailing);

        $stream = fopen('php://temp', 'r+');
        fwrite($stream, "\xEF\xBB\xBF");
        fputcsv($stream, $headers);

        (clone $baseBuilder)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->chunk(200, function ($chunk) use ($stream, $fieldKeys, $includeTrashedCol) {
                foreach ($chunk as $s) {
                    $payload = is_array($s->payload) ? $s->payload : [];
                    $row = [$s->id, $s->is_imported ? 'Importato' : 'Nuovo (ECF)', optional($s->created_at)->toDateTimeString()];
                    foreach ($fieldKeys as $key) {
                        $row[] = $this->formatCsvPayloadValue($payload[$key] ?? null);
                    }
                    $row[] = $s->source_url ?? '';
                    $row[] = $s->ip ?? '';
                    if ($includeTrashedCol) {
                        $row[] = optional($s->deleted_at)->toDateTimeString() ?? '';
                    }
                    fputcsv($stream, $row);
                }
            });

        rewind($stream);
        $csv = stream_get_contents($stream);
        fclose($stream);

        $suffix = $trashedMode === 'only' ? '-archiviate' : '';
        $filename = 'submissions-' . preg_replace('/[^a-z0-9]+/i', '-', $form->name) . $suffix . '.csv';
        $response->getBody()->write($csv);

        return $response
            ->withHeader('Content-Type', 'text/csv; charset=utf-8')
            ->withHeader('Content-Disposition', 'attachment; filename="' . $filename . '"')
            ->withStatus(200);
    }

    private function formatCsvPayloadValue(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_bool($value)) {
            return $value ? '1' : '';
        }
        if (is_array($value)) {
            return implode(', ', array_map('strval', $value));
        }

        return (string) $value;
    }

    /**
     * POST /api/forms/{id}/submissions/import → importa lo storico submission da CSV/JSON
     * (solo Admin e Super Admin; puro salvataggio storico, nessuna email o Brevo).
     */
    public function import(Request $request, Response7 $response, array $args): Response7
    {
        $form = Form::with('fields')->find((int) $args['id']);
        if ($form === null) {
            return Response::error($response, 'Form non trovato.', 404);
        }

        $body = (array) ($request->getParsedBody() ?? []);
        $rows = is_array($body['rows'] ?? null) ? $body['rows'] : [];
        $mapping = is_array($body['mapping'] ?? null) ? $body['mapping'] : [];
        $skipDuplicates = array_key_exists('skip_duplicates', $body) ? !empty($body['skip_duplicates']) : true;
        $filename = is_string($body['filename'] ?? null) ? trim($body['filename']) : null;
        $format = is_string($body['format'] ?? null) ? trim($body['format']) : null;

        try {
            $summary = (new SubmissionImportService())->import(
                $form,
                $rows,
                $mapping,
                $skipDuplicates,
                $filename,
                $format
            );
        } catch (\InvalidArgumentException $e) {
            return Response::validationError($response, ['import' => [$e->getMessage()]], $e->getMessage());
        }

        $parts = ["Importate {$summary['imported']} submission"];
        if ($summary['skipped_duplicates'] > 0) {
            $parts[] = "{$summary['skipped_duplicates']} duplicati saltati";
        }
        if ($summary['skipped_empty'] > 0) {
            $parts[] = "{$summary['skipped_empty']} righe vuote ignorate";
        }

        return Response::success($response, $summary, implode(' · ', $parts) . '.', 201);
    }

    /**
     * DELETE /api/submissions/{id} → archivia (soft-delete) una singola submission.
     * Riservato esclusivamente ai Super Admin (capability: delete_submissions).
     * Il record resta nel DB per consultazione/export delle prove o ripristino.
     */
    public function destroy(Request $request, Response7 $response, array $args): Response7
    {
        /** @var User|null $actor */
        $actor = $request->getAttribute('user');
        $submission = Submission::find((int) $args['id']);
        if ($submission === null) {
            return Response::error($response, 'Submission non trovata.', 404);
        }

        $submission->deleted_by = $actor?->id;
        $submission->save();
        $submission->delete();

        Auditor::instance()->record('action', 'submission.archived', [
            'form_id' => $submission->form_id,
            'subject_type' => 'submission',
            'subject_id' => $submission->id,
            'subject_label' => "Submission #{$submission->id}",
            'outcome' => 'ok',
        ]);

        return Response::success(
            $response,
            [
                'id' => $submission->id,
                'deleted_at' => optional($submission->deleted_at)->toDateTimeString(),
            ],
            'Submission archiviata nel cestino (conservata per consultazione o ripristino).'
        );
    }

    /**
     * POST /api/submissions/{id}/restore → ripristina una submission archiviata.
     * Riservato esclusivamente ai Super Admin (capability: delete_submissions).
     */
    public function restore(Request $request, Response7 $response, array $args): Response7
    {
        $submission = Submission::onlyTrashed()->find((int) $args['id']);
        if ($submission === null) {
            return Response::error($response, 'Submission archiviata non trovata.', 404);
        }

        $submission->deleted_by = null;
        $submission->restore();

        Auditor::instance()->record('action', 'submission.restored', [
            'form_id' => $submission->form_id,
            'subject_type' => 'submission',
            'subject_id' => $submission->id,
            'subject_label' => "Submission #{$submission->id}",
            'outcome' => 'ok',
        ]);

        return Response::success(
            $response,
            ['id' => $submission->id],
            'Submission ripristinata nella vista principale.'
        );
    }

    /**
     * POST /api/submissions/bulk-delete → archivia (soft-delete) più submission in una sola operazione.
     */
    public function bulkDelete(Request $request, Response7 $response): Response7
    {
        /** @var User|null $actor */
        $actor = $request->getAttribute('user');
        $ids = $this->extractIds((array) ($request->getParsedBody() ?? []));
        if ($ids === []) {
            return Response::validationError($response, ['ids' => ['Seleziona almeno una submission da archiviare.']]);
        }

        $rows = Submission::whereIn('id', $ids)->get();
        $archivedIds = [];
        $formIds = [];
        foreach ($rows as $s) {
            $s->deleted_by = $actor?->id;
            $s->save();
            $s->delete();
            $archivedIds[] = (int) $s->id;
            $formIds[(int) $s->form_id] = true;
        }

        if ($archivedIds !== []) {
            Auditor::instance()->record('action', 'submission.archived', [
                'form_id' => count($formIds) === 1 ? (int) array_key_first($formIds) : null,
                'subject_type' => 'submission',
                'outcome' => 'ok',
                'properties' => [
                    'count' => count($archivedIds),
                    'ids' => $archivedIds,
                ],
            ]);
        }

        $count = count($archivedIds);

        return Response::success(
            $response,
            ['archived' => $count, 'ids' => $archivedIds],
            $count === 1
                ? '1 submission archiviata nel cestino.'
                : "{$count} submission archiviate nel cestino."
        );
    }

    /**
     * POST /api/submissions/bulk-restore → ripristina più submission archiviate.
     */
    public function bulkRestore(Request $request, Response7 $response): Response7
    {
        $ids = $this->extractIds((array) ($request->getParsedBody() ?? []));
        if ($ids === []) {
            return Response::validationError($response, ['ids' => ['Seleziona almeno una submission da ripristinare.']]);
        }

        $rows = Submission::onlyTrashed()->whereIn('id', $ids)->get();
        $restoredIds = [];
        $formIds = [];
        foreach ($rows as $s) {
            $s->deleted_by = null;
            $s->restore();
            $restoredIds[] = (int) $s->id;
            $formIds[(int) $s->form_id] = true;
        }

        if ($restoredIds !== []) {
            Auditor::instance()->record('action', 'submission.restored', [
                'form_id' => count($formIds) === 1 ? (int) array_key_first($formIds) : null,
                'subject_type' => 'submission',
                'outcome' => 'ok',
                'properties' => [
                    'count' => count($restoredIds),
                    'ids' => $restoredIds,
                ],
            ]);
        }

        $count = count($restoredIds);

        return Response::success(
            $response,
            ['restored' => $count, 'ids' => $restoredIds],
            $count === 1
                ? '1 submission ripristinata.'
                : "{$count} submission ripristinate."
        );
    }

    private function canManageTrash(Request $request): bool
    {
        $actor = $request->getAttribute('user');

        return $actor instanceof User && $actor->canDeleteSubmissions();
    }

    /**
     * Ritorna 'active' | 'only' | 'with'. Per i ruoli non Super Admin forza sempre 'active'.
     *
     * @param array<string, mixed> $query
     */
    private function resolveTrashedMode(array $query, bool $canManageTrash): string
    {
        if (!$canManageTrash) {
            return 'active';
        }

        $mode = trim((string) ($query['trashed'] ?? 'active'));

        return in_array($mode, ['only', 'with'], true) ? $mode : 'active';
    }

    /**
     * @param array<string, mixed> $body
     * @return int[]
     */
    private function extractIds(array $body): array
    {
        $raw = $body['ids'] ?? null;
        if (!is_array($raw)) {
            return [];
        }

        $ids = [];
        foreach ($raw as $item) {
            $id = (int) $item;
            if ($id > 0) {
                $ids[$id] = $id;
            }
            if (count($ids) >= 200) {
                break;
            }
        }

        return array_values($ids);
    }

    /**
     * Costruisce la query filtrata per la vista globale delle submission.
     *
     * @param array<string, mixed> $query
     */
    private function filteredGlobalQuery(array $query, string $trashedMode = 'active'): Builder
    {
        $builder = Submission::query();
        if ($trashedMode === 'only') {
            $builder->onlyTrashed();
        } elseif ($trashedMode === 'with') {
            $builder->withTrashed();
        }

        if (isset($query['form_id']) && ctype_digit((string) $query['form_id']) && (int) $query['form_id'] > 0) {
            $builder->where('form_id', (int) $query['form_id']);
        }

        $projectFilter = trim((string) ($query['project_id'] ?? ''));
        if ($projectFilter === 'none') {
            $builder->whereHas('form', fn (Builder $fq) => $fq->whereNull('project_id'));
        } elseif ($projectFilter !== '' && ctype_digit($projectFilter) && (int) $projectFilter > 0) {
            $pid = (int) $projectFilter;
            $builder->whereHas('form', fn (Builder $fq) => $fq->where('project_id', $pid));
        }

        $dateFrom = trim((string) ($query['date_from'] ?? ''));
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
            $builder->where('created_at', '>=', $dateFrom . ' 00:00:00');
        }

        $dateTo = trim((string) ($query['date_to'] ?? ''));
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
            $builder->where('created_at', '<=', $dateTo . ' 23:59:59');
        }

        $origin = trim((string) ($query['origin'] ?? ''));
        if ($origin === 'live') {
            $builder->where('is_imported', false);
        } elseif ($origin === 'imported') {
            $builder->where('is_imported', true);
        }

        $status = trim((string) ($query['integration_status'] ?? ''));
        if ($status === 'errors') {
            $builder->where(function (Builder $q) {
                $q->whereNotNull('brevo_sync_error')
                    ->orWhereNotNull('notify_error')
                    ->orWhereNotNull('autoresponder_error');
            });
        } elseif ($status === 'ok') {
            $builder->whereNull('brevo_sync_error')
                ->whereNull('notify_error')
                ->whereNull('autoresponder_error');
        }

        $search = trim((string) ($query['q'] ?? ''));
        if ($search !== '') {
            $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $search) . '%';
            $builder->where(function (Builder $q) use ($like) {
                $q->whereRaw('CAST(payload AS CHAR) LIKE ?', [$like])
                    ->orWhere('source_url', 'like', $like)
                    ->orWhere('ip', 'like', $like)
                    ->orWhereHas('form', fn (Builder $fq) => $fq->where('name', 'like', $like));
            });
        }

        return $builder;
    }

    /** @return array<string, mixed> */
    private function serialize(Submission $s): array
    {
        return [
            'id' => $s->id,
            'payload' => $s->payload,
            'source_url' => $s->source_url,
            'ip' => $s->ip,
            'user_agent' => $s->user_agent,
            'brevo_synced_at' => optional($s->brevo_synced_at)->toDateTimeString(),
            'brevo_sync_error' => $s->brevo_sync_error,
            'notify_sent_at' => optional($s->notify_sent_at)->toDateTimeString(),
            'notify_error' => $s->notify_error,
            'autoresponder_sent_at' => optional($s->autoresponder_sent_at)->toDateTimeString(),
            'autoresponder_error' => $s->autoresponder_error,
            'is_imported' => (bool) $s->is_imported,
            'files' => $s->files->map(fn ($f) => $f->toPublicArray())->values()->all(),
            'created_at' => optional($s->created_at)->toDateTimeString(),
            'deleted_at' => optional($s->deleted_at)->toDateTimeString(),
            'deleted_by_label' => $s->deleted_at !== null && $s->relationLoaded('deletedByUser') && $s->deletedByUser !== null
                ? ($s->deletedByUser->name ?: $s->deletedByUser->email)
                : null,
        ];
    }

    /** @return array<string, mixed> */
    private function serializeWithForm(Submission $s): array
    {
        $data = $this->serialize($s);
        $data['form'] = $s->form ? [
            'id' => $s->form->id,
            'uuid' => $s->form->uuid,
            'name' => $s->form->name,
            'status' => $s->form->status,
            'brevo_enabled' => (bool) $s->form->brevo_enabled,
            'notify_enabled' => (bool) $s->form->notify_enabled,
            'autoresponder_enabled' => (bool) $s->form->autoresponder_enabled,
        ] : null;

        return $data;
    }
}
