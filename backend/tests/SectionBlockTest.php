<?php

declare(strict_types=1);

namespace Ecf\Tests;

use Ecf\Models\FormField;
use Ecf\Services\FormDefinitionService;
use Ecf\Services\FormRenderer;
use Ecf\Services\FormValidator;
use Ecf\Services\NotificationService;
use Ecf\Support\MiniMarkdown;
use PHPUnit\Framework\TestCase;

/**
 * Blocchi "section": mini-markdown sicuro, raggruppamento nel render,
 * esclusione da validazione/payload/email e validazione strict API v1.
 */
final class SectionBlockTest extends TestCase
{
    // --- Mini-markdown ------------------------------------------------------

    public function testInlineFormattingAndParagraphs(): void
    {
        $html = MiniMarkdown::toHtml("Riga **importante** e *corsiva*\nseconda riga\n\nNuovo _paragrafo_");

        $this->assertSame(
            '<p>Riga <strong>importante</strong> e <em>corsiva</em><br>seconda riga</p><p>Nuovo <em>paragrafo</em></p>',
            $html
        );
    }

    public function testLists(): void
    {
        $this->assertSame(
            '<p>Servono:</p><ul><li>foto della <strong>partenza</strong></li><li>foto della destinazione</li></ul>',
            MiniMarkdown::toHtml("Servono:\n\n- foto della **partenza**\n* foto della destinazione")
        );
    }

    public function testSafeLinks(): void
    {
        $html = MiniMarkdown::toHtml('Vedi [condizioni](https://esempio.it/c?a=1&b=2), [scrivici](mailto:info@esempio.it), [chiama](tel:+39041123456) o [privacy](/privacy.html)');

        $this->assertStringContainsString('<a href="https://esempio.it/c?a=1&amp;b=2" target="_blank" rel="noopener noreferrer">condizioni</a>', $html);
        $this->assertStringContainsString('href="mailto:info@esempio.it"', $html);
        $this->assertStringContainsString('href="tel:+39041123456"', $html);
        $this->assertStringContainsString('href="/privacy.html"', $html);
    }

