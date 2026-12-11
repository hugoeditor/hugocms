<?php
/*
 * HugoCMS Pro — dieser Bestandteil steht NICHT unter der AGPL.
 * Nutzung nur mit gültigem Pro-Schlüssel gemäß LICENSE-PRO im Wurzelverzeichnis.
 * SPDX-License-Identifier: LicenseRef-HugoCMS-Pro
 */

declare(strict_types=1);

namespace HugoCMS\FileManager\Pro\Audit;

use HugoCMS\FileManager\AnthropicClient;
use HugoCMS\FileManager\Exception\ApiException;
use HugoCMS\FileManager\FileService;
use HugoCMS\FileManager\MountResolver;

/**
 * Prüft EINE Content-Datei per LLM auf redaktionelle Qualität (Lesbarkeit,
 * Dünn-Content, Keyword-Fokus, Tonalität, konkrete Verbesserungen). Bewusst pro
 * Seite und auf Abruf — ein Aufruf ist genau ein {@see AnthropicClient::createMessage}
 * (kein Werkzeug-Loop, kein Hintergrundprozess): Das bleibt hosting-tauglich und
 * folgt demselben Ein-Request-eine-Antwort-Prinzip wie der übrige Backend-Code.
 *
 * Die Ergebnisse liegen als JSON — eine Datei je geprüfter Seite — im
 * Speicherverzeichnis (keine Datenbank), sodass sich die bereits geprüften
 * Seiten auflisten lassen. Erneutes Prüfen überschreibt den vorhandenen Eintrag.
 *
 * Die Datei wird ausschließlich über {@see MountResolver}/{@see FileService}
 * gelesen — damit greifen Mount-Einsperrung, erlaubte Endungen und Größenlimit.
 * Es wird nie geschrieben; das erzwungene Werkzeug liefert nur Struktur.
 */
final class ContentQualityService
{
    /** Obergrenze des an das Modell gesendeten Fließtexts (Zeichen). */
    private const int MAX_BODY_CHARS = 24000;

    /** Antwortlänge des Modells. */
    private const int MAX_TOKENS = 8000;

    /** Erlaubtes Format eines Eintragsschlüssels (sha1). */
    private const string KEY_PATTERN = '/^[a-f0-9]{40}$/';

    public function __construct(
        private readonly AnthropicClient $client,
        private readonly string $model,
        private readonly MountResolver $resolver,
        private readonly FileService $files,
        private readonly string $storageDir,
    ) {
    }

    /**
     * Prüft die durch die Dateimanager-ID bezeichnete Content-Datei und legt das
     * Ergebnis ab.
     *
     * @return array<string, mixed> Eintrag inkl. Verdikt
     */
    public function analyze(string $fileId, string $locale): array
    {
        $r = $this->resolver->resolve($fileId, true);
        $read = $this->files->readText($r['mount'], $r['abs']);

        [$title, $body, $truncated] = self::prepareBody((string) $read['content']);
        if ($body === '') {
            throw new ApiException('ECONTENT', 422, 'AUDIT-CONTENT-EMPTY', [(string) $read['name']]);
        }
        $title ??= (string) $read['name'];

        $verdict = $this->askModel($title, $body, $locale);

        $mountName = $r['mount']->name();
        $key = sha1($mountName . ':' . $r['rel']);
        $entry = [
            'key' => $key,
            'mount' => $mountName,
            'rel' => $r['rel'],
            'title' => $title,
            'checkedAt' => gmdate('c'),
            'model' => $this->model,
            'contentHash' => sha1($body),
            'truncated' => $truncated,
            'verdict' => $verdict,
            // Eine frische Prüfung löscht einen früheren Verbesserungs-Vermerk.
            'improvedAt' => null,
            'improveModel' => null,
        ];

        $this->persist($key, $entry);

        return $entry;
    }

    /** Höchstzahl vorgemerkter Search-Console-Aufträge je Datei. */
    private const int MAX_SEARCH_TASKS = 6;

