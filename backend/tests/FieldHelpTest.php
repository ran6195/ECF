<?php

declare(strict_types=1);

namespace Ecf\Tests;

use Ecf\Models\FormField;
use Ecf\Services\ApiSchemaService;
use Ecf\Services\FormDefinitionService;
use Ecf\Services\FormRenderer;
use PHPUnit\Framework\TestCase;

/**
 * Testo di aiuto dei campi (proprietà "help"): render accessibile,
 * escape, normalizzazione e validazione strict API v1.
 */
final class FieldHelpTest extends TestCase
{
    public function testHelpIsRenderedBelowControlAndLinked(): void
    {
        $form = Support::makeForm([
            ['key' => 'email', 'label' => 'Email', 'type' => 'email', 'help' => 'Useremo questo indirizzo per la conferma.'],
        ]);
        $html = (new FormRenderer())->render($form);

        $this->assertStringContainsString('id="ecf-email" aria-describedby="ecf-email-help"', $html);
        $this->assertMatchesRegularExpression(
            '#<input[^>]+id="ecf-email"[^>]*>\s*<p class="ecf-field-help" id="ecf-email-help">Useremo questo indirizzo per la conferma\.</p>#',
            $html
        );
    }

    public function testFieldWithoutHelpIsUnchanged(): void
    {
        $html = (new FormRenderer())->render(Support::makeForm([['key' => 'nome', 'label' => 'Nome', 'type' => 'text']]));

        $this->assertStringNotContainsString('aria-describedby', $html);
        $this->assertStringNotContainsString('class="ecf-field-help"', $html);
    }

    public function testHelpIsEscaped(): void
    {
        $html = (new FormRenderer())->render(Support::makeForm([
            ['key' => 'nome', 'label' => 'Nome', 'type' => 'text', 'help' => '<b>x</b> & "y"'],
        ]));

        $this->assertStringContainsString('>&lt;b&gt;x&lt;/b&gt; &amp; &quot;y&quot;</p>', $html);
    }

    public function testGroupsSelectsAndPrivacy(): void
    {
        $html = (new FormRenderer())->render(Support::makeForm([
            ['key' => 'servizi', 'label' => 'Servizi', 'type' => 'checkbox', 'options' => ['A', 'B'], 'help' => 'Anche più di uno.'],
            ['key' => 'piano', 'label' => 'Piano', 'type' => 'select', 'options' => ['Terra', 'Primo'], 'help' => 'Piano di partenza.'],
            ['key' => 'privacy', 'label' => 'Accetto', 'type' => 'privacy_consent', 'validation' => ['link_url' => '/privacy.html'], 'help' => 'Obbligatorio per rispondere.'],
        ]));

        $this->assertMatchesRegularExpression('#<fieldset class="ecf-field ecf-field-checkbox" aria-describedby="ecf-servizi-help">#', $html);
        $this->assertStringContainsString('<p class="ecf-field-help" id="ecf-servizi-help">Anche più di uno.</p>', $html);
        $this->assertMatchesRegularExpression('#<select[^>]+id="ecf-piano" aria-describedby="ecf-piano-help"#', $html);
        $this->assertStringContainsString('name="privacy" value="1" required aria-describedby="ecf-privacy-help">', $html);
        $this->assertStringContainsString('<p class="ecf-field-help" id="ecf-privacy-help">Obbligatorio per rispondere.</p></div>', $html);
    }

    public function testNormalization(): void
    {
        $this->assertSame('Riga uno riga due', FormDefinitionService::normalizeHelp('text', "  Riga uno\r\n  riga due "));
        $this->assertNull(FormDefinitionService::normalizeHelp('text', '   '));
        $this->assertNull(FormDefinitionService::normalizeHelp('section', 'x'));
        $this->assertNull(FormDefinitionService::normalizeHelp('hidden', 'x'));
        $this->assertSame(FormField::HELP_MAX_LENGTH, mb_strlen((string) FormDefinitionService::normalizeHelp('text', str_repeat('è', 600))));

        $form = (new FormDefinitionService())->buildInMemoryForm([
            'name' => 'P',
            'fields' => [['key' => 'nome', 'label' => 'Nome', 'type' => 'text', 'help' => ' Come da documento ']],
        ]);
        $this->assertSame('Come da documento', $form->fields->first()->help);
    }

    public function testStrictValidation(): void
    {
        $svc = new FormDefinitionService();

        $errors = $svc->validateStrict([
            'name' => 'P',
            'fields' => [
                ['label' => 'A', 'type' => 'text', 'help' => str_repeat('a', FormField::HELP_MAX_LENGTH + 1)],
                ['label' => 'B', 'type' => 'text', 'help' => ['non', 'stringa']],
                ['label' => 'C', 'type' => 'hidden', 'help' => 'no'],
                ['label' => 'D', 'type' => 'section', 'help' => 'no'],
            ],
        ]);
        foreach ([0, 1, 2, 3] as $i) {
            $this->assertArrayHasKey("fields.{$i}.help", $errors);
        }

        $this->assertSame([], $svc->validateStrict([
            'name' => 'P',
            'fields' => [['label' => 'A', 'type' => 'text', 'help' => 'Aiuto'], ['label' => 'B', 'type' => 'text', 'help' => null]],
        ]));
    }

    public function testSchemaDocumentsHelp(): void
    {
        $svc = new ApiSchemaService();
        $openApi = $svc->openApi('https://ecf.edysma.com');

        $this->assertSame(
            FormField::HELP_MAX_LENGTH,
            $openApi['components']['schemas']['FormFieldInput']['properties']['help']['maxLength']
        );
        $this->assertSame(FormField::HELP_MAX_LENGTH, $svc->schema('https://ecf.edysma.com')['field_help']['max_length']);
    }
}
