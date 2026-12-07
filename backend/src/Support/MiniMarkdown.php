<?php

declare(strict_types=1);

namespace Ecf\Support;

use Ecf\Services\FormDefinitionService;

/**
 * Mini-markdown per i testi dei blocchi "section": un sottoinsieme volutamente
 * minimo, senza dipendenze, in cui l'HTML è sempre e solo generato da qui.
 *
 * Supportati:
 *  - **grassetto**, *corsivo* oppure _corsivo_
 *  - [testo](https://…) · link http(s), mailto:, tel: o percorsi relativi al sito ospite
 *  - righe che iniziano con "- " o "* " → elenco puntato
 *  - riga vuota → nuovo paragrafo; a capo singolo → <br>
 *
 * Tutto il resto (compreso qualsiasi tag HTML scritto dall'utente) viene
 * escapato: l'escape avviene PRIMA di applicare la sintassi, quindi nessun
 * input può produrre markup diverso da quello elencato sopra.
 */
final class MiniMarkdown
{
    public static function toHtml(?string $source): string
    {
        $source = str_replace(["\r\n", "\r"], "\n", (string) $source);
        $source = trim($source);
        if ($source === '') {
            return '';
        }

        $html = '';
        foreach (preg_split('/\n[ \t]*\n+/', $source) ?: [] as $block) {
            $lines = array_values(array_filter(
                array_map('rtrim', explode("\n", $block)),
                static fn (string $l) => trim($l) !== ''
            ));
            if ($lines === []) {
                continue;
            }

            $isList = true;
            foreach ($lines as $line) {
                if (preg_match('/^\s*[-*]\s+/', $line) !== 1) {
                    $isList = false;
                    break;
                }
            }

            if ($isList) {
                $items = array_map(
                    static fn (string $l) => '<li>' . self::inline((string) preg_replace('/^\s*[-*]\s+/', '', $l)) . '</li>',
                    $lines
                );
                $html .= '<ul>' . implode('', $items) . '</ul>';
            } else {
                $html .= '<p>' . implode('<br>', array_map(static fn (string $l) => self::inline(trim($l)), $lines)) . '</p>';
            }
        }

        return $html;
    }

    /** Versione testo semplice (sintassi rimossa), per contesti non HTML. */
    public static function toText(?string $source): string
    {
        $text = (string) preg_replace('/\[([^\]]+)\]\(([^)\s]+)\)/', '$1 ($2)', (string) $source);
        $text = (string) preg_replace('/\*\*(.+?)\*\*/s', '$1', $text);
        $text = (string) preg_replace('/(?<![\w*])[*_](?!\s)(.+?)(?<!\s)[*_](?![\w*])/', '$1', $text);

        return trim($text);
    }

    private static function inline(string $text): string
    {
        $escaped = self::e($text);

        // 1. I link diventano segnaposto, così grassetto/corsivo non toccano mai gli URL.
        $links = [];
        $escaped = (string) preg_replace_callback(
            '/\[([^\]]+)\]\(([^)\s]+)\)/',
            static function (array $m) use (&$links): string {
                $url = self::safeUrl(html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                if ($url === null) {
                    return $m[0]; // URL non ammesso: resta testo letterale (già escapato)
                }
                $links[] = sprintf(
                    '<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>',
                    self::e($url),
                    self::emphasis($m[1])
                );

                return "\x01" . (count($links) - 1) . "\x01";
            },
            $escaped
        );

        // 2. Enfasi sul testo restante.
        $escaped = self::emphasis($escaped);

        // 3. Ripristino dei link.
        return (string) preg_replace_callback('/\x01(\d+)\x01/', static fn (array $m) => $links[(int) $m[1]] ?? '', $escaped);
    }

    private static function emphasis(string $escaped): string
    {
        $escaped = (string) preg_replace('/\*\*(?!\s)(.+?)(?<!\s)\*\*/s', '<strong>$1</strong>', $escaped);
        $escaped = (string) preg_replace('/(?<![\w*])\*(?!\s)(.+?)(?<!\s)\*(?![\w*])/', '<em>$1</em>', $escaped);

        return (string) preg_replace('/(?<![\w_])_(?!\s)(.+?)(?<!\s)_(?![\w_])/', '<em>$1</em>', $escaped);
    }

    private static function safeUrl(string $url): ?string
    {
        if (preg_match('/^mailto:[^\s<>"\'\\\\]+@[^\s<>"\'\\\\]+$/i', $url) === 1) {
            return $url;
        }
        if (preg_match('/^tel:\+?[0-9 .\-()]{3,30}$/i', $url) === 1) {
            return $url;
        }

        // http(s) assoluti e percorsi relativi: stesse regole (anti javascript:, //host, ecc.)
        // già usate per il link dell'informativa privacy.
        return FormDefinitionService::normalizePrivacyLinkUrl($url);
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