    /**
     * Merkt für eine Content-Datei einen Auftrag aus der Search Console vor
     * (Art, Ziel, Filter — NICHT der Anweisungstext; den baut der Lauf frisch
     * aus den dann aktuellen Daten). Der Auftrag steht neben einer etwaigen
     * gewöhnlichen Vormerkung: `queued`, Score und Verbesserungs-Vermerk
     * bleiben unberührt. Derselbe Auftrag (Art + Ziel) wird nicht doppelt
     * abgelegt, sondern aufgefrischt.
     *
     * @param array{kind: string, url?: string, query?: string, days?: int, type?: string, device?: string, country?: string} $task
     * @return array<string, mixed> der abgelegte Eintrag
     */
    public function queueSearchTask(string $fileId, array $task): array
    {
        $r = $this->resolver->resolve($fileId, true);
        $mountName = $r['mount']->name();
        $key = sha1($mountName . ':' . $r['rel']);

        $entry = $this->read($this->pathFor($key));
        if ($entry === null) {
            $read = $this->files->readText($r['mount'], $r['abs']);
            [$title, $body] = self::prepareBody((string) $read['content']);
            // Neuer Eintrag ohne Prüfung und ohne gewöhnliche Vormerkung.
            $entry = [
                'key' => $key,
                'mount' => $mountName,
                'rel' => $r['rel'],
                'title' => $title ?? (string) $read['name'],
                'checkedAt' => null,
                'model' => null,
                'contentHash' => sha1($body),
                'verdict' => null,
            ];
        }

        $same = static fn (array $t): bool => ($t['kind'] ?? '') === $task['kind']
            && ($t['url'] ?? '') === ($task['url'] ?? '') && ($t['query'] ?? '') === ($task['query'] ?? '');
        $tasks = array_values(array_filter(
            (array) ($entry['searchTasks'] ?? []),
            static fn ($t): bool => is_array($t) && !$same($t),
        ));
        $tasks[] = $task + ['queuedAt' => gmdate('c')];
        // Die ältesten fallen heraus — mehr als eine Handvoll Aufträge in
        // einem Durchgang bearbeitet das Modell nicht mehr sorgfältig.
        $entry['searchTasks'] = array_slice($tasks, -self::MAX_SEARCH_TASKS);
        $entry['queuedAt'] ??= gmdate('c');

        $this->persist($key, $entry);

        return $entry;
    }

    /**
     * Vorgemerkte Search-Console-Aufträge eines Eintrags (leer, wenn keine).
     *
     * @return list<array<string, mixed>>
     */
    public function searchTasks(string $key): array
    {
        $entry = $this->read($this->pathFor($key));

        return array_values(array_filter((array) ($entry['searchTasks'] ?? []), 'is_array'));
    }

    /**
     * Löscht die vorgemerkten Search-Console-Aufträge eines Eintrags — nach
     * dem Lauf, gleich ob er etwas geschrieben hat: „nichts zu tun" ist ein
     * Ergebnis und wird nicht wiederholt. Bestand der Eintrag nur wegen dieser
     * Aufträge (nie geprüft, nie gewöhnlich vorgemerkt, nie verbessert),
     * verschwindet er ganz; sonst bliebe ein leerer Eintrag in der Liste.
     */
    public function finishSearchTasks(string $key): void
    {
        $path = $this->pathFor($key);
        $entry = $this->read($path);
        if ($entry === null || !isset($entry['searchTasks'])) {
            return;
        }
        unset($entry['searchTasks']);
        if (($entry['verdict'] ?? null) === null && empty($entry['queued']) && empty($entry['improvedAt'])) {
            @unlink($path);

            return;
        }
        $this->persist($key, $entry);
    }

