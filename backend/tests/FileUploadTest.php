<?php

declare(strict_types=1);

namespace Ecf\Tests;

use Ecf\Models\SubmissionFile;
use Ecf\Services\FileStorage;
use Ecf\Services\FormDefinitionService;
use Ecf\Services\FormRenderer;
use Ecf\Services\FormValidator;
use Ecf\Services\NotificationService;
use Ecf\Support\FileTypes;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\UploadedFile;

/**
 * Campo di tipo "file": validazione server (numero, dimensione, formato reale),
 * ricodifica immagini, link firmati, render e schema API. Nessun DB.
 */
final class FileUploadTest extends TestCase
{
    /** @var string[] */
    private array $tmpFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tmpFiles as $f) {
            @unlink($f);
        }
        $this->tmpFiles = [];
    }

    // --- Validazione ------------------------------------------------------

    public function testRequiredFileFieldWithoutUploadFails(): void
    {
        $form = Support::makeForm([['key' => 'foto', 'label' => 'Foto', 'type' => 'file', 'required' => true]]);
        $v = new FormValidator();

        $this->assertFalse($v->validate($form, [], []));
        $this->assertArrayHasKey('foto', $v->errors());
    }

    public function testOptionalFileFieldWithoutUploadIsEmptyList(): void
    {
        $form = Support::makeForm([['key' => 'foto', 'label' => 'Foto', 'type' => 'file']]);
        $v = new FormValidator();

        // Anche un "no file" esplicito del browser (UPLOAD_ERR_NO_FILE) conta come vuoto.
        $empty = new UploadedFile($this->tmp(''), '', null, 0, UPLOAD_ERR_NO_FILE);
        $this->assertTrue($v->validate($form, [], ['foto' => [$empty]]));
        $this->assertSame([], $v->clean()['foto']);
        $this->assertSame([], $v->acceptedFiles());
    }

    public function testValidImagesAreAcceptedAndNamesGoInPayload(): void
    {
        $form = Support::makeForm([[
            'key' => 'foto', 'label' => 'Foto', 'type' => 'file',
            'validation' => ['max_files' => 3, 'accept' => ['jpg', 'png']],
        ]]);
        $v = new FormValidator();
        $files = [
            $this->upload($this->png(40, 30), 'casa.png'),
            $this->upload($this->jpeg(40, 30), '../../etc/salotto.jpg'),
        ];

        $this->assertTrue($v->validate($form, ['foto' => 'C:\\fakepath\\ignorato.png'], ['foto' => $files]));
        // Il nome è ripulito dal percorso; il valore testuale inviato è ignorato.
        $this->assertSame(['casa.png', 'salotto.jpg'], $v->clean()['foto']);
        $this->assertSame(['png', 'jpg'], array_column($v->acceptedFiles()['foto'], 'type'));
    }

    public function testTooManyFilesIsRejected(): void
    {
        $form = Support::makeForm([['key' => 'foto', 'label' => 'Foto', 'type' => 'file', 'validation' => ['max_files' => 2]]]);
        $v = new FormValidator();
        $files = [
            $this->upload($this->png(), 'a.png'),
            $this->upload($this->png(), 'b.png'),
            $this->upload($this->png(), 'c.png'),
        ];

        $this->assertFalse($v->validate($form, [], ['foto' => $files]));
        $this->assertStringContainsString('al massimo 2 file', $v->errors()['foto'][0]);
    }

    public function testFormatIsCheckedOnRealContentNotExtension(): void
    {
        $form = Support::makeForm([['key' => 'foto', 'label' => 'Foto', 'type' => 'file', 'validation' => ['accept' => ['jpg', 'png']]]]);
        $v = new FormValidator();
        $fake = $this->upload($this->tmp("<?php echo 'ciao';"), 'innocua.jpg');

        $this->assertFalse($v->validate($form, [], ['foto' => [$fake]]));
        $this->assertStringContainsString('non è in un formato ammesso', $v->errors()['foto'][0]);
    }

    public function testFormatNotInAcceptListIsRejected(): void
    {
        $form = Support::makeForm([['key' => 'doc', 'label' => 'Documento', 'type' => 'file', 'validation' => ['accept' => ['pdf']]]]);
        $v = new FormValidator();

        $this->assertFalse($v->validate($form, [], ['doc' => [$this->upload($this->png(), 'foto.png')]]));
    }

    public function testPdfIsAccepted(): void
    {
        $form = Support::makeForm([['key' => 'doc', 'label' => 'Documento', 'type' => 'file', 'validation' => ['accept' => ['pdf']]]]);
        $v = new FormValidator();
        $pdf = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n";

        $this->assertTrue($v->validate($form, [], ['doc' => [$this->upload($this->tmp($pdf), 'preventivo.pdf')]]));
    }

    public function testOversizedFileIsRejected(): void
    {
        $form = Support::makeForm([['key' => 'foto', 'label' => 'Foto', 'type' => 'file']]);
        $v = new FormValidator();
        $big = new UploadedFile($this->png(), 'enorme.png', 'image/png', FileTypes::MAX_FILE_BYTES + 1, UPLOAD_ERR_OK);

        $this->assertFalse($v->validate($form, [], ['foto' => [$big]]));
        $this->assertStringContainsString('supera', $v->errors()['foto'][0]);
    }

    public function testPhpUploadErrorIsReported(): void
    {
        $form = Support::makeForm([['key' => 'foto', 'label' => 'Foto', 'type' => 'file']]);
        $v = new FormValidator();
        $failed = new UploadedFile($this->png(), 'foto.png', 'image/png', 10, UPLOAD_ERR_INI_SIZE);

        $this->assertFalse($v->validate($form, [], ['foto' => [$failed]]));
    }

    public function testTotalSizeLimitAcrossFields(): void
    {
        $fields = [];
        for ($i = 1; $i <= 5; $i++) {
            $fields[] = ['key' => "f{$i}", 'label' => "F{$i}", 'type' => 'file'];
        }
        $form = Support::makeForm($fields);
        $v = new FormValidator();

        // 5 file da 4,5 MB dichiarati = 22,5 MB > 20 MB per submission.
        $files = [];
        for ($i = 1; $i <= 5; $i++) {
            $files["f{$i}"] = [new UploadedFile($this->png(), "f{$i}.png", 'image/png', (int) (4.5 * 1024 * 1024), UPLOAD_ERR_OK)];
        }

        $this->assertFalse($v->validate($form, [], $files));
        $this->assertArrayHasKey('f5', $v->errors());
        $this->assertArrayNotHasKey('f1', $v->errors());
    }

    public function testSanitizeName(): void
    {
        $this->assertSame('foto.jpg', FileTypes::sanitizeName('C:\\Users\\mario\\foto.jpg'));
        $this->assertSame('a_b_.png', FileTypes::sanitizeName('a<b>.png'));
        $this->assertSame('file', FileTypes::sanitizeName('...'));
        $this->assertSame('città è.pdf', FileTypes::sanitizeName("città è.pdf\x00"));
    }

    // --- Elaborazione immagini -----------------------------------------------

    public function testImagesAreResizedAndReencoded(): void
    {
        $source = $this->jpeg(2600, 1300);
        $prepared = (new FileStorage())->prepare($this->upload($source, 'grande.jpg'), 'jpg');
        $this->tmpFiles[] = $prepared['tmp'];

        [$w, $h] = getimagesize($prepared['tmp']);
        $this->assertSame(FileTypes::IMAGE_MAX_SIDE, $w);
        $this->assertSame(960, $h);
        $this->assertSame('image/jpeg', $prepared['mime']);
        $this->assertSame(hash_file('sha256', $prepared['tmp']), $prepared['sha256']);
    }

    public function testReencodingStripsTrailingPayload(): void
    {
        // PNG "poliglotta": dati validi + codice accodato dopo IEND.
        $path = $this->png(20, 20);
        file_put_contents($path, file_get_contents($path) . '<?php system($_GET["c"]); ?>');

        $prepared = (new FileStorage())->prepare($this->upload($path, 'poli.png'), 'png');
        $this->tmpFiles[] = $prepared['tmp'];

        $this->assertStringNotContainsString('<?php', (string) file_get_contents($prepared['tmp']));
    }

    public function testCorruptedImageIsRejectedDuringPrepare(): void
    {
        $path = $this->tmp("\x89PNG\r\n\x1a\nnon-una-vera-immagine");

        $this->expectException(\RuntimeException::class);
        (new FileStorage())->prepare($this->upload($path, 'rotta.png'), 'png');
    }

    // --- Link firmati -----------------------------------------------------

    public function testSignedLinksVerifyAndExpire(): void
    {
        $_ENV['JWT_SECRET'] = 'segreto-di-test-abbastanza-lungo';
        $_ENV['APP_URL'] = 'https://ecf.test';

        $file = new SubmissionFile();
        $file->id = 42;

        $url = FileStorage::signedUrl($file);
        $this->assertStringStartsWith('https://ecf.test/api/files/42/download?expires=', $url);

        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        $this->assertTrue(FileStorage::verifySignature(42, (int) $q['expires'], (string) $q['sig']));
        $this->assertFalse(FileStorage::verifySignature(43, (int) $q['expires'], (string) $q['sig']), 'firma legata all\'id');
        $this->assertFalse(FileStorage::verifySignature(42, (int) $q['expires'] + 1, (string) $q['sig']), 'scadenza non modificabile');

        $expired = time() - 10;
        $expiredUrl = FileStorage::signedUrl($file, $expired);
        parse_str((string) parse_url($expiredUrl, PHP_URL_QUERY), $q2);
        $this->assertFalse(FileStorage::verifySignature(42, $expired, (string) $q2['sig']));
    }

    public function testAbsolutePathRejectsTraversal(): void
    {
        $this->expectException(\RuntimeException::class);
        (new FileStorage())->absolutePath('1/../../.env');
    }

    // --- Render -----------------------------------------------------------

    public function testRendersFileInput(): void
    {
        $form = Support::makeForm([
            ['key' => 'foto', 'label' => 'Foto', 'type' => 'file', 'validation' => ['max_files' => 3, 'accept' => ['jpg', 'png']]],
            ['key' => 'cv', 'label' => 'CV', 'type' => 'file', 'required' => true, 'validation' => ['accept' => ['pdf']]],
        ]);
        $html = (new FormRenderer())->render($form);

        $this->assertStringContainsString('class="ecf-field ecf-field-file"', $html);
        $this->assertMatchesRegularExpression('/<input class="ecf-input ecf-file" type="file" id="ecf-foto" name="foto" accept="[^"]*\.jpg[^"]*" data-ecf-max-files="3"[^>]* multiple>/', $html);
        $this->assertMatchesRegularExpression('/name="cv" accept="\.pdf,application\/pdf" data-ecf-max-files="1"[^>]* required>/', $html);
        $this->assertStringNotContainsString('name="cv" multiple', $html);
        $this->assertStringContainsString('Fino a 3 file · JPG, PNG · max 5,0 MB ciascuno', $html);
    }

    public function testFormsWithoutFileFieldsAreUnchanged(): void
    {
        $form = Support::makeForm([['key' => 'nome', 'label' => 'Nome', 'type' => 'text']]);
        $html = (new FormRenderer())->render($form);

        $this->assertStringNotContainsString('type="file"', $html);
        $this->assertStringContainsString('<input class="ecf-input" type="text" id="ecf-nome" name="nome">', $html);
    }

    // --- Schema / API v1 ----------------------------------------------------

    public function testStrictApiValidationForFileRules(): void
    {
        $svc = new FormDefinitionService();
        $errors = $svc->validateStrict([
            'name' => 'Preventivo',
            'file_retention_months' => 0,
            'fields' => [
                ['label' => 'Foto', 'type' => 'file', 'validation' => ['max_files' => 11, 'accept' => ['jpg', 'exe']]],
                ['label' => 'Nome', 'type' => 'text', 'validation' => ['max_files' => 2]],
            ],
        ]);

        $this->assertArrayHasKey('fields.0.validation.max_files', $errors);
        $this->assertArrayHasKey('fields.0.validation.accept', $errors);
        $this->assertStringContainsString("'exe'", $errors['fields.0.validation.accept'][0]);
        $this->assertArrayHasKey('fields.1.validation', $errors);
        $this->assertArrayHasKey('file_retention_months', $errors);

        $ok = $svc->validateStrict([
            'name' => 'Preventivo',
            'file_retention_months' => 24,
            'fields' => [['label' => 'Foto', 'type' => 'file', 'validation' => ['max_files' => 3, 'accept' => ['jpg', 'png', 'gif']]]],
        ]);
        $this->assertSame([], $ok);
    }

    public function testValidationNormalizationForFileRules(): void
    {
        $out = FormDefinitionService::normalizeValidationRules(['max_files' => '25', 'accept' => ['JPG', 'exe', 'pdf', 'jpg']]);
        $this->assertSame(['max_files' => 10, 'accept' => ['jpg', 'pdf']], $out);
    }

    public function testFileFieldsCannotBeMappedToBrevo(): void
    {
        $attrs = (new FormDefinitionService())->extractFormAttributes([
            'name' => 'Preventivo',
            'brevo_field_mapping' => ['EMAIL' => 'email', 'FOTO' => 'foto'],
            'fields' => [
                ['key' => 'email', 'label' => 'Email', 'type' => 'email'],
                ['key' => 'foto', 'label' => 'Foto', 'type' => 'file'],
            ],
        ]);

        $this->assertSame(['EMAIL' => 'email'], $attrs['brevo_field_mapping']);
    }

    // --- Email ------------------------------------------------------------

    public function testNotificationShowsSignedLinksWhenFilesAreNotAttached(): void
    {
        $form = Support::makeForm([
            ['key' => 'nome', 'label' => 'Nome', 'type' => 'text'],
            ['key' => 'foto', 'label' => 'Foto partenza', 'type' => 'file'],
        ], ['name' => 'Preventivo']);

        $msg = (new NotificationService())->buildNotification(
            $form,
            ['nome' => 'Mario', 'foto' => ['casa.jpg', 'scale.jpg']],
            null,
            null,
            [
                ['field_key' => 'foto', 'name' => 'casa.jpg', 'url' => 'https://ecf.test/api/files/1/download?expires=1&sig=a'],
                ['field_key' => 'foto', 'name' => 'scale.jpg', 'url' => 'https://ecf.test/api/files/2/download?expires=1&sig=b'],
            ]
        );

        $this->assertStringContainsString('<a href="https://ecf.test/api/files/1/download?expires=1&amp;sig=a"', $msg['html']);
        $this->assertStringContainsString('>scale.jpg</a>', $msg['html']);
        $this->assertStringContainsString('casa.jpg — https://ecf.test/api/files/1/download', $msg['text']);
        $this->assertStringContainsString('scaricabili dai link', $msg['text']);
    }

    public function testNotificationMentionsAttachments(): void
    {
        $form = Support::makeForm([['key' => 'foto', 'label' => 'Foto', 'type' => 'file']], ['name' => 'Preventivo']);

        $msg = (new NotificationService())->buildNotification(
            $form,
            ['foto' => ['casa.jpg']],
            null,
            null,
            [['field_key' => 'foto', 'name' => 'casa.jpg', 'url' => null]]
        );

        $this->assertStringContainsString('casa.jpg', $msg['html']);
        $this->assertStringNotContainsString('<a href', $msg['html']);
        $this->assertStringContainsString('1 allegati a questa email', $msg['text']);
    }

    // --- Helper -----------------------------------------------------------

    private function tmp(string $content): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'ecf_test_');
        file_put_contents($path, $content);
        $this->tmpFiles[] = $path;

        return $path;
    }

    private function png(int $w = 10, int $h = 10): string
    {
        $img = imagecreatetruecolor($w, $h);
        $path = $this->tmp('');
        imagepng($img, $path);
        imagedestroy($img);

        return $path;
    }

    private function jpeg(int $w = 10, int $h = 10): string
    {
        $img = imagecreatetruecolor($w, $h);
        $path = $this->tmp('');
        imagejpeg($img, $path, 80);
        imagedestroy($img);

        return $path;
    }

    private function upload(string $path, string $name): UploadedFile
    {
        return new UploadedFile($path, $name, null, (int) filesize($path), UPLOAD_ERR_OK);
    }
}
