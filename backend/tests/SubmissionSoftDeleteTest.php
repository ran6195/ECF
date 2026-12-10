<?php

declare(strict_types=1);

namespace Ecf\Tests;

use Ecf\Controllers\SubmissionController;
use Ecf\Middleware\AuditMiddleware;
use Ecf\Middleware\AuthMiddleware;
use Ecf\Models\AuditLog;
use Ecf\Models\Form;
use Ecf\Models\FormField;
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
 * Test end-to-end per l'archiviazione (soft-delete) e il ripristino delle submission di test:
 * - riservati esclusivamente ai Super Admin (`delete_submissions`),
 * - esclusi automaticamente da liste, conteggi ed export standard,
 * - consultabili, esportabili in CSV e ripristinabili dal cestino Super Admin.
 */
final class SubmissionSoftDeleteTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        date_default_timezone_set('Europe/Rome');
        $_ENV['JWT_SECRET'] = 'test-sub-softdelete-jwt-secret-key-32-chars!!';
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
            $t->unsignedBigInteger('project_id')->nullable();
            $t->string('uuid', 36)->unique();
            $t->string('name', 190);
            $t->boolean('brevo_enabled')->default(false);
            $t->boolean('notify_enabled')->default(false);
            $t->boolean('autoresponder_enabled')->default(false);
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

    private function createUser(string $role, string $email, string $name): User
    {
        return Auditor::instance()->withoutAuditing(function () use ($role, $email, $name): User {
            $u = new User([
                'email' => $email,
                'name' => $name,
                'password_hash' => password_hash('Secret123!', PASSWORD_DEFAULT),
                'role' => $role,
                'is_active' => true,
                'token_version' => 1,
            ]);
            $u->save();

            return $u;
        });
    }

    private function createFormWithSubmissions(): array
    {
        return Auditor::instance()->withoutAuditing(function (): array {
            $form = Form::create([
                'uuid' => 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee',
                'name' => 'Contatti Cliente',
                'status' => 'active',
            ]);
            FormField::create([
                'form_id' => $form->id,
                'key' => 'email',
                'label' => 'Email',
                'type' => 'email',
                'required' => true,
                'sort_order' => 0,
            ]);

            $real = Submission::create([
                'form_id' => $form->id,
                'payload' => ['email' => 'cliente@esempio.it'],
                'created_at' => '2026-12-07 10:00:00',
            ]);
            $test1 = Submission::create([
                'form_id' => $form->id,
                'payload' => ['email' => 'prova1@edysma.com'],
                'created_at' => '2026-12-07 09:00:00',
            ]);
            $test2 = Submission::create([
                'form_id' => $form->id,
                'payload' => ['email' => 'prova2@edysma.com'],
                'created_at' => '2026-12-07 08:30:00',
            ]);

            return [$form, $real, $test1, $test2];
        });
    }

    private function makeApp(): \Slim\App
    {
        $app = AppFactory::create();
        $app->add(new AuditMiddleware(flushImmediately: true));
        $app->addBodyParsingMiddleware();
        $app->addRoutingMiddleware();

        $app->group('/api/forms', function ($group) {
            $group->get('/{id:[0-9]+}/submissions', [SubmissionController::class, 'index']);
            $group->get('/{id:[0-9]+}/submissions/export', [SubmissionController::class, 'export']);
        })->add(new AuthMiddleware());

        $app->group('/api/submissions', function ($group) {
            $group->get('', [SubmissionController::class, 'all']);
            $group->get('/export', [SubmissionController::class, 'exportAll']);
            $group->post('/bulk-delete', [SubmissionController::class, 'bulkDelete'])->add(new AuthMiddleware('delete_submissions'));
            $group->post('/bulk-restore', [SubmissionController::class, 'bulkRestore'])->add(new AuthMiddleware('delete_submissions'));
            $group->delete('/{id:[0-9]+}', [SubmissionController::class, 'destroy'])->add(new AuthMiddleware('delete_submissions'));
            $group->post('/{id:[0-9]+}/restore', [SubmissionController::class, 'restore'])->add(new AuthMiddleware('delete_submissions'));
        })->add(new AuthMiddleware('view_all_submissions'));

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
        $req = $factory->createServerRequest($method, $path, ['REMOTE_ADDR' => '127.0.0.1'])
            ->withHeader('Authorization', 'Bearer ' . $jwt);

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

    public function testOnlySuperAdminCanArchiveRestoreAndViewTrashedSubmissions(): void
    {
        $super = $this->createUser(User::ROLE_SUPER_ADMIN, 'super@edysma.test', 'Francesco Super');
        $admin = $this->createUser(User::ROLE_ADMIN, 'admin@edysma.test', 'Admin Team');
        [$form, $real, $test1, $test2] = $this->createFormWithSubmissions();

        // Admin NON può archiviare o ripristinare (403)
        self::assertSame(403, $this->requestAs($admin, 'DELETE', "/api/submissions/{$test1->id}")->getStatusCode());
        self::assertSame(403, $this->requestAs($admin, 'POST', '/api/submissions/bulk-delete', ['ids' => [$test1->id]])->getStatusCode());

        // Super Admin archivia una submission di test (soft-delete)
        $resDel = $this->requestAs($super, 'DELETE', "/api/submissions/{$test1->id}");
        self::assertSame(200, $resDel->getStatusCode());
        self::assertNotNull($this->json($resDel)['data']['deleted_at']);

        // Nel DB il record esiste ancora ma non compare nelle query standard (Form::withCount, liste, export)
        self::assertNull(Submission::find($test1->id));
        self::assertNotNull(Submission::onlyTrashed()->find($test1->id));
        self::assertSame(2, Form::withCount('submissions')->find($form->id)->submissions_count);

        // Lista standard per form: 2 attive + counts.trashed = 1 per Super Admin
        $listSuper = $this->json($this->requestAs($super, 'GET', "/api/forms/{$form->id}/submissions"))['data'];
        self::assertCount(2, $listSuper['items']);
        self::assertSame(2, $listSuper['counts']['all']);
        self::assertSame(1, $listSuper['counts']['trashed']);

        // Lista cestino (?trashed=only) per Super Admin: vede test1 con autore archiviazione
        $trashSuper = $this->json($this->requestAs($super, 'GET', "/api/forms/{$form->id}/submissions?trashed=only"))['data'];
        self::assertCount(1, $trashSuper['items']);
        self::assertSame($test1->id, $trashSuper['items'][0]['id']);
        self::assertSame('Francesco Super', $trashSuper['items'][0]['deleted_by_label']);

        // Admin che passa ?trashed=only NON vede il cestino (forzato a active) e non riceve counts.trashed
        $adminForced = $this->json($this->requestAs($admin, 'GET', "/api/forms/{$form->id}/submissions?trashed=only"))['data'];
        self::assertCount(2, $adminForced['items']);
        self::assertArrayNotHasKey('trashed', $adminForced['counts']);

        // Export CSV standard NON include prova1@edysma.com
        $csvActive = (string) $this->requestAs($super, 'GET', "/api/forms/{$form->id}/submissions/export")->getBody();
        self::assertStringContainsString('cliente@esempio.it', $csvActive);
        self::assertStringNotContainsString('prova1@edysma.com', $csvActive);

        // Export CSV cestino (?trashed=only) include prova1@edysma.com e colonna archiviata_il
        $csvTrash = (string) $this->requestAs($super, 'GET', "/api/forms/{$form->id}/submissions/export?trashed=only")->getBody();
        self::assertStringContainsString('archiviata_il', $csvTrash);
        self::assertStringContainsString('prova1@edysma.com', $csvTrash);
        self::assertStringNotContainsString('cliente@esempio.it', $csvTrash);

        // Audit log contiene evento submission.archived
        self::assertTrue(AuditLog::where('action', 'submission.archived')->where('subject_id', $test1->id)->exists());

        // Ripristino singolo (bloccato per Admin, consentito per Super Admin)
        self::assertSame(403, $this->requestAs($admin, 'POST', "/api/submissions/{$test1->id}/restore")->getStatusCode());
        $resRestore = $this->requestAs($super, 'POST', "/api/submissions/{$test1->id}/restore");
        self::assertSame(200, $resRestore->getStatusCode());
        self::assertSame(3, $form->submissions()->count());
        self::assertNull(Submission::find($test1->id)->deleted_by);
        self::assertTrue(AuditLog::where('action', 'submission.restored')->where('subject_id', $test1->id)->exists());
    }

    public function testBulkArchiveAndRestoreAcrossGlobalView(): void
    {
        $super = $this->createUser(User::ROLE_SUPER_ADMIN, 'super@edysma.test', 'Francesco Super');
        [$form, $real, $test1, $test2] = $this->createFormWithSubmissions();

        // Bulk archive di 2 prove di test
        $resBulkDel = $this->requestAs($super, 'POST', '/api/submissions/bulk-delete', [
            'ids' => [$test1->id, $test2->id],
        ]);
        self::assertSame(200, $resBulkDel->getStatusCode());
        self::assertSame(2, $this->json($resBulkDel)['data']['archived']);

        // Vista globale: 1 attiva, 2 archiviate
        $globalActive = $this->json($this->requestAs($super, 'GET', '/api/submissions'))['data'];
        self::assertCount(1, $globalActive['items']);
        self::assertSame($real->id, $globalActive['items'][0]['id']);
        self::assertSame(1, $globalActive['active_count']);
        self::assertSame(2, $globalActive['trashed_count']);

        $globalTrash = $this->json($this->requestAs($super, 'GET', '/api/submissions?trashed=only'))['data'];
        self::assertCount(2, $globalTrash['items']);

        // Bulk restore delle 2 prove
        $resBulkRestore = $this->requestAs($super, 'POST', '/api/submissions/bulk-restore', [
            'ids' => [$test1->id, $test2->id],
        ]);
        self::assertSame(200, $resBulkRestore->getStatusCode());
        self::assertSame(2, $this->json($resBulkRestore)['data']['restored']);
        self::assertSame(3, Submission::count());
        self::assertSame(0, Submission::onlyTrashed()->count());
    }
}
