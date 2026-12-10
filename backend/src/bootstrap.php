<?php

declare(strict_types=1);

use Dotenv\Dotenv;
use Ecf\Controllers\ApiKeyController;
use Ecf\Controllers\ApiV1Controller;
use Ecf\Controllers\AuditController;
use Ecf\Controllers\AuthController;
use Ecf\Controllers\BrevoController;
use Ecf\Controllers\EmbedController;
use Ecf\Controllers\FileController;
use Ecf\Controllers\FormController;
use Ecf\Controllers\MailController;
use Ecf\Controllers\McpController;
use Ecf\Controllers\ProjectController;
use Ecf\Controllers\SubmissionController;
use Ecf\Controllers\UserController;
use Ecf\Middleware\AdminCorsMiddleware;
use Ecf\Middleware\ApiKeyMiddleware;
use Ecf\Middleware\AuditMiddleware;
use Ecf\Middleware\AuthMiddleware;
use Ecf\Middleware\FormAccessMiddleware;
use Ecf\Middleware\CorsOriginMiddleware;
use Ecf\Support\Database;
use Ecf\Support\Env;
use Slim\Factory\AppFactory;

/**
 * Bootstrap dell'applicazione: carica l'ambiente, avvia Eloquent, costruisce
 * l'app Slim con middleware e rotte. Ritorna l'istanza pronta per ->run().
 */
