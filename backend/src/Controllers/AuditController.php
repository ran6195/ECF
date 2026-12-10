<?php

declare(strict_types=1);

namespace Ecf\Controllers;

use Ecf\Models\AuditLog;
use Ecf\Models\Form;
use Ecf\Models\Project;
use Ecf\Services\AuditCatalog;
use Ecf\Services\Auditor;
use Ecf\Support\Response;
use Illuminate\Database\Eloquent\Builder;
use Psr\Http\Message\ResponseInterface as Response7;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Consultazione, polling live, export CSV e pulizia del registro attività.
 * Tutte le rotte sono riservate esclusivamente ai Super Admin (view_audit_logs).
 */
final class AuditController
{
    /**
     * GET /api/audit-logs → elenco paginato e filtrabile ordinato per created_at DESC, id DESC.
     */
    public function index(Request $request, Response7 $response): Response7
    {
        $query = $request->getQueryParams();
        $page = max(1, (int) ($query['page'] ?? 1));
        $perPage = min(100, max(1, (int) ($query['per_page'] ?? 30)));

        $builder = $this->filteredQuery($query);
        $total = (clone $builder)->count();

        $rows = $builder
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->forPage($page, $perPage)
            ->get();

        $formsMap = Form::select(['id', 'name', 'status'])->orderBy('name')->get();
        $formNames = $formsMap->pluck('name', 'id')->all();
        $deletedFormNames = $this->resolveDeletedFormNames($rows->pluck('form_id')->all(), $formNames);

        $items = $rows->map(fn (AuditLog $row) => $this->serialize($row, $formNames, $deletedFormNames))->values();

        $projectsFilter = [];
        try {
            $projectsFilter = Project::select(['id', 'name'])
                ->orderBy('name')
                ->get()
                ->map(fn (Project $p) => ['id' => (int) $p->id, 'name' => $p->name])
                ->values()
                ->all();
        } catch (\Illuminate\Database\QueryException) {
            // Schema di test isolato privo di tabella `projects`.
        }

        return Response::success($response, [
            'items' => $items,
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'last_page' => (int) ceil($total / $perPage) ?: 1,
            ],
            'filters' => [
                'forms' => $formsMap->map(fn (Form $f) => ['id' => $f->id, 'name' => $f->name])->values(),
                'projects' => $projectsFilter,
                'categories' => AuditCatalog::CATEGORIES,
                'outcomes' => AuditCatalog::OUTCOMES,
                'channels' => AuditCatalog::CHANNELS,
                'retention_months' => AuditLog::RETENTION_MONTHS,
            ],
        ]);
    }

    /**
     * GET /api/audit-logs/latest?since_id= → voci più recenti per l'aggiornamento live.
     * Rotta esclusa dal registro stesso (AuditMiddleware::IGNORED_PATTERNS).
     */
    public function latest(Request $request, Response7 $response): Response7
    {
        $query = $request->getQueryParams();
        $sinceId = isset($query['since_id']) && ctype_digit((string) $query['since_id'])
            ? (int) $query['since_id']
            : 0;
        $limit = min(50, max(1, (int) ($query['limit'] ?? 30)));

        $latestId = (int) (AuditLog::max('id') ?? 0);
        if ($sinceId <= 0 || $latestId <= $sinceId) {
            return Response::success($response, [
                'latest_id' => $latestId,
                'items' => [],
            ]);
        }

        $formNames = Form::pluck('name', 'id')->all();
        $rows = $this->filteredQuery($query)
            ->where('id', '>', $sinceId)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();
        $deletedFormNames = $this->resolveDeletedFormNames($rows->pluck('form_id')->all(), $formNames);

        return Response::success($response, [
            'latest_id' => $latestId,
            'items' => $rows->map(fn (AuditLog $r) => $this->serialize($r, $formNames, $deletedFormNames))->values(),
        ]);
    }

    /**
     * GET /api/audit-logs/export → export CSV con gli stessi filtri di index().
     */
    public function export(Request $request, Response7 $response): Response7
    {
        $query = $request->getQueryParams();
        $builder = $this->filteredQuery($query)
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        $formNames = Form::pluck('name', 'id')->all();
        $exportFormIds = (clone $builder)->whereNotNull('form_id')->distinct()->pluck('form_id')->all();
        $deletedFormNames = $this->resolveDeletedFormNames($exportFormIds, $formNames);

        $headers = [
            'id',
            'data_ora',
            'request_id',
            'canale',
            'categoria',
            'azione',
            'azione_codice',
            'esito',
            'utente_nome',
            'utente_email',
            'ruolo',
            'form',
            'oggetto_tipo',
            'oggetto_id',
            'oggetto_etichetta',
            'metodo',
            'url',
            'status_http',
            'durata_ms',
            'ip',
            'properties_json',
        ];

        $stream = fopen('php://temp', 'r+');
        fputcsv($stream, $headers);

        $builder->chunk(250, function ($chunk) use ($stream, $formNames, $deletedFormNames) {
            foreach ($chunk as $r) {
                /** @var AuditLog $r */
                fputcsv($stream, [
                    $r->id,
                    $r->created_at,
                    $r->request_id,
                    AuditCatalog::channelLabel($r->channel),
                    AuditCatalog::categoryLabel($r->category),
                    AuditCatalog::actionLabel($r->action),
                    $r->action,
                    AuditCatalog::outcomeLabel($r->outcome),
                    $r->user_name ?? '',
                    $r->user_email ?? '',
                    AuditCatalog::roleLabel($r->user_role) ?? '',
                    $this->formatFormName($r, $formNames, $deletedFormNames) ?? '',
                    AuditCatalog::subjectLabel($r->subject_type) ?? '',
                    $r->subject_id ?? '',
                    $r->subject_label ?? '',
                    $r->method ?? '',
                    $r->url ?? '',
                    $r->status ?? '',
                    $r->duration_ms ?? '',
                    $r->ip ?? '',
                    $r->properties ? json_encode($r->properties, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '',
                ]);
            }
        });

        rewind($stream);
        $csv = (string) stream_get_contents($stream);
        fclose($stream);

        $filename = 'registro-attivita-' . date('Y-m-d') . '.csv';
        $response->getBody()->write($csv);

        return $response
            ->withHeader('Content-Type', 'text/csv; charset=utf-8')
            ->withHeader('Content-Disposition', 'attachment; filename="' . $filename . '"')
            ->withStatus(200);
    }

    /**
     * POST /api/audit-logs/prune → avvia manualmente la pulizia delle voci > 24 mesi.
     */
    public function prune(Request $request, Response7 $response): Response7
    {
        $deleted = AuditLog::pruneOlderThan(AuditLog::RETENTION_MONTHS);

        Auditor::instance()->record('system', 'audit.pruned', [
            'outcome' => 'ok',
            'properties' => [
                'deleted_rows' => $deleted,
                'retention_months' => AuditLog::RETENTION_MONTHS,
                'cutoff' => AuditLog::retentionCutoff(AuditLog::RETENTION_MONTHS),
                'source' => 'manual_super_admin',
            ],
        ]);

        return Response::success(
            $response,
            ['deleted_rows' => $deleted, 'retention_months' => AuditLog::RETENTION_MONTHS],
            $deleted > 0
                ? "Pulizia completata: eliminate {$deleted} voci precedenti a " . AuditLog::RETENTION_MONTHS . ' mesi.'
                : 'Nessuna voce più vecchia di ' . AuditLog::RETENTION_MONTHS . ' mesi da eliminare.'
        );
    }

    /**
     * @param array<string, mixed> $query
     */
    private function filteredQuery(array $query): Builder
    {
        $builder = AuditLog::query();

        if (isset($query['form_id']) && ctype_digit((string) $query['form_id']) && (int) $query['form_id'] > 0) {
            $builder->where('form_id', (int) $query['form_id']);
        }

        $projectFilter = trim((string) ($query['project_id'] ?? ''));
        if ($projectFilter === 'none') {
            $ids = Form::whereNull('project_id')->pluck('id')->all();
            $builder->whereIn('form_id', $ids !== [] ? $ids : [-1]);
        } elseif ($projectFilter !== '' && ctype_digit($projectFilter) && (int) $projectFilter > 0) {
            $ids = Form::where('project_id', (int) $projectFilter)->pluck('id')->all();
            $builder->whereIn('form_id', $ids !== [] ? $ids : [-1]);
        }

        $user = trim((string) ($query['user'] ?? ''));
        if ($user !== '') {
            $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $user) . '%';
            $builder->where(function (Builder $q) use ($like) {
                $q->where('user_name', 'like', $like)
                    ->orWhere('user_email', 'like', $like);
            });
        }

        $category = trim((string) ($query['category'] ?? ''));
        if ($category !== '' && array_key_exists($category, AuditCatalog::CATEGORIES)) {
            $builder->where('category', $category);
        }

        $outcome = trim((string) ($query['outcome'] ?? ''));
        if ($outcome !== '' && array_key_exists($outcome, AuditCatalog::OUTCOMES)) {
            $builder->where('outcome', $outcome);
        }

        $channel = trim((string) ($query['channel'] ?? ''));
        if ($channel !== '' && array_key_exists($channel, AuditCatalog::CHANNELS)) {
            $builder->where('channel', $channel);
        }

        // Il database ECF salva già le date in Europe/Rome (Database::boot()).
        $dateFrom = trim((string) ($query['date_from'] ?? ''));
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
            $builder->where('created_at', '>=', $dateFrom . ' 00:00:00.000');
        }

        $dateTo = trim((string) ($query['date_to'] ?? ''));
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
            $builder->where('created_at', '<=', $dateTo . ' 23:59:59.999');
        }

        $requestId = trim((string) ($query['request_id'] ?? ''));
        if ($requestId !== '') {
            $builder->where('request_id', $requestId);
        }

        $ip = trim((string) ($query['ip'] ?? ''));
        if ($ip !== '') {
            $builder->where('ip', $ip);
        }

        return $builder;
    }

    /**
     * Recupera dal registro storico l'ultimo nome noto (`subject_label`) dei form
     * che non esistono più nella tabella `forms`, evitando di mostrare solo "Form #ID".
     *
     * @param array<int, mixed> $formIds
     * @param array<int, string> $activeFormNames
     * @return array<int, string>
     */
    private function resolveDeletedFormNames(array $formIds, array $activeFormNames): array
    {
        $missing = [];
        foreach ($formIds as $id) {
            if ($id === null) {
                continue;
            }
            $intId = (int) $id;
            if ($intId > 0 && !array_key_exists($intId, $activeFormNames)) {
                $missing[$intId] = $intId;
            }
        }

        if ($missing === []) {
            return [];
        }

        $rows = AuditLog::query()
            ->where('subject_type', 'form')
            ->whereIn('form_id', array_values($missing))
            ->whereNotNull('subject_label')
            ->where('subject_label', '!=', '')
            ->orderByDesc('id')
            ->get(['form_id', 'subject_label']);

        $resolved = [];
        foreach ($rows as $row) {
            $fid = (int) $row->form_id;
            if (!isset($resolved[$fid])) {
                $resolved[$fid] = (string) $row->subject_label;
            }
        }

        return $resolved;
    }

    /**
     * @param array<int, string> $formNames
     * @param array<int, string> $deletedFormNames
     */
    private function formatFormName(AuditLog $r, array $formNames, array $deletedFormNames): ?string
    {
        if ($r->form_id === null) {
            return null;
        }

        $fid = (int) $r->form_id;
        if (isset($formNames[$fid])) {
            return $formNames[$fid];
        }

        $historical = $deletedFormNames[$fid]
            ?? ($r->subject_type === 'form' && is_string($r->subject_label) && $r->subject_label !== '' ? $r->subject_label : null);

        if ($historical !== null) {
            return "{$historical} (eliminato)";
        }

        return "Form #{$fid}";
    }

    /**
     * @param array<int, string> $formNames
     * @param array<int, string> $deletedFormNames
     * @return array<string, mixed>
     */
    private function serialize(AuditLog $r, array $formNames, array $deletedFormNames = []): array
    {
        return [
            'id' => $r->id,
            'created_at' => $r->created_at,
            'request_id' => $r->request_id,
            'channel' => $r->channel,
            'channel_label' => AuditCatalog::channelLabel($r->channel),
            'category' => $r->category,
            'category_label' => AuditCatalog::categoryLabel($r->category),
            'action' => $r->action,
            'action_label' => AuditCatalog::actionLabel($r->action),
            'user_id' => $r->user_id,
            'user_name' => $r->user_name,
            'user_email' => $r->user_email,
            'user_role' => $r->user_role,
            'user_role_label' => AuditCatalog::roleLabel($r->user_role),
            'form_id' => $r->form_id,
            'form_name' => $this->formatFormName($r, $formNames, $deletedFormNames),
            'subject_type' => $r->subject_type,
            'subject_type_label' => AuditCatalog::subjectLabel($r->subject_type),
            'subject_id' => $r->subject_id,
            'subject_label' => $r->subject_label,
            'method' => $r->method,
            'url' => $r->url,
            'status' => $r->status,
            'outcome' => $r->outcome,
            'outcome_label' => AuditCatalog::outcomeLabel($r->outcome),
            'duration_ms' => $r->duration_ms,
            'ip' => $r->ip,
            'user_agent' => $r->user_agent,
            'properties' => $r->properties,
        ];
    }
}
