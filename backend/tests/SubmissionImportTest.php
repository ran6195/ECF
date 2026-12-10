<?php

declare(strict_types=1);

namespace Ecf\Tests;

use Ecf\Controllers\SubmissionController;
use Ecf\Middleware\AuthMiddleware;
use Ecf\Models\AuditLog;
use Ecf\Models\Form;
use Ecf\Models\FormField;
use Ecf\Models\Submission;
use Ecf\Models\User;
use Ecf\Services\Auditor;
use Ecf\Services\SubmissionImportService;
use Ecf\Support\Jwt;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\Schema\Blueprint;
use PHPUnit\Framework\TestCase;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Test per l'importazione storica di submission (es. migrazione da vecchi form Joomla!).
 */
final class SubmissionImportTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        date_default_timezone_set('Europe/Rome');
        $_ENV['JWT_SECRET'] = 'test-import-jwt-secret-key-32-chars-minimum!';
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
            $t->unsignedBigInteger('project_id')->nullable();
            $t->string('uuid', 36)->unique();
            $t->string('name', 190);
            $t->boolean('notify_enabled')->default(false);
            $t->text('notify_recipients')->nullable();
            $t->boolean('autoresponder_enabled')->default(false);
            $t->string('autoresponder_email_field', 100)->nullable();
            $t->text('autoresponder_body')->nullable();
            $t->boolean('brevo_enabled')->default(false);
            $t->string('status', 20)->default('active');
            $t->timestamps();
        });

        $schema->create('form_fields', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('form_id');
            $t->string('key', 64);
            $t->string('label', 190);
            $t->string('type', 32);
            $t->boolean('required')->default(false);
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
        Capsule::table('submissions')->delete();
        Capsule::table('form_fields')->delete();
        Capsule::table('forms')->delete();
        Capsule::table('users')->delete();
    }

    private function createFormWithFields(): Form
    {
        return Auditor::instance()->withoutAuditing(function (): Form {
            $form = Form::create([
                'uuid' => 'aaaaaaaa-1111-4222-8333-bbbbbbbbbbbb',
                'name' => 'Contatti Joomla Migrato',
                'status' => 'active',
                // Anche se le integrazioni sono attive, l'import storico NON deve mai inviare nulla.
                'notify_enabled' => true,
                'notify_recipients' => ['info@edysma.test'],
                'autoresponder_enabled' => true,
                'autoresponder_email_field' => 'email',
                'autoresponder_body' => 'Grazie!',
                'brevo_enabled' => true,
            ]);

            FormField::create(['form_id' => $form->id, 'key' => 'nome', 'label' => 'Nome', 'type' => 'text', 'required' => true, 'sort_order' => 0]);
            FormField::create(['form_id' => $form->id, 'key' => 'email', 'label' => 'Email', 'type' => 'email', 'required' => true, 'sort_order' => 1]);
            FormField::create(['form_id' => $form->id, 'key' => 'interessi', 'label' => 'Interessi', 'type' => 'checkbox', 'required' => false, 'sort_order' => 2]);
            FormField::create(['form_id' => $form->id, 'key' => 'privacy', 'label' => 'Privacy', 'type' => 'privacy_consent', 'required' => true, 'sort_order' => 3]);

            return $form->fresh('fields');
        });
    }

    private function createUser(string $role, string $email): User
    {
        return Auditor::instance()->withoutAuditing(fn () => User::create([
            'email' => $email,
            'name' => ucfirst($role),
            'password_hash' => password_hash('Secret123!', PASSWORD_DEFAULT),
            'role' => $role,
            'is_active' => true,
            'token_version' => 1,
        ]));
    }

    public function testParseDateSupportsCommonJoomlaPhpMyAdminAndExcelFormats(): void
    {
        $this->assertSame('2023-05-14 09:30:00', SubmissionImportService::parseDate('2023-05-14 09:30:00'));
        $this->assertSame('2023-05-14 00:00:00', SubmissionImportService::parseDate('2023-05-14'));
        $this->assertSame('2023-05-14 09:30:15', SubmissionImportService::parseDate('14/05/2023 09:30:15'));
        $this->assertSame('2023-05-14 00:00:00', SubmissionImportService::parseDate('14/05/2023'));
        $this->assertSame('2023-05-14 09:30:00', SubmissionImportService::parseDate('14-05-2023 09:30'));
        $this->assertNull(SubmissionImportService::parseDate('0000-00-00 00:00:00'));
        $this->assertNull(SubmissionImportService::parseDate(''));
    }

    public function testHistoricalImportPreservesDatesExtraColumnsDeduplicatesAndSkipsIntegrations(): void
    {
        $form = $this->createFormWithFields();
        $service = new SubmissionImportService();

        $mapping = [
            'nominativo' => 'field:nome',
            'mail' => 'field:email',
            'servizi' => 'field:interessi',
            'citta_old' => 'extra:citta_old',
            'created' => 'meta:created_at',
            'ip_addr' => 'meta:ip',
            'pagina' => 'meta:source_url',
            'joomla_id' => 'ignore',
        ];

        $rows = [
            // Riga 1: valida, senza campo privacy_consent (modalità storica permissiva) + colonna extra
            [
                'joomla_id' => '101',
                'nominativo' => 'Mario Rossi',
                'mail' => 'mario@esempio.it',
                'servizi' => 'Web, SEO',
                'citta_old' => 'Milano',
                'created' => '15/03/2024 11:20:00',
                'ip_addr' => '203.0.113.5',
                'pagina' => 'https://vecchiosito.it/contatti',
            ],
            // Riga 2: duplicata identica della riga 1 nello stesso file → saltata
            [
                'joomla_id' => '101',
                'nominativo' => '  mario rossi ',
                'mail' => 'MARIO@esempio.it',
                'servizi' => 'SEO, Web',
                'citta_old' => 'Milano',
                'created' => '2024-03-15 11:20:00',
                'ip_addr' => '203.0.113.5',
            ],
            // Riga 3: completamente vuota → saltata
            [
                'joomla_id' => '102',
                'nominativo' => '',
                'mail' => '',
                'servizi' => '',
                'citta_old' => '',
            ],
            // Riga 4: seconda persona valida
            [
                'joomla_id' => '103',
                'nominativo' => 'Giulia Bianchi',
                'mail' => 'giulia@esempio.it',
                'servizi' => '',
                'citta_old' => 'Torino',
                'created' => '2024-04-01 16:45:00',
            ],
        ];

        $res1 = $service->import($form, $rows, $mapping, true, 'contatti_joomla.csv', 'csv');
        Auditor::instance()->flush();

        $this->assertSame(2, $res1['imported']);
        $this->assertSame(1, $res1['skipped_duplicates']);
        $this->assertSame(1, $res1['skipped_empty']);

        $subs = Submission::where('form_id', $form->id)->orderBy('id')->get();
        $this->assertCount(2, $subs);

        $first = $subs[0];
        $this->assertSame('Mario Rossi', $first->payload['nome']);
        $this->assertSame('mario@esempio.it', $first->payload['email']);
        $this->assertSame(['Web', 'SEO'], $first->payload['interessi']);
        $this->assertSame('Milano', $first->payload['citta_old']);
        $this->assertSame('2024-03-15 11:20:00', $first->created_at->format('Y-m-d H:i:s'));
        $this->assertSame('203.0.113.5', $first->ip);
        $this->assertSame('https://vecchiosito.it/contatti', $first->source_url);
        $this->assertTrue((bool) $first->is_imported);
        // Nessuna integrazione eseguita
        $this->assertNull($first->notify_sent_at);
        $this->assertNull($first->autoresponder_sent_at);
        $this->assertNull($first->brevo_synced_at);

        // Audit log registrato con riepilogo
        $audit = AuditLog::where('action', 'submissions.imported')->first();
        $this->assertNotNull($audit);
        $this->assertSame($form->id, $audit->form_id);
        $this->assertSame(2, $audit->properties['imported'] ?? null);

        // Re-import dello stesso identico file: tutti i record già presenti vengono saltati!
        $res2 = $service->import($form, $rows, $mapping, true, 'contatti_joomla.csv', 'csv');
        $this->assertSame(0, $res2['imported']);
        $this->assertSame(3, $res2['skipped_duplicates']);
        $this->assertSame(1, $res2['skipped_empty']);
        $this->assertSame(2, Submission::where('form_id', $form->id)->count());
    }

    public function testImportEndpointRbacAllowsAdminAndDeniesEditorAndViewer(): void
    {
        $form = $this->createFormWithFields();
        $admin = $this->createUser(User::ROLE_ADMIN, 'admin@edysma.test');
        $editor = $this->createUser(User::ROLE_EDITOR, 'editor@edysma.test');
        $viewer = $this->createUser(User::ROLE_VIEWER, 'viewer@edysma.test');

        $app = AppFactory::create();
        $app->addBodyParsingMiddleware();
        $app->addRoutingMiddleware();
        $app->post('/api/forms/{id:[0-9]+}/submissions/import', [SubmissionController::class, 'import'])
            ->add(new AuthMiddleware('publish_forms'));

        $payload = [
            'rows' => [['nome' => 'Luca', 'email' => 'luca@esempio.it', 'data' => '2024-01-10 10:00:00']],
            'mapping' => ['nome' => 'field:nome', 'email' => 'field:email', 'data' => 'meta:created_at'],
            'skip_duplicates' => true,
            'format' => 'csv',
        ];

        $makeReq = function (User $user) use ($form, $payload) {
            $token = Jwt::issue([
                'sub' => $user->id,
                'email' => $user->email,
                'role' => $user->normalizedRole(),
                'tv' => 1,
            ]);
            return (new ServerRequestFactory())
                ->createServerRequest('POST', "/api/forms/{$form->id}/submissions/import")
                ->withHeader('Authorization', 'Bearer ' . $token)
                ->withHeader('Content-Type', 'application/json')
                ->withParsedBody($payload);
        };

        $this->assertSame(403, $app->handle($makeReq($editor))->getStatusCode());
        $this->assertSame(403, $app->handle($makeReq($viewer))->getStatusCode());

        $resAdmin = $app->handle($makeReq($admin));
        $this->assertSame(201, $resAdmin->getStatusCode());
        $body = json_decode((string) $resAdmin->getBody(), true);
        $this->assertTrue($body['success']);
        $this->assertSame(1, $body['data']['imported']);
    }

    public function testOriginFilterSeparatesImportedFromLiveAndExcludesImportedFromLatest(): void
    {
        $form = $this->createFormWithFields();
        $admin = $this->createUser(User::ROLE_ADMIN, 'admin@edysma.test');

        // 1 invio live (is_imported = false)
        $liveSub = Submission::create([
            'form_id' => $form->id,
            'payload' => ['nome' => 'Utente Live', 'email' => 'live@esempio.it'],
            'is_imported' => false,
        ]);

        // 2 invii storici importati (is_imported = true)
        (new SubmissionImportService())->import(
            $form,
            [
                ['nome' => 'Storico 1', 'email' => 's1@esempio.it', 'created' => '2023-01-10 10:00:00'],
                ['nome' => 'Storico 2', 'email' => 's2@esempio.it', 'created' => '2023-02-15 11:00:00'],
            ],
            ['nome' => 'field:nome', 'email' => 'field:email', 'created' => 'meta:created_at'],
            true
        );

        $app = AppFactory::create();
        $app->addBodyParsingMiddleware();
        $app->addRoutingMiddleware();
        $app->get('/api/forms/{id:[0-9]+}/submissions', [SubmissionController::class, 'index'])
            ->add(new AuthMiddleware());
        $app->get('/api/submissions', [SubmissionController::class, 'all'])
            ->add(new AuthMiddleware('view_all_submissions'));
        $app->get('/api/submissions/latest', [SubmissionController::class, 'latest'])
            ->add(new AuthMiddleware('view_all_submissions'));

        $token = Jwt::issue([
            'sub' => $admin->id,
            'email' => $admin->email,
            'role' => $admin->normalizedRole(),
            'tv' => 1,
        ]);
        $get = fn (string $url) => $app->handle(
            (new ServerRequestFactory())->createServerRequest('GET', $url)
                ->withHeader('Authorization', 'Bearer ' . $token)
        );

        // Vista per-form: origin=live → 1; origin=imported → 2; counts riporta 3 / 1 / 2
        $resLive = json_decode((string) $get("/api/forms/{$form->id}/submissions?origin=live")->getBody(), true);
        $this->assertCount(1, $resLive['data']['items']);
        $this->assertFalse($resLive['data']['items'][0]['is_imported']);
        $this->assertSame(['all' => 3, 'live' => 1, 'imported' => 2], $resLive['data']['counts']);

        $resImported = json_decode((string) $get("/api/forms/{$form->id}/submissions?origin=imported")->getBody(), true);
        $this->assertCount(2, $resImported['data']['items']);
        $this->assertTrue($resImported['data']['items'][0]['is_imported']);

        // Vista globale: origin=live → 1; origin=imported → 2
        $allLive = json_decode((string) $get('/api/submissions?origin=live')->getBody(), true);
        $this->assertCount(1, $allLive['data']['items']);
        $allImp = json_decode((string) $get('/api/submissions?origin=imported')->getBody(), true);
        $this->assertCount(2, $allImp['data']['items']);

        // Polling live (/api/submissions/latest): vede solo il record live, ignora gli importati con ID maggiore
        $latest = json_decode((string) $get('/api/submissions/latest?since_id=' . $liveSub->id)->getBody(), true);
        $this->assertSame(0, $latest['data']['new_count']);
        $this->assertSame($liveSub->id, $latest['data']['latest_id']);
    }

    public function testCsvExportsFlattenPayloadFieldsAndExtraColumnsWithoutJson(): void
    {
        $form = $this->createFormWithFields();
        $admin = $this->createUser(User::ROLE_ADMIN, 'admin@edysma.test');

        Submission::create([
            'form_id' => $form->id,
            'payload' => [
                'nome' => 'Mario Rossi',
                'email' => 'mario@esempio.it',
                'interessi' => ['Web', 'SEO'],
                'privacy' => ['1'],
                'page_title' => 'CONTATTI',
            ],
            'source_url' => 'https://esempio.it/contatti',
            'ip' => '87.16.51.48',
            'is_imported' => true,
        ]);

        $app = AppFactory::create();
        $app->addBodyParsingMiddleware();
        $app->addRoutingMiddleware();
        $app->get('/api/submissions/export', [SubmissionController::class, 'exportAll'])
            ->add(new AuthMiddleware('view_all_submissions'));
        $app->get('/api/forms/{id:[0-9]+}/submissions/export', [SubmissionController::class, 'export'])
            ->add(new AuthMiddleware());

        $token = Jwt::issue([
            'sub' => $admin->id,
            'email' => $admin->email,
            'role' => $admin->normalizedRole(),
            'tv' => 1,
        ]);

        // 1) Export globale (/api/submissions/export)
        $resAll = $app->handle(
            (new ServerRequestFactory())->createServerRequest('GET', '/api/submissions/export')
                ->withHeader('Authorization', 'Bearer ' . $token)
        );
        $this->assertSame(200, $resAll->getStatusCode());
        $csvAll = ltrim((string) $resAll->getBody(), "\xEF\xBB\xBF");
        $linesAll = array_values(array_filter(explode("\n", trim($csvAll))));
        $headersAll = str_getcsv($linesAll[0]);
        $rowAll = array_combine($headersAll, str_getcsv($linesAll[1]));

        $this->assertNotContains('payload_json', $headersAll);
        $this->assertContains('nome', $headersAll);
        $this->assertContains('email', $headersAll);
        $this->assertContains('interessi', $headersAll);
        $this->assertContains('page_title', $headersAll);
        $this->assertSame('Mario Rossi', $rowAll['nome']);
        $this->assertSame('Web, SEO', $rowAll['interessi']);
        $this->assertSame('1', $rowAll['privacy']);
        $this->assertSame('CONTATTI', $rowAll['page_title']);
        $this->assertSame('Importato', $rowAll['origine_dati']);

        // 2) Export singolo form (/api/forms/{id}/submissions/export) include anche colonne extra storiche
        $resForm = $app->handle(
            (new ServerRequestFactory())->createServerRequest('GET', "/api/forms/{$form->id}/submissions/export")
                ->withHeader('Authorization', 'Bearer ' . $token)
        );
        $this->assertSame(200, $resForm->getStatusCode());
        $csvForm = ltrim((string) $resForm->getBody(), "\xEF\xBB\xBF");
        $linesForm = array_values(array_filter(explode("\n", trim($csvForm))));
        $headersForm = str_getcsv($linesForm[0]);
        $rowForm = array_combine($headersForm, str_getcsv($linesForm[1]));

        $this->assertContains('page_title', $headersForm);
        $this->assertSame('CONTATTI', $rowForm['page_title']);
        $this->assertSame('Web, SEO', $rowForm['interessi']);
    }

    public function testSkipDuplicatesDeduplicatesRowsWithMissingOrInvalidDateWhenCreatedAtMapped(): void
    {
        $form = $this->createFormWithFields();
        $service = new SubmissionImportService();

        $mapping = [
            'created' => 'meta:created_at',
            'nome' => 'field:nome',
            'email' => 'field:email',
        ];

        $rows = [
            ['created' => '0000-00-00 00:00:00', 'nome' => 'Senza Data', 'email' => 'nodate@esempio.it'],
            ['created' => '', 'nome' => 'Data Vuota', 'email' => 'emptydate@esempio.it'],
            ['created' => '15/03/2024, 10:30:00', 'nome' => 'Con Data IT', 'email' => 'dateit@esempio.it'],
        ];

        $first = $service->import($form, $rows, $mapping, true, 'test.csv', 'csv');
        $this->assertSame(3, $first['imported']);
        $this->assertSame(0, $first['skipped_duplicates']);

        // Sposta indietro `created_at` delle righe esistenti per simulare un secondo import
        // eseguito minuti/ore dopo: anche le righe senza data valida vanno riconosciute come duplicate.
        Submission::where('form_id', $form->id)
            ->where('created_at', '!=', '2024-03-15 10:30:00')
            ->update(['created_at' => '2026-12-06 10:00:00']);

        $second = $service->import($form, $rows, $mapping, true, 'test.csv', 'csv');
        $this->assertSame(0, $second['imported']);
        $this->assertSame(3, $second['skipped_duplicates']);
        $this->assertSame(3, Submission::where('form_id', $form->id)->count());
    }
}
