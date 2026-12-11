<?php

declare(strict_types=1);

namespace Ecf\Tests;

use Ecf\Controllers\ApiV1Controller;
use Ecf\Controllers\EmbedController;
use Ecf\Middleware\ApiKeyMiddleware;
use Ecf\Models\ApiKey;
use Ecf\Services\Auditor;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\Schema\Blueprint;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Test HTTP end-to-end su POST /api/v1/forms, POST /api/v1/forms/preview e
 * GET /api/embed/{uuid}/render per la validazione e il rendering di
 * `privacy_consent` (`validation.link_url`).
 */
final class PrivacyLinkUrlTest extends TestCase
{
    private static string $apiKeyPlain = 'ecf_live_privacy_test_token_1234567890abcdef';

    public static function setUpBeforeClass(): void
    {
        date_default_timezone_set('Europe/Rome');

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

        $schema->create('forms', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('project_id')->nullable();
            $t->string('uuid', 36)->unique();
            $t->string('name', 190);
            $t->text('description')->nullable();
            $t->text('success_message')->nullable();
            $t->string('redirect_url', 500)->nullable();
            $t->text('allowed_origins')->nullable();
            $t->text('style')->nullable();
            $t->boolean('recaptcha_enabled')->default(false);
            $t->string('recaptcha_site_key', 255)->nullable();
            $t->string('recaptcha_secret_key', 255)->nullable();
            $t->boolean('brevo_enabled')->default(false);
            $t->string('brevo_api_key', 255)->nullable();
            $t->integer('brevo_list_id')->nullable();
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

        $schema->create('api_keys', function (Blueprint $t) {
            $t->id();
            $t->string('name', 120);
            $t->string('key_prefix', 24);
            $t->string('key_hash', 64)->unique();
            $t->text('scopes');
            $t->boolean('is_active')->default(true);
            $t->timestamp('last_used_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamp('revoked_at')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
        });
    }

    protected function setUp(): void
    {
        Auditor::reset();
        Capsule::table('form_fields')->delete();
        Capsule::table('forms')->delete();
        Capsule::table('api_keys')->delete();

        Auditor::instance()->withoutAuditing(function (): void {
            ApiKey::create([
                'name' => 'Privacy Test Key',
                'key_prefix' => 'ecf_live_pri',
                'key_hash' => ApiKey::hashKey(self::$apiKeyPlain),
                'scopes' => ['forms:read', 'forms:write', 'forms:publish'],
                'is_active' => true,
            ]);
        });
    }

    private function makeApp(): \Slim\App
    {
        $app = AppFactory::create();
        $app->addBodyParsingMiddleware();
        $app->addRoutingMiddleware();

        $app->post('/api/v1/forms', [ApiV1Controller::class, 'createForm'])
            ->add(new ApiKeyMiddleware('forms:write'));
        $app->post('/api/v1/forms/preview', [ApiV1Controller::class, 'previewForm'])
            ->add(new ApiKeyMiddleware('forms:read'));
        $app->get('/api/embed/{uuid}/render', [EmbedController::class, 'render']);

        return $app;
    }

    private function postJson(\Slim\App $app, string $path, array $body): ResponseInterface
    {
        $req = (new ServerRequestFactory())
            ->createServerRequest('POST', $path)
            ->withHeader('Authorization', 'Bearer ' . self::$apiKeyPlain)
            ->withHeader('Content-Type', 'application/json')
            ->withParsedBody($body);

        return $app->handle($req);
    }

    private function formPayload(string $linkUrl, string $status = 'active'): array
    {
        return [
            'name' => 'Contatti Privacy',
            'status' => $status,
            'fields' => [
                [
                    'key' => 'email',
                    'label' => 'Email',
                    'type' => 'email',
                    'required' => true,
                ],
                [
                    'key' => 'privacy',
                    'label' => 'Accetto la',
                    'type' => 'privacy_consent',
                    'validation' => [
                        'link_url' => $linkUrl,
                        'link_text' => 'Privacy Policy',
                    ],
                ],
            ],
        ];
    }

    public function testApiV1FormsAndPreviewAcceptValidAbsoluteAndRelativeLinkUrls(): void
    {
        $app = $this->makeApp();
        $validUrls = [
            'https://esempio.it/privacy',
            '/privacy.html',
            '/it/privacy?lang=it#top',
            'privacy.html',
        ];

        foreach ($validUrls as $url) {
            // 1) POST /api/v1/forms/preview → 200 con href esatto
            $previewRes = $this->postJson($app, '/api/v1/forms/preview', $this->formPayload($url));
            $this->assertSame(200, $previewRes->getStatusCode(), "Preview doveva accettare {$url}");
            $previewData = json_decode((string) $previewRes->getBody(), true);
            $this->assertTrue($previewData['success']);
            $expectedHref = htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $this->assertStringContainsString(
                '<a href="' . $expectedHref . '" target="_blank" rel="noopener noreferrer">Privacy Policy</a>',
                $previewData['data']['html']
            );

            // 2) POST /api/v1/forms → 201 con link_url preservato
            $createRes = $this->postJson($app, '/api/v1/forms', $this->formPayload($url));
            $this->assertSame(201, $createRes->getStatusCode(), "Create doveva accettare {$url}");
            $createData = json_decode((string) $createRes->getBody(), true);
            $this->assertSame($url, $createData['data']['fields'][1]['validation']['link_url']);

            // 3) GET /api/embed/{uuid}/render → 200 con href esatto senza prefisso dominio ECF
            $uuid = $createData['data']['uuid'];
            $renderReq = (new ServerRequestFactory())->createServerRequest('GET', "/api/embed/{$uuid}/render");
            $renderRes = $app->handle($renderReq);
            $this->assertSame(200, $renderRes->getStatusCode());
            $this->assertStringContainsString('no-store', $renderRes->getHeaderLine('Cache-Control'));
            $this->assertStringContainsString(
                '<a href="' . $expectedHref . '" target="_blank" rel="noopener noreferrer">Privacy Policy</a>',
                (string) $renderRes->getBody()
            );
        }
    }

    public function testApiV1FormsAndPreviewRejectUnsafeLinkUrlsWith422(): void
    {
        $app = $this->makeApp();
        $invalidUrls = [
            '',
            '//evil.com/privacy',
            'javascript:alert(1)',
            'data:text/html,test',
            'ftp://esempio.it/privacy',
            'vbscript:msgbox(1)',
            '/\\evil.com/privacy',
        ];

        foreach ($invalidUrls as $badUrl) {
            $previewRes = $this->postJson($app, '/api/v1/forms/preview', $this->formPayload($badUrl));
            $this->assertSame(422, $previewRes->getStatusCode(), "Preview doveva rifiutare {$badUrl}");
            $previewBody = json_decode((string) $previewRes->getBody(), true);
            $this->assertArrayHasKey('fields.1.validation.link_url', $previewBody['errors']);

            $createRes = $this->postJson($app, '/api/v1/forms', $this->formPayload($badUrl));
            $this->assertSame(422, $createRes->getStatusCode(), "Create doveva rifiutare {$badUrl}");
            $createBody = json_decode((string) $createRes->getBody(), true);
            $this->assertArrayHasKey('fields.1.validation.link_url', $createBody['errors']);
        }
    }
}