    /**
     * Metadaten aller geprüften und aller vorgemerkten Seiten dieser Webseite,
     * neueste zuerst (ohne die ausführlichen Findings/Vorschläge). Vorgemerkte
     * Seiten (queued) wurden ohne Qualitätsprüfung zur Verbesserung eingereiht;
     * ihnen fehlt das Verdikt (score = null).
     *
     * @return list<array<string, mixed>>
     */
    public function list(): array
    {
        $out = [];
        foreach ($this->files() as $path) {
            $entry = $this->read($path);
            if ($entry === null) {
                continue;
            }
            $verdict = is_array($entry['verdict'] ?? null) ? $entry['verdict'] : [];
            $readability = is_array($verdict['readability'] ?? null) ? $verdict['readability'] : [];
            // Veraltet-Erkennung: aktuellen Prüf-Hash der Quelle mit dem
            // gespeicherten vergleichen. null = Quelle fehlt/nicht lesbar.
            $current = $this->currentBodyHash($entry['mount'] ?? null, $entry['rel'] ?? null);
            // Sortier-/Anzeigezeitpunkt: Prüfung, sonst Vormerkung.
            $when = $entry['checkedAt'] ?? ($entry['queuedAt'] ?? null);
            $out[] = [
                'key' => $entry['key'] ?? basename($path, '.json'),
                'mount' => $entry['mount'] ?? null,
                'rel' => $entry['rel'] ?? null,
                'title' => $entry['title'] ?? null,
                'checkedAt' => $entry['checkedAt'] ?? null,
                'queuedAt' => $entry['queuedAt'] ?? null,
                // true, wenn ohne Prüfung zur Verbesserung vorgemerkt.
                'queued' => (bool) ($entry['queued'] ?? false),
                'hasInstruction' => trim((string) ($entry['userInstruction'] ?? '')) !== '',
                // Vorgemerkte Aufträge aus der Search Console (nur ihre Arten).
                'searchTasks' => array_values(array_map(
                    static fn (array $t): string => (string) ($t['kind'] ?? ''),
                    array_filter((array) ($entry['searchTasks'] ?? []), 'is_array'),
                )),
                'model' => $entry['model'] ?? null,
                'contentHash' => $entry['contentHash'] ?? null,
                'score' => $verdict['score'] ?? null,
                'rating' => $readability['rating'] ?? null,
                'sourceMissing' => $current === null,
                'stale' => $current !== null && $current !== ($entry['contentHash'] ?? null),
                'improvedAt' => $entry['improvedAt'] ?? null,
                'improveModel' => $entry['improveModel'] ?? null,
                'sortAt' => $when,
            ];
        }
        usort($out, static fn (array $a, array $b): int => strcmp((string) ($b['sortAt'] ?? ''), (string) ($a['sortAt'] ?? '')));

        return $out;
    }

    /**
     * Merkt eine Content-Datei zur KI-Verbesserung vor — OHNE den
     * kostenpflichtigen Qualitäts-Check. Danach erscheint sie unter „zu
     * verbessern" und wird vom Cron-Verbesserer (oder auf Knopfdruck)
     * bearbeitet. Eine optionale Freitext-Anweisung wird der KI mitgegeben
     * ({@see userInstruction}).
     *
     * Ist bereits ein Eintrag vorhanden (schon geprüft oder vorgemerkt), bleibt
     * er erhalten: Der Verbesserungs-Vermerk wird gelöscht (wieder eingereiht),
     * die Anweisung — falls angegeben — gesetzt und `queued` markiert, damit die
     * Datei unabhängig vom Score in der Arbeitsliste steht. Andernfalls entsteht
     * ein neuer, prüfungsloser Eintrag ohne Verdikt.
     *
     * @return array<string, mixed> der abgelegte Eintrag
     */
    public function queueForImprovement(string $fileId, ?string $userInstruction): array
    {
        $r = $this->resolver->resolve($fileId, true);
        $read = $this->files->readText($r['mount'], $r['abs']);
        [$title, $body] = self::prepareBody((string) $read['content']);
        $title ??= (string) $read['name'];

        $mountName = $r['mount']->name();
        $key = sha1($mountName . ':' . $r['rel']);

        $instruction = $userInstruction !== null ? trim($userInstruction) : '';
        $instruction = $instruction === '' ? null : mb_substr($instruction, 0, 4000);

        $entry = $this->read($this->pathFor($key));
        if ($entry === null) {
            // Neuer, prüfungsloser Eintrag.
            $entry = [
                'key' => $key,
                'mount' => $mountName,
                'rel' => $r['rel'],
                'title' => $title,
                'checkedAt' => null,
                'model' => null,
                'contentHash' => sha1($body),
                'verdict' => null,
            ];
        }
        // In jedem Fall: als vorgemerkt markieren, Verbesserungs-Vermerk lösen.
        $entry['queued'] = true;
        $entry['queuedAt'] = gmdate('c');
        $entry['improvedAt'] = null;
        $entry['improveModel'] = null;
        // Anweisung nur überschreiben, wenn eine übergeben wurde — eine vorhandene
        // Anweisung soll ein leeres Feld nicht versehentlich löschen.
        if ($instruction !== null) {
            $entry['userInstruction'] = $instruction;
        }

        $this->persist($key, $entry);

        return $entry;
    }

