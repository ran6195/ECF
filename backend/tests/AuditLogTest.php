<?php

declare(strict_types=1);

namespace Ecf\Tests;

use Ecf\Controllers\AuditController;
use Ecf\Controllers\AuthController;
use Ecf\Controllers\EmbedController;
use Ecf\Middleware\AuditMiddleware;
use Ecf\Middleware\AuthMiddleware;
use Ecf\Models\ApiKey;
use Ecf\Models\AuditLog;
use Ecf\Models\Form;
use Ecf\Models\FormField;
use Ecf\Models\User;
use Ecf\Services\AuditCatalog;
use Ecf\Services\AuditCleaner;
use Ecf\Services\Auditor;
use Ecf\Services\SpamAlertService;
use Ecf\Support\Jwt;
use Ecf\Support\Response;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\Schema\Blueprint;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Suite completa per il Registro Attività (Audit Log).
 * Usa SQLite in-memory con DatabaseTransactionsManager abilitato per testare
 * realmente Eloquent, transazioni con rollback, immutabilità, pruning e rotte Slim.
 */
final class AuditLogTest extends TestCase
{
    private static ?Capsule $capsule = null;

    public static function setUpBeforeClass(): void
    {
        date_default_timezone_set('Europe/Rome');
        $_ENV['JWT_SECRET'] = 'test-audit-jwt-secret-key-32-chars-minimum!';
        $_SERVER['JWT_SECRET'] = $_ENV['JWT_SECRET'];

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
            $t->unsignedBigInteger('parent_id')->nullable();
            $t->unsignedInteger('token_version')->default(1);
            $t->timestamp('last_login_at')->nullable();
            $t->timestamps();
        });

        $schema->create('form_user', function (Blueprint $t) {
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('form_id');
            $t->timestamp('created_at')->nullable();
        });
        $schema->create('forms', function (Blueprint $t) {
            $t->id();
            $t->string('uuid', 36)->unique();
            $t->string('name', 190);
            $t->text('description')->nullable();
            $t->string('status', 20)->default('draft');
            $t->string('submit_label', 120)->default('Invia');
            $t->text('success_message')->nullable();
            $t->string('redirect_url', 500)->nullable();
            $t->boolean('recaptcha_enabled')->default(false);
            $t->string('recaptcha_site_key', 255)->nullable();
            $t->string('recaptcha_secret_key', 255)->nullable();
            $t->boolean('brevo_enabled')->default(false);
            $t->string('brevo_api_key', 255)->nullable();
            $t->text('style')->nullable();
            $t->text('custom_css')->nullable();
            $t->text('allowed_origins')->nullable();
            $t->boolean('spam_alert_enabled')->default(true);
            $t->unsignedSmallInteger('spam_alert_threshold')->default(5);
            $t->unsignedSmallInteger('spam_alert_window_minutes')->default(60);
            $t->unsignedSmallInteger('spam_alert_cooldown_minutes')->default(60);
            $t->text('spam_alert_recipients')->nullable();
            $t->unsignedSmallInteger('file_retention_months')->nullable();
            $t->timestamps();
        });

        $schema->create('form_fields', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('form_id');
            $t->string('key', 64);
            $t->string('type', 32);
            $t->string('label', 190);
            $t->boolean('required')->default(false);
            $t->integer('position')->default(0);
            $t->integer('sort_order')->default(0);
            $t->timestamps();
        });

        $schema->create('api_keys', function (Blueprint $t) {
            $t->id();
            $t->string('name', 120);
            $t->string('key_prefix', 24);
            $t->string('key_hash', 64)->unique();
            $t->text('scopes');
            $t->boolean('is_active')->default(true);
            $t->timestamp('last_used_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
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

        self::$capsule = $capsule;
    }

    protected function setUp(): void
    {
        Auditor::reset();
        Capsule::table('audit_logs')->delete();
        Capsule::table('form_fields')->delete();
        Capsule::table('forms')->delete();
        Capsule::table('api_keys')->delete();
        Capsule::table('users')->delete();
    }

    private function createUser(string $role = User::ROLE_SUPER_ADMIN, string $email = 'super@edysma.test', string $password = 'Secret123!'): User
    {
        return Auditor::instance()->withoutAuditing(function () use ($role, $email, $password): User {
            $u = new User([
                'email' => $email,
                'name' => ucfirst($role),
                'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                'role' => $role,
                'is_active' => true,
                'token_version' => 1,
            ]);
            $u->save();

            return $u;
        });
    }

    private function makeSlimApp(?callable $configure = null): \Slim\App
    {
        $app = AppFactory::create();
        $app->add(new AuditMiddleware(flushImmediately: true));
        $app->addBodyParsingMiddleware();
        $app->addRoutingMiddleware();

        if ($configure !== null) {
            $configure($app);
        }

        return $app;
    }

    private function makeRequest(
        string $method,
        string $uri,
        ?array $jsonBody = null,
        ?User $authUser = null,
        array $serverParams = ['REMOTE_ADDR' => '10.0.0.42']
    ): ServerRequestInterface {
        $req = (new ServerRequestFactory())->createServerRequest($method, $uri, $serverParams)
            ->withHeader('User-Agent', 'PHPUnit-ECF/1.0');

        if ($authUser !== null) {
            $token = Jwt::issue([
                'sub' => $authUser->id,
                'email' => $authUser->email,
                'role' => $authUser->normalizedRole(),
                'tv' => (int) ($authUser->token_version ?? 1),
            ]);
            $req = $req->withHeader('Authorization', 'Bearer ' . $token);
        }

        if ($jsonBody !== null) {
            $req = $req->withHeader('Content-Type', 'application/json')
                ->withParsedBody($jsonBody);
        }

        return $req;
    }

    // 1. Richiesta GET autenticata → voce `view` con utente, rotta, stato, durata, esito `ok`
    public function testAuthenticatedGetRecordsViewEntry(): void
    {
        $super = $this->createUser(User::ROLE_SUPER_ADMIN, 'boss@edysma.test');
        $app = $this->makeSlimApp(function (\Slim\App $app) {
            $app->get('/api/forms', fn ($req, $res) => Response::success($res, ['items' => []]))
                ->add(new AuthMiddleware());
        });

        $res = $app->handle($this->makeRequest('GET', '/api/forms?status=active', null, $super));
        $this->assertSame(200, $res->getStatusCode());

        $logs = AuditLog::all();
        $this->assertCount(1, $logs);

        $entry = $logs[0];
        $this->assertSame('view', $entry->category);
        $this->assertSame('GET /api/forms', $entry->action);
        $this->assertSame('web', $entry->channel);
        $this->assertSame('ok', $entry->outcome);
        $this->assertSame(200, $entry->status);
        $this->assertSame($super->id, $entry->user_id);
        $this->assertSame('boss@edysma.test', $entry->user_email);
        $this->assertSame(User::ROLE_SUPER_ADMIN, $entry->user_role);
        $this->assertSame('/api/forms?status=active', $entry->url);
        $this->assertSame('10.0.0.42', $entry->ip);
        $this->assertIsInt($entry->duration_ms);
        $this->assertGreaterThanOrEqual(0, $entry->duration_ms);
    }

    // 2. Richiesta GET anonima → nessuna voce; POST anonima di login → voce creata
    public function testAnonymousGetIsIgnoredWhileAnonymousPostIsRecorded(): void
    {
        $user = $this->createUser(User::ROLE_ADMIN, 'admin@edysma.test', 'Password123!');
        $app = $this->makeSlimApp(function (\Slim\App $app) {
            $app->get('/api/embed/{uuid}/render', fn ($req, $res) => Response::success($res, ['html' => '<form/>']));
            $app->post('/api/auth/login', [AuthController::class, 'login']);
        });

        // GET anonima: nessuna voce.
        $resGet = $app->handle($this->makeRequest('GET', '/api/embed/abc-123/render'));
        $this->assertSame(200, $resGet->getStatusCode());
        $this->assertSame(0, AuditLog::count());

        // POST anonima di login riuscito: voce `access` (login) + voce `action` (POST /api/auth/login).
        $resPost = $app->handle($this->makeRequest('POST', '/api/auth/login', [
            'email' => $user->email,
            'password' => 'Password123!',
            'remember' => true,
        ]));
        $this->assertSame(200, $resPost->getStatusCode());

        $logs = AuditLog::all();
        $this->assertGreaterThanOrEqual(2, $logs->count());
        $this->assertTrue($logs->contains(fn (AuditLog $l) => $l->category === 'access' && $l->action === 'login' && $l->outcome === 'ok'));
        $this->assertTrue($logs->contains(fn (AuditLog $l) => $l->category === 'action' && $l->action === 'POST /api/auth/login'));
    }

    // 3. POST con errori di validazione 422 → `action`, esito `invalid`, `properties.errors` solo nomi campo
    public function testPostValidationError422RecordsInvalidOutcomeAndFieldNamesOnly(): void
    {
        $super = $this->createUser();
        $app = $this->makeSlimApp(function (\Slim\App $app) {
            $app->post('/api/forms', fn ($req, $res) => Response::validationError($res, [
                'name' => ['Il nome è obbligatorio.'],
                'redirect_url' => ['URL non valido.'],
            ]))->add(new AuthMiddleware());
        });

        $res = $app->handle($this->makeRequest('POST', '/api/forms', ['name' => ''], $super));
        $this->assertSame(422, $res->getStatusCode());

        $entry = AuditLog::first();
        $this->assertNotNull($entry);
        $this->assertSame('action', $entry->category);
        $this->assertSame('invalid', $entry->outcome);
        $this->assertSame(422, $entry->status);
        $this->assertSame(['name', 'redirect_url'], $entry->properties['errors'] ?? null);
    }

    // 4. Input con password/token/secret → `•••`; `code`, `state`, `token`, `signature` rimossi dall'URL
    public function testSensitiveInputMaskedAndSensitiveQueryParamsStripped(): void
    {
        $super = $this->createUser();
        $app = $this->makeSlimApp(function (\Slim\App $app) {
            $app->post('/api/auth/change-password', fn ($req, $res) => Response::success($res, ['ok' => true]))
                ->add(new AuthMiddleware());
        });

        $res = $app->handle($this->makeRequest(
            'POST',
            '/api/auth/change-password?tab=security&token=topsecret&code=abc&state=xyz&signature=deadbeef',
            [
                'current_password' => 'OldPass123!',
                'new_password' => 'NewPass456!',
                'brevo_api_key' => 'xkeysib-super-secret',
                'recaptcha_secret_key' => '6Lc-secret',
                'empty_secret' => '',
                'note' => 'Cambio periodico',
            ],
            $super
        ));
        $this->assertSame(200, $res->getStatusCode());

        $entry = AuditLog::first();
        $this->assertNotNull($entry);
        $this->assertSame('/api/auth/change-password?tab=security', $entry->url);

        $input = $entry->properties['input'] ?? [];
        $this->assertSame('•••', $input['current_password']);
        $this->assertSame('•••', $input['new_password']);
        $this->assertSame('•••', $input['brevo_api_key']);
        $this->assertSame('•••', $input['recaptcha_secret_key']);
        $this->assertSame('', $input['empty_secret']);
        $this->assertSame('Cambio periodico', $input['note']);

        // Verifica anche troncamento stringhe > 2000 caratteri e profondità > 3.
        $long = str_repeat('a', 2100);
        $cleanedLong = AuditCleaner::clean($long);
        $this->assertStringEndsWith('… [troncato]', $cleanedLong);

        $deep = ['l1' => ['l2' => ['l3' => ['l4' => ['too_deep' => 'x']]]]];
        $cleanedDeep = AuditCleaner::clean($deep);
        $this->assertSame('[…]', $cleanedDeep['l1']['l2']['l3']);
    }

    // 5. Aggiornamento modello auditato → `change` con soli campi modificati; nessuna voce su campi esclusi o no-op
    public function testAuditableModelChangeTracksOnlyChangedNonExcludedFields(): void
    {
        $super = $this->createUser();
        Auditor::instance()->setUser($super);

        $form = new Form([
            'uuid' => '11111111-1111-4111-8111-111111111111',
            'name' => 'Contatti iniziale',
            'status' => 'draft',
            'submit_label' => 'Invia',
        ]);
        $form->save();

        $field = new FormField([
            'form_id' => $form->id,
            'key' => 'email',
            'type' => 'email',
            'label' => 'Email',
            'required' => true,
            'position' => 0,
        ]);
        $field->save();

        Auditor::instance()->flush();
        Capsule::table('audit_logs')->delete();

        // Modifica solo `name` su Form.
        $form->name = 'Contatti aggiornato';
        $form->save();

        // Salvataggio senza modifiche reali: non deve generare voci.
        $form->save();

        // Aggiornamento di soli campi esclusi su User (`last_login_at`, `password_hash`, `token_version`): nessuna voce.
        $super->last_login_at = date('Y-m-d H:i:s');
        $super->token_version = 2;
        $super->save();

        // Aggiornamento di soli campi esclusi su ApiKey (`last_used_at`): nessuna voce.
        $apiKey = Auditor::instance()->withoutAuditing(function () use ($super): ApiKey {
            $k = new ApiKey([
                'name' => 'Agente AI',
                'key_prefix' => 'ecf_live_1234',
                'key_hash' => hash('sha256', 'secret-token'),
                'scopes' => ['forms:read'],
                'is_active' => true,
                'created_by' => $super->id,
            ]);
            $k->save();
            return $k;
        });
        $apiKey->last_used_at = date('Y-m-d H:i:s');
        $apiKey->save();

        Auditor::instance()->flush();

        $logs = AuditLog::all();
        $this->assertCount(1, $logs);

        $change = $logs[0];
        $this->assertSame('change', $change->category);
        $this->assertSame('form.updated', $change->action);
        $this->assertSame('form', $change->subject_type);
        $this->assertSame($form->id, $change->subject_id);
        $this->assertSame($form->id, $change->form_id);
        $this->assertSame(['name' => 'Contatti iniziale'], $change->properties['old']);
        $this->assertSame(['name' => 'Contatti aggiornato'], $change->properties['new']);
    }

    // 6. Modifica modello dentro una transazione DB che fa rollback → nessuna voce registrata
    public function testRolledBackTransactionRecordsNoAuditEntryWhileCommittedDoes(): void
    {
        $conn = Capsule::connection();

        // Transazione con rollback: nessuna voce.
        $conn->beginTransaction();
        $rolledForm = new Form([
            'uuid' => '22222222-2222-4222-8222-222222222222',
            'name' => 'Form annullato',
            'status' => 'draft',
        ]);
        $rolledForm->save();
        $conn->rollBack();

        Auditor::instance()->flush();
        $this->assertSame(0, AuditLog::count());

        // Transazione con commit: voce regolarmente registrata dopo il commit.
        $conn->beginTransaction();
        $committedForm = new Form([
            'uuid' => '33333333-3333-4333-8333-333333333333',
            'name' => 'Form confermato',
            'status' => 'draft',
        ]);
        $committedForm->save();
        $conn->commit();

        Auditor::instance()->flush();
        $this->assertSame(1, AuditLog::count());
        $this->assertSame('form.created', AuditLog::first()->action);
    }

    // 7. Login fallito → `access` `login_failed` con esito `denied`
    public function testFailedLoginRecordsAccessDenied(): void
    {
        $this->createUser(User::ROLE_ADMIN, 'esiste@edysma.test', 'Giusta123!');
        $app = $this->makeSlimApp(function (\Slim\App $app) {
            $app->post('/api/auth/login', [AuthController::class, 'login']);
        });

        $res = $app->handle($this->makeRequest('POST', '/api/auth/login', [
            'email' => 'esiste@edysma.test',
            'password' => 'Sbagliata!',
        ]));
        $this->assertSame(401, $res->getStatusCode());

        $failed = AuditLog::where('category', 'access')->where('action', 'login_failed')->first();
        $this->assertNotNull($failed);
        $this->assertSame('denied', $failed->outcome);
        $this->assertSame('esiste@edysma.test', $failed->properties['email'] ?? null);
    }

    // 8. Comando console → `system` con exit code; modifiche dentro enterSource portano `properties.source`
    public function testConsoleSourcePropagatesToModelChangesAndSystemEntry(): void
    {
        $auditor = Auditor::reset();
        $auditor->setContext(channel: 'console');
        $auditor->enterSource('console:forms:sync');

        $form = new Form([
            'uuid' => '44444444-4444-4444-8444-444444444444',
            'name' => 'Form CLI',
            'status' => 'draft',
        ]);
        $form->save();

        $auditor->record('system', 'console:forms:sync', [
            'outcome' => 'ok',
            'duration_ms' => 15,
            'properties' => ['exit_code' => 0],
        ]);
        $auditor->leaveSource();
        $auditor->flush();

        $change = AuditLog::where('category', 'change')->first();
        $system = AuditLog::where('category', 'system')->first();

        $this->assertNotNull($change);
        $this->assertSame('console', $change->channel);
        $this->assertSame('console:forms:sync', $change->properties['source'] ?? null);

        $this->assertNotNull($system);
        $this->assertSame('console:forms:sync', $system->action);
        $this->assertSame(0, $system->properties['exit_code'] ?? null);
    }

    // 9. Più voci nella stessa richiesta condividono `request_id` e vengono scritte in un solo batch INSERT
    public function testMultipleEntriesInOneRequestShareRequestIdAndSingleBatchInsert(): void
    {
        $super = $this->createUser();
        $batches = [];

        $app = $this->makeSlimApp(function (\Slim\App $app) use (&$batches) {
            $app->post('/api/forms', function ($req, $res) use (&$batches) {
                Auditor::instance()->setWriter(function (array $chunk) use (&$batches): void {
                    $batches[] = $chunk;
                    Capsule::table('audit_logs')->insert($chunk);
                });

                $form = new Form([
                    'uuid' => '55555555-5555-4555-8555-555555555555',
                    'name' => 'Form Batch',
                    'status' => 'active',
                ]);
                $form->save();

                Auditor::instance()->record('publish', 'form.published', [
                    'form_id' => $form->id,
                    'subject_type' => 'form',
                    'subject_id' => $form->id,
                    'subject_label' => $form->name,
                    'outcome' => 'ok',
                ]);

                return Response::success($res, ['id' => $form->id], 'Creato.', 201);
            })->add(new AuthMiddleware());
        });

        $res = $app->handle($this->makeRequest('POST', '/api/forms', ['name' => 'Form Batch'], $super));
        $this->assertSame(201, $res->getStatusCode());

        // Un solo batch INSERT con 3 voci: form.created + form.published + POST /api/forms.
        $this->assertCount(1, $batches);
        $this->assertCount(3, $batches[0]);

        $requestIds = array_unique(array_column($batches[0], 'request_id'));
        $this->assertCount(1, $requestIds);
        $this->assertSame(26, strlen($requestIds[0]));
    }

    // 10. AuditLog immutabile (save/update/delete → LogicException) e pruneOlderThan(24)
    public function testAuditLogIsImmutableAndPruneDeletesOnlyExpiredRows(): void
    {
        $now = new \DateTimeImmutable('2026-12-05 12:00:00', new \DateTimeZone('Europe/Rome'));

        $old = AuditLog::create([
            'created_at' => '2024-11-01 10:00:00.000', // > 24 mesi fa
            'request_id' => AuditCleaner::ulid(),
            'channel' => 'web',
            'category' => 'view',
            'action' => 'GET /api/forms',
            'outcome' => 'ok',
        ]);

        $recent = AuditLog::create([
            'created_at' => '2026-10-01 10:00:00.000', // 2 mesi fa
            'request_id' => AuditCleaner::ulid(),
            'channel' => 'web',
            'category' => 'view',
            'action' => 'GET /api/forms',
            'outcome' => 'ok',
        ]);

        // Tentativo di modifica via save() → LogicException.
        $threwSave = false;
        try {
            $recent->action = 'tampered';
            $recent->save();
        } catch (\LogicException) {
            $threwSave = true;
        }
        $this->assertTrue($threwSave);

        // Tentativo di modifica via update() → LogicException.
        $threwUpdate = false;
        try {
            $recent->update(['action' => 'tampered']);
        } catch (\LogicException) {
            $threwUpdate = true;
        }
        $this->assertTrue($threwUpdate);

        // Tentativo di eliminazione via delete() → LogicException.
        $threwDelete = false;
        try {
            $recent->delete();
        } catch (\LogicException) {
            $threwDelete = true;
        }
        $this->assertTrue($threwDelete);

        // Unica eliminazione ammessa: pruneOlderThan(24).
        $deleted = AuditLog::pruneOlderThan(24, $now);
        $this->assertSame(1, $deleted);
        $this->assertNull(AuditLog::find($old->id));
        $this->assertNotNull(AuditLog::find($recent->id));
    }

    // 11. Errore di scrittura DB durante flush() non rompe la risposta all'utente
    public function testDatabaseWriteErrorDuringFlushDoesNotBreakResponse(): void
    {
        $super = $this->createUser();
        $app = $this->makeSlimApp(function (\Slim\App $app) {
            $app->get('/api/forms', function ($req, $res) {
                Auditor::instance()->setWriter(static function (): void {
                    throw new \RuntimeException('Simulated DB outage');
                });

                return Response::success($res, ['alive' => true]);
            })->add(new AuthMiddleware());
        });

        // Silenzia temporaneamente error_log per non sporcare l'output PHPUnit.
        $prevErrorLog = ini_get('error_log');
        ini_set('error_log', '/dev/null');
        try {
            $res = $app->handle($this->makeRequest('GET', '/api/forms', null, $super));
        } finally {
            ini_set('error_log', (string) $prevErrorLog);
        }

        $this->assertSame(200, $res->getStatusCode());
        $payload = json_decode((string) $res->getBody(), true);
        $this->assertTrue($payload['success']);
        $this->assertTrue($payload['data']['alive']);
    }

    // 12. Controllo accessi (solo super_admin) + filtri ed export CSV
    public function testAuditEndpointsDeniedToNonSuperAdminsAndFiltersWork(): void
    {
        $super = $this->createUser(User::ROLE_SUPER_ADMIN, 'super@edysma.test');
        $admin = $this->createUser(User::ROLE_ADMIN, 'admin@edysma.test');
        $editor = $this->createUser(User::ROLE_EDITOR, 'editor@edysma.test');
        $viewer = $this->createUser(User::ROLE_VIEWER, 'viewer@edysma.test');

        $form = Auditor::instance()->withoutAuditing(function (): Form {
            $f = new Form([
                'uuid' => '66666666-6666-4666-8666-666666666666',
                'name' => 'Contatti Web',
                'status' => 'active',
            ]);
            $f->save();
            return $f;
        });

        $reqIdA = AuditCleaner::ulid();
        $reqIdB = AuditCleaner::ulid();

        AuditLog::create([
            'created_at' => '2026-12-04 10:00:00.000',
            'request_id' => $reqIdA,
            'channel' => 'web',
            'category' => 'publish',
            'action' => 'form.published',
            'user_id' => $super->id,
            'user_name' => 'Super',
            'user_email' => 'super@edysma.test',
            'user_role' => User::ROLE_SUPER_ADMIN,
            'form_id' => $form->id,
            'outcome' => 'ok',
            'ip' => '192.168.1.10',
        ]);
        AuditLog::create([
            'created_at' => '2026-12-05 15:30:00.000',
            'request_id' => $reqIdB,
            'channel' => 'api',
            'category' => 'access',
            'action' => 'login_failed',
            'user_email' => 'intruso@example.com',
            'outcome' => 'denied',
            'ip' => '203.0.113.9',
        ]);

        $app = $this->makeSlimApp(function (\Slim\App $app) {
            $app->group('/api/audit-logs', function ($g) {
                $g->get('', [AuditController::class, 'index']);
                $g->get('/export', [AuditController::class, 'export']);
                $g->post('/prune', [AuditController::class, 'prune']);
            })->add(new AuthMiddleware('view_audit_logs'));
        });

        // Admin, Editor e Viewer devono ricevere 403 su elenco, export e prune.
        foreach ([$admin, $editor, $viewer] as $nonSuper) {
            $this->assertSame(403, $app->handle($this->makeRequest('GET', '/api/audit-logs', null, $nonSuper))->getStatusCode());
            $this->assertSame(403, $app->handle($this->makeRequest('GET', '/api/audit-logs/export', null, $nonSuper))->getStatusCode());
            $this->assertSame(403, $app->handle($this->makeRequest('POST', '/api/audit-logs/prune', null, $nonSuper))->getStatusCode());
        }

        // Super Admin: filtro per form_id + category + ip + request_id.
        $resFiltered = $app->handle($this->makeRequest(
            'GET',
            "/api/audit-logs?form_id={$form->id}&category=publish&ip=192.168.1.10&request_id={$reqIdA}&date_from=2026-12-04&date_to=2026-12-04",
            null,
            $super
        ));
        $this->assertSame(200, $resFiltered->getStatusCode());
        $body = json_decode((string) $resFiltered->getBody(), true);
        $this->assertTrue($body['success']);
        $this->assertCount(1, $body['data']['items']);
        $this->assertSame('form.published', $body['data']['items'][0]['action']);
        $this->assertSame(AuditCatalog::actionLabel('form.published'), $body['data']['items'][0]['action_label']);
        $this->assertSame('Contatti Web', $body['data']['items'][0]['form_name']);

        // Super Admin: export CSV filtrato per outcome=denied.
        $resCsv = $app->handle($this->makeRequest('GET', '/api/audit-logs/export?outcome=denied', null, $super));
        $this->assertSame(200, $resCsv->getStatusCode());
        $this->assertStringContainsString('text/csv', $resCsv->getHeaderLine('Content-Type'));
        $csvText = (string) $resCsv->getBody();
        $this->assertStringContainsString('Tentativo di accesso fallito', $csvText);
        $this->assertStringContainsString('203.0.113.9', $csvText);
        $this->assertStringNotContainsString('192.168.1.10', $csvText);
    }

    // 13. Richiesta autenticata con API Key (/api/v1/*) → canale `api`, ruolo `api_key`, `properties.api_key_id`
    public function testApiKeyRequestRecordsApiActorAndKeyId(): void
    {
        $plain = 'ecf_live_test_secret_token_999999999999';
        $apiKey = Auditor::instance()->withoutAuditing(function () use ($plain): ApiKey {
            $k = new ApiKey([
                'name' => 'Agente MCP',
                'key_prefix' => 'ecf_live_test',
                'key_hash' => hash('sha256', $plain),
                'scopes' => ['forms:read'],
                'is_active' => true,
            ]);
            $k->save();
            return $k;
        });

        $app = $this->makeSlimApp(function (\Slim\App $app) {
            $app->get('/api/v1/forms', fn ($req, $res) => Response::success($res, ['items' => []]))
                ->add(new \Ecf\Middleware\ApiKeyMiddleware('forms:read'));
        });

        $req = (new ServerRequestFactory())->createServerRequest('GET', '/api/v1/forms', ['REMOTE_ADDR' => '198.51.100.5'])
            ->withHeader('Authorization', 'Bearer ' . $plain)
            ->withHeader('User-Agent', 'Agent/1.0');

        $res = $app->handle($req);
        $this->assertSame(200, $res->getStatusCode());

        $entry = AuditLog::first();
        $this->assertNotNull($entry);
        $this->assertSame('api', $entry->channel);
        $this->assertSame('view', $entry->category);
        $this->assertSame('API: Agente MCP', $entry->user_name);
        $this->assertSame('api_key', $entry->user_role);
        $this->assertSame($apiKey->id, $entry->properties['api_key_id'] ?? null);
    }

    // 14. Honeypot valorizzato su /api/embed/{uuid}/submit → silent drop 200 al bot + 1 sola voce `security` (`denied`)
    public function testHoneypotSubmitReturnsSilent200AndRecordsSingleSecurityDeniedAuditEntry(): void
    {
        $form = Auditor::instance()->withoutAuditing(function (): Form {
            $f = new Form([
                'uuid' => '77777777-7777-4777-8777-777777777777',
                'name' => 'Contatti Pubblici',
                'status' => 'active',
                'success_message' => 'Grazie per il messaggio!',
            ]);
            $f->save();
            return $f;
        });

        $app = $this->makeSlimApp(function (\Slim\App $app) {
            $app->post('/api/embed/{uuid}/submit', [EmbedController::class, 'submit']);
        });

        $res = $app->handle($this->makeRequest(
            'POST',
            "/api/embed/{$form->uuid}/submit",
            [
                'nome' => 'SpamBot',
                'email' => 'bot@spam.test',
                '_ecf_hp' => 'http://buy-now.spam',
                'source_url' => 'https://cliente.it/contatti',
            ],
            null,
            ['REMOTE_ADDR' => '198.51.100.77']
        ));

        // Silent drop: il bot vede HTTP 200 + messaggio di successo.
        $this->assertSame(200, $res->getStatusCode());
        $body = json_decode((string) $res->getBody(), true);
        $this->assertTrue($body['success']);
        $this->assertSame('Grazie per il messaggio!', $body['message']);

        // Nel registro deve comparire UNA sola voce `security` / `submission.spam_honeypot` (`denied`),
        // NON una seconda voce HTTP generica con esito `ok`.
        $logs = AuditLog::all();
        $this->assertCount(1, $logs);

        $entry = $logs[0];
        $this->assertSame('security', $entry->category);
        $this->assertSame(SpamAlertService::SPAM_ACTION, $entry->action);
        $this->assertSame('denied', $entry->outcome);
        $this->assertSame('api', $entry->channel);
        $this->assertSame($form->id, $entry->form_id);
        $this->assertSame('198.51.100.77', $entry->ip);
        $this->assertSame('honeypot', $entry->properties['reason'] ?? null);
        $this->assertSame('http://buy-now.spam', $entry->properties['honeypot_value'] ?? null);
        $this->assertSame('https://cliente.it/contatti', $entry->properties['source_url'] ?? null);
    }

    // 15. SpamAlertService: soglia oraria → invia alert email ai soli Super Admin attivi con cooldown persistente
    public function testSpamAlertNotifiesOnlyActiveSuperAdminsOncePerCooldownWindow(): void
    {
        $_ENV['APP_URL'] = 'https://ecf.edysma.com';
        $_SERVER['APP_URL'] = 'https://ecf.edysma.com';

        $this->createUser(User::ROLE_SUPER_ADMIN, 'boss1@edysma.test');
        $this->createUser(User::ROLE_SUPER_ADMIN, 'boss2@edysma.test');
        $inactiveSuper = $this->createUser(User::ROLE_SUPER_ADMIN, 'inactive-boss@edysma.test');
        Auditor::instance()->withoutAuditing(function () use ($inactiveSuper): void {
            $inactiveSuper->is_active = false;
            $inactiveSuper->save();
        });
        $this->createUser(User::ROLE_ADMIN, 'admin@edysma.test');

        $form = Auditor::instance()->withoutAuditing(function (): Form {
            $f = new Form([
                'uuid' => '88888888-8888-4888-8888-888888888888',
                'name' => 'Richiesta Preventivo',
                'status' => 'active',
            ]);
            $f->save();
            return $f;
        });

        $sent = [];
        $service = new SpamAlertService(
            sender: function (array $recipients, string $subject, string $html, string $text) use (&$sent): void {
                $sent[] = compact('recipients', 'subject', 'html', 'text');
            },
            threshold: 3,
            windowMinutes: 60,
            cooldownMinutes: 60
        );

        $t0 = new \DateTimeImmutable('2026-12-06 12:00:00', new \DateTimeZone('Europe/Rome'));

        // Tentativi 1 e 2: sotto soglia → nessuna email.
        for ($i = 1; $i <= 2; $i++) {
            Auditor::reset()->setContext(channel: 'api', ip: '203.0.113.10');
            $this->assertFalse($service->handleHoneypotBlocked($form, '203.0.113.10', 'https://cliente.it/preventivo', 'spam', [], '/api/embed/x/submit', $t0));
            Auditor::instance()->flush();
        }
        $this->assertCount(0, $sent);

        // Tentativo 3: raggiunge soglia (3) → invia 1 email ai soli Super Admin attivi + registra spam.alert_sent.
        Auditor::reset()->setContext(channel: 'api', ip: '203.0.113.10');
        $this->assertTrue($service->handleHoneypotBlocked($form, '203.0.113.10', 'https://cliente.it/preventivo', 'spam', [], '/api/embed/x/submit', $t0->modify('+2 minutes')));
        Auditor::instance()->flush();

        $this->assertCount(1, $sent);
        $this->assertEqualsCanonicalizing(['boss1@edysma.test', 'boss2@edysma.test'], $sent[0]['recipients']);
        $this->assertStringContainsString('3 tentativi di spam', $sent[0]['subject']);
        $this->assertStringContainsString('Richiesta Preventivo', $sent[0]['subject']);
        $this->assertStringContainsString('203.0.113.10', $sent[0]['html']);
        $this->assertStringContainsString("audit-logs?form_id={$form->id}&amp;category=security", $sent[0]['html']);

        $alertLog = AuditLog::where('action', SpamAlertService::ALERT_ACTION)->first();
        $this->assertNotNull($alertLog);
        $this->assertSame('ok', $alertLog->outcome);
        $this->assertSame(3, $alertLog->properties['attempts'] ?? null);

        // Tentativo 4 entro il cooldown (10 minuti dopo): NON invia una seconda email.
        Auditor::reset()->setContext(channel: 'api', ip: '203.0.113.11');
        $this->assertFalse($service->handleHoneypotBlocked($form, '203.0.113.11', 'https://cliente.it/preventivo', 'spam', [], '/api/embed/x/submit', $t0->modify('+10 minutes')));
        Auditor::instance()->flush();
        $this->assertCount(1, $sent);
    }

    // 16. Configurazione per-form di spam_alert_*: soglia/destinatari personalizzati e disattivazione per singolo form
    public function testSpamAlertRespectsPerFormConfigurationAndCustomRecipients(): void
    {
        $this->createUser(User::ROLE_SUPER_ADMIN, 'boss@edysma.test');

        $formCustom = Auditor::instance()->withoutAuditing(function (): Form {
            $f = new Form([
                'uuid' => '99999999-9999-4999-8999-999999999991',
                'name' => 'Form Custom Alert',
                'status' => 'active',
                'spam_alert_enabled' => true,
                'spam_alert_threshold' => 2,
                'spam_alert_window_minutes' => 30,
                'spam_alert_cooldown_minutes' => 15,
                'spam_alert_recipients' => ['security@cliente.test'],
            ]);
            $f->save();
            return $f;
        });

        $formMuted = Auditor::instance()->withoutAuditing(function (): Form {
            $f = new Form([
                'uuid' => '99999999-9999-4999-8999-999999999992',
                'name' => 'Form Solo Log',
                'status' => 'active',
                'spam_alert_enabled' => false,
                'spam_alert_threshold' => 1,
                'spam_alert_window_minutes' => 60,
                'spam_alert_cooldown_minutes' => 60,
            ]);
            $f->save();
            return $f;
        });

        $sent = [];
        // Nessun override nel costruttore: legge tutto dal modello Form!
        $service = new SpamAlertService(
            sender: function (array $recipients, string $subject, string $html, string $text) use (&$sent): void {
                $sent[] = compact('recipients', 'subject', 'html', 'text');
            }
        );

        $t0 = new \DateTimeImmutable('2026-12-06 14:00:00', new \DateTimeZone('Europe/Rome'));

        // Form disattivato: registra comunque nel log, ma NON invia email.
        Auditor::reset()->setContext(channel: 'api', ip: '198.51.100.1');
        $this->assertFalse($service->handleHoneypotBlocked($formMuted, '198.51.100.1', null, 'spam', [], '/api/embed/x/submit', $t0));
        Auditor::instance()->flush();
        $this->assertCount(0, $sent);
        $this->assertSame(1, AuditLog::where('form_id', $formMuted->id)->where('action', SpamAlertService::SPAM_ACTION)->count());

        // Form con soglia personalizzata 2 e destinatario custom: 1° tentativo no, 2° tentativo sì verso security@cliente.test.
        Auditor::reset()->setContext(channel: 'api', ip: '198.51.100.2');
        $this->assertFalse($service->handleHoneypotBlocked($formCustom, '198.51.100.2', null, 'spam1', [], '/api/embed/x/submit', $t0));
        Auditor::instance()->flush();
        $this->assertCount(0, $sent);

        Auditor::reset()->setContext(channel: 'api', ip: '198.51.100.2');
        $this->assertTrue($service->handleHoneypotBlocked($formCustom, '198.51.100.2', null, 'spam2', [], '/api/embed/x/submit', $t0->modify('+1 minute')));
        Auditor::instance()->flush();

        $this->assertCount(1, $sent);
        $this->assertSame(['security@cliente.test'], $sent[0]['recipients']);
        $this->assertStringContainsString('30 minuti', $sent[0]['html']);
    }

    // 17. GDPR: /api/embed/{uuid}/submit non salva mai PII in audit_logs (solo metadati tecnici)
    public function testEmbedSubmitRedactsPiiAndLogsOnlySafeMetadata(): void
    {
        $app = $this->makeSlimApp(function (\Slim\App $app) {
            $app->post('/api/embed/{uuid}/submit', function ($req, $res) {
                $body = (array) ($req->getParsedBody() ?? []);
                if (empty($body['email'])) {
                    return Response::validationError($res, ['email' => ['Obbligatorio']]);
                }

                return Response::success($res, ['id' => 987, 'redirect_url' => null], 'Grazie!');
            });
        });

        // Caso 1: invio valido (200) → nessuno dei valori PII finisce in audit_logs
        $resOk = $app->handle($this->makeRequest('POST', '/api/embed/abc-uuid/submit', [
            'nomecognome' => 'Mario Rossi',
            'email' => 'mario.rossi@cliente.it',
            'telefono' => '+39 333 1234567',
            'partitaiva' => 'RSSMRA80A01F205X',
            'messaggio' => 'Richiesta personale riservata',
            'source_url' => 'https://cliente.it/contatti?email=mario@cliente.it&utm=1#form',
        ]));
        $this->assertSame(200, $resOk->getStatusCode());

        // Caso 2: 422 → logga solo nomi dei campi in errore e metadati sicuri, mai i valori
        $res422 = $app->handle($this->makeRequest('POST', '/api/embed/abc-uuid/submit', [
            'nomecognome' => 'Giulia Bianchi',
            'email' => '',
            'source_url' => 'https://cliente.it/contatti?token=secret',
        ]));
        $this->assertSame(422, $res422->getStatusCode());

        $logs = AuditLog::orderBy('id')->get();
        $this->assertCount(2, $logs);

        $okLog = $logs[0];
        $this->assertSame('ok', $okLog->outcome);
        $this->assertArrayNotHasKey('input', $okLog->properties ?? []);
        $this->assertSame(5, $okLog->properties['fields_count'] ?? null);
        $this->assertSame(987, $okLog->properties['submission_id'] ?? null);
        $this->assertSame('https://cliente.it/contatti', $okLog->properties['source_url'] ?? null);
        $rawOkJson = json_encode($okLog->properties);
        $this->assertStringNotContainsString('Mario Rossi', (string) $rawOkJson);
        $this->assertStringNotContainsString('mario.rossi@cliente.it', (string) $rawOkJson);
        $this->assertStringNotContainsString('RSSMRA80A01F205X', (string) $rawOkJson);

        $errLog = $logs[1];
        $this->assertSame('invalid', $errLog->outcome);
        $this->assertArrayNotHasKey('input', $errLog->properties ?? []);
        $this->assertSame(['email'], $errLog->properties['errors'] ?? null);
        $this->assertSame('https://cliente.it/contatti', $errLog->properties['source_url'] ?? null);
        $this->assertStringNotContainsString('Giulia Bianchi', (string) json_encode($errLog->properties));
    }

    // 18. /api/mail/status è registrato solo in caso di errore; import CSV non logga l'array `rows`
    public function testMailStatusIsFailureOnlyAndImportStripsRowsArray(): void
    {
        $super = $this->createUser();
        $failMailStatus = false;
        $app = $this->makeSlimApp(function (\Slim\App $app) use (&$failMailStatus) {
            $app->get('/api/mail/status', function ($req, $res) use (&$failMailStatus) {
                if ($failMailStatus) {
                    return Response::error($res, 'Errore SMTP', 500);
                }

                return Response::success($res, ['configured' => true]);
            })->add(new AuthMiddleware());
            $app->post('/api/forms/{id:[0-9]+}/submissions/import', fn ($req, $res) => Response::success($res, ['imported' => 2], 'OK', 201))
                ->add(new AuthMiddleware());
        });

        // GET /api/mail/status 200 → nessuna voce
        $resOk = $app->handle($this->makeRequest('GET', '/api/mail/status', null, $super));
        $this->assertSame(200, $resOk->getStatusCode());
        $this->assertSame(0, AuditLog::count());

        // GET /api/mail/status 500 (utente autenticato) → voce registrata
        $failMailStatus = true;
        $resErr = $app->handle($this->makeRequest('GET', '/api/mail/status', null, $super));
        $this->assertSame(500, $resErr->getStatusCode());
        $this->assertSame(1, AuditLog::where('action', 'GET /api/mail/status')->where('outcome', 'error')->count());

        // POST /api/forms/14/submissions/import → sostituisce `rows` con `rows_count`
        $resImport = $app->handle($this->makeRequest('POST', '/api/forms/14/submissions/import', [
            'rows' => [
                ['nome' => 'Segreto 1', 'email' => 'a@test.it'],
                ['nome' => 'Segreto 2', 'email' => 'b@test.it'],
            ],
            'mapping' => ['nome' => 'field:nome'],
            'skip_duplicates' => true,
            'filename' => 'storico.csv',
        ], $super));
        $this->assertSame(201, $resImport->getStatusCode());

        $importLog = AuditLog::where('action', 'POST /api/forms/{id:[0-9]+}/submissions/import')->first();
        $this->assertNotNull($importLog);
        $this->assertArrayNotHasKey('rows', $importLog->properties['input'] ?? []);
        $this->assertSame(2, $importLog->properties['input']['rows_count'] ?? null);
        $this->assertStringNotContainsString('Segreto 1', (string) json_encode($importLog->properties));
    }

    // 19. Diff modello JSON: riordino chiavi associative (es. MySQL JSON su `forms.style`) non genera falsi `form.updated`
    public function testReorderedJsonKeysDoNotTriggerFalsePositiveStyleDiff(): void
    {
        $super = $this->createUser();
        Auditor::instance()->setUser($super);

        $form = Auditor::instance()->withoutAuditing(function (): Form {
            $f = new Form([
                'uuid' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
                'name' => 'Test Style Order',
                'status' => 'draft',
                'style' => [
                    'customCss' => '.ecf-form{border:0;}',
                    'theme' => [
                        'align' => 'center',
                        'border' => '#e5e7eb',
                        'primary' => '#4f46e5',
                    ],
                ],
            ]);
            $f->save();

            return $f;
        });

        // Ricarica e riassegna lo stesso style ma con le chiavi in ordine diverso (come fa FormBuilder vs MySQL JSON).
        $reloaded = Form::findOrFail($form->id);
        $reloaded->style = [
            'theme' => [
                'primary' => '#4f46e5',
                'border' => '#e5e7eb',
                'align' => 'center',
            ],
            'customCss' => '.ecf-form{border:0;}',
        ];
        $reloaded->save();
        Auditor::instance()->flush();

        // Nessuna voce `form.updated` perché il contenuto semantico di `style` è identico.
        $this->assertSame(0, AuditLog::where('action', 'form.updated')->count());

        // Se invece cambia davvero un valore interno, `form.updated` viene registrato.
        $reloaded->style = [
            'theme' => [
                'primary' => '#000000',
                'border' => '#e5e7eb',
                'align' => 'center',
            ],
            'customCss' => '.ecf-form{border:0;}',
        ];
        $reloaded->save();
        Auditor::instance()->flush();

        $this->assertSame(1, AuditLog::where('action', 'form.updated')->count());
    }

    // 20. Registro attività (JSON + CSV): recupera il nome reale storico dei form eliminati
    public function testDeletedFormNameIsResolvedFromAuditHistoryInIndexAndCsv(): void
    {
        $super = $this->createUser(User::ROLE_SUPER_ADMIN, 'super@edysma.test');
        $deletedFormId = 999;

        AuditLog::create([
            'created_at' => '2026-12-08 10:00:00.000',
            'request_id' => AuditCleaner::ulid(),
            'channel' => 'web',
            'category' => 'change',
            'action' => 'form.deleted',
            'form_id' => $deletedFormId,
            'subject_type' => 'form',
            'subject_id' => $deletedFormId,
            'subject_label' => 'Landing Promo 2026',
            'outcome' => 'ok',
        ]);
        AuditLog::create([
            'created_at' => '2026-12-08 10:00:01.000',
            'request_id' => AuditCleaner::ulid(),
            'channel' => 'web',
            'category' => 'action',
            'action' => 'DELETE /api/forms/{id:[0-9]+}',
            'form_id' => $deletedFormId,
            'outcome' => 'ok',
        ]);

        $app = $this->makeSlimApp(function (\Slim\App $app) {
            $app->group('/api/audit-logs', function ($g) {
                $g->get('', [AuditController::class, 'index']);
                $g->get('/export', [AuditController::class, 'export']);
            })->add(new AuthMiddleware('view_audit_logs'));
        });

        $resIndex = $app->handle($this->makeRequest('GET', "/api/audit-logs?form_id={$deletedFormId}", null, $super));
        $this->assertSame(200, $resIndex->getStatusCode());
        $items = json_decode((string) $resIndex->getBody(), true)['data']['items'] ?? [];
        $this->assertCount(2, $items);
        $this->assertSame('Landing Promo 2026 (eliminato)', $items[0]['form_name']);
        $this->assertSame('Landing Promo 2026 (eliminato)', $items[1]['form_name']);

        $resCsv = $app->handle($this->makeRequest('GET', "/api/audit-logs/export?form_id={$deletedFormId}", null, $super));
        $this->assertSame(200, $resCsv->getStatusCode());
        $csv = (string) $resCsv->getBody();
        $this->assertStringContainsString('Landing Promo 2026 (eliminato)', $csv);
        $this->assertStringNotContainsString('Form #999', $csv);
    }

    // 21. PATCH /api/forms/{id}/status: cambia solo lo stato con RBAC publish_forms e logga form.unpublished
    public function testPatchFormStatusDisablesFormAndRecordsPublishAuditEvent(): void
    {
        $admin = $this->createUser(User::ROLE_ADMIN, 'admin@edysma.test');
        $editor = $this->createUser(User::ROLE_EDITOR, 'editor@edysma.test');
        $form = Auditor::instance()->withoutAuditing(function (): Form {
            $f = new Form([
                'uuid' => 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb',
                'name' => 'Form Da Disabilitare',
                'status' => 'active',
            ]);
            $f->save();

            return $f;
        });

        $app = $this->makeSlimApp(function (\Slim\App $app) {
            $app->patch('/api/forms/{id:[0-9]+}/status', [\Ecf\Controllers\FormController::class, 'updateStatus'])
                ->add(new AuthMiddleware('publish_forms'));
        });

        // Editor senza publish_forms → 403
        $resEditor = $app->handle($this->makeRequest('PATCH', "/api/forms/{$form->id}/status", ['status' => 'disabled'], $editor));
        $this->assertSame(403, $resEditor->getStatusCode());

        // Stato non valido → 422
        $resInvalid = $app->handle($this->makeRequest('PATCH', "/api/forms/{$form->id}/status", ['status' => 'archived'], $admin));
        $this->assertSame(422, $resInvalid->getStatusCode());

        // Admin disabilita → 200, stato DB aggiornato e voce publish / form.unpublished registrata
        $resOk = $app->handle($this->makeRequest('PATCH', "/api/forms/{$form->id}/status", ['status' => 'disabled'], $admin));
        $this->assertSame(200, $resOk->getStatusCode());
        $this->assertSame('disabled', Form::find($form->id)->status);
        $this->assertSame(1, AuditLog::where('category', 'publish')->where('action', 'form.unpublished')->where('form_id', $form->id)->count());
    }
}
