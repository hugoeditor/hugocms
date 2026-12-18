<?php
/*
 * HugoCMS Pro — dieser Bestandteil steht NICHT unter der AGPL.
 * Nutzung nur mit gültigem Pro-Schlüssel gemäß LICENSE-PRO im Wurzelverzeichnis.
 * SPDX-License-Identifier: LicenseRef-HugoCMS-Pro
 */

declare(strict_types=1);

namespace HugoCMS\FileManager\Pro\Questions;

use HugoCMS\FileManager\Exception\ApiException;

/**
 * Regeln der Rubrik „Fragen & Antworten“, soweit sie ohne Dateizugriff
 * auskommen: Prüfung dessen, was ein Besucher über das öffentliche Formular
 * schickt, die signierte Zeitmarke, der Kurzname einer Frage und der
 * Seitenkopf der veröffentlichten Datei.
 *
 * Alle Methoden sind statisch und zustandslos. Fehler tragen — wie überall im
 * Backend — nur Schlüssel (QUESTION-*); die Texte dazu stehen im Formular der
 * Webseite bzw. in der Oberfläche.
 */
final class QuestionForm
{
    public const int TITLE_MIN = 10;
    public const int TITLE_MAX = 120;
    public const int TEXT_MIN = 20;
    public const int TEXT_MAX = 3000;
    public const int NAME_MAX = 60;
    public const int EMAIL_MAX = 120;
    public const int ANSWER_MAX = 20000;

    /** Höchstzahl von Internetadressen in einem Beitrag (Spam trägt meist viele). */
    public const int LINKS_MAX = 2;

    /** Sekunden zwischen Ausgabe der Zeitmarke und frühestem Absenden. */
    public const int TOKEN_MIN_AGE = 4;

    /** Lebensdauer der Zeitmarke in Sekunden (drei Stunden). */
    public const int TOKEN_MAX_AGE = 10800;

    /** Erlaubter Kurzname einer Frage (Ordnername unter dem Abschnitt). */
    public const string SLUG_PATTERN = '/^[a-z0-9][a-z0-9-]{0,80}$/';

    /**
     * Signierte Zeitmarke für das Formular. Sie belegt, dass das Formular
     * tatsächlich geladen wurde, und erlaubt Mindest- und Höchstalter zu prüfen
     * — ohne Sitzung und ohne Cookie beim Besucher.
     *
     * @return array{t: string, s: string}
     */
    public static function issueToken(string $secret): array
    {
        $t = (string) time();

        return ['t' => $t, 's' => hash_hmac('sha256', $t, $secret)];
    }

    /** Prüft die Zeitmarke; wirft bei ungültiger, zu junger oder abgelaufener. */
    public static function checkToken(string $secret, string $t, string $s): void
    {
        if (!ctype_digit($t) || !hash_equals(hash_hmac('sha256', $t, $secret), $s)) {
            throw ApiException::badRequest('QUESTION-TOKEN-INVALID');
        }
        $age = time() - (int) $t;
        if ($age < self::TOKEN_MIN_AGE) {
            throw new ApiException('ERATE', 429, 'QUESTION-TOO-FAST');
        }
        if ($age > self::TOKEN_MAX_AGE) {
            throw ApiException::badRequest('QUESTION-TOKEN-INVALID');
        }
    }

