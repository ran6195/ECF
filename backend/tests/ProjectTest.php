<?php

declare(strict_types=1);

namespace Ecf\Tests;

use Ecf\Controllers\ApiV1Controller;
use Ecf\Controllers\AuditController;
use Ecf\Controllers\FormController;
use Ecf\Controllers\McpController;
use Ecf\Controllers\ProjectController;
use Ecf\Controllers\SubmissionController;
use Ecf\Controllers\UserController;
use Ecf\Middleware\ApiKeyMiddleware;
use Ecf\Middleware\AuditMiddleware;
use Ecf\Middleware\AuthMiddleware;
use Ecf\Middleware\FormAccessMiddleware;
use Ecf\Models\ApiKey;
use Ecf\Models\AuditLog;
use Ecf\Models\Form;
use Ecf\Models\Project;
use Ecf\Models\Submission;
use Ecf\Models\User;
use Ecf\Services\Auditor;
use Ecf\Support\Jwt;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\Schema\Blueprint;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Suite end-to-end per la funzionalità Progetti:
 * - CRUD admin (/api/projects) + RBAC (manage_projects solo Admin/Super Admin),
 * - eliminazione progetto che scollega i form (ON DELETE SET NULL, mai cancellazione form),
 * - precompilazione default progetto (CORS e destinatari notifica) su creazione form admin, API v1 e MCP,
 * - assegnazione progetti a Viewer/Editor (`project_user` in unione con `form_user`, e sicurezza su progetto vuoto),
 * - filtri per progetto su Form, Submission e Registro attività,
 * - CRUD Progetti via API v1 e tool/risorse MCP.
 */
