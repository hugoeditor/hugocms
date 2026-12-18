<?php
/*
 * HugoCMS Pro — dieser Bestandteil steht NICHT unter der AGPL.
 * Nutzung nur mit gültigem Pro-Schlüssel gemäß LICENSE-PRO im Wurzelverzeichnis.
 * SPDX-License-Identifier: LicenseRef-HugoCMS-Pro
 */

declare(strict_types=1);

namespace HugoCMS\FileManager\Pro\Questions;

/**
 * Setzt die Formatierung eines Besucherbeitrags in HTML um.
 *
 * Besucher schreiben im Formular mit einer kleinen Formatleiste; an den Server
 * kommt Markdown. Dieses Markdown geht bewusst NICHT durch Hugos Renderer: Je
 * nach Einstellung der Webseite (markup.goldmark.renderer.unsafe) ließe der
 * rohes HTML und gefährliche Adressen durch. Stattdessen erzeugt diese Klasse
 * das HTML selbst — aus einer festen, kleinen Menge an Elementen:
 *
 *   Absätze und Zeilenumbrüche, **fett**, *kursiv*, `Code`, Codeblöcke (```),
 *   Listen (- und 1.), Zitate (>) und Verweise auf http(s)-Adressen.
 *
 * Alles andere bleibt wörtlicher Text. Jedes Zeichen des Besuchers wird
 * maskiert, bevor ein Element darum gelegt wird; HTML des Besuchers kann so
 * nicht in die Seite gelangen. Verweise tragen rel="nofollow ugc noopener".
 */
final class QuestionMarkup
{
    /** Schachtelungstiefe für Zitate — begrenzt die Rekursion. */
    private const MAX_DEPTH = 3;

    public static function toHtml(string $text, int $depth = 0): string
    {
        $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", trim($text)));
        $count = count($lines);
        $out = [];
        for ($i = 0; $i < $count;) {
            $line = $lines[$i];
            if (trim($line) === '') {
                $i++;
                continue;
            }
            // Codeblock: bis zur schließenden Zeile wörtlich.
            if (str_starts_with(ltrim($line), '```')) {
                $code = [];
                for ($i++; $i < $count && !str_starts_with(ltrim($lines[$i]), '```'); $i++) {
                    $code[] = $lines[$i];
                }
                $i++;
                $out[] = '<pre><code>' . self::escape(implode("\n", $code)) . '</code></pre>';
                continue;
            }
            // Zitat: aufeinanderfolgende Zeilen mit „>“.
            if (preg_match('/^\s*>/', $line) === 1) {
                $quote = [];
                for (; $i < $count && preg_match('/^\s*>\s?(.*)$/', $lines[$i], $m) === 1; $i++) {
                    $quote[] = $m[1];
                }
                $inner = $depth < self::MAX_DEPTH
                    ? self::toHtml(implode("\n", $quote), $depth + 1)
                    : '<p>' . self::escape(implode(' ', $quote)) . '</p>';
                $out[] = '<blockquote>' . $inner . '</blockquote>';
                continue;
            }
            // Liste: Aufzählung oder Nummerierung.
            $kind = self::listKind($line);
            if ($kind !== null) {
                $items = [];
                for (; $i < $count && self::listKind($lines[$i]) === $kind; $i++) {
                    $items[] = '<li>' . self::inline(self::listText($lines[$i])) . '</li>';
                }
                $out[] = '<' . $kind . '>' . implode('', $items) . '</' . $kind . '>';
                continue;
            }
            // Absatz: bis zur Leerzeile oder zum nächsten Block.
            $paragraph = [];
            for (; $i < $count; $i++) {
                $current = $lines[$i];
                if (trim($current) === '' || ($paragraph !== [] && (
                    str_starts_with(ltrim($current), '```')
                    || preg_match('/^\s*>/', $current) === 1
                    || self::listKind($current) !== null
                ))) {
                    break;
                }
                $paragraph[] = self::inline(trim($current));
            }
            $out[] = '<p>' . implode('<br>', $paragraph) . '</p>';
        }

        return implode("\n", $out);
    }

    private static function listKind(string $line): ?string
    {
        if (preg_match('/^\s*[-*]\s+\S/', $line) === 1) {
            return 'ul';
        }

        return preg_match('/^\s*\d{1,3}[.)]\s+\S/', $line) === 1 ? 'ol' : null;
    }

    private static function listText(string $line): string
    {
        return trim((string) preg_replace('/^\s*(?:[-*]|\d{1,3}[.)])\s+/', '', $line));
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Formatierung innerhalb einer Zeile. Code und Verweise werden zuerst
     * herausgelöst und durch Platzhalter ersetzt, damit die Regeln für fett
     * und kursiv weder Code noch Adressen (Unterstriche!) verändern.
     */
    private static function inline(string $text): string
    {
        $kept = [];
        $keep = static function (string $html) use (&$kept): string {
            $kept[] = $html;

            return "\x00" . (count($kept) - 1) . "\x00";
        };
        $text = str_replace("\x00", '', $text);

        $text = (string) preg_replace_callback(
            '/`([^`]+)`/',
            static fn (array $m): string => $keep('<code>' . self::escape($m[1]) . '</code>'),
            $text,
        );
        $text = self::escape($text);
        $text = (string) preg_replace_callback(
            '~\[([^\]\x00]+)\]\((https?://[^\s)\x00]+)\)|(https?://[^\s<\x00]+)~i',
            static function (array $m) use ($keep): string {
                if (($m[3] ?? '') !== '') {
                    // Bloße Adresse: Satzzeichen am Ende gehören nicht dazu.
                    $url = rtrim($m[3], '.,;:!?)');
                    $rest = substr($m[3], strlen($url));

                    return $keep(self::anchor($url, $url)) . $rest;
                }

                return $keep(self::anchor($m[2], $m[1]));
            },
            $text,
        );
        $text = (string) preg_replace('/\*\*(?=\S)(.+?)(?<=\S)\*\*/', '<strong>$1</strong>', $text);
        $text = (string) preg_replace('/(?<![*\w])\*(?=\S)([^*]+?)(?<=\S)\*(?![*\w])/', '<em>$1</em>', $text);
        $text = (string) preg_replace('/(?<![\w_])_(?=\S)([^_]+?)(?<=\S)_(?![\w_])/', '<em>$1</em>', $text);

        return (string) preg_replace_callback(
            '/\x00(\d+)\x00/',
            static fn (array $m): string => $kept[(int) $m[1]] ?? '',
            $text,
        );
    }

    /** $url und $label sind bereits maskiert (kommen aus maskiertem Text). */
    private static function anchor(string $url, string $label): string
    {
        return '<a href="' . $url . '" rel="nofollow ugc noopener">' . $label . '</a>';
    }
}
