<?php

declare(strict_types=1);

namespace Ecf\Tests;

use Ecf\Controllers\McpController;
use Ecf\Middleware\AdminCorsMiddleware;
use Ecf\Middleware\ApiKeyMiddleware;
use Ecf\Middleware\AuditMiddleware;
use Ecf\Models\ApiKey;
use Ecf\Models\AuditLog;
use Ecf\Models\Form;
use Ecf\Models\Submission;
use Ecf\Services\Auditor;
use Ecf\Services\McpServerService;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\Schema\Blueprint;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Suite end-to-end per il server MCP Streamable HTTP (`POST/GET/DELETE /mcp`):
 * autenticazione API Key, handshake MCP, scope granulari su tools/resources,
 * ciclo di vita form, lettura submission (con filtro origin live/imported),
 * consultazione audit log / anti-spam e batch JSON-RPC 2.0.
 */
final class McpServerTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        date_default_timezone_set('Europe/Rome');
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

        $schema->create('brevo_attributes', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('form_id');
            $t->string('name', 190);
            $t->string('type', 50)->nullable();
            $t->timestamps();
        });

        $schema->create('api_keys', function (Blueprint $t) {
            $t->id();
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
        Capsule::table('audit_logs')->delete();
        Capsule::table('brevo_attributes')->delete();
        Capsule::table('submissions')->delete();
        Capsule::table('form_fields')->delete();
        Capsule::table('forms')->delete();
        Capsule::table('projects')->delete();
        Capsule::table('api_keys')->delete();
    }

    /** @param string[] $scopes */
    private function createApiKey(array $scopes, string $name = 'MCP Test Key'): string
    {
        $generated = ApiKey::generate();
        Auditor::instance()->withoutAuditing(function () use ($generated, $scopes, $name): void {
            ApiKey::create([
                'name' => $name,
                'key_prefix' => $generated['prefix'],
                'key_hash' => $generated['hash'],
                'scopes' => $scopes,
            ]);
        });

        return $generated['plain'];
    }

    private function makeSlimApp(): \Slim\App
    {
        $app = AppFactory::create();
        $app->add(new AuditMiddleware(flushImmediately: true));
        $app->addBodyParsingMiddleware();
        $app->addRoutingMiddleware();

        $app->group('/mcp', function ($group) {
            $group->post('', [McpController::class, 'handlePost'])->add(new ApiKeyMiddleware());
            $group->get('', [McpController::class, 'handleGet'])->add(new ApiKeyMiddleware());
            $group->delete('', [McpController::class, 'handleDelete'])->add(new ApiKeyMiddleware());
            $group->options('', fn ($request, $response) => $response->withStatus(204));
        })->add(new AdminCorsMiddleware());

        return $app;
    }

    /**
     * @param array<int|string, mixed>|string|null $body
     */
    private function sendMcp(
        string $method,
        array|string|null $body = null,
        ?string $token = null,
        array $headers = []
    ): ResponseInterface {
        $factory = new ServerRequestFactory();
        $request = $factory->createServerRequest($method, '/mcp', ['REMOTE_ADDR' => '127.0.0.1']);

        if ($token !== null) {
            $request = $request->withHeader('Authorization', 'Bearer ' . $token);
        }
        foreach ($headers as $k => $v) {
            $request = $request->withHeader($k, $v);
        }
        if ($body !== null) {
            $raw = is_string($body) ? $body : (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $request->getBody()->write($raw);
            $request->getBody()->rewind();
            $request = $request->withHeader('Content-Type', 'application/json');
        }

        return $this->makeSlimApp()->handle($request);
    }

    /** @return array<string, mixed> */
    private function decodeJson(ResponseInterface $response): array
    {
        $decoded = json_decode((string) $response->getBody(), true);
        self::assertIsArray($decoded, 'La risposta deve essere JSON valido: ' . (string) $response->getBody());

        return $decoded;
    }

    /** @return array<string, mixed> */
    private function decodeToolText(array $rpcResponse): array
    {
        $text = $rpcResponse['result']['content'][0]['text'] ?? null;
        self::assertIsString($text);
        $decoded = json_decode($text, true);
        self::assertIsArray($decoded);

        return $decoded;
    }

    public function testUnauthenticatedRequestReturns401(): void
    {
        $res = $this->sendMcp('POST', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => [],
        ]);

        self::assertSame(401, $res->getStatusCode());
    }

    public function testCorsPreflightOptionsWithoutAuthReturns204(): void
    {
        $res = $this->sendMcp('OPTIONS', null, null, ['Origin' => 'https://inspector.modelcontextprotocol.io']);

        self::assertSame(204, $res->getStatusCode());
        self::assertSame('https://inspector.modelcontextprotocol.io', $res->getHeaderLine('Access-Control-Allow-Origin'));
        self::assertStringContainsString('Mcp-Session-Id', $res->getHeaderLine('Access-Control-Allow-Headers'));
        self::assertStringContainsString('MCP-Protocol-Version', $res->getHeaderLine('Access-Control-Allow-Headers'));
    }

    public function testInvalidJsonAndEmptyBatchReturnJsonRpcErrors(): void
    {
        $token = $this->createApiKey(['forms:read']);

        $resInvalid = $this->sendMcp('POST', '{not-json', $token);
        self::assertSame(400, $resInvalid->getStatusCode());
        $dataInvalid = $this->decodeJson($resInvalid);
        self::assertSame(-32700, $dataInvalid['error']['code']);

        $resEmptyBatch = $this->sendMcp('POST', [], $token);
        self::assertSame(400, $resEmptyBatch->getStatusCode());
        $dataEmptyBatch = $this->decodeJson($resEmptyBatch);
        self::assertSame(-32600, $dataEmptyBatch['error']['code']);
    }

    public function testHandshakePingNotificationsGetAndDelete(): void
    {
        $token = $this->createApiKey(['forms:read']);

        // initialize con versione più recente 2025-11-25
        $resInitLatest = $this->sendMcp('POST', [
            'jsonrpc' => '2.0',
            'id' => 0,
            'method' => 'initialize',
            'params' => ['protocolVersion' => '2025-11-25'],
        ], $token);
        self::assertSame(200, $resInitLatest->getStatusCode());
        self::assertSame('2025-11-25', $this->decodeJson($resInitLatest)['result']['protocolVersion']);

        // initialize con versione precedente supportata 2025-06-18
        $resInit = $this->sendMcp('POST', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => ['protocolVersion' => '2025-06-18'],
        ], $token);

        self::assertSame(200, $resInit->getStatusCode());
        self::assertStringContainsString('no-store', $resInit->getHeaderLine('Cache-Control'));
        $init = $this->decodeJson($resInit);
        self::assertSame('2025-06-18', $init['result']['protocolVersion']);
        self::assertSame(McpServerService::SERVER_NAME, $init['result']['serverInfo']['name']);
        self::assertArrayHasKey('tools', $init['result']['capabilities']);
        self::assertArrayHasKey('resources', $init['result']['capabilities']);

        // notifications/initialized → HTTP 202 vuoto
        $resNotif = $this->sendMcp('POST', [
            'jsonrpc' => '2.0',
            'method' => 'notifications/initialized',
        ], $token);
        self::assertSame(202, $resNotif->getStatusCode());
        self::assertSame('', (string) $resNotif->getBody());

        // ping
        $resPing = $this->sendMcp('POST', [
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'ping',
        ], $token);
        self::assertSame(200, $resPing->getStatusCode());
        $ping = $this->decodeJson($resPing);
        self::assertSame(2, $ping['id']);
        self::assertSame([], $ping['result']);

        // resources/templates/list → lista vuota standard MCP (non -32601)
        $resTemplates = $this->sendMcp('POST', [
            'jsonrpc' => '2.0',
            'id' => 3,
            'method' => 'resources/templates/list',
        ], $token);
        self::assertSame(200, $resTemplates->getStatusCode());
        self::assertSame(['resourceTemplates' => []], $this->decodeJson($resTemplates)['result']);

        // server/discover (probe non standard) → risponde -32601 ma non intasa il registro
        $resProbe = $this->sendMcp('POST', [
            'jsonrpc' => '2.0',
            'id' => 'probe-1',
            'method' => 'server/discover',
        ], $token);
        self::assertSame(200, $resProbe->getStatusCode());
        self::assertSame(-32601, $this->decodeJson($resProbe)['error']['code']);

        // Handshake/discovery/probe non devono generare voci POST /mcp nel registro
        self::assertSame(0, AuditLog::where('action', 'POST /mcp')->count());

        // GET /mcp → 405 Method Not Allowed
        $resGet = $this->sendMcp('GET', null, $token);
        self::assertSame(405, $resGet->getStatusCode());
        self::assertStringContainsString('POST', $resGet->getHeaderLine('Allow'));

        // DELETE /mcp → 204 No Content
        $resDel = $this->sendMcp('DELETE', null, $token);
        self::assertSame(204, $resDel->getStatusCode());

        // Operazione reale (tools/call) → tracciata in audit_logs con canale = api e outcome = ok
        $resTool = $this->sendMcp('POST', [
            'jsonrpc' => '2.0',
            'id' => 4,
            'method' => 'tools/call',
            'params' => ['name' => 'list_forms', 'arguments' => []],
        ], $token);
        self::assertSame(200, $resTool->getStatusCode());

        // Errore JSON-RPC reale (metodo sconosciuto non-probe) → tracciato con outcome = invalid (NON ok!)
        $resUnknown = $this->sendMcp('POST', [
            'jsonrpc' => '2.0',
            'id' => 5,
            'method' => 'custom/unknown',
        ], $token);
        self::assertSame(200, $resUnknown->getStatusCode());
        self::assertSame(-32601, $this->decodeJson($resUnknown)['error']['code']);

        // Errore permesso su tools/call (isError=true su HTTP 200) → tracciato con outcome = denied (NON ok!)
        $resDenied = $this->sendMcp('POST', [
            'jsonrpc' => '2.0',
            'id' => 6,
            'method' => 'tools/call',
            'params' => ['name' => 'delete_form', 'arguments' => ['identifier' => '1']],
        ], $token);
        self::assertSame(200, $resDenied->getStatusCode());
        self::assertTrue($this->decodeJson($resDenied)['result']['isError'] ?? false);

        $mcpLogs = AuditLog::where('action', 'POST /mcp')->orderBy('id')->get();
        self::assertCount(3, $mcpLogs);
        self::assertSame('api', $mcpLogs[0]->channel);
        self::assertSame('ok', $mcpLogs[0]->outcome);
        self::assertSame('invalid', $mcpLogs[1]->outcome);
        self::assertSame(-32601, $mcpLogs[1]->properties['mcp_error']['code'] ?? null);
        self::assertSame('denied', $mcpLogs[2]->outcome);
        self::assertStringContainsString('scope', (string) ($mcpLogs[2]->properties['mcp_error']['message'] ?? ''));
    }

    public function testToolsListIsFilteredByApiKeyScopes(): void
    {
        $readOnlyToken = $this->createApiKey(['forms:read'], 'Read Only');
        $fullToken = $this->createApiKey(array_keys(ApiKey::SCOPES), 'Full Admin');

        $resRead = $this->sendMcp('POST', [
            'jsonrpc' => '2.0',
            'id' => 't1',
            'method' => 'tools/list',
        ], $readOnlyToken);
        $readTools = array_column($this->decodeJson($resRead)['result']['tools'], 'name');

        self::assertEqualsCanonicalizing(
            ['get_schema', 'list_projects', 'list_forms', 'get_form', 'preview_form'],
            $readTools
        );

        $resFull = $this->sendMcp('POST', [
            'jsonrpc' => '2.0',
            'id' => 't2',
            'method' => 'tools/list',
        ], $fullToken);
        $fullTools = array_column($this->decodeJson($resFull)['result']['tools'], 'name');

        self::assertCount(15, $fullTools);
        self::assertContains('list_projects', $fullTools);
        self::assertContains('create_project', $fullTools);
        self::assertContains('update_project', $fullTools);
        self::assertContains('delete_project', $fullTools);
        self::assertContains('create_form', $fullTools);
        self::assertContains('delete_form', $fullTools);
        self::assertContains('list_form_submissions', $fullTools);
        self::assertContains('list_all_submissions', $fullTools);
        self::assertContains('list_audit_logs', $fullTools);
    }

    public function testFormLifecycleAndScopeEnforcement(): void
    {
        $draftToken = $this->createApiKey(['forms:read', 'forms:write'], 'Draft AI');
        $fullToken = $this->createApiKey(array_keys(ApiKey::SCOPES), 'Full AI');

        // 1. get_schema
        $resSchema = $this->sendMcp('POST', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => 'get_schema', 'arguments' => []],
        ], $draftToken);
        $schemaRpc = $this->decodeJson($resSchema);
        self::assertFalse($schemaRpc['result']['isError'] ?? false);
        self::assertIsArray($schemaRpc['result']['structuredContent'] ?? null);
        $schemaData = $this->decodeToolText($schemaRpc);
        self::assertArrayHasKey('field_types', $schemaData);

        // 2. create_form con status=active SENZA forms:publish → errore controllato isError=true
        $resDeniedPublish = $this->sendMcp('POST', [
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'tools/call',
            'params' => [
                'name' => 'create_form',
                'arguments' => [
                    'name' => 'Contatti Pubblico',
                    'status' => 'active',
                    'fields' => [
                        ['key' => 'email', 'label' => 'Email', 'type' => 'email', 'required' => true],
                    ],
                ],
            ],
        ], $draftToken);
        $deniedPublish = $this->decodeJson($resDeniedPublish);
        self::assertTrue($deniedPublish['result']['isError'] ?? false);

        // 3. create_form in draft con forms:write → OK
        $resCreate = $this->sendMcp('POST', [
            'jsonrpc' => '2.0',
            'id' => 3,
            'method' => 'tools/call',
            'params' => [
                'name' => 'create_form',
                'arguments' => [
                    'name' => 'Contatti MCP',
                    'fields' => [
                        ['key' => 'nome', 'label' => 'Nome', 'type' => 'text', 'required' => true],
                        ['key' => 'email', 'label' => 'Email', 'type' => 'email', 'required' => true],
                    ],
                ],
            ],
        ], $draftToken);
        $created = $this->decodeToolText($this->decodeJson($resCreate));
        self::assertSame('Contatti MCP', $created['name']);
        self::assertSame('draft', $created['status']);
        self::assertCount(2, $created['fields']);
        $formId = (int) $created['id'];
        $formUuid = (string) $created['uuid'];

        // 4. update_form (PATCH parziale) + pubblicazione con fullToken
        $resUpdate = $this->sendMcp('POST', [
            'jsonrpc' => '2.0',
            'id' => 4,
            'method' => 'tools/call',
            'params' => [
                'name' => 'update_form',
                'arguments' => [
                    'identifier' => $formUuid,
                    'status' => 'active',
                    'description' => 'Aggiornato via MCP',
                ],
            ],
        ], $fullToken);
        $updated = $this->decodeToolText($this->decodeJson($resUpdate));
        self::assertSame('active', $updated['status']);
        self::assertSame('Aggiornato via MCP', $updated['description']);
        self::assertCount(2, $updated['fields']); // campi preservati dal PATCH

        // 5. preview_form dry-run
        $resPreview = $this->sendMcp('POST', [
            'jsonrpc' => '2.0',
            'id' => 5,
            'method' => 'tools/call',
            'params' => [
                'name' => 'preview_form',
                'arguments' => [
                    'name' => 'Anteprima MCP',
                    'fields' => [
                        ['key' => 'email', 'label' => 'Email', 'type' => 'email', 'required' => true],
                    ],
                ],
            ],
        ], $draftToken);
        $preview = $this->decodeToolText($this->decodeJson($resPreview));
        self::assertTrue($preview['valid']);
        self::assertStringContainsString('<form', $preview['html']);

        // 6. duplicate_form
        $resDup = $this->sendMcp('POST', [
            'jsonrpc' => '2.0',
            'id' => 6,
            'method' => 'tools/call',
            'params' => [
                'name' => 'duplicate_form',
                'arguments' => ['identifier' => (string) $formId],
            ],
        ], $draftToken);
        $dup = $this->decodeToolText($this->decodeJson($resDup));
        self::assertSame('draft', $dup['status']);
        self::assertNotSame($formUuid, $dup['uuid']);

        // 7. delete_form negato con draftToken (manca forms:delete), consentito con fullToken
        $resDelDenied = $this->sendMcp('POST', [
            'jsonrpc' => '2.0',
            'id' => 7,
            'method' => 'tools/call',
            'params' => [
                'name' => 'delete_form',
                'arguments' => ['identifier' => (string) $dup['id']],
            ],
        ], $draftToken);
        self::assertTrue($this->decodeJson($resDelDenied)['result']['isError'] ?? false);

        $resDelOk = $this->sendMcp('POST', [
            'jsonrpc' => '2.0',
            'id' => 8,
            'method' => 'tools/call',
            'params' => [
                'name' => 'delete_form',
                'arguments' => ['identifier' => (string) $dup['id']],
            ],
        ], $fullToken);
        $delData = $this->decodeToolText($this->decodeJson($resDelOk));
        self::assertTrue($delData['deleted']);
        self::assertNull(Form::find($dup['id']));
    }

    public function testSubmissionsAndAuditLogsToolsWithOriginAndSecurityFilters(): void
    {
        $form = Auditor::instance()->withoutAuditing(function (): Form {
            $f = Form::create([
                'uuid' => '11111111-2222-4333-8444-555555555555',
                'name' => 'Lead Sito',
                'status' => 'active',
            ]);

            Submission::create([
                'form_id' => $f->id,
                'payload' => ['nome' => 'Mario Live', 'email' => 'live@example.com'],
                'is_imported' => false,
                'created_at' => '2026-12-06 10:00:00',
            ]);
            Submission::create([
                'form_id' => $f->id,
                'payload' => ['nome' => 'Luca Joomla', 'email' => 'old@example.com'],
                'is_imported' => true,
                'created_at' => '2025-05-01 09:00:00',
            ]);

            Capsule::table('audit_logs')->insert([
                'created_at' => '2026-12-06 11:00:00.000000',
                'request_id' => '01JTESTREQUESTID0000000001',
                'channel' => 'api',
                'category' => 'security',
                'action' => 'submission.spam_honeypot',
                'form_id' => $f->id,
                'outcome' => 'denied',
                'ip' => '203.0.113.9',
                'properties' => json_encode(['reason' => 'honeypot']),
            ]);

            return $f;
        });

        $subToken = $this->createApiKey(['submissions:read'], 'Sub Reader');
        $auditToken = $this->createApiKey(['audit:read'], 'Audit Reader');

        // list_form_submissions filtrato per origin=imported
        $resFormSub = $this->sendMcp('POST', [
            'jsonrpc' => '2.0',
            'id' => 10,
            'method' => 'tools/call',
            'params' => [
                'name' => 'list_form_submissions',
                'arguments' => [
                    'identifier' => $form->uuid,
                    'origin' => 'imported',
                ],
            ],
        ], $subToken);
        $formSubData = $this->decodeToolText($this->decodeJson($resFormSub));
        self::assertSame(1, $formSubData['pagination']['total']);
        self::assertTrue($formSubData['items'][0]['is_imported']);
        self::assertSame('Luca Joomla', $formSubData['items'][0]['payload']['nome']);

        // list_all_submissions filtrato per origin=live
        $resAllSub = $this->sendMcp('POST', [
            'jsonrpc' => '2.0',
            'id' => 11,
            'method' => 'tools/call',
            'params' => [
                'name' => 'list_all_submissions',
                'arguments' => ['origin' => 'live'],
            ],
        ], $subToken);
        $allSubData = $this->decodeToolText($this->decodeJson($resAllSub));
        self::assertSame(1, $allSubData['pagination']['total']);
        self::assertFalse($allSubData['items'][0]['is_imported']);
        self::assertSame('Mario Live', $allSubData['items'][0]['payload']['nome']);

        // list_audit_logs negato con subToken (manca audit:read)
        $resAuditDenied = $this->sendMcp('POST', [
            'jsonrpc' => '2.0',
            'id' => 12,
            'method' => 'tools/call',
            'params' => [
                'name' => 'list_audit_logs',
                'arguments' => ['category' => 'security'],
            ],
        ], $subToken);
        self::assertTrue($this->decodeJson($resAuditDenied)['result']['isError'] ?? false);

        // list_audit_logs consentito con auditToken e filtro category=security
        $resAuditOk = $this->sendMcp('POST', [
            'jsonrpc' => '2.0',
            'id' => 13,
            'method' => 'tools/call',
            'params' => [
                'name' => 'list_audit_logs',
                'arguments' => ['category' => 'security'],
            ],
        ], $auditToken);
        $auditData = $this->decodeToolText($this->decodeJson($resAuditOk));
        self::assertSame(1, $auditData['pagination']['total']);
        self::assertSame('submission.spam_honeypot', $auditData['items'][0]['action']);
        self::assertSame('security', $auditData['items'][0]['category']);
    }

    public function testResourcesAndBatchRequests(): void
    {
        $token = $this->createApiKey(['forms:read'], 'Resources Reader');
        $noFormsToken = $this->createApiKey(['audit:read'], 'No Forms');

        // Batch con una notifica + resources/list + resources/read
        $resBatch = $this->sendMcp('POST', [
            ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
            ['jsonrpc' => '2.0', 'id' => 'r1', 'method' => 'resources/list'],
            ['jsonrpc' => '2.0', 'id' => 'r2', 'method' => 'resources/read', 'params' => ['uri' => 'ecf://schema']],
            ['jsonrpc' => '2.0', 'id' => 'r3', 'method' => 'resources/read', 'params' => ['uri' => 'ecf://forms']],
        ], $token);

        self::assertSame(200, $resBatch->getStatusCode());
        $batch = $this->decodeJson($resBatch);
        // La notifica non produce risposta → 3 risposte nel batch
        self::assertCount(3, $batch);
        self::assertSame('r1', $batch[0]['id']);
        self::assertCount(3, $batch[0]['result']['resources']);

        self::assertSame('r2', $batch[1]['id']);
        self::assertSame('ecf://schema', $batch[1]['result']['contents'][0]['uri']);
        self::assertSame('application/json', $batch[1]['result']['contents'][0]['mimeType']);

        self::assertSame('r3', $batch[2]['id']);
        self::assertSame('ecf://forms', $batch[2]['result']['contents'][0]['uri']);

        // Senza forms:read resources/list è vuoto e resources/read fallisce con errore JSON-RPC
        $resNoFormsList = $this->sendMcp('POST', [
            'jsonrpc' => '2.0',
            'id' => 'nf1',
            'method' => 'resources/list',
        ], $noFormsToken);
        self::assertSame([], $this->decodeJson($resNoFormsList)['result']['resources']);

        $resNoFormsRead = $this->sendMcp('POST', [
            'jsonrpc' => '2.0',
            'id' => 'nf2',
            'method' => 'resources/read',
            'params' => ['uri' => 'ecf://schema'],
        ], $noFormsToken);
        self::assertArrayHasKey('error', $this->decodeJson($resNoFormsRead));
    }

    public function testActiveFormWithoutDeliveryChannelReturnsOperationalWarning(): void
    {
        $fullToken = $this->createApiKey(array_keys(ApiKey::SCOPES), 'Full Publisher');

        // Form creato direttamente active senza notifiche né Brevo → warnings valorizzato
        $resCreate = $this->sendMcp('POST', [
            'jsonrpc' => '2.0',
            'id' => 'w1',
            'method' => 'tools/call',
            'params' => [
                'name' => 'create_form',
                'arguments' => [
                    'name' => 'Landing Senza Email',
                    'status' => 'active',
                    'fields' => [
                        ['key' => 'email', 'label' => 'Email', 'type' => 'email', 'required' => true],
                    ],
                ],
            ],
        ], $fullToken);
        $created = $this->decodeToolText($this->decodeJson($resCreate));
        self::assertNotEmpty($created['warnings'] ?? []);
        self::assertStringContainsString('notifiche email', $created['warnings'][0]);

        // Attivando notifiche email con destinatario → warnings si azzera
        $resUpdate = $this->sendMcp('POST', [
            'jsonrpc' => '2.0',
            'id' => 'w2',
            'method' => 'tools/call',
            'params' => [
                'name' => 'update_form',
                'arguments' => [
                    'identifier' => (string) $created['id'],
                    'notify_enabled' => true,
                    'notify_recipients' => ['info@cliente.it'],
                ],
            ],
        ], $fullToken);
        $updated = $this->decodeToolText($this->decodeJson($resUpdate));
        self::assertSame([], $updated['warnings'] ?? null);
    }
}