    /**
     * Vollständiger Eintrag einer geprüften Seite.
     *
     * @return array<string, mixed>
     */
    public function get(string $key): array
    {
        $entry = $this->read($this->pathFor($key));
        if ($entry === null) {
            throw ApiException::notFound('AUDIT-CONTENT-NOT-FOUND', [$key]);
        }

        return $entry;
    }

    /**
     * Gespeicherter Eintrag zur Datei hinter einer Dateimanager-ID oder null,
     * falls die Datei noch nie geprüft wurde. Löst die ID über den Resolver auf
     * (Mount-Einsperrung greift) und bildet daraus denselben Schlüssel wie beim
     * Prüfen.
     *
     * @return array<string, mixed>|null
     */
    public function forFile(string $fileId): ?array
    {
        $r = $this->resolver->resolve($fileId, true);

        return $this->read($this->pathFor(sha1($r['mount']->name() . ':' . $r['rel'])));
    }

    /**
     * Vermerkt eine KI-Bearbeitung an der Datei hinter einer Dateimanager-ID:
     * setzt {@see improvedAt}/{@see improveModel} am zugehörigen Eintrag. Kein
     * Eintrag (Datei nie geprüft) → No-op. Wird aus dem Schreibpfad des
     * Assistenten aufgerufen, darf den Schreibvorgang nie stören.
     */
    public function markImproved(string $fileId, string $model): void
    {
        try {
            $r = $this->resolver->resolve($fileId, true);
        } catch (\Throwable) {
            return;
        }
        $path = $this->pathFor(sha1($r['mount']->name() . ':' . $r['rel']));
        $entry = $this->read($path);
        if ($entry === null) {
            return;
        }
        $entry['improvedAt'] = gmdate('c');
        $entry['improveModel'] = $model;
        $this->persist($entry['key'] ?? sha1($r['mount']->name() . ':' . $r['rel']), $entry);
    }

    /**
     * Nimmt eine bereits verbesserte Datei wieder in die Arbeitsliste auf:
     * löscht {@see improvedAt}/{@see improveModel} (ohne Neuprüfung). Danach
     * erscheint sie wieder unter „zu verbessern", falls der Score < 100 ist.
     *
     * @return array<string, mixed> aktualisierter Eintrag
     */
    public function requeue(string $key): array
    {
        $path = $this->pathFor($key);
        $entry = $this->read($path);
        if ($entry === null) {
            throw ApiException::notFound('AUDIT-CONTENT-NOT-FOUND', [$key]);
        }
        $entry['improvedAt'] = null;
        $entry['improveModel'] = null;
        $this->persist($key, $entry);

        return $entry;
    }

    /**
     * Überschreibt die vom Benutzer editierbaren Teile eines Eintrags: die
     * Vorschlagsliste ({@see verdict.suggestions}) sowie ein optionales Freitext-
     * Feld {@see userInstruction}, das der KI-Verbesserung zusätzlich mitgegeben
     * wird. Die KI-Befunde ({@see verdict.findings}) und die Bewertung bleiben
     * unangetastet. Setzt einen {@see editedAt}-Vermerk. Eine spätere Neuprüfung
     * baut den Eintrag frisch auf und verwirft damit diese Bearbeitungen.
     *
     * @param list<mixed> $suggestions
     * @return array<string, mixed> aktualisierter Eintrag
     */
    public function updateEditable(string $key, array $suggestions, ?string $userInstruction): array
    {
        $path = $this->pathFor($key);
        $entry = $this->read($path);
        if ($entry === null) {
            throw ApiException::notFound('AUDIT-CONTENT-NOT-FOUND', [$key]);
        }

        // Vorschläge säubern: nur Strings, getrimmt, Leereinträge verwerfen,
        // Anzahl und Länge begrenzen (defensiv gegen fehlerhafte Eingaben).
        $clean = [];
        foreach ($suggestions as $s) {
            if (!is_string($s)) {
                continue;
            }
            $s = trim($s);
            if ($s !== '') {
                $clean[] = mb_substr($s, 0, 1000);
            }
            if (count($clean) >= 50) {
                break;
            }
        }

        $instruction = $userInstruction !== null ? trim($userInstruction) : '';
        $instruction = $instruction === '' ? null : mb_substr($instruction, 0, 4000);

        if (!isset($entry['verdict']) || !is_array($entry['verdict'])) {
            $entry['verdict'] = [];
        }
        $entry['verdict']['suggestions'] = $clean;
        $entry['userInstruction'] = $instruction;
        $entry['editedAt'] = gmdate('c');
        $this->persist($key, $entry);

        return $entry;
    }