return (static function () {
    $root = dirname(__DIR__);

    // .env (silent: in produzione le var possono arrivare dall'ambiente reale).
    if (file_exists($root . '/.env')) {
        Dotenv::createImmutable($root)->safeLoad();
    }

    // Avvia la connessione Eloquent globale.
    Database::boot();

    $app = AppFactory::create();

    // Base path quando l'app vive in una sottocartella (es. /ecf).
    // Su sottodominio dedicato (ecf.edysma.com) e in locale resta vuoto.
    $basePath = trim((string) Env::get('APP_BASE_PATH', ''));
    if ($basePath !== '') {
        $app->setBasePath('/' . trim($basePath, '/'));
    }

    // --- Middleware globali (l'ordine conta: l'ultimo aggiunto è il più esterno) ---
    // Esecuzione in ingresso: Error → Routing → BodyParsing → Audit → middleware di rotta.
    // Così AuditMiddleware riceve sia il pattern di rotta risolto sia il body JSON già parsato.
    $app->add(new AuditMiddleware());
    $app->addBodyParsingMiddleware();
    $app->addRoutingMiddleware();

    $displayErrors = Env::bool('APP_DEBUG', false);
    $app->addErrorMiddleware($displayErrors, true, true);

    // --- Rotte pubbliche di embed (CORS per-form) ---
    $app->group('/api/embed/{uuid}', function ($group) {
        $group->map(['GET', 'OPTIONS'], '/render', [EmbedController::class, 'render']);
        $group->map(['POST', 'OPTIONS'], '/submit', [EmbedController::class, 'submit']);
    })->add(new CorsOriginMiddleware());

    // --- Download file tramite link firmato a scadenza (email di notifica, API v1) ---
    // Nessun CORS né JWT: è un link da aprire nel browser, la firma HMAC fa da credenziale.
    $app->get('/api/files/{id:[0-9]+}/download', [FileController::class, 'signedDownload']);

    // --- Auth (pubbliche + profilo autenticato) ---
    $app->group('/api/auth', function ($group) {
        $group->map(['POST', 'OPTIONS'], '/login', [AuthController::class, 'login']);
        $group->map(['POST', 'OPTIONS'], '/forgot-password', [AuthController::class, 'forgotPassword']);
        $group->map(['POST', 'OPTIONS'], '/reset-password', [AuthController::class, 'resetPassword']);
        $group->post('/logout', [AuthController::class, 'logout'])->add(new AuthMiddleware());
        $group->get('/me', [AuthController::class, 'me'])->add(new AuthMiddleware());
        $group->post('/change-password', [AuthController::class, 'changePassword'])->add(new AuthMiddleware());
    })->add(new AdminCorsMiddleware());

    // --- Rotte admin progetti (lettura filtrata per tutti; gestione solo admin e super_admin) ---
    $app->group('/api/projects', function ($group) {
        $group->get('', [ProjectController::class, 'index']);
        $group->get('/{id:[0-9]+}', [ProjectController::class, 'show']);
        $group->post('', [ProjectController::class, 'store'])->add(new AuthMiddleware('manage_projects'));
        $group->put('/{id:[0-9]+}', [ProjectController::class, 'update'])->add(new AuthMiddleware('manage_projects'));
        $group->delete('/{id:[0-9]+}', [ProjectController::class, 'destroy'])->add(new AuthMiddleware('manage_projects'));
    })->add(new AuthMiddleware())->add(new AdminCorsMiddleware());

    // --- Rotte admin form (JWT live + capability RBAC per rotta) ---
    $app->group('/api/forms', function ($group) {
        $group->get('', [FormController::class, 'index']);
        $group->post('', [FormController::class, 'store'])->add(new AuthMiddleware('create_forms'));
        $group->post('/preview', [FormController::class, 'preview']);
        $group->get('/{id:[0-9]+}', [FormController::class, 'show']);
        $group->put('/{id:[0-9]+}', [FormController::class, 'update'])->add(new AuthMiddleware('edit_forms'));
        $group->patch('/{id:[0-9]+}/status', [FormController::class, 'updateStatus'])->add(new AuthMiddleware('publish_forms'));
        $group->patch('/{id:[0-9]+}/project', [FormController::class, 'updateProject'])->add(new AuthMiddleware('edit_forms'));
        $group->delete('/{id:[0-9]+}', [FormController::class, 'destroy'])->add(new AuthMiddleware('delete_forms'));
        $group->post('/{id:[0-9]+}/duplicate', [FormController::class, 'duplicate'])->add(new AuthMiddleware('create_forms'));
        $group->get('/{id:[0-9]+}/submissions', [SubmissionController::class, 'index']);
        $group->get('/{id:[0-9]+}/submissions/export', [SubmissionController::class, 'export']);
        $group->get('/{id:[0-9]+}/submissions/{sid:[0-9]+}/files/zip', [FileController::class, 'zip']);
        $group->get('/{id:[0-9]+}/submissions/{sid:[0-9]+}/files/{fid:[0-9]+}', [FileController::class, 'download']);
        $group->post('/{id:[0-9]+}/submissions/import', [SubmissionController::class, 'import'])->add(new AuthMiddleware('publish_forms'));
        $group->post('/{id:[0-9]+}/brevo/test-connection', [BrevoController::class, 'testConnection'])->add(new AuthMiddleware('publish_forms'));
        $group->get('/{id:[0-9]+}/brevo/attributes', [BrevoController::class, 'attributes'])->add(new AuthMiddleware('publish_forms'));
        $group->post('/{id:[0-9]+}/mail/test', [MailController::class, 'test'])->add(new AuthMiddleware('publish_forms'));
    })->add(new FormAccessMiddleware())->add(new AuthMiddleware())->add(new AdminCorsMiddleware());

    // Stato configurazione SMTP globale (per banner informativo nell'admin).
    $app->get('/api/mail/status', [MailController::class, 'status'])
        ->add(new AuthMiddleware())->add(new AdminCorsMiddleware());

    // Tutte le submission trasversali ai form (filtrabili e paginabili; solo admin e super_admin).
    // Archiviazione (soft-delete) e ripristino delle prove di test riservati ai soli super_admin.
    $app->group('/api/submissions', function ($group) {
        $group->get('', [SubmissionController::class, 'all']);
        $group->get('/latest', [SubmissionController::class, 'latest']);
        $group->get('/export', [SubmissionController::class, 'exportAll']);
        $group->post('/bulk-delete', [SubmissionController::class, 'bulkDelete'])->add(new AuthMiddleware('delete_submissions'));
        $group->post('/bulk-restore', [SubmissionController::class, 'bulkRestore'])->add(new AuthMiddleware('delete_submissions'));
        $group->delete('/{id:[0-9]+}', [SubmissionController::class, 'destroy'])->add(new AuthMiddleware('delete_submissions'));
        $group->post('/{id:[0-9]+}/restore', [SubmissionController::class, 'restore'])->add(new AuthMiddleware('delete_submissions'));
    })->add(new AuthMiddleware('view_all_submissions'))->add(new AdminCorsMiddleware());

    // Gestione utenti con gerarchia RBAC (solo admin e super_admin).
    $app->group('/api/users', function ($group) {
        $group->get('', [UserController::class, 'index']);
        $group->post('', [UserController::class, 'store']);
        $group->put('/{id:[0-9]+}', [UserController::class, 'update']);
        $group->post('/{id:[0-9]+}/invite', [UserController::class, 'sendInvite']);
        $group->delete('/{id:[0-9]+}', [UserController::class, 'destroy']);
    })->add(new AuthMiddleware('manage_users'))->add(new AdminCorsMiddleware());

    // Gestione chiavi API e MCP (super_admin: tutte le chiavi; admin: solo le proprie).
    $app->group('/api/api-keys', function ($group) {
        $group->get('', [ApiKeyController::class, 'index']);
        $group->post('', [ApiKeyController::class, 'store']);
        $group->patch('/{id:[0-9]+}', [ApiKeyController::class, 'update']);
        $group->delete('/{id:[0-9]+}', [ApiKeyController::class, 'destroy']);
    })->add(new AuthMiddleware('manage_api_keys'))->add(new AdminCorsMiddleware());

    // Registro attività interno (super_admin + admin esplicitamente autorizzati; prune solo super_admin).
    $app->group('/api/audit-logs', function ($group) {
        $group->get('', [AuditController::class, 'index']);
        $group->get('/latest', [AuditController::class, 'latest']);
        $group->get('/export', [AuditController::class, 'export']);
        $group->post('/prune', [AuditController::class, 'prune'])->add(new AuthMiddleware('prune_audit_logs'));
    })->add(new AuthMiddleware('view_audit_logs'))->add(new AdminCorsMiddleware());

    // --- API RESTful v1 (machine-to-machine / agenti AI, protetta da API Key con scope) ---
    $app->group('/api/v1', function ($group) {
        // Discovery pubblica dello schema e della specifica OpenAPI 3.1.
        $group->get('/schema', [ApiV1Controller::class, 'schema']);
        $group->get('/openapi.json', [ApiV1Controller::class, 'openApi']);

        // Progetti CRUD (riusa gli scope forms:read / forms:write / forms:delete).
        $group->get('/projects', [ApiV1Controller::class, 'listProjects'])
            ->add(new ApiKeyMiddleware('forms:read'));
        $group->post('/projects', [ApiV1Controller::class, 'createProject'])
            ->add(new ApiKeyMiddleware('forms:write'));
        $group->get('/projects/{id:[0-9]+}', [ApiV1Controller::class, 'getProject'])
            ->add(new ApiKeyMiddleware('forms:read'));
        $group->patch('/projects/{id:[0-9]+}', [ApiV1Controller::class, 'patchProject'])
            ->add(new ApiKeyMiddleware('forms:write'));
        $group->delete('/projects/{id:[0-9]+}', [ApiV1Controller::class, 'deleteProject'])
            ->add(new ApiKeyMiddleware('forms:delete'));

        // Form CRUD + dry-run preview + duplicazione + lettura submission.
        $group->get('/forms', [ApiV1Controller::class, 'listForms'])
            ->add(new ApiKeyMiddleware('forms:read'));
        $group->post('/forms', [ApiV1Controller::class, 'createForm'])
            ->add(new ApiKeyMiddleware('forms:write'));
        $group->post('/forms/preview', [ApiV1Controller::class, 'previewForm'])
            ->add(new ApiKeyMiddleware('forms:read'));
        $group->get('/forms/{identifier}', [ApiV1Controller::class, 'getForm'])
            ->add(new ApiKeyMiddleware('forms:read'));
        $group->patch('/forms/{identifier}', [ApiV1Controller::class, 'patchForm'])
            ->add(new ApiKeyMiddleware('forms:write'));
        $group->delete('/forms/{identifier}', [ApiV1Controller::class, 'deleteForm'])
            ->add(new ApiKeyMiddleware('forms:delete'));
        $group->post('/forms/{identifier}/duplicate', [ApiV1Controller::class, 'duplicateForm'])
            ->add(new ApiKeyMiddleware('forms:write'));
        $group->get('/forms/{identifier}/submissions', [ApiV1Controller::class, 'listSubmissions'])
            ->add(new ApiKeyMiddleware('submissions:read'));
    })->add(new AdminCorsMiddleware());

    // --- Server MCP (Model Context Protocol, Streamable HTTP stateless su /mcp) ---
    // Autenticato con le stesse Chiavi API (Bearer / X-API-Key); i singoli tool/risorse
    // vengono filtrati e verificati in base agli scope granulari della chiave.
    $app->group('/mcp', function ($group) {
        $group->post('', [McpController::class, 'handlePost'])->add(new ApiKeyMiddleware());
        $group->get('', [McpController::class, 'handleGet'])->add(new ApiKeyMiddleware());
        $group->delete('', [McpController::class, 'handleDelete'])->add(new ApiKeyMiddleware());
        $group->options('', fn ($request, $response) => $response->withStatus(204));
    })->add(new AdminCorsMiddleware());

    // Preflight OPTIONS per le rotte admin (non coperte dai metodi sopra).
    $app->options('/{routes:.+}', fn ($request, $response) => $response)
        ->add(new AdminCorsMiddleware());

    // Healthcheck semplice.
    $app->get('/health', function ($request, $response) {
        $response->getBody()->write(json_encode(['success' => true, 'service' => 'ecf']));
        return $response->withHeader('Content-Type', 'application/json');
    });

    return $app;
})();
