<?php

declare(strict_types=1);

namespace Ecf\Tests;

use Ecf\Models\FormField;
use Ecf\Services\FormDefinitionService;
use Ecf\Services\FormRenderer;
use Ecf\Services\FormValidator;
use PHPUnit\Framework\TestCase;

/**
 * Campi hidden compilati automaticamente dalla pagina ospite (validation.auto).
 */
final class HiddenAutoTest extends TestCase
{
    public function testRendererExposesSourceAndFallback(): void
    {
        $html = (new FormRenderer())->render(Support::makeForm([
            ['key' => 'fonte', 'label' => 'Fonte', 'type' => 'hidden', 'placeholder' => 'diretto', 'validation' => ['auto' => 'utm_source']],
            ['key' => 'fisso', 'label' => 'Fisso', 'type' => 'hidden', 'placeholder' => 'x'],
        ]));

        $this->assertStringContainsString('<input type="hidden" name="fonte" value="diretto" data-ecf-auto="utm_source">', $html);
        $this->assertStringContainsString('<input type="hidden" name="fisso" value="x">', $html);
    }

    public function testUnknownSourceIsNotRendered(): void
    {
        $html = (new FormRenderer())->render(Support::makeForm([
            ['key' => 'f', 'label' => 'F', 'type' => 'hidden', 'validation' => ['auto' => 'cookie']],
        ]));

        $this->assertStringNotContainsString('data-ecf-auto', $html);
    }

    public function testAutoValuesAreSanitizedAndCapped(): void
    {
        $form = Support::makeForm([
            ['key' => 'url', 'label' => 'URL', 'type' => 'hidden', 'validation' => ['auto' => 'page_url']],
        ]);
        $v = new FormValidator();

        $this->assertTrue($v->validate($form, ['url' => "https://esempio.it/?a=1\r\nX: y" . str_repeat('a', 2000)]));
        $clean = $v->clean()['url'];
        $this->assertStringNotContainsString("\n", $clean);
        $this->assertSame(FormField::AUTO_MAX_LENGTH, mb_strlen($clean));
    }

    public function testStrictValidationAndNormalization(): void
    {
        $svc = new FormDefinitionService();
        $errors = $svc->validateStrict([
            'name' => 'P',
            'fields' => [
                ['label' => 'A', 'type' => 'hidden', 'validation' => ['auto' => 'cookie']],
                ['label' => 'B', 'type' => 'text', 'validation' => ['auto' => 'referrer']],
            ],
        ]);
        $this->assertArrayHasKey('fields.0.validation.auto', $errors);
        $this->assertArrayHasKey('fields.1.validation.auto', $errors);

        $this->assertSame([], $svc->validateStrict([
            'name' => 'P',
            'fields' => [['label' => 'Provenienza', 'type' => 'hidden', 'validation' => ['auto' => 'referrer']]],
        ]));

        $this->assertSame(['auto' => 'gclid'], FormDefinitionService::normalizeValidationRules(['auto' => 'gclid']));
        $this->assertNull(FormDefinitionService::normalizeValidationRules(['auto' => 'document.cookie']));
    }

    public function testHiddenFieldsAreNeverRequired(): void
    {
        // Anche un campo salvato come obbligatorio in passato non blocca l'invio.
        $form = Support::makeForm([
            ['key' => 'utm_medium', 'label' => 'Mezzo', 'type' => 'hidden', 'required' => true, 'validation' => ['auto' => 'utm_medium']],
        ]);
        $v = new FormValidator();
        $this->assertTrue($v->validate($form, []));
        $this->assertSame(['utm_medium' => ''], $v->clean());

        $svc = new FormDefinitionService();
        $built = $svc->buildInMemoryForm(['name' => 'P', 'fields' => [['key' => 'h', 'label' => 'H', 'type' => 'hidden', 'required' => true]]]);
        $this->assertFalse($built->fields->first()->required);

        $errors = $svc->validateStrict(['name' => 'P', 'fields' => [['label' => 'H', 'type' => 'hidden', 'required' => true]]]);
        $this->assertArrayHasKey('fields.0.required', $errors);
    }
}
