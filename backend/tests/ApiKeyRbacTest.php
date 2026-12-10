<?php

declare(strict_types=1);

namespace Ecf\Tests;

use Ecf\Controllers\ApiKeyController;
use Ecf\Controllers\AuditController;
use Ecf\Controllers\McpController;
use Ecf\Controllers\UserController;
use Ecf\Middleware\ApiKeyMiddleware;
use Ecf\Middleware\AuthMiddleware;
use Ecf\Models\ApiKey;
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
 * Test end-to-end per:
 * - chiavi API/MCP personali degli Admin (isolamento per user_id),
 * - non-escalation di default sullo scope `audit:read`,
 * - delega da parte del Super Admin sia su singola chiave (PATCH /api/api-keys/{id})
 *   sia su un intero account Admin (users.can_view_audit_logs via PUT /api/users/{id}).
 */
final class ApiKeyRbacTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        date_default_timezone_set('Europe/Rome');
        $_ENV['JWT_SECRET'] = 'test-apikey-rbac-jwt-secret-key-32-chars-min!';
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
            $t->boolean('can_view_audit_logs')->default(false);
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
            $t->string('status', 20)->default('draft');
            $t->timestamps();
        });

        $schema->create('api_keys', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('name', 190);
            $t->string('key_prefix', 20);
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
        Capsule::table('audit_logs')->delete();
        Capsule::table('api_keys')->delete();
        Capsule::table('forms')->delete();
        Capsule::table('users')->delete();
    }

    private function createUser(string $role, string $email, bool $canViewAuditLogs = false): User
    {
        return Auditor::instance()->withoutAuditing(function () use ($role, $email, $canViewAuditLogs): User {
            $u = new User([
                'email' => $email,
                'name' => ucfirst($role) . ' User',
                'password_hash' => password_hash('Secret123!', PASSWORD_DEFAULT),
                'role' => $role,
                'is_active' => true,
                'can_view_audit_logs' => $canViewAuditLogs,
                'token_version' => 1,
            ]);
            $u->save();

            return $u;
        });
    }

    private function makeApp(): \Slim\App
    {
        $app = AppFactory::create();
        $app->addBodyParsingMiddleware();
        $app->addRoutingMiddleware();

        $app->group('/api/api-keys', function ($group) {
            $group->get('', [ApiKeyController::class, 'index']);
            $group->post('', [ApiKeyController::class, 'store']);
            $group->patch('/{id:[0-9]+}', [ApiKeyController::class, 'update']);
            $group->delete('/{id:[0-9]+}', [ApiKeyController::class, 'destroy']);
        })->add(new AuthMiddleware('manage_api_keys'));

        $app->group('/api/users', function ($group) {
            $group->get('', [UserController::class, 'index']);
            $group->post('', [UserController::class, 'store']);
            $group->put('/{id:[0-9]+}', [UserController::class, 'update']);
        })->add(new AuthMiddleware('manage_users'));

        $app->group('/api/audit-logs', function ($group) {
            $group->get('', [AuditController::class, 'index']);
            $group->post('/prune', [AuditController::class, 'prune'])->add(new AuthMiddleware('prune_audit_logs'));
        })->add(new AuthMiddleware('view_audit_logs'));

        $app->post('/mcp', [McpController::class, 'handlePost'])->add(new ApiKeyMiddleware());

        return $app;
    }

    /** @param array<string, mixed>|null $body */
    private function requestAs(User $user, string $method, string $path, ?array $body = null): ResponseInterface
    {
        $jwt = Jwt::issue([
            'sub' => $user->id,
            'email' => $user->email,
            'role' => $user->normalizedRole(),
            'tv' => (int) $user->token_version,
        ]);

        $factory = new ServerRequestFactory();
        $req = $factory->createServerRequest($method, $path)
            ->withHeader('Authorization', 'Bearer ' . $jwt);

        if ($body !== null) {
            $req->getBody()->write((string) json_encode($body));
            $req->getBody()->rewind();
            $req = $req->withHeader('Content-Type', 'application/json');
        }

        return $this->makeApp()->handle($req);
    }

    /** @param array<string, mixed> $body */
    private function mcpCall(string $apiToken, array $body): ResponseInterface
    {
        $factory = new ServerRequestFactory();
        $req = $factory->createServerRequest('POST', '/mcp')
            ->withHeader('Authorization', 'Bearer ' . $apiToken)
            ->withHeader('Content-Type', 'application/json');
        $req->getBody()->write((string) json_encode($body));
        $req->getBody()->rewind();

        return $this->makeApp()->handle($req);
    }

    /** @return array<string, mixed> */
    private function json(ResponseInterface $res): array
    {
        $decoded = json_decode((string) $res->getBody(), true);
        self::assertIsArray($decoded);

        return $decoded;
    }

    public function testAdminManagesOnlyOwnApiKeysAndCannotAssignAuditReadByDefault(): void
    {
        $super = $this->createUser(User::ROLE_SUPER_ADMIN, 'super@edysma.test');
        $adminA = $this->createUser(User::ROLE_ADMIN, 'admin-a@edysma.test');
        $adminB = $this->createUser(User::ROLE_ADMIN, 'admin-b@edysma.test');
        $editor = $this->createUser(User::ROLE_EDITOR, 'editor@edysma.test');

        // Editor resta bloccato (403)
        self::assertSame(403, $this->requestAs($editor, 'GET', '/api/api-keys')->getStatusCode());

        // Chiave legacy (user_id = null) + chiave Super Admin
        $genLegacy = ApiKey::generate();
        $legacyKey = ApiKey::create([
            'user_id' => null,
            'name' => 'Legacy Super Key',
            'key_prefix' => $genLegacy['prefix'],
            'key_hash' => $genLegacy['hash'],
            'scopes' => ['forms:read', 'audit:read'],
        ]);

        // Admin A tenta di creare una chiave con audit:read → 422 (non-escalation)
        $resForbiddenScope = $this->requestAs($adminA, 'POST', '/api/api-keys', [
            'name' => 'Chiave furba',
            'scopes' => ['forms:read', 'audit:read'],
        ]);
        self::assertSame(422, $resForbiddenScope->getStatusCode());

        // Admin A crea una propria chiave valida (anche se invia user_id altrui, viene forzato al proprio id)
        $resCreateA = $this->requestAs($adminA, 'POST', '/api/api-keys', [
            'name' => 'Chiave Admin A',
            'user_id' => $super->id,
            'scopes' => ['forms:read', 'forms:write', 'submissions:read'],
        ]);
        self::assertSame(201, $resCreateA->getStatusCode());
        $keyA = $this->json($resCreateA)['data'];
        self::assertSame($adminA->id, $keyA['user_id']);
        self::assertStringStartsWith('ecf_', $keyA['token']);

        // Admin B crea la propria chiave
        $resCreateB = $this->requestAs($adminB, 'POST', '/api/api-keys', [
            'name' => 'Chiave Admin B',
            'scopes' => ['forms:read'],
        ]);
        self::assertSame(201, $resCreateB->getStatusCode());
        $keyB = $this->json($resCreateB)['data'];

        // GET /api/api-keys per Admin A mostra SOLO la chiave di Admin A e NON espone audit:read in available_scopes
        $listA = $this->json($this->requestAs($adminA, 'GET', '/api/api-keys'))['data'];
        self::assertFalse($listA['can_manage_all']);
        self::assertCount(1, $listA['items']);
        self::assertSame($keyA['id'], $listA['items'][0]['id']);
        self::assertArrayNotHasKey('audit:read', $listA['available_scopes']);

        // Admin A NON può revocare la chiave di Admin B né quella legacy (403)
        self::assertSame(403, $this->requestAs($adminA, 'DELETE', '/api/api-keys/' . $keyB['id'])->getStatusCode());
        self::assertSame(403, $this->requestAs($adminA, 'DELETE', '/api/api-keys/' . $legacyKey->id)->getStatusCode());

        // Admin A può revocare la propria chiave (200)
        self::assertSame(200, $this->requestAs($adminA, 'DELETE', '/api/api-keys/' . $keyA['id'])->getStatusCode());

        // Super Admin vede tutte e 3 le chiavi (legacy, A, B) con gli intestatari
        $listSuper = $this->json($this->requestAs($super, 'GET', '/api/api-keys'))['data'];
        self::assertTrue($listSuper['can_manage_all']);
        self::assertCount(3, $listSuper['items']);
        self::assertArrayHasKey('audit:read', $listSuper['available_scopes']);
        self::assertNotEmpty($listSuper['owners']);
    }

    public function testSuperAdminCanGrantAuditReadToSingleAdminKeyViaPatch(): void
    {
        $super = $this->createUser(User::ROLE_SUPER_ADMIN, 'super@edysma.test');
        $admin = $this->createUser(User::ROLE_ADMIN, 'admin@edysma.test');

        // Admin crea chiave senza audit:read
        $resCreate = $this->requestAs($admin, 'POST', '/api/api-keys', [
            'name' => 'MCP Admin',
            'scopes' => ['forms:read'],
        ]);
        $created = $this->json($resCreate)['data'];
        $token = $created['token'];

        // Prima del grant: MCP list_audit_logs restituisce isError = true
        $beforeMcp = $this->json($this->mcpCall($token, [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => 'list_audit_logs', 'arguments' => []],
        ]));
        self::assertTrue($beforeMcp['result']['isError'] ?? false);

        // Admin non può auto-modificare gli scope con PATCH (403)
        self::assertSame(403, $this->requestAs($admin, 'PATCH', '/api/api-keys/' . $created['id'], [
            'scopes' => ['forms:read', 'audit:read'],
        ])->getStatusCode());

        // Super Admin concede `audit:read` sulla chiave dell'Admin senza rigenerare il token
        $resPatch = $this->requestAs($super, 'PATCH', '/api/api-keys/' . $created['id'], [
            'scopes' => ['forms:read', 'audit:read'],
        ]);
        self::assertSame(200, $resPatch->getStatusCode());
        self::assertContains('audit:read', $this->json($resPatch)['data']['scopes']);

        // Dopo il grant: la stessa chiave accede a list_audit_logs via MCP!
        $afterMcp = $this->json($this->mcpCall($token, [
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'tools/call',
            'params' => ['name' => 'list_audit_logs', 'arguments' => []],
        ]));
        self::assertFalse($afterMcp['result']['isError'] ?? true);
    }

    public function testSuperAdminCanGrantAuditLogsAccessToAdminUser(): void
    {
        $super = $this->createUser(User::ROLE_SUPER_ADMIN, 'super@edysma.test');
        $admin = $this->createUser(User::ROLE_ADMIN, 'admin@edysma.test');

        // Di default l'Admin non accede al Registro attività (403)
        self::assertSame(403, $this->requestAs($admin, 'GET', '/api/audit-logs')->getStatusCode());

        // Super Admin abilita `can_view_audit_logs` sull'Admin
        $resGrant = $this->requestAs($super, 'PUT', '/api/users/' . $admin->id, [
            'can_view_audit_logs' => true,
        ]);
        self::assertSame(200, $resGrant->getStatusCode());
        self::assertTrue($this->json($resGrant)['data']['audit_logs_granted']);

        // Ora l'Admin consulta il Registro attività (200) e può creare chiavi con `audit:read` (201)
        self::assertSame(200, $this->requestAs($admin, 'GET', '/api/audit-logs')->getStatusCode());

        $resKey = $this->requestAs($admin, 'POST', '/api/api-keys', [
            'name' => 'Chiave Audit Admin',
            'scopes' => ['forms:read', 'audit:read'],
        ]);
        self::assertSame(201, $resKey->getStatusCode());
        self::assertContains('audit:read', $this->json($resKey)['data']['scopes']);

        // Ma la pulizia distruttiva (/prune) resta sempre esclusiva dei Super Admin (403)
        self::assertSame(403, $this->requestAs($admin, 'POST', '/api/audit-logs/prune')->getStatusCode());
        self::assertSame(200, $this->requestAs($super, 'POST', '/api/audit-logs/prune')->getStatusCode());

        // Degradando l'Admin a Editor, il flag can_view_audit_logs viene azzerato automaticamente
        $resDemote = $this->requestAs($super, 'PUT', '/api/users/' . $admin->id, [
            'role' => User::ROLE_EDITOR,
        ]);
        self::assertSame(200, $resDemote->getStatusCode());
        $fresh = User::find($admin->id);
        self::assertFalse((bool) $fresh->can_view_audit_logs);
    }

    public function testApiKeyLifecycleLogsSingleAccessEventWithoutAuditableDuplicates(): void
    {
        $super = $this->createUser(User::ROLE_SUPER_ADMIN, 'super@edysma.test');

        // 1. Creazione: una sola voce `api_key.created` (category: access), nessun duplicato `change`
        $resCreate = $this->requestAs($super, 'POST', '/api/api-keys', [
            'name' => 'Chiave Test Unica',
            'scopes' => ['forms:read'],
        ]);
        self::assertSame(201, $resCreate->getStatusCode());
        $keyId = (int) $this->json($resCreate)['data']['id'];
        Auditor::instance()->flush();

        $createdLogs = Capsule::table('audit_logs')->where('action', 'api_key.created')->get();
        self::assertCount(1, $createdLogs);
        self::assertSame('access', $createdLogs[0]->category);

        // 2. PATCH permessi: una voce `change` / `api_key.updated`
        $resPatch = $this->requestAs($super, 'PATCH', '/api/api-keys/' . $keyId, [
            'scopes' => ['forms:read', 'forms:write'],
        ]);
        self::assertSame(200, $resPatch->getStatusCode());
        Auditor::instance()->flush();
        self::assertSame(1, Capsule::table('audit_logs')->where('action', 'api_key.updated')->count());

        // 3. Revoca: una sola voce `access` / `api_key.revoked`, nessun `api_key.updated` aggiuntivo
        $resRevoke = $this->requestAs($super, 'DELETE', '/api/api-keys/' . $keyId);
        self::assertSame(200, $resRevoke->getStatusCode());
        Auditor::instance()->flush();
        self::assertSame(1, Capsule::table('audit_logs')->where('action', 'api_key.revoked')->count());
        self::assertSame(1, Capsule::table('audit_logs')->where('action', 'api_key.updated')->count());

        // 4. Eliminazione definitiva (?purge=1): una sola voce `access` / `api_key.deleted`
        $resPurge = $this->requestAs($super, 'DELETE', '/api/api-keys/' . $keyId . '?purge=1');
        self::assertSame(200, $resPurge->getStatusCode());
        Auditor::instance()->flush();

        $deletedLogs = Capsule::table('audit_logs')->where('action', 'api_key.deleted')->get();
        self::assertCount(1, $deletedLogs);
        self::assertSame('access', $deletedLogs[0]->category);
    }
}