    /**
     * Löscht einen Eintrag.
     *
     * @return array{deleted: string}
     */
    public function delete(string $key): array
    {
        $path = $this->pathFor($key);
        if (!is_file($path)) {
            throw ApiException::notFound('AUDIT-CONTENT-NOT-FOUND', [$key]);
        }
        @unlink($path);

        return ['deleted' => $key];
    }

    // --- LLM ----------------------------------------------------------------

    /**
     * Ein einziger, strukturierter Modellaufruf. Die Antwort kommt über das
     * Werkzeug report_quality; `strict` in der Werkzeugdefinition sichert das
     * Schema.
     *
     * Die unterstützten Modelle (AiModels::SUPPORTED) lehnen ein ERZWUNGENES
     * Werkzeug (tool_choice tool/any) mit einem 400 ab. Deshalb `auto` plus
     * ausdrückliche Anweisung im Systemprompt; `disable_parallel_tool_use`
     * hält es bei höchstens einem Aufruf. Antwortet das Modell dennoch ohne
     * Werkzeug, greift der Fehler am Ende der Methode.
     *
     * Thinking lässt sich bei diesen Modellen nicht (durchgehend) abschalten
     * und zählt gegen max_tokens — daher der niedrige Aufwand (die Aufgabe ist
     * eine Bewertung, kein Agentenlauf) und der Spielraum in MAX_TOKENS.
     *
     * @return array<string, mixed>
     */
    private function askModel(string $title, string $body, string $locale): array
    {
        $lang = str_starts_with(strtolower($locale), 'en') ? 'en' : 'de';
        $system = $lang === 'en'
            ? 'You are an experienced editorial and SEO proofreader. Assess ONLY the page text supplied by the user. Do not invent facts and do not assume content that is not present. Always answer by calling the report_quality tool exactly once; never answer in plain text. Write all free-text fields in English.'
            : 'Du bist ein erfahrener Redaktions- und SEO-Lektor. Bewerte AUSSCHLIESSLICH den vom Nutzer gelieferten Seitentext. Erfinde keine Fakten und unterstelle keine nicht vorhandenen Inhalte. Antworte immer mit genau einem Aufruf des Werkzeugs report_quality, nie als Fließtext. Formuliere alle Freitextfelder auf Deutsch.';

        $userText = ($lang === 'en' ? "Title: " : "Titel: ") . $title . "\n\n" . $body;

        $payload = [
            'model' => $this->model,
            'max_tokens' => self::MAX_TOKENS,
            'system' => $system,
            'messages' => [
                ['role' => 'user', 'content' => $userText],
            ],
            'tools' => [self::toolDef()],
            'tool_choice' => ['type' => 'auto', 'disable_parallel_tool_use' => true],
            'output_config' => ['effort' => 'low'],
        ];

        $response = $this->client->createMessage($payload);

        foreach ($response['content'] ?? [] as $block) {
            if (is_array($block)
                && ($block['type'] ?? '') === 'tool_use'
                && ($block['name'] ?? '') === 'report_quality'
                && is_array($block['input'] ?? null)) {
                return self::normalizeVerdict($block['input']);
            }
        }

        throw new ApiException('EAI', 502, 'AI-REQUEST-FAILED', ['kein strukturiertes Ergebnis']);
    }

