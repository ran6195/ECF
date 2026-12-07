<?php

declare(strict_types=1);

namespace Ecf\Tests;

use Ecf\Services\FormDefinitionService;
use Ecf\Services\FormRenderer;
use Ecf\Services\FormValidator;
use Ecf\Services\NotificationService;
use PHPUnit\Framework\TestCase;

/**
 * Date collegate (validation.min_field / max_field) e formato GG/MM/AAAA
 * delle date nelle sole email.
 */
final class LinkedDatesTest extends TestCase
{
    private function form(): \Ecf\Models\Form
    {
        return Support::makeForm([
            ['key' => 'partenza', 'label' => 'Data partenza', 'type' => 'date', 'required' => true],
            ['key' => 'arrivo', 'label' => 'Data arrivo', 'type' => 'date', 'validation' => ['min_field' => 'partenza']],
            ['key' => 'sopralluogo', 'label' => 'Sopralluogo', 'type' => 'date', 'validation' => ['max_field' => 'partenza']],
        ]);
    }

    public function testEndDateBeforeStartIsRejected(): void
    {
        $v = new FormValidator();

        $this->assertFalse($v->validate($this->form(), ['partenza' => '2027-03-10', 'arrivo' => '2027-03-09']));
        $this->assertSame(['"Data arrivo" non può essere precedente a "Data partenza".'], $v->errors()['arrivo']);
    }

    public function testMaxFieldIsEnforced(): void
    {
        $v = new FormValidator();

        $this->assertFalse($v->validate($this->form(), ['partenza' => '2027-03-10', 'sopralluogo' => '2027-03-11']));
        $this->assertArrayHasKey('sopralluogo', $v->errors());
    }

    public function testSameDayAndValidRangesPass(): void
    {
        $v = new FormValidator();

        $this->assertTrue($v->validate($this->form(), ['partenza' => '2027-03-10', 'arrivo' => '2027-03-10', 'sopralluogo' => '2027-03-01']));
        $this->assertTrue($v->validate($this->form(), ['partenza' => '2027-03-10', 'arrivo' => '2027-04-01']));
    }

    public function testConstraintSkippedWhenOtherDateMissingOrInvalid(): void
    {
        $form = Support::makeForm([
            ['key' => 'partenza', 'label' => 'Data partenza', 'type' => 'date'],
            ['key' => 'arrivo', 'label' => 'Data arrivo', 'type' => 'date', 'validation' => ['min_field' => 'partenza']],
        ]);
        $v = new FormValidator();

        $this->assertTrue($v->validate($form, ['arrivo' => '2027-01-01']));
        $this->assertFalse($v->validate($form, ['partenza' => 'ieri', 'arrivo' => '2027-01-01']));
        $this->assertArrayNotHasKey('arrivo', $v->errors());
    }

    public function testRendererExposesLinks(): void
    {
        $html = (new FormRenderer())->render($this->form());

        $this->assertMatchesRegularExpression('#<input[^>]+name="arrivo"[^>]+data-ecf-min-field="partenza"#', $html);
        $this->assertMatchesRegularExpression('#<input[^>]+name="sopralluogo"[^>]+data-ecf-max-field="partenza"#', $html);
    }

    public function testStrictValidation(): void
    {
        $svc = new FormDefinitionService();
        $errors = $svc->validateStrict([
            'name' => 'P',
            'fields' => [
                ['key' => 'inizio', 'label' => 'Inizio', 'type' => 'date', 'validation' => ['min_field' => 'inizio']],
                ['key' => 'fine', 'label' => 'Fine', 'type' => 'date', 'validation' => ['min_field' => 'inesistente']],
                ['key' => 'nome', 'label' => 'Nome', 'type' => 'text', 'validation' => ['max_field' => 'inizio']],
                ['key' => 'altro', 'label' => 'Altro', 'type' => 'date', 'validation' => ['max_field' => 'nome']],
            ],
        ]);

        $this->assertArrayHasKey('fields.0.validation.min_field', $errors);
        $this->assertArrayHasKey('fields.1.validation.min_field', $errors);
        $this->assertArrayHasKey('fields.2.validation.max_field', $errors);
        $this->assertArrayHasKey('fields.3.validation.max_field', $errors);

        $this->assertSame([], $svc->validateStrict([
            'name' => 'P',
            'fields' => [
                ['key' => 'inizio', 'label' => 'Inizio', 'type' => 'date'],
                ['key' => 'fine', 'label' => 'Fine', 'type' => 'date', 'validation' => ['min_field' => 'inizio']],
            ],
        ]));
    }

    public function testNormalizationKeepsOnlyValidKeys(): void
    {
        $this->assertSame(['min_field' => 'partenza'], FormDefinitionService::normalizeValidationRules(['min_field' => 'partenza', 'max_field' => '"><script>']));
    }

    public function testEmailsShowItalianDateFormat(): void
    {
        $form = Support::makeForm([
            ['key' => 'partenza', 'label' => 'Data partenza', 'type' => 'date'],
            ['key' => 'codice', 'label' => 'Codice', 'type' => 'text'],
        ], [
            'name' => 'Trasloco',
            'notify_subject' => 'Partenza {partenza}',
            'autoresponder_enabled' => true,
            'autoresponder_email_field' => 'email',
            'autoresponder_body' => 'Ci vediamo il {partenza}.',
        ]);
        $payload = ['partenza' => '2027-03-10', 'codice' => '2027-03-10', 'email' => 'a@b.it'];
        $svc = new NotificationService();

        $msg = $svc->buildNotification($form, $payload);
        $this->assertSame('Partenza 10/03/2027', $msg['subject']);
        $this->assertStringContainsString('Data partenza: 10/03/2027', $msg['text']);
        // Un campo di testo con un valore "a forma di data" non viene toccato.
        $this->assertStringContainsString('Codice: 2027-03-10', $msg['text']);

        $auto = $svc->buildAutoresponder($form, $payload);
        $this->assertStringContainsString('Ci vediamo il 10/03/2027.', $auto['text']);
    }
}