final class ProjectTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        date_default_timezone_set('Europe/Rome');
        $_ENV['JWT_SECRET'] = 'test-projects-jwt-secret-key-32-chars-minimum!';
        $_SERVER['JWT_SECRET'] = $_ENV['JWT_SECRET'];
        $_ENV['APP_URL'] = 'https://ecf.edysma.com';
        $_SERVER['APP_URL'] = $_ENV['APP_URL'];

        $capsule = new Capsule();
        $capsule->addConnection([
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        $capsule->setAsGlobal();
        $capsule->bootEloquent();

        $txManager = new DatabaseTransactionsManager();
        $capsule->getContainer()->instance('db.transactions', $txManager);
        $capsule->getConnection()->setTransactionManager($txManager);

        $schema = $capsule->schema();

        $schema->create('users', function (Blueprint $t) {
            $t->id();
            $t->string('email', 190)->unique();
            $t->string('name', 190)->nullable();
            $t->string('password_hash', 255);
            $t->string('role', 32)->default('viewer');
            $t->boolean('is_active')->default(true);
            $t->boolean('can_view_audit_logs')->default(false);
            $t->unsignedBigInteger('parent_id')->nullable();
            $t->unsignedInteger('token_version')->default(1);
            $t->timestamp('last_login_at')->nullable();
            $t->timestamps();
        });

        $schema->create('projects', function (Blueprint $t) {
            $t->id();
            $t->string('name', 190);
            $t->text('description')->nullable();
            $t->text('default_allowed_origins')->nullable();
            $t->text('default_notify_recipients')->nullable();
            $t->text('default_notify_cc')->nullable();
            $t->text('default_notify_bcc')->nullable();
            $t->string('default_notify_from_name', 190)->nullable();
            $t->string('default_notify_from_email', 190)->nullable();
            $t->string('default_autoresponder_from_name', 190)->nullable();
            $t->string('default_autoresponder_from_email', 190)->nullable();
            $t->string('default_autoresponder_reply_to', 190)->nullable();
            $t->timestamps();
        });

        $schema->create('forms', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('project_id')->nullable();
            $t->string('uuid', 36)->unique();
            $t->string('name', 190);
            $t->text('description')->nullable();
            $t->string('success_message', 255)->nullable();
            $t->string('redirect_url', 500)->nullable();
            $t->text('allowed_origins')->nullable();
            $t->text('style')->nullable();
            $t->boolean('recaptcha_enabled')->default(false);
            $t->string('recaptcha_site_key', 190)->nullable();
            $t->string('recaptcha_secret_key', 190)->nullable();
            $t->boolean('brevo_enabled')->default(false);
            $t->string('brevo_api_key', 190)->nullable();
            $t->unsignedInteger('brevo_list_id')->nullable();
            $t->text('brevo_field_mapping')->nullable();
            $t->boolean('notify_enabled')->default(false);
            $t->text('notify_recipients')->nullable();
            $t->text('notify_cc')->nullable();
            $t->text('notify_bcc')->nullable();
            $t->string('notify_from_name', 190)->nullable();
            $t->string('notify_from_email', 190)->nullable();
            $t->string('notify_subject', 190)->nullable();
            $t->string('notify_reply_to_field', 100)->nullable();
            $t->text('notify_body')->nullable();
            $t->boolean('autoresponder_enabled')->default(false);
            $t->string('autoresponder_email_field', 100)->nullable();
            $t->string('autoresponder_from_name', 190)->nullable();
            $t->string('autoresponder_from_email', 190)->nullable();
            $t->string('autoresponder_reply_to', 190)->nullable();
            $t->string('autoresponder_subject', 190)->nullable();
            $t->text('autoresponder_body')->nullable();
            $t->boolean('spam_alert_enabled')->default(true);
            $t->unsignedSmallInteger('spam_alert_threshold')->default(5);
            $t->unsignedSmallInteger('spam_alert_window_minutes')->default(60);
            $t->unsignedSmallInteger('spam_alert_cooldown_minutes')->default(60);
            $t->text('spam_alert_recipients')->nullable();
            $t->unsignedSmallInteger('file_retention_months')->nullable();
            $t->string('status', 20)->default('draft');
            $t->timestamps();
        });

        $schema->create('form_fields', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('form_id');
            $t->string('key', 64);
            $t->string('label', 190);
            $t->string('type', 32);
            $t->boolean('required')->default(false);
            $t->string('placeholder', 190)->nullable();
            $t->text('options')->nullable();
            $t->text('validation')->nullable();
            $t->text('content')->nullable();
            $t->string('help', 500)->nullable();
            $t->integer('sort_order')->default(0);
            $t->timestamps();
        });

        $schema->create('submissions', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('form_id');
            $t->text('payload');
            $t->string('source_url', 500)->nullable();
            $t->string('ip', 45)->nullable();
            $t->string('user_agent', 255)->nullable();
            $t->timestamp('brevo_synced_at')->nullable();
            $t->string('brevo_sync_error', 500)->nullable();
            $t->timestamp('notify_sent_at')->nullable();
            $t->string('notify_error', 500)->nullable();
            $t->timestamp('autoresponder_sent_at')->nullable();
            $t->string('autoresponder_error', 500)->nullable();
            $t->boolean('is_imported')->default(false);
            $t->timestamp('created_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
            $t->unsignedBigInteger('deleted_by')->nullable();
        });

        $schema->create('submission_files', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('submission_id');
            $t->unsignedBigInteger('form_id');
            $t->string('field_key', 100);
            $t->string('original_name', 190);
            $t->string('stored_path', 255);
            $t->string('mime', 100);
            $t->unsignedInteger('size');
            $t->string('sha256', 64);
            $t->timestamp('created_at')->nullable();
        });

        $schema->create('form_user', function (Blueprint $t) {
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('form_id');
            $t->timestamp('created_at')->nullable();
        });

        $schema->create('project_user', function (Blueprint $t) {
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('project_id');
            $t->timestamp('created_at')->nullable();
        });

        $schema->create('api_keys', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('name', 120);
            $t->string('key_prefix', 24);
            $t->string('key_hash', 64)->unique();
            $t->text('scopes');
            $t->timestamp('expires_at')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamp('revoked_at')->nullable();
            $t->timestamps();
        });

        $schema->create('audit_logs', function (Blueprint $t) {
            $t->id();
            $t->string('created_at', 26);
            $t->string('request_id', 36);
            $t->string('channel', 10);
            $t->string('category', 16);
            $t->string('action', 100);
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('user_name', 190)->nullable();
            $t->string('user_email', 190)->nullable();
            $t->string('user_role', 32)->nullable();
            $t->unsignedBigInteger('form_id')->nullable();
            $t->string('subject_type', 40)->nullable();
            $t->unsignedBigInteger('subject_id')->nullable();
            $t->string('subject_label', 190)->nullable();
            $t->string('method', 10)->nullable();
            $t->string('url', 500)->nullable();
            $t->smallInteger('status')->nullable();
            $t->string('outcome', 12);
            $t->unsignedInteger('duration_ms')->nullable();
            $t->string('ip', 45)->nullable();
            $t->string('user_agent', 255)->nullable();
            $t->text('properties')->nullable();
        });
    }

    protected function setUp(): void
    {
        Auditor::reset();
        foreach (['audit_logs', 'project_user', 'form_user', 'submission_files', 'submissions', 'form_fields', 'forms', 'projects', 'api_keys', 'users'] as $table) {
            Capsule::table($table)->delete();
        }
    }

    private function createUser(string $role, string $email): User
    {
        return Auditor::instance()->withoutAuditing(function () use ($role, $email): User {
            $u = new User([
                'email' => $email,
                'name' => ucfirst($role),
                'password_hash' => password_hash('Secret123!', PASSWORD_DEFAULT),
                'role' => $role,
                'is_active' => true,
                'token_version' => 1,
            ]);
            $u->save();

            return $u;
        });
    }

    /** @param string[] $scopes */
    private function createApiKey(array $scopes): string
    {
        $gen = ApiKey::generate();
        Auditor::instance()->withoutAuditing(function () use ($gen, $scopes): void {
            ApiKey::create([
                'name' => 'Test Key',
                'key_prefix' => $gen['prefix'],
                'key_hash' => $gen['hash'],
                'scopes' => $scopes,
            ]);
        });

        return $gen['plain'];
    }

    private function makeApp(): \Slim\App
    {
        $app = AppFactory::create();
        $app->add(new AuditMiddleware(flushImmediately: true));
        $app->addBodyParsingMiddleware();
        $app->addRoutingMiddleware();

        $app->group('/api/projects', function ($group) {
            $group->get('', [ProjectController::class, 'index']);
            $group->get('/{id:[0-9]+}', [ProjectController::class, 'show']);
            $group->post('', [ProjectController::class, 'store'])->add(new AuthMiddleware('manage_projects'));
            $group->put('/{id:[0-9]+}', [ProjectController::class, 'update'])->add(new AuthMiddleware('manage_projects'));
            $group->delete('/{id:[0-9]+}', [ProjectController::class, 'destroy'])->add(new AuthMiddleware('manage_projects'));
        })->add(new AuthMiddleware());

        $app->group('/api/forms', function ($group) {
            $group->get('', [FormController::class, 'index']);
            $group->post('', [FormController::class, 'store'])->add(new AuthMiddleware('create_forms'));
            $group->get('/{id:[0-9]+}', [FormController::class, 'show']);
            $group->patch('/{id:[0-9]+}/project', [FormController::class, 'updateProject'])->add(new AuthMiddleware('edit_forms'));
        })->add(new FormAccessMiddleware())->add(new AuthMiddleware());

        $app->get('/api/submissions', [SubmissionController::class, 'all'])->add(new AuthMiddleware('view_all_submissions'));
        $app->get('/api/audit-logs', [AuditController::class, 'index'])->add(new AuthMiddleware('view_audit_logs'));

        $app->group('/api/users', function ($group) {
            $group->get('', [UserController::class, 'index']);
            $group->post('', [UserController::class, 'store']);
            $group->put('/{id:[0-9]+}', [UserController::class, 'update']);
        })->add(new AuthMiddleware('manage_users'));

        $app->group('/api/v1', function ($group) {
            $group->get('/projects', [ApiV1Controller::class, 'listProjects'])->add(new ApiKeyMiddleware('forms:read'));
            $group->post('/projects', [ApiV1Controller::class, 'createProject'])->add(new ApiKeyMiddleware('forms:write'));
            $group->patch('/projects/{id:[0-9]+}', [ApiV1Controller::class, 'patchProject'])->add(new ApiKeyMiddleware('forms:write'));
            $group->delete('/projects/{id:[0-9]+}', [ApiV1Controller::class, 'deleteProject'])->add(new ApiKeyMiddleware('forms:delete'));
            $group->get('/forms', [ApiV1Controller::class, 'listForms'])->add(new ApiKeyMiddleware('forms:read'));
            $group->post('/forms', [ApiV1Controller::class, 'createForm'])->add(new ApiKeyMiddleware('forms:write'));
        });

        $app->post('/mcp', [McpController::class, 'handlePost'])->add(new ApiKeyMiddleware());

        return $app;
    }

    /** @param array<string, mixed>|null $body */
    private function jwtRequest(User $user, string $method, string $path, ?array $body = null): ResponseInterface
    {
        $jwt = Jwt::issue([
            'sub' => $user->id,
            'email' => $user->email,
            'role' => $user->normalizedRole(),
            'tv' => (int) $user->token_version,
        ]);

        $req = (new ServerRequestFactory())->createServerRequest($method, $path)
            ->withHeader('Authorization', 'Bearer ' . $jwt);

        if ($body !== null) {
            $req->getBody()->write((string) json_encode($body));
            $req->getBody()->rewind();
            $req = $req->withHeader('Content-Type', 'application/json');
        }

        return $this->makeApp()->handle($req);
    }

    /** @param array<string, mixed>|null $body */
    private function apiRequest(string $token, string $method, string $path, ?array $body = null): ResponseInterface
    {
        $req = (new ServerRequestFactory())->createServerRequest($method, $path)
            ->withHeader('Authorization', 'Bearer ' . $token);

        if ($body !== null) {
            $req->getBody()->write((string) json_encode($body));
            $req->getBody()->rewind();
            $req = $req->withHeader('Content-Type', 'application/json');
        }

        return $this->makeApp()->handle($req);
    }

    /** @return array<string, mixed> */
    private function json(ResponseInterface $res): array
    {
        $decoded = json_decode((string) $res->getBody(), true);
        self::assertIsArray($decoded);

        return $decoded;
    }

    public function testProjectCrudDefaultsPrefillAndDetachOnDelete(): void
    {
        $admin = $this->createUser(User::ROLE_ADMIN, 'admin@edysma.test');
        $editor = $this->createUser(User::ROLE_EDITOR, 'editor@edysma.test');

        // Editor non può creare progetti (403)
        self::assertSame(403, $this->jwtRequest($editor, 'POST', '/api/projects', ['name' => 'No'])->getStatusCode());

        // Admin crea un progetto con default CORS e destinatari notifica
        $resCreate = $this->jwtRequest($admin, 'POST', '/api/projects', [
            'name' => 'Nasole Consulting',
            'description' => 'Campagne 2026',
            'default_allowed_origins' => ['https://www.nasoleconsulting.com/', 'https://nasoleconsulting.com'],
            'default_notify_recipients' => ['Info@NasoleConsulting.com'],
        ]);
        self::assertSame(201, $resCreate->getStatusCode());
        $project = $this->json($resCreate)['data'];
        self::assertSame(['https://www.nasoleconsulting.com', 'https://nasoleconsulting.com'], $project['default_allowed_origins']);
        self::assertSame(['info@nasoleconsulting.com'], $project['default_notify_recipients']);

        // Creando un form nel progetto senza specificare CORS/notifiche → precompilati dai default!
        $resForm = $this->jwtRequest($admin, 'POST', '/api/forms', [
            'project_id' => $project['id'],
            'name' => 'Consulenza Holding',
            'status' => 'active',
            'fields' => [
                ['key' => 'email', 'label' => 'Email', 'type' => 'email', 'required' => true],
            ],
        ]);
        self::assertSame(201, $resForm->getStatusCode());
        $formData = $this->json($resForm)['data'];
        self::assertSame($project['id'], $formData['project_id']);
        self::assertSame(['https://www.nasoleconsulting.com', 'https://nasoleconsulting.com'], $formData['allowed_origins']);
        self::assertTrue($formData['notify_enabled']);
        self::assertSame(['info@nasoleconsulting.com'], $formData['notify_recipients']);

        // Eliminando il progetto, il form NON viene eliminato ma spostato in "Senza progetto" (project_id = null)
        $resDel = $this->jwtRequest($admin, 'DELETE', '/api/projects/' . $project['id']);
        self::assertSame(200, $resDel->getStatusCode());
        self::assertSame(1, $this->json($resDel)['data']['detached_forms']);

        $freshForm = Form::find($formData['id']);
        self::assertNotNull($freshForm);
        self::assertNull($freshForm->project_id);
        self::assertNull(Project::find($project['id']));
    }

    public function testViewerAssignedToProjectSeesFutureFormsAndUnionWithIndividualFormsAndZeroOnEmptyProject(): void
    {
        $admin = $this->createUser(User::ROLE_ADMIN, 'admin@edysma.test');
        $viewer = $this->createUser(User::ROLE_VIEWER, 'cliente@edysma.test');

        $projA = Project::create(['name' => 'Cliente A']);
        $projB = Project::create(['name' => 'Cliente B']);
        $projEmpty = Project::create(['name' => 'Progetto Vuoto']);

        $formA1 = Form::create(['project_id' => $projA->id, 'uuid' => '11111111-1111-4111-8111-111111111111', 'name' => 'Form A1', 'status' => 'active']);
        $formB1 = Form::create(['project_id' => $projB->id, 'uuid' => '22222222-2222-4222-8222-222222222222', 'name' => 'Form B1', 'status' => 'active']);
        $formExtra = Form::create(['project_id' => null, 'uuid' => '33333333-3333-4333-8333-333333333333', 'name' => 'Form Extra', 'status' => 'active']);

        // 1. Assegna il Viewer al SOLO progetto vuoto → deve vedere 0 form (MAI tutti!)
        $resAssignEmpty = $this->jwtRequest($admin, 'PUT', '/api/users/' . $viewer->id, [
            'project_ids' => [$projEmpty->id],
            'form_ids' => [],
        ]);
        self::assertSame(200, $resAssignEmpty->getStatusCode());
        $listEmpty = $this->json($this->jwtRequest($viewer, 'GET', '/api/forms'))['data'];
        self::assertCount(0, $listEmpty);
        // FormAccessMiddleware restituisce 404 (non 403) per non esporre l'esistenza di form altrui.
        self::assertSame(404, $this->jwtRequest($viewer, 'GET', '/api/forms/' . $formB1->id)->getStatusCode());

        // 2. Assegna Progetto A + Form Extra (unione)
        $resAssignUnion = $this->jwtRequest($admin, 'PUT', '/api/users/' . $viewer->id, [
            'project_ids' => [$projA->id],
            'form_ids' => [$formExtra->id],
        ]);
        self::assertSame(200, $resAssignUnion->getStatusCode());

        // Crea un NUOVO form futuro nel Progetto A: il Viewer lo vede subito automaticamente!
        $formA2 = Form::create(['project_id' => $projA->id, 'uuid' => '44444444-4444-4444-8444-444444444444', 'name' => 'Form A2 Futuro', 'status' => 'active']);

        $visibleIds = array_column($this->json($this->jwtRequest($viewer, 'GET', '/api/forms'))['data'], 'id');
        self::assertEqualsCanonicalizing([$formA1->id, $formA2->id, $formExtra->id], $visibleIds);
        self::assertNotContains($formB1->id, $visibleIds);

        // Verifica anche che il Viewer veda solo il proprio Progetto A su GET /api/projects
        $visibleProjectIds = array_column($this->json($this->jwtRequest($viewer, 'GET', '/api/projects'))['data'], 'id');
        self::assertSame([$projA->id], $visibleProjectIds);

        // Evento audit user.projects_assigned registrato
        self::assertGreaterThanOrEqual(1, AuditLog::where('action', 'user.projects_assigned')->count());
    }

    public function testApiV1McpAndGlobalFiltersByProject(): void
    {
        $super = $this->createUser(User::ROLE_SUPER_ADMIN, 'super@edysma.test');
        $token = $this->createApiKey(['forms:read', 'forms:write', 'forms:publish', 'forms:delete']);

        // 1. Crea progetto via MCP
        $resMcpProj = $this->apiRequest($token, 'POST', '/mcp', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => [
                'name' => 'create_project',
                'arguments' => [
                    'name' => 'Mira Arredo Bagno',
                    'default_allowed_origins' => ['https://www.arredobagnomira.it'],
                    'default_notify_recipients' => ['info@mira-srl.it'],
                ],
            ],
        ]);
        self::assertSame(200, $resMcpProj->getStatusCode());
        $mcpProj = json_decode((string) $this->json($resMcpProj)['result']['content'][0]['text'], true);
        $projectId = (int) $mcpProj['id'];

        // 2. Crea form via API v1 nel progetto → eredita CORS e destinatari, zero warnings anche se active!
        $resV1Form = $this->apiRequest($token, 'POST', '/api/v1/forms', [
            'project_id' => $projectId,
            'name' => 'Contatti Mira',
            'status' => 'active',
            'fields' => [
                ['key' => 'email', 'label' => 'Email', 'type' => 'email', 'required' => true],
            ],
        ]);
        self::assertSame(201, $resV1Form->getStatusCode());
        $v1Form = $this->json($resV1Form)['data'];
        self::assertSame($projectId, $v1Form['project_id']);
        self::assertSame('Mira Arredo Bagno', $v1Form['project']['name'] ?? null);
        self::assertTrue($v1Form['notify_enabled']);
        self::assertSame(['info@mira-srl.it'], $v1Form['notify_recipients']);
        self::assertSame([], $v1Form['warnings']);

        // Form senza progetto per verificare il filtro
        $orphanForm = Form::create([
            'project_id' => null,
            'uuid' => '55555555-5555-4555-8555-555555555555',
            'name' => 'Orfano',
            'status' => 'active',
        ]);

        Submission::create(['form_id' => $v1Form['id'], 'payload' => ['email' => 'mira@test.it'], 'created_at' => '2026-12-10 10:00:00']);
        Submission::create(['form_id' => $orphanForm->id, 'payload' => ['email' => 'orfano@test.it'], 'created_at' => '2026-12-10 10:01:00']);

        // 3. Filtro ?project_id= su GET /api/v1/forms, GET /api/submissions e GET /api/audit-logs
        $v1Filtered = $this->json($this->apiRequest($token, 'GET', "/api/v1/forms?project_id={$projectId}"))['data']['items'];
        self::assertCount(1, $v1Filtered);
        self::assertSame($v1Form['id'], $v1Filtered[0]['id']);

        $subsProject = $this->json($this->jwtRequest($super, 'GET', "/api/submissions?project_id={$projectId}"))['data']['items'];
        self::assertCount(1, $subsProject);
        self::assertSame($v1Form['id'], $subsProject[0]['form']['id']);

        $subsNone = $this->json($this->jwtRequest($super, 'GET', '/api/submissions?project_id=none'))['data']['items'];
        self::assertCount(1, $subsNone);
        self::assertSame($orphanForm->id, $subsNone[0]['form']['id']);

        $auditProject = $this->json($this->jwtRequest($super, 'GET', "/api/audit-logs?project_id={$projectId}"))['data'];
        self::assertNotEmpty($auditProject['items']);
        self::assertNotEmpty($auditProject['filters']['projects']);
        foreach ($auditProject['items'] as $row) {
            self::assertSame($v1Form['id'], $row['form_id']);
        }

        // 4. Risorsa MCP ecf://projects
        $resMcpRes = $this->apiRequest($token, 'POST', '/mcp', [
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'resources/read',
            'params' => ['uri' => 'ecf://projects'],
        ]);
        self::assertSame(200, $resMcpRes->getStatusCode());
        $projectsRes = json_decode((string) $this->json($resMcpRes)['result']['contents'][0]['text'], true);
        self::assertCount(1, $projectsRes['projects']);
        self::assertSame('Mira Arredo Bagno', $projectsRes['projects'][0]['name']);
    }

    public function testPatchFormProjectMovesFormBetweenProjectsAndEnforcesRbac(): void
    {
        $editor = $this->createUser(User::ROLE_EDITOR, 'editor@edysma.test');
        $viewer = $this->createUser(User::ROLE_VIEWER, 'viewer@edysma.test');

        $projA = Project::create(['name' => 'Progetto A']);
        $projB = Project::create(['name' => 'Progetto B']);
        $form = Form::create([
            'project_id' => $projA->id,
            'uuid' => '66666666-6666-4666-8666-666666666666',
            'name' => 'Form Mobile',
            'status' => 'draft',
        ]);

        // Viewer (senza edit_forms) → 403
        self::assertSame(
            403,
            $this->jwtRequest($viewer, 'PATCH', "/api/forms/{$form->id}/project", ['project_id' => $projB->id])->getStatusCode()
        );

        // Progetto inesistente → 422
        self::assertSame(
            422,
            $this->jwtRequest($editor, 'PATCH', "/api/forms/{$form->id}/project", ['project_id' => 99999])->getStatusCode()
        );

        // Sposta da Progetto A a Progetto B → 200
        $resMove = $this->jwtRequest($editor, 'PATCH', "/api/forms/{$form->id}/project", ['project_id' => $projB->id]);
        self::assertSame(200, $resMove->getStatusCode());
        $moveData = $this->json($resMove)['data'];
        self::assertSame($projB->id, $moveData['project_id']);
        self::assertSame('Progetto B', $moveData['project_name']);
        self::assertSame($projB->id, (int) Form::find($form->id)->project_id);

        // Sposta in "Senza progetto" (null) → 200
        $resUnassign = $this->jwtRequest($editor, 'PATCH', "/api/forms/{$form->id}/project", ['project_id' => null]);
        self::assertSame(200, $resUnassign->getStatusCode());
        self::assertNull($this->json($resUnassign)['data']['project_id']);
        self::assertNull(Form::find($form->id)->project_id);
    }

    public function testProjectEmailSenderCcBccDefaultsPrecompileNewFormsAndAllowOverrides(): void
    {
        $admin = $this->createUser(User::ROLE_ADMIN, 'admin-mail@edysma.test');

        // 1. Crea progetto con default CC, BCC, From separati e Reply-To autoresponder
        $resProj = $this->jwtRequest($admin, 'POST', '/api/projects', [
            'name' => 'Cliente Email Custom',
            'default_allowed_origins' => ['https://www.cliente.it'],
            'default_notify_recipients' => ['Info@Cliente.it'],
            'default_notify_cc' => ['Sales@Cliente.it'],
            'default_notify_bcc' => ['Archivio@Edysma.com'],
            'default_notify_from_name' => 'Notifiche Cliente',
            'default_notify_from_email' => 'NoReply@Edysma.com',
            'default_autoresponder_from_name' => 'Cliente Srl',
            'default_autoresponder_from_email' => 'Conferme@Edysma.com',
            'default_autoresponder_reply_to' => 'Risposte@Cliente.it',
        ]);
        self::assertSame(201, $resProj->getStatusCode());
        $project = $this->json($resProj)['data'];
        self::assertSame(['sales@cliente.it'], $project['default_notify_cc']);
        self::assertSame(['archivio@edysma.com'], $project['default_notify_bcc']);
        self::assertSame('Notifiche Cliente', $project['default_notify_from_name']);
        self::assertSame('noreply@edysma.com', $project['default_notify_from_email']);
        self::assertSame('Cliente Srl', $project['default_autoresponder_from_name']);
        self::assertSame('conferme@edysma.com', $project['default_autoresponder_from_email']);
        self::assertSame('risposte@cliente.it', $project['default_autoresponder_reply_to']);

        // 2. Nuovo form nel progetto senza campi email → eredita tutti i default
        $resForm = $this->jwtRequest($admin, 'POST', '/api/forms', [
            'project_id' => $project['id'],
            'name' => 'Contatti Ereditati',
            'fields' => [['key' => 'email', 'label' => 'Email', 'type' => 'email', 'required' => true]],
        ]);
        self::assertSame(201, $resForm->getStatusCode());
        $form = $this->json($resForm)['data'];
        self::assertTrue($form['notify_enabled']);
        self::assertSame(['info@cliente.it'], $form['notify_recipients']);
        self::assertSame(['sales@cliente.it'], $form['notify_cc']);
        self::assertSame(['archivio@edysma.com'], $form['notify_bcc']);
        self::assertSame('Notifiche Cliente', $form['notify_from_name']);
        self::assertSame('noreply@edysma.com', $form['notify_from_email']);
        self::assertSame('Cliente Srl', $form['autoresponder_from_name']);
        self::assertSame('conferme@edysma.com', $form['autoresponder_from_email']);
        self::assertSame('risposte@cliente.it', $form['autoresponder_reply_to']);

        // 3. Nuovo form con override espliciti → mantiene gli override e eredita il resto
        $resOverride = $this->jwtRequest($admin, 'POST', '/api/forms', [
            'project_id' => $project['id'],
            'name' => 'Contatti Override',
            'notify_cc' => ['custom-cc@cliente.it'],
            'notify_from_name' => 'Custom Sender',
            'autoresponder_reply_to' => 'supporto@cliente.it',
            'fields' => [['key' => 'email', 'label' => 'Email', 'type' => 'email', 'required' => true]],
        ]);
        self::assertSame(201, $resOverride->getStatusCode());
        $overrideForm = $this->json($resOverride)['data'];
        self::assertSame(['custom-cc@cliente.it'], $overrideForm['notify_cc']);
        self::assertSame(['archivio@edysma.com'], $overrideForm['notify_bcc']);
        self::assertSame('Custom Sender', $overrideForm['notify_from_name']);
        self::assertSame('supporto@cliente.it', $overrideForm['autoresponder_reply_to']);

        // 4. Validazione 422 su email non valida nel progetto e nel form
        $badProj = $this->jwtRequest($admin, 'POST', '/api/projects', [
            'name' => 'Bad Email',
            'default_notify_cc' => ['non-valida'],
            'default_autoresponder_reply_to' => 'anche-questa-no',
        ]);
        self::assertSame(422, $badProj->getStatusCode());

        $badForm = $this->jwtRequest($admin, 'POST', '/api/forms', [
            'name' => 'Bad Form Email',
            'notify_bcc' => ['invalid-bcc'],
            'notify_from_email' => 'invalid-from',
            'autoresponder_reply_to' => 'invalid-reply',
        ]);
        self::assertSame(422, $badForm->getStatusCode());
        $badErrors = $this->json($badForm)['errors'];
        self::assertArrayHasKey('notify_bcc', $badErrors);
        self::assertArrayHasKey('notify_from_email', $badErrors);
        self::assertArrayHasKey('autoresponder_reply_to', $badErrors);
    }
}
