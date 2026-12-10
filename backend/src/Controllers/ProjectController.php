<?php

declare(strict_types=1);

namespace Ecf\Controllers;

use Ecf\Models\Project;
use Ecf\Models\User;
use Ecf\Services\ProjectService;
use Ecf\Support\Response;
use Psr\Http\Message\ResponseInterface as Response7;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Gestione Progetti nel pannello admin (/api/projects).
 * - Lettura lista: accessibile a tutti gli utenti autenticati (filtrata per Viewer/Editor ristretti).
 * - Creazione, modifica ed eliminazione: riservate ad Admin e Super Admin (`manage_projects`).
 */
final class ProjectController
{
    /** GET /api/projects → elenco progetti visibili con conteggio form e submission. */
    public function index(Request $request, Response7 $response): Response7
    {
        /** @var User|null $user */
        $user = $request->getAttribute('user');
        $items = (new ProjectService())->listWithStats($user);

        return Response::success($response, $items);
    }

    /** GET /api/projects/{id} → dettaglio progetto + elenco sintetico form collegati. */
    public function show(Request $request, Response7 $response, array $args): Response7
    {
        $project = Project::find((int) $args['id']);
        if ($project === null) {
            return Response::error($response, 'Progetto non trovato.', 404);
        }

        /** @var User|null $user */
        $user = $request->getAttribute('user');
        $allowedFormIds = $user?->restrictedFormIds();
        $formsQuery = $project->forms()->withCount('submissions');
        if ($allowedFormIds !== null) {
            $formsQuery->whereIn('id', $allowedFormIds !== [] ? $allowedFormIds : [-1]);
        }
        $forms = $formsQuery->get();

        $service = new ProjectService();
        $data = $service->serialize($project, [
            'forms_count' => $forms->count(),
            'active_forms_count' => $forms->where('status', 'active')->count(),
            'submissions_count' => (int) $forms->sum('submissions_count'),
        ]);
        $data['forms'] = $forms->map(fn ($f) => [
            'id' => $f->id,
            'uuid' => $f->uuid,
            'name' => $f->name,
            'status' => $f->status,
            'submissions_count' => (int) ($f->submissions_count ?? 0),
        ])->values();

        return Response::success($response, $data);
    }

    /** POST /api/projects → crea un nuovo progetto. */
    public function store(Request $request, Response7 $response): Response7
    {
        $body = (array) ($request->getParsedBody() ?? []);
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

    /** PUT /api/projects/{id} → aggiorna anagrafica e default di un progetto. */
    public function update(Request $request, Response7 $response, array $args): Response7
    {
        $project = Project::find((int) $args['id']);
        if ($project === null) {
            return Response::error($response, 'Progetto non trovato.', 404);
        }

        $body = (array) ($request->getParsedBody() ?? []);
        $service = new ProjectService();
        $errors = $service->validate($body, false);
        if ($errors !== []) {
            return Response::validationError($response, $errors);
        }

        $project->fill($service->extractAttributes($body, false));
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

    /**
     * DELETE /api/projects/{id} → elimina il progetto SENZA eliminare i suoi form
     * (vengono spostati automaticamente in "Senza progetto").
     */
    public function destroy(Request $request, Response7 $response, array $args): Response7
    {
        $project = Project::find((int) $args['id']);
        if ($project === null) {
            return Response::error($response, 'Progetto non trovato.', 404);
        }

        $detached = (new ProjectService())->deleteAndDetachForms($project);

        $msg = $detached > 0
            ? "Progetto eliminato. {$detached} form spostati in «Senza progetto»."
            : 'Progetto eliminato.';

        return Response::success($response, ['detached_forms' => $detached], $msg);
    }
}
