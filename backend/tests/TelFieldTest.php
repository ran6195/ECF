<?php

declare(strict_types=1);

namespace Ecf\Tests;

use Ecf\Services\FormDefinitionService;
use Ecf\Services\FormRenderer;
use Ecf\Services\FormValidator;
use PHPUnit\Framework\TestCase;

/** Tipo campo "tel": render mobile-friendly e validazione server. */
final class TelFieldTest extends TestCase
{
    public function testRender(): void
    {
        $html = (new FormRenderer())->render(Support::makeForm([
            ['key' => 'telefono', 'label' => 'Telefono', 'type' => 'tel', 'required' => true, 'placeholder' => '+39 333 1234567', 'validation' => ['icon' => 'phone']],
        ]));

        $this->assertMatchesRegularExpression('#<input class="ecf-input" type="tel" id="ecf-telefono" name="telefono" placeholder="\+39 333 1234567" required inputmode="tel" autocomplete="tel">#', $html);
        $this->assertStringContainsString('ecf-input-icon', $html);
        $this->assertStringContainsString('ecf-field ecf-field-tel', $html);
    }

    /** @return array<string, array{0: string, 1: bool}> */
    public static function numbers(): array
    {
        return [
            'mobile' => ['333 1234567', true],
            'internazionale' => ['+39 041 123 4567', true],
            'separatori' => ['(041) 12-34.56/7', true],
            'troppo corto' => ['12345', false],
            'troppo lungo' => ['+39 1234567890123456', false],
            'lettere' => ['333 CHIAMAMI', false],
            'più in mezzo' => ['39+3331234567', false],
        ];
    }

    /** @dataProvider numbers */
    public function testValidation(string $value, bool $valid): void
    {
        $form = Support::makeForm([['key' => 'tel', 'label' => 'Telefono', 'type' => 'tel']]);
        $v = new FormValidator();

        $this->assertSame($valid, $v->validate($form, ['tel' => $value]));
        if ($valid) {
            $this->assertSame($value, $v->clean()['tel']);
        }
    }

    public function testAcceptedByStrictApi(): void
    {
        $this->assertSame([], (new FormDefinitionService())->validateStrict([
            'name' => 'P',
            'fields' => [['label' => 'Telefono', 'type' => 'tel', 'validation' => ['icon' => 'phone']]],
        ]));
    }
}