    /**
     * Werkzeugdefinition, die das Antwortschema erzwingt. Maschinenwerte
     * (rating, severity) sind stabil englisch; der Client übersetzt sie.
     *
     * `strict` lässt die API das Schema durchsetzen, statt es dem Modell nur
     * nahezulegen — ohne das kann die Antwort verschachtelte Felder flach oder
     * als Zeichenkette liefern. Dafür verlangt die API auf jedem Objekt
     * `additionalProperties: false` samt vollständigem `required`; Zahlen- und
     * Längengrenzen (minimum/maximum) unterstützt sie nicht, die gehören in die
     * Beschreibung.
     *
     * @return array<string, mixed>
     */
    private static function toolDef(): array
    {
        return [
            'name' => 'report_quality',
            'description' => 'Report the editorial/SEO quality assessment of the supplied page text.',
            'strict' => true,
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'score' => [
                        'type' => 'integer',
                        'description' => 'Overall content quality from 0 (poor) to 100 (excellent).',
                    ],
                    'summary' => ['type' => 'string', 'description' => 'One or two sentences summarising the assessment.'],
                    'readability' => [
                        'type' => 'object',
                        'properties' => [
                            'rating' => ['type' => 'string', 'enum' => ['good', 'medium', 'weak']],
                            'note' => ['type' => 'string'],
                        ],
                        'required' => ['rating', 'note'],
                        'additionalProperties' => false,
                    ],
                    'findings' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'severity' => ['type' => 'string', 'enum' => ['hint', 'warning']],
                                'title' => ['type' => 'string'],
                                'detail' => ['type' => 'string'],
                            ],
                            'required' => ['severity', 'title', 'detail'],
                            'additionalProperties' => false,
                        ],
                    ],
                    'suggestions' => [
                        'type' => 'array',
                        'items' => ['type' => 'string'],
                        'description' => 'Concrete, actionable improvement suggestions.',
                    ],
                ],
                'required' => ['score', 'summary', 'readability', 'findings', 'suggestions'],
                'additionalProperties' => false,
            ],
        ];
    }

    /**
     * Prüft und säubert das Modellergebnis, bevor es abgelegt wird.
     *
     * Nötig, weil die API `tool_use.input` nur bei Modellen mit `strict`-Support
     * gegen das Schema prüft. Ohne diese Schranke landet eine misslungene Antwort
     * (etwa `findings` als Zeichenkette statt Liste) unbemerkt im Speicher, und
     * der Client iteriert die Zeichenkette zeichenweise.
     *
     * Fehlt die Grundstruktur, ist das Ergebnis unbrauchbar → Fehler statt
     * Teilbericht: erneutes Prüfen liefert in aller Regel ein sauberes Verdikt.
     * Einzelne unbrauchbare Befunde/Vorschläge werden nur verworfen.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private static function normalizeVerdict(array $input): array
    {
        $score = $input['score'] ?? null;
        $summary = $input['summary'] ?? null;
        $readability = $input['readability'] ?? null;
        if (!is_numeric($score)
            || !is_string($summary)
            || trim($summary) === ''
            || !is_array($readability)
            || !in_array($readability['rating'] ?? null, ['good', 'medium', 'weak'], true)
            || !is_array($input['findings'] ?? null)) {
            throw new ApiException('EAI', 502, 'AI-REQUEST-FAILED', ['unbrauchbares Ergebnis']);
        }

        $findings = [];
        foreach ($input['findings'] as $f) {
            if (is_array($f)
                && in_array($f['severity'] ?? null, ['hint', 'warning'], true)
                && is_string($f['title'] ?? null)
                && is_string($f['detail'] ?? null)) {
                $findings[] = [
                    'severity' => $f['severity'],
                    'title' => $f['title'],
                    'detail' => $f['detail'],
                ];
            }
        }

        $suggestions = [];
        foreach (is_array($input['suggestions'] ?? null) ? $input['suggestions'] : [] as $s) {
            if (is_string($s) && trim($s) !== '') {
                $suggestions[] = $s;
            }
        }

        return [
            'score' => max(0, min(100, (int) $score)),
            'summary' => $summary,
            'readability' => [
                'rating' => $readability['rating'],
                'note' => is_string($readability['note'] ?? null) ? $readability['note'] : '',
            ],
            'findings' => $findings,
            'suggestions' => $suggestions,
        ];
    }

    // --- Textaufbereitung ---------------------------------------------------

    /**
     * Zerlegt den Rohinhalt in Titel (aus dem Front-Matter) und den zu prüfenden
     * Fließtext — getrimmt und auf {@see MAX_BODY_CHARS} begrenzt. Dieselbe
     * Aufbereitung liefert den Prüf-Hash (sha1 des Body), sodass sich später
     * erkennen lässt, ob die Quelle seit der Prüfung geändert wurde.
     *
     * @return array{0: ?string, 1: string, 2: bool} [title, body, truncated]
     */
    private static function prepareBody(string $raw): array
    {
        [$front, $body] = self::splitFrontMatter($raw);
        $body = trim($body);
        $truncated = false;
        if (mb_strlen($body) > self::MAX_BODY_CHARS) {
            $body = mb_substr($body, 0, self::MAX_BODY_CHARS);
            $truncated = true;
        }

        return [self::extractTitle($front), $body, $truncated];
    }

    /**
     * Aktueller Prüf-Hash der Quelldatei (Mount + Relativpfad) oder null, wenn
     * der Mount weg, die Datei gelöscht oder nicht lesbar ist. Für die
     * Veraltet-Erkennung in {@see list()}.
     */
    private function currentBodyHash(mixed $mountName, mixed $rel): ?string
    {
        if (!is_string($mountName) || !is_string($rel) || !isset($this->resolver->all()[$mountName])) {
            return null;
        }
        try {
            $r = $this->resolver->resolve($this->resolver->encodeId($mountName, $rel), true);
            $read = $this->files->readText($r['mount'], $r['abs']);
        } catch (\Throwable) {
            return null;
        }
        [, $body] = self::prepareBody((string) $read['content']);

        return sha1($body);
    }

    // --- Front-Matter -------------------------------------------------------

    /**
     * Trennt einen führenden Hugo-Front-Matter-Block (TOML `+++` oder YAML `---`)
     * vom Fließtext. Ohne Parser — best effort per Delimiter.
     *
     * @return array{0: string, 1: string} [front-matter, body]
     */
    private static function splitFrontMatter(string $raw): array
    {
        // BOM entfernen, führende Leerzeilen tolerieren.
        $text = preg_replace('/^\xEF\xBB\xBF/', '', $raw) ?? $raw;
        if (preg_match('/^\s*(\+\+\+|---)\r?\n(.*?)\r?\n\1\r?\n?(.*)$/s', $text, $m) === 1) {
            return [$m[2], $m[3]];
        }

        return ['', $text];
    }

    /** Liest das title-Feld aus einem Front-Matter-Block (TOML/YAML). */
    private static function extractTitle(string $front): ?string
    {
        if ($front === '') {
            return null;
        }
        if (preg_match('/^\s*title\s*[:=]\s*["\']?(.+?)["\']?\s*$/mi', $front, $m) === 1) {
            $title = trim($m[1]);

            return $title === '' ? null : $title;
        }

        return null;
    }

    // --- Speicher -----------------------------------------------------------

    /** @param array<string, mixed> $entry */
    private function persist(string $key, array $entry): void
    {
        if (!is_dir($this->storageDir) && !@mkdir($this->storageDir, 0775, true) && !is_dir($this->storageDir)) {
            throw new ApiException('EIO', 500, 'AUDIT-STORAGE-FAILED');
        }
        $json = json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false || file_put_contents($this->pathFor($key), $json, LOCK_EX) === false) {
            throw new ApiException('EIO', 500, 'AUDIT-STORAGE-FAILED');
        }
    }

    /**
     * Gespeicherte Einträge (Dateipfade); Sortierung erfolgt in {@see list()}.
     *
     * @return list<string>
     */
    private function files(): array
    {
        if (!is_dir($this->storageDir)) {
            return [];
        }

        return array_values(glob($this->storageDir . '/*.json') ?: []);
    }

    private function pathFor(string $key): string
    {
        if (preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw ApiException::badRequest('AUDIT-CONTENT-NOT-FOUND', [$key]);
        }

        return $this->storageDir . '/' . $key . '.json';
    }

    /**
     * Liest und dekodiert einen Eintrag oder null bei Fehler.
     *
     * @return array<string, mixed>|null
     */
    private function read(string $path): ?array
    {
        if (!is_file($path)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($path), true);

        return is_array($data) ? $data : null;
    }
}