    /**
     * Prüft und säubert die Eingaben des Formulars.
     *
     * @param array<string, mixed> $request
     * @param bool                 $isReply true = Beitrag zu einer Frage (ohne Titel)
     * @return array{title: string, text: string, name: string, email: string}
     */
    public static function validate(array $request, bool $isReply): array
    {
        $title = self::clean(self::stringOf($request, 'title'), false);
        $text = self::clean(self::stringOf($request, 'text'), true);
        $name = self::clean(self::stringOf($request, 'name'), false);
        $email = trim(self::stringOf($request, 'email'));

        if (!$isReply) {
            if (mb_strlen($title) < self::TITLE_MIN) {
                throw new ApiException('EINVAL', 422, 'QUESTION-TITLE-SHORT', [self::TITLE_MIN]);
            }
            if (mb_strlen($title) > self::TITLE_MAX) {
                throw new ApiException('EINVAL', 422, 'QUESTION-TITLE-LONG', [self::TITLE_MAX]);
            }
        }
        if (mb_strlen($text) < self::TEXT_MIN) {
            throw new ApiException('EINVAL', 422, 'QUESTION-TEXT-SHORT', [self::TEXT_MIN]);
        }
        if (mb_strlen($text) > self::TEXT_MAX) {
            throw new ApiException('EINVAL', 422, 'QUESTION-TEXT-LONG', [self::TEXT_MAX]);
        }
        if (mb_strlen($name) > self::NAME_MAX) {
            throw new ApiException('EINVAL', 422, 'QUESTION-NAME-LONG', [self::NAME_MAX]);
        }
        if ($email !== '' && (strlen($email) > self::EMAIL_MAX || filter_var($email, FILTER_VALIDATE_EMAIL) === false)) {
            throw new ApiException('EINVAL', 422, 'QUESTION-EMAIL-INVALID');
        }
        $links = '~https?://|www\.~i';
        if (preg_match($links, $name) === 1
            || preg_match_all($links, ($isReply ? '' : $title . ' ') . $text) > self::LINKS_MAX) {
            throw new ApiException('EINVAL', 422, 'QUESTION-TOO-MANY-LINKS', [self::LINKS_MAX]);
        }

        return ['title' => $isReply ? '' : $title, 'text' => $text, 'name' => $name, 'email' => $email];
    }

    /**
     * Entfernt Steuer- und unsichtbare Richtungszeichen, vereinheitlicht
     * Zeilenenden und Leerraum. Einzeilige Felder verlieren Zeilenumbrüche.
     */
    public static function clean(string $value, bool $multiline): string
    {
        if (!mb_check_encoding($value, 'UTF-8')) {
            throw new ApiException('EINVAL', 422, 'QUESTION-ENCODING');
        }
        $value = str_replace(["\r\n", "\r"], "\n", $value);
        $value = (string) preg_replace('/[\x00-\x09\x0B-\x1F\x7F]|\x{200B}|\x{200E}|\x{200F}|[\x{202A}-\x{202E}]|[\x{2066}-\x{2069}]|\x{FEFF}/u', ' ', $value);
        if ($multiline) {
            $value = (string) preg_replace('/[ \t]+/u', ' ', $value);
            $value = (string) preg_replace('/ ?\n ?/u', "\n", $value);
            $value = (string) preg_replace('/\n{3,}/u', "\n\n", $value);
        } else {
            $value = (string) preg_replace('/\s+/u', ' ', $value);
        }

        return trim($value);
    }

    /** Kurzname für Ordner und Adresse aus dem Titel einer Frage. */
    public static function slug(string $title): string
    {
        $slug = mb_strtolower($title, 'UTF-8');
        $slug = strtr($slug, [
            'ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss',
            'à' => 'a', 'á' => 'a', 'â' => 'a', 'ã' => 'a', 'å' => 'a', 'ç' => 'c',
            'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e', 'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i',
            'ñ' => 'n', 'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ø' => 'o',
            'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ý' => 'y', 'æ' => 'ae', 'œ' => 'oe',
        ]);
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', $slug), '-');
        if (strlen($slug) > 60) {
            $slug = substr($slug, 0, 60);
            $end = strrpos($slug, '-');
            if ($end !== false && $end > 30) {
                $slug = substr($slug, 0, $end);
            }
        }

        return $slug !== '' ? $slug : 'question';
    }

