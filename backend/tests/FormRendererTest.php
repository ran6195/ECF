<?php

declare(strict_types=1);

namespace Ecf\Tests;

use Ecf\Services\FormRenderer;
use PHPUnit\Framework\TestCase;

final class FormRendererTest extends TestCase
{
    public function testRendersFieldsAndStyle(): void
    {
        $form = Support::makeForm([
            ['key' => 'nome', 'label' => 'Nome', 'type' => 'text', 'required' => true],
            ['key' => 'messaggio', 'label' => 'Messaggio', 'type' => 'textarea', 'required' => true],
        ]);

        $html = (new FormRenderer())->render($form);

        $this->assertStringContainsString('<style>', $html);
        $this->assertStringContainsString('name="nome"', $html);
        $this->assertStringContainsString('<textarea', $html);
        $this->assertStringContainsString('type="submit"', $html);
    }

    public function testHoneypotIsIncluded(): void
    {
        $form = Support::makeForm([
            ['key' => 'nome', 'label' => 'Nome', 'type' => 'text'],
        ]);

        $html = (new FormRenderer())->render($form);

        $this->assertStringContainsString(FormRenderer::HONEYPOT_KEY, $html);
        $this->assertStringContainsString('ecf-hp', $html);
    }

    public function testThemeVariablesAndCustomCssAreApplied(): void
    {
        $form = Support::makeForm(
            [['key' => 'nome', 'label' => 'Nome', 'type' => 'text']],
            ['style' => [
                'theme' => ['primary' => '#ff0000', 'background' => '#0f172a'],
                'customCss' => '.ecf-submit { letter-spacing: 1px; }',
            ]]
        );

        $html = (new FormRenderer())->render($form);

        $this->assertStringContainsString('--ecf-primary: #ff0000;', $html);
        $this->assertStringContainsString('--ecf-bg: #0f172a;', $html);
        $this->assertStringContainsString('letter-spacing: 1px', $html);
    }

    public function testFormIsFullWidthWithDefaultReadabilityCap(): void
    {
        $form = Support::makeForm([
            ['key' => 'nome', 'label' => 'Nome', 'type' => 'text'],
        ]);

        $html = (new FormRenderer())->render($form);

        // Il form occupa il 100% del contenitore...
        $this->assertStringContainsString('width: 100%; max-width: var(--ecf-max-width);', $html);
        // ...con il cap di leggibilità di default a 720px.
        $this->assertStringContainsString('--ecf-max-width: 720px;', $html);
    }

    public function testMaxWidthCanBeOverriddenToFull(): void
    {
        $form = Support::makeForm(
            [['key' => 'nome', 'label' => 'Nome', 'type' => 'text']],
            ['style' => ['theme' => ['maxWidth' => '100%']]]
        );

        $html = (new FormRenderer())->render($form);

        $this->assertStringContainsString('--ecf-max-width: 100%;', $html);
    }

    public function testFormIsCenteredByDefault(): void
    {
        $form = Support::makeForm([
            ['key' => 'nome', 'label' => 'Nome', 'type' => 'text'],
        ]);

        $html = (new FormRenderer())->render($form);

        $this->assertStringContainsString('--ecf-form-margin: 0 auto;', $html);
        $this->assertStringContainsString('margin: var(--ecf-form-margin);', $html);
    }

    public function testFormAlignmentCanBeOverridden(): void
    {
        $form = Support::makeForm(
            [['key' => 'nome', 'label' => 'Nome', 'type' => 'text']],
            ['style' => ['theme' => ['align' => 'right']]]
        );

        $html = (new FormRenderer())->render($form);

        $this->assertStringContainsString('--ecf-form-margin: 0 0 0 auto;', $html);
    }

    public function testCustomCssCannotBreakOutOfStyleTag(): void
    {
        $form = Support::makeForm(
            [['key' => 'nome', 'label' => 'Nome', 'type' => 'text']],
            ['style' => ['customCss' => '</style><script>alert(1)</script>']]
        );

        $html = (new FormRenderer())->render($form);

        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('</style><', $html);
    }

    public function testDynamicValuesAreEscaped(): void
    {
        $form = Support::makeForm([
            ['key' => 'nome', 'label' => '<script>alert(1)</script>', 'type' => 'text'],
        ], ['name' => '"><img src=x>']);

        $html = (new FormRenderer())->render($form);

        // Niente tag <script> grezzo iniettato dalla label.
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
    }

    public function testTimeSlotRendersGeneratedOptions(): void
    {
        $form = Support::makeForm([
            ['key' => 'orario', 'label' => 'Orario', 'type' => 'time_slot', 'validation' => [
                'start_time' => '09:00', 'end_time' => '10:00', 'step' => 30,
            ]],
        ]);

        $html = (new FormRenderer())->render($form);

        $this->assertStringContainsString('<select class="ecf-input ecf-select" id="ecf-orario" name="orario">', $html);
        $this->assertStringContainsString('<option value="09:00">09:00</option>', $html);
        $this->assertStringContainsString('<option value="09:30">09:30</option>', $html);
        $this->assertStringContainsString('<option value="10:00">10:00</option>', $html);
        $this->assertStringNotContainsString('<option value="10:30">', $html);
    }

