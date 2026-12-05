<?php

declare(strict_types=1);

namespace Ecf\Tests;

use Ecf\Controllers\AuditController;
use Ecf\Controllers\AuthController;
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
}