    public function testDangerousInputStaysText(): void
    {
        $html = MiniMarkdown::toHtml('<script>alert(1)</script> [clic](javascript:alert(1)) [x](//evil.com) <img src=x onerror=alert(1)>');

        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringNotContainsString('<a ', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
        $this->assertStringContainsString('[clic](javascript:alert(1))', $html);
    }

    public function testEmphasisDoesNotTouchUrlsOrWords(): void
    {
        $html = MiniMarkdown::toHtml('[file](https://esempio.it/a_b_c*d*.pdf) nome_file_lungo 2*3*4');

        $this->assertStringContainsString('href="https://esempio.it/a_b_c*d*.pdf"', $html);
        $this->assertStringContainsString('nome_file_lungo', $html);
        $this->assertStringNotContainsString('<em>', $html);
    }

    public function testEmptyContent(): void
    {
        $this->assertSame('', MiniMarkdown::toHtml(null));
        $this->assertSame('', MiniMarkdown::toHtml("  \n\n "));
    }

    // --- Render -------------------------------------------------------------

    public function testSectionsWrapFollowingFields(): void
    {
        $form = Support::makeForm([
            ['key' => 'intro', 'label' => 'Prima della sezione', 'type' => 'text'],
            ['key' => 'partenza', 'label' => 'Partenza', 'type' => 'section', 'content' => 'Indica **dove** ritiriamo.'],
            ['key' => 'indirizzo', 'label' => 'Indirizzo', 'type' => 'text'],
            ['key' => 'arrivo', 'label' => 'Destinazione', 'type' => 'section'],
            ['key' => 'citta', 'label' => 'Città', 'type' => 'text'],
        ]);
        $html = (new FormRenderer())->render($form);

        // Il campo prima della prima sezione resta fuori da qualsiasi .ecf-section.
        $intro = strpos($html, 'id="ecf-intro"');
        $firstSection = strpos($html, 'class="ecf-section ');
        $this->assertNotFalse($intro);
        $this->assertLessThan($firstSection, $intro);

        $this->assertMatchesRegularExpression(
            '#<div class="ecf-section ecf-section-partenza" data-ecf-section="partenza" role="group" aria-labelledby="ecf-partenza">\s*'
            . '<h4 class="ecf-section-title" id="ecf-partenza">Partenza</h4><div class="ecf-section-text"><p>Indica <strong>dove</strong> ritiriamo.</p></div>\s*'
            . '<div class="ecf-field ecf-field-text">.*?id="ecf-indirizzo".*?</div>\s*</div>\s*'
            . '<div class="ecf-section ecf-section-arrivo"#s',
            $html
        );
        // Sezioni chiuse correttamente: tanti <div class="ecf-section" aperti quanti blocchi.
        $this->assertSame(2, substr_count($html, 'data-ecf-section='));
        // Nessun input per la sezione stessa.
        $this->assertStringNotContainsString('name="partenza"', $html);
    }

    public function testSectionWithoutTitleHasNoHeading(): void
    {
        $form = Support::makeForm([['key' => 'note', 'label' => '', 'type' => 'section', 'content' => 'Solo testo']]);
        $html = (new FormRenderer())->render($form);

        $this->assertStringNotContainsString('<h4', $html);
        $this->assertStringNotContainsString('aria-labelledby', $html);
        $this->assertStringContainsString('<div class="ecf-section-text"><p>Solo testo</p></div>', $html);
    }

    public function testTitleIsEscaped(): void
    {
        $form = Support::makeForm([['key' => 's', 'label' => '<b>Dati</b>', 'type' => 'section']]);
        $html = (new FormRenderer())->render($form);

        $this->assertStringContainsString('&lt;b&gt;Dati&lt;/b&gt;</h4>', $html);
    }

    // --- Dati -----------------------------------------------------------------

    public function testSectionsAreIgnoredByValidator(): void
    {
        $form = Support::makeForm([
            ['key' => 'sez', 'label' => 'Sezione', 'type' => 'section', 'required' => true],
            ['key' => 'nome', 'label' => 'Nome', 'type' => 'text', 'required' => true],
        ]);
        $v = new FormValidator();

        $this->assertTrue($v->validate($form, ['nome' => 'Mario', 'sez' => 'iniettato']));
        $this->assertSame(['nome' => 'Mario'], $v->clean());
    }

    public function testSectionsAreNotInEmailSummary(): void
    {
        $form = Support::makeForm([
            ['key' => 'sez', 'label' => 'Titolo sezione', 'type' => 'section'],
            ['key' => 'nome', 'label' => 'Nome', 'type' => 'text'],
        ], ['name' => 'Preventivo']);

        $msg = (new NotificationService())->buildNotification($form, ['nome' => 'Mario']);

        $this->assertStringNotContainsString('Titolo sezione', $msg['html']);
        $this->assertStringContainsString('Nome: Mario', $msg['text']);
    }

    public function testIsInput(): void
    {
        $this->assertFalse((new FormField(['type' => 'section']))->isInput());
        $this->assertTrue((new FormField(['type' => 'text']))->isInput());
    }

    // --- API v1 ---------------------------------------------------------------

    public function testStrictValidation(): void
    {
        $svc = new FormDefinitionService();

        $errors = $svc->validateStrict([
            'name' => 'Preventivo',
            'fields' => [
                ['type' => 'section'],
                ['label' => 'Nome', 'type' => 'text', 'content' => 'non ammesso'],
                ['label' => 'Lunga', 'type' => 'section', 'content' => str_repeat('a', FormField::CONTENT_MAX_LENGTH + 1)],
            ],
        ]);
        $this->assertArrayHasKey('fields.0.label', $errors);
        $this->assertArrayHasKey('fields.1.content', $errors);
        $this->assertArrayHasKey('fields.2.content', $errors);

        $ok = $svc->validateStrict([
            'name' => 'Preventivo',
            'fields' => [
                ['type' => 'section', 'content' => 'Solo testo, senza titolo'],
                ['label' => 'Dati', 'type' => 'section'],
            ],
        ]);
        $this->assertSame([], $ok);
    }

    public function testSectionPropertiesAreNormalized(): void
    {
        $form = (new FormDefinitionService())->buildInMemoryForm([
            'name' => 'P',
            'fields' => [
                ['key' => 'sez', 'label' => 'Sezione', 'type' => 'section', 'required' => true, 'placeholder' => 'x', 'validation' => ['minLength' => 3], 'content' => "  Testo\r\n  "],
                ['key' => 'nome', 'label' => 'Nome', 'type' => 'text', 'content' => 'ignorato'],
            ],
        ]);
        [$sez, $nome] = $form->fields->all();

        $this->assertFalse($sez->required);
        $this->assertNull($sez->placeholder);
        $this->assertNull($sez->validation);
        $this->assertSame('Testo', $sez->content);
        $this->assertNull($nome->content);
    }

    public function testSectionsCannotBeMappedToBrevo(): void
    {
        $attrs = (new FormDefinitionService())->extractFormAttributes([
            'name' => 'P',
            'brevo_field_mapping' => ['EMAIL' => 'email', 'SEZ' => 'sez'],
            'fields' => [
                ['key' => 'email', 'label' => 'Email', 'type' => 'email'],
                ['key' => 'sez', 'label' => 'Sezione', 'type' => 'section'],
            ],
        ]);

        $this->assertSame(['EMAIL' => 'email'], $attrs['brevo_field_mapping']);
    }
}