    /**
     * Baut eine Markdown-Datei aus Seitenkopf (YAML) und Text.
     *
     * Zeichenketten werden als JSON geschrieben — das ist gültiges YAML und
     * schließt aus, dass Besuchertext den Seitenkopf verändert (Zeilenumbrüche,
     * Anführungszeichen, Doppelpunkte, `---`).
     *
     * @param array<string, string|bool> $fields
     */
    public static function document(array $fields, string $body): string
    {
        $lines = ['---'];
        foreach ($fields as $key => $value) {
            $lines[] = $key . ': ' . (is_bool($value)
                ? ($value ? 'true' : 'false')
                : json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        }
        $lines[] = '---';
        $body = trim(str_replace(["\r\n", "\r"], "\n", $body));

        return implode("\n", $lines) . "\n" . ($body !== '' ? "\n" . $body . "\n" : '');
    }

    /**
     * Liest aus dem Anfang einer veröffentlichten Frage, was die Annahme eines
     * Beitrags wissen muss: Titel, Entwurf, geschlossen. Ohne lesbaren
     * Seitenkopf gilt die Seite als Entwurf — dann wird nichts angenommen.
     *
     * @return array{title: string, draft: bool, closed: bool}
     */
    public static function inspect(string $raw): array
    {
        if (preg_match('/\A---\n(.*?)\n---/s', str_replace("\r\n", "\n", $raw), $m) !== 1) {
            return ['title' => '', 'draft' => true, 'closed' => false];
        }
        $head = $m[1];
        $title = '';
        if (preg_match('/^title:\s*(.+)$/m', $head, $t) === 1) {
            $decoded = json_decode(trim($t[1]));
            $title = is_string($decoded) ? $decoded : trim($t[1], " \t\"'");
        }

        return [
            'title' => $title,
            'draft' => preg_match('/^draft:\s*["\']?true["\']?\s*$/mi', $head) === 1,
            'closed' => preg_match('/^closed:\s*["\']?true["\']?\s*$/mi', $head) === 1,
        ];
    }

    /** Höchstzahl und Höchstlänge der Kategorien einer Rubrik. */
    public const TOPICS_MAX = 20;
    public const TOPIC_MAX = 60;

    /**
     * Liest die Kategorien der Rubrik aus dem Seitenkopf ihrer Abschnittsseite
     * (`topics`). Beide YAML-Schreibweisen gelten: die Liste in eckigen
     * Klammern (`topics: ["Technik", "Preise"]`) und die Blockliste
     * (`topics:` gefolgt von Zeilen mit `- Technik`). Ohne Eintrag gibt es
     * keine Kategorien — dann fragt das Formular auch nicht danach.
     *
     * @return list<string>
     */
    public static function topics(string $raw): array
    {
        if (preg_match('/\A---\n(.*?)\n---/s', str_replace("\r\n", "\n", $raw), $m) !== 1) {
            return [];
        }
        $found = [];
        if (preg_match('/^topics:[ \t]*(\[.*\])[ \t]*$/m', $m[1], $inline) === 1) {
            $decoded = json_decode($inline[1], true);
            if (!is_array($decoded)) {
                // Einfache Anführungszeichen oder gar keine: an den Kommas trennen.
                $decoded = explode(',', trim($inline[1], '[]'));
            }
            $found = $decoded;
        } elseif (preg_match('/^topics:[ \t]*\n((?:[ \t]*-[ \t]+.*\n?)+)/m', $m[1] . "\n", $block) === 1) {
            preg_match_all('/^[ \t]*-[ \t]+(.*)$/m', $block[1], $items);
            $found = $items[1];
        }
        $topics = [];
        foreach ($found as $topic) {
            if (!is_string($topic)) {
                continue;
            }
            $topic = trim(trim($topic), "\"'");
            if ($topic !== '' && mb_strlen($topic) <= self::TOPIC_MAX && !in_array($topic, $topics, true)) {
                $topics[] = $topic;
            }
        }

        return array_slice($topics, 0, self::TOPICS_MAX);
    }

    /** @param array<string, mixed> $request */
    private static function stringOf(array $request, string $key): string
    {
        $value = $request[$key] ?? '';

        return is_string($value) ? $value : '';
    }
}
