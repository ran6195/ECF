<?php

declare(strict_types=1);

namespace Ecf\Controllers;

use Ecf\Models\Form;
use Ecf\Models\Submission;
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

        $builder = $this->filteredGlobalQuery($query);
        $total = (clone $builder)->count();

        $items = $builder
            ->with('form:id,uuid,name,status,brevo_enabled,notify_enabled,autoresponder_enabled')
            ->orderByDesc('id')
            ->forPage($page, $perPage)
            ->get()
            ->map(fn (Submission $s) => $this->serializeWithForm($s))
            ->values();

        $forms = Form::select(['id', 'name', 'status'])
            ->orderBy('name')
            ->get()
            ->map(fn (Form $f) => ['id' => $f->id, 'name' => $f->name, 'status' => $f->status])
            ->values();

        return Response::success($response, [
            'items' => $items,
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'last_page' => (int) ceil($total / $perPage) ?: 1,
            ],
            'forms' => $forms,
        ]);
    }

    /**
     * GET /api/submissions/export → esporta in CSV piatto (una colonna per ogni campo del payload,
     * senza colonna payload_json) le submission globali con gli stessi filtri di all().
     */
    public function exportAll(Request $request, Response7 $response): Response7
    {
        $query = $request->getQueryParams();
        $baseBuilder = $this->filteredGlobalQuery($query);

        // 1) Raccoglie l'unione ordinata delle chiavi payload: prima i campi definiti sui form
        //    coinvolti (nel loro sort_order), poi eventuali chiavi extra storiche importate.
        $formIds = (clone $baseBuilder)->distinct()->pluck('form_id')->filter()->values()->all();
        $payloadKeys = [];
        $seenKeys = [];

        if ($formIds !== []) {
            $formsWithFields = Form::with('fields')->whereIn('id', $formIds)->get();
            foreach ($formsWithFields as $f) {
                foreach ($f->fields as $field) {
                    if (!isset($seenKeys[$field->key])) {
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

        $headers = array_merge(
            ['id', 'form_id', 'form_name', 'origine_dati', 'created_at'],
            $payloadKeys,
            [
                'source_url',
                'ip',
                'brevo_synced_at',
                'brevo_sync_error',
                'notify_sent_at',
                'notify_error',
                'autoresponder_sent_at',
                'autoresponder_error',
            ]
        );

        $stream = fopen('php://temp', 'r+');
        // BOM UTF-8 per apertura corretta in Excel con caratteri accentati italiani.
        fwrite($stream, "\xEF\xBB\xBF");
        fputcsv($stream, $headers);

        $builder = (clone $baseBuilder)
            ->with('form:id,name')
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        $builder->chunk(200, function ($chunk) use ($stream, $payloadKeys) {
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
                fputcsv($stream, $row);
            }
        });

        rewind($stream);
        $csv = stream_get_contents($stream);
        fclose($stream);

        $filename = 'submissions-tutte-' . date('Y-m-d') . '.csv';
        $response->getBody()->write((string) $csv);

        return $response
            ->withHeader('Content-Type', 'text/csv; charset=utf-8')
            ->withHeader('Content-Disposition', 'attachment; filename="' . $filename . '"')
            ->withStatus(200);
    }

    /** GET /api/forms/{id}/submissions?page=&per_page=&origin= → lista paginata. */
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

        $allCount = $form->submissions()->count();
        $importedCount = $form->submissions()->where('is_imported', true)->count();
        $liveCount = max(0, $allCount - $importedCount);

        $builder = $form->submissions();
        if ($origin === 'live') {
            $builder->where('is_imported', false);
        } elseif ($origin === 'imported') {
            $builder->where('is_imported', true);
        }

        $total = (clone $builder)->count();
        $items = $builder
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->forPage($page, $perPage)
            ->get()
            ->map(fn (Submission $s) => $this->serialize($s));

        return Response::success($response, [
            'items' => $items,
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'last_page' => (int) ceil($total / $perPage) ?: 1,
            ],
            'counts' => [
                'all' => $allCount,
                'live' => $liveCount,
                'imported' => $importedCount,
            ],
            // Le chiavi dei campi: utile all'admin per costruire le colonne e la mappatura import.
            'form_name' => $form->name,
            'fields' => $form->fields->map(fn ($f) => ['key' => $f->key, 'label' => $f->label, 'type' => $f->type])->values(),
            // Dice all'admin quali colonne di stato integrazioni/email mostrare.
            'brevo_enabled' => $form->brevo_enabled,
            'notify_enabled' => $form->notify_enabled,
            'autoresponder_enabled' => $form->autoresponder_enabled,
        ]);
    }

    /** GET /api/forms/{id}/submissions/export?origin= → CSV piatto (campi form + eventuali colonne extra storiche). */
    public function export(Request $request, Response7 $response, array $args): Response7
    {
        $form = Form::with('fields')->find((int) $args['id']);
        if ($form === null) {
            return Response::error($response, 'Form non trovato.', 404);
        }

        $query = $request->getQueryParams();
        $origin = trim((string) ($query['origin'] ?? ''));

        $baseBuilder = $form->submissions();
        if ($origin === 'live') {
            $baseBuilder->where('is_imported', false);
        } elseif ($origin === 'imported') {
            $baseBuilder->where('is_imported', true);
        }

        $fieldKeys = $form->fields->pluck('key')->all();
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

        $headers = array_merge(['id', 'origine_dati', 'created_at'], $fieldKeys, ['source_url', 'ip']);

        $stream = fopen('php://temp', 'r+');
        fwrite($stream, "\xEF\xBB\xBF");
        fputcsv($stream, $headers);

        (clone $baseBuilder)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->chunk(200, function ($chunk) use ($stream, $fieldKeys) {
                foreach ($chunk as $s) {
                    $payload = is_array($s->payload) ? $s->payload : [];
                    $row = [$s->id, $s->is_imported ? 'Importato' : 'Nuovo (ECF)', optional($s->created_at)->toDateTimeString()];
                    foreach ($fieldKeys as $key) {
                        $row[] = $this->formatCsvPayloadValue($payload[$key] ?? null);
                    }
                    $row[] = $s->source_url ?? '';
                    $row[] = $s->ip ?? '';
                    fputcsv($stream, $row);
                }
            });

        rewind($stream);
        $csv = stream_get_contents($stream);
        fclose($stream);

        $filename = 'submissions-' . preg_replace('/[^a-z0-9]+/i', '-', $form->name) . '.csv';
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
     * Costruisce la query filtrata per la vista globale delle submission.
     *
     * @param array<string, mixed> $query
     */
    private function filteredGlobalQuery(array $query): Builder
    {
        $builder = Submission::query();

        if (isset($query['form_id']) && ctype_digit((string) $query['form_id']) && (int) $query['form_id'] > 0) {
            $builder->where('form_id', (int) $query['form_id']);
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
            'created_at' => optional($s->created_at)->toDateTimeString(),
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