    public function testTimeSlotFallsBackToDefaultRange(): void
    {
        $form = Support::makeForm([
            ['key' => 'orario', 'label' => 'Orario', 'type' => 'time_slot'],
        ]);

        $html = (new FormRenderer())->render($form);

        $this->assertStringContainsString('<option value="08:00">08:00</option>', $html);
        $this->assertStringContainsString('<option value="17:00">17:00</option>', $html);
    }

    public function testSelectUsesDefaultPlaceholderWhenNotConfigured(): void
    {
        $form = Support::makeForm([
            ['key' => 'colore', 'label' => 'Colore', 'type' => 'select', 'options' => [
                ['value' => 'rosso', 'label' => 'Rosso'],
            ]],
        ]);

        $html = (new FormRenderer())->render($form);

        $this->assertStringContainsString('<option value="">— Seleziona —</option>', $html);
    }

    public function testSelectPlaceholderLabelIsConfigurable(): void
    {
        $form = Support::makeForm([
            ['key' => 'colore', 'label' => 'Colore', 'type' => 'select', 'options' => [
                ['value' => 'rosso', 'label' => 'Rosso'],
            ], 'validation' => [
                'placeholder_label' => 'Scegli un colore...',
            ]],
        ]);

        $html = (new FormRenderer())->render($form);

        $this->assertStringContainsString('<option value="">Scegli un colore...</option>', $html);
        $this->assertStringNotContainsString('— Seleziona —', $html);
    }

    public function testTimeSlotPlaceholderLabelIsConfigurable(): void
    {
        $form = Support::makeForm([
            ['key' => 'orario', 'label' => 'Orario', 'type' => 'time_slot', 'validation' => [
                'start_time' => '09:00', 'end_time' => '10:00', 'step' => 30,
                'placeholder_label' => 'Scegli un orario...',
            ]],
        ]);

        $html = (new FormRenderer())->render($form);

        $this->assertStringContainsString('<option value="">Scegli un orario...</option>', $html);
    }

    public function testDateFieldRendersConstraintAttributesWhenConfigured(): void
    {
        $form = Support::makeForm([
            ['key' => 'appuntamento', 'label' => 'Appuntamento', 'type' => 'date', 'validation' => [
                'exclude_past' => true, 'exclude_weekends' => true,
            ]],
        ]);

        $html = (new FormRenderer())->render($form);
        $today = date('Y-m-d');

        $this->assertStringContainsString('min="' . $today . '"', $html);
        $this->assertStringContainsString('data-ecf-exclude-weekends="1"', $html);
    }

    public function testDateFieldWithExcludeWeekendsRendersHint(): void
    {
        $form = Support::makeForm([
            ['key' => 'appuntamento', 'label' => 'Appuntamento', 'type' => 'date', 'validation' => [
                'exclude_weekends' => true,
            ]],
        ]);

        $html = (new FormRenderer())->render($form);

        $this->assertStringContainsString('<p class="ecf-field-hint">Sabato e domenica non disponibili.</p>', $html);
    }

    public function testDateFieldWithoutExcludeWeekendsHasNoHint(): void
    {
        $form = Support::makeForm([
            ['key' => 'appuntamento', 'label' => 'Appuntamento', 'type' => 'date', 'validation' => [
                'exclude_past' => true,
            ]],
        ]);

        $html = (new FormRenderer())->render($form);

        $this->assertStringNotContainsString('<p class="ecf-field-hint">', $html);
    }

    public function testDateFieldWithoutConstraintsHasNoExtraAttributes(): void
    {
        $form = Support::makeForm([
            ['key' => 'appuntamento', 'label' => 'Appuntamento', 'type' => 'date'],
        ]);

        $html = (new FormRenderer())->render($form);

        $this->assertStringNotContainsString(' min=', $html);
        $this->assertStringNotContainsString('data-ecf-exclude-weekends', $html);
    }

    public function testRequiredCheckboxGroupRendersDataRequiredAttributeForClientValidation(): void
    {
        $form = Support::makeForm([
            ['key' => 'servizi', 'label' => 'Servizi', 'type' => 'checkbox', 'required' => true, 'options' => ['A', 'B']],
            ['key' => 'extra', 'label' => 'Extra', 'type' => 'checkbox', 'required' => false, 'options' => ['X']],
        ]);

        $html = (new FormRenderer())->render($form);

        $this->assertStringContainsString('<fieldset class="ecf-field ecf-field-checkbox" data-ecf-required="1">', $html);
        $this->assertStringContainsString('<fieldset class="ecf-field ecf-field-checkbox">', $html);
    }
}
