<?php
/*
 * HugoCMS Pro — dieser Bestandteil steht NICHT unter der AGPL.
 * Nutzung nur mit gültigem Pro-Schlüssel gemäß LICENSE-PRO im Wurzelverzeichnis.
 * SPDX-License-Identifier: LicenseRef-HugoCMS-Pro
 */

declare(strict_types=1);

namespace HugoCMS\FileManager\Pro;

use HugoCMS\FileManager\Exception\ApiException;

/**
 * Schlanker Client für die Google-Search-Console-API. Wie die übrigen
 * HTTP-Clients bewusst über cURL statt SDK — HugoCMS kommt ohne Composer aus.
 *
 * Anmeldung über ein DIENSTKONTO (Service Account): Aus Dienstkonto-Adresse
 * und privatem Schlüssel entsteht ein mit RS256 signiertes JWT, das Google
 * gegen ein Zugriffstoken tauscht (gültig eine Stunde). Das braucht weder eine
 * Weiterleitungsadresse noch eine Nutzer-Zustimmung im Browser; die
 * Dienstkonto-Adresse muss lediglich in der Search Console als Nutzer der
 * Property eingetragen sein. Einzige Voraussetzung am Server: die
 * PHP-Erweiterung OpenSSL.
 *
 * Das Token wird — falls ein Ablagepfad übergeben ist — bis kurz vor Ablauf
 * zwischengespeichert, damit nicht jeder Befehl einen zusätzlichen Aufruf
 * kostet. Der private Schlüssel bleibt serverseitig; der Client sieht ihn nie.
 */
final class SearchConsoleClient
{
    private const TOKEN_ENDPOINT = 'https://oauth2.googleapis.com/token';
    private const SITES_ENDPOINT = 'https://www.googleapis.com/webmasters/v3/sites';
    private const INSPECT_ENDPOINT = 'https://searchconsole.googleapis.com/v1/urlInspection/index:inspect';

    /** Nur Lesezugriff — das Einreichen von Sitemaps verlangte den Schreibumfang. */
    private const SCOPE = 'https://www.googleapis.com/auth/webmasters.readonly';

    /** Lebensdauer der Zusicherung in Sekunden (Googles Höchstwert). */
    private const ASSERTION_LIFETIME = 3600;

    /** Sicherheitsabstand, mit dem ein gespeichertes Token als abgelaufen gilt. */
    private const TOKEN_MARGIN = 120;

    /**
     * Berechtigungsstufen, mit denen das Dienstkonto Daten einer Property
     * lesen darf. „siteUnverifiedUser" zählt nicht: Die Property ist dann
     * zwar eingetragen, aber nicht bestätigt — Abfragen schlagen fehl.
     */
    private const USABLE_PERMISSIONS = ['siteOwner', 'siteFullUser', 'siteRestrictedUser'];

    /**
     * @param string  $clientEmail Adresse des Dienstkontos (client_email)
     * @param string  $privateKey  privater Schlüssel als einzeilige Base64-Folge
     *                             (PKCS#8 ohne PEM-Rahmen, siehe {@see parseKeyFile()})
     * @param ?string $tokenFile   Ablage des Zugriffstokens; null = nicht speichern
     */
    public function __construct(
        private readonly string $clientEmail,
        private readonly string $privateKey,
        private readonly ?string $tokenFile = null,
        private readonly int $timeout = 30,
    ) {
    }

    /**
     * Liest die von Google ausgestellte JSON-Schlüsseldatei eines Dienstkontos
     * und liefert daraus NUR die beiden benötigten Angaben. Der mehrzeilige
     * PEM-Schlüssel wird auf seine Base64-Nutzlast reduziert — einzeilig und
     * ohne Anführungszeichen, damit er als gewöhnlicher INI-Wert taugt.
     *
     * @return array{clientEmail: string, privateKey: string}
     */
    public static function parseKeyFile(string $json): array
    {
        $data = json_decode(trim($json), true);
        if (!is_array($data)) {
            throw ApiException::badRequest('GSC-KEYFILE-INVALID');
        }
        // Google kennzeichnet die Datei; ein OAuth-Client-Geheimnis oder ein
        // API-Schlüssel sieht ähnlich aus, taugt hier aber nicht.
        if (($data['type'] ?? '') !== 'service_account') {
            throw ApiException::badRequest('GSC-KEYFILE-NOT-SERVICE-ACCOUNT');
        }

        $email = trim((string) ($data['client_email'] ?? ''));
        $pem = (string) ($data['private_key'] ?? '');
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false
            || preg_match('/-----BEGIN PRIVATE KEY-----(.+?)-----END PRIVATE KEY-----/s', $pem, $m) !== 1) {
            throw ApiException::badRequest('GSC-KEYFILE-INVALID');
        }

        $body = preg_replace('/\s+/', '', $m[1]) ?? '';
        if ($body === '' || preg_match('/^[A-Za-z0-9+\/]+=*$/', $body) !== 1) {
            throw ApiException::badRequest('GSC-KEYFILE-INVALID');
        }

        // Früh prüfen, ob OpenSSL den Schlüssel überhaupt annimmt — sonst fiele
        // der Fehler erst beim ersten Abruf auf.
        self::requireOpenSsl();
        if (openssl_pkey_get_private(self::pem($body)) === false) {
            throw ApiException::badRequest('GSC-KEYFILE-INVALID');
        }

        return ['clientEmail' => $email, 'privateKey' => $body];
    }

    /**
     * Listet die Properties, auf die das Dienstkonto zugreifen darf —
     * alphabetisch, jeweils mit Berechtigungsstufe und der Angabe, ob sich
     * damit Daten lesen lassen.
     *
     * @return list<array{siteUrl: string, permissionLevel: string, usable: bool}>
     */
    public function listSites(): array
    {
        $data = $this->request('GET', self::SITES_ENDPOINT);

        $sites = [];
        foreach ((array) ($data['siteEntry'] ?? []) as $entry) {
            $url = is_array($entry) ? trim((string) ($entry['siteUrl'] ?? '')) : '';
            if ($url === '') {
                continue;
            }
            $level = (string) ($entry['permissionLevel'] ?? '');
            $sites[] = [
                'siteUrl' => $url,
                'permissionLevel' => $level,
                'usable' => in_array($level, self::USABLE_PERMISSIONS, true),
            ];
        }
        usort($sites, static fn (array $a, array $b): int => strcmp($a['siteUrl'], $b['siteUrl']));

        return $sites;
    }

    /**
     * Fragt die Leistungsdaten (Search Analytics) einer Property ab und liefert
     * die Zeilen in Googles Reihenfolge — nach Klicks absteigend, bei
     * Gruppierung nach Datum aufsteigend. Tage ohne Daten lässt Google aus.
     *
     * @param list<string>                                                     $dimensions date | query | page | country | device
     * @param list<array{dimension: string, operator: string, expression: string}> $filters    alle müssen zutreffen
     * @return list<array{keys: list<string>, clicks: float, impressions: float, ctr: float, position: float}>
     */
    public function searchAnalytics(
        string $property,
        string $startDate,
        string $endDate,
        array $dimensions,
        string $type = 'web',
        array $filters = [],
        int $rowLimit = 1000,
    ): array {
        $body = [
            'startDate' => $startDate,
            'endDate' => $endDate,
            'dimensions' => array_values($dimensions),
            'type' => $type,
            'rowLimit' => max(1, min(25000, $rowLimit)),
        ];
        if ($filters !== []) {
            $body['dimensionFilterGroups'] = [['groupType' => 'and', 'filters' => array_values($filters)]];
        }

        // Die Property steht als Pfadsegment in der Adresse und wird vollständig kodiert.
        $data = $this->request(
            'POST',
            self::SITES_ENDPOINT . '/' . rawurlencode($property) . '/searchAnalytics/query',
            $body,
        );

        $rows = [];
        foreach ((array) ($data['rows'] ?? []) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $rows[] = [
                'keys' => array_map('strval', array_values((array) ($row['keys'] ?? []))),
                'clicks' => (float) ($row['clicks'] ?? 0),
                'impressions' => (float) ($row['impressions'] ?? 0),
                'ctr' => (float) ($row['ctr'] ?? 0),
                'position' => (float) ($row['position'] ?? 0),
            ];
        }

        return $rows;
    }

    /**
     * Listet die bei der Search Console eingereichten Sitemaps einer Property
     * mit Verarbeitungsstand, Fehler- und Warnungszahl sowie der Zahl der
     * eingereichten Adressen je Inhaltsart.
     *
     * @return list<array{path: string, type: string, isIndex: bool, isPending: bool, lastSubmitted: ?string, lastDownloaded: ?string, errors: int, warnings: int, contents: list<array{type: string, submitted: int}>}>
     */
    public function listSitemaps(string $property): array
    {
        $data = $this->request('GET', self::SITES_ENDPOINT . '/' . rawurlencode($property) . '/sitemaps');
        $str = static fn (mixed $v): ?string => is_string($v) && $v !== '' ? $v : null;

        $out = [];
        foreach ((array) ($data['sitemap'] ?? []) as $entry) {
            $path = is_array($entry) ? trim((string) ($entry['path'] ?? '')) : '';
            if ($path === '') {
                continue;
            }
            $contents = [];
            foreach ((array) ($entry['contents'] ?? []) as $content) {
                // „indexed" hat Google abgekündigt — nur die eingereichte Zahl zählt.
                // Zahlen können als Zeichenkette ankommen, daher die Umwandlung.
                $contents[] = [
                    'type' => (string) ($content['type'] ?? ''),
                    'submitted' => (int) ($content['submitted'] ?? 0),
                ];
            }
            $out[] = [
                'path' => $path,
                'type' => (string) ($entry['type'] ?? ''),
                'isIndex' => (bool) ($entry['isSitemapsIndex'] ?? false),
                'isPending' => (bool) ($entry['isPending'] ?? false),
                'lastSubmitted' => $str($entry['lastSubmitted'] ?? null),
                'lastDownloaded' => $str($entry['lastDownloaded'] ?? null),
                'errors' => (int) ($entry['errors'] ?? 0),
                'warnings' => (int) ($entry['warnings'] ?? 0),
                'contents' => $contents,
            ];
        }

        return $out;
    }

    /**
     * Prüft EINE Adresse gegen Googles Index (URL-Prüfung) und liefert die
     * reduzierte Antwort: Indexstatus, Abruf, Canonical und erkannte
     * strukturierte Daten. Beschrieben wird der Stand IM INDEX, nicht die
     * Live-Seite. Die Nutzbarkeit auf Mobilgeräten bleibt außen vor — Google
     * hat diesen Teil der Antwort abgekündigt. Jeder Aufruf zählt gegen das
     * Tageskontingent der Property (2.000).
     *
     * @param string $languageCode Sprache der übersetzten Meldungen (BCP 47, z. B. „de-DE")
     * @return array<string, mixed>
     */
    public function inspectUrl(string $property, string $url, string $languageCode = 'en-US'): array
    {
        $data = $this->request('POST', self::INSPECT_ENDPOINT, [
            'inspectionUrl' => $url,
            'siteUrl' => $property,
            'languageCode' => $languageCode,
        ]);

        $result = is_array($data['inspectionResult'] ?? null) ? $data['inspectionResult'] : [];
        $index = is_array($result['indexStatusResult'] ?? null) ? $result['indexStatusResult'] : [];
        $str = static fn (mixed $v): ?string => is_string($v) && $v !== '' ? $v : null;
        $list = static fn (mixed $v): array => array_values(array_filter((array) $v, 'is_string'));

        $rich = null;
        if (is_array($result['richResultsResult'] ?? null)) {
            $items = [];
            foreach ((array) ($result['richResultsResult']['detectedItems'] ?? []) as $group) {
                foreach ((array) ($group['items'] ?? []) as $item) {
                    $issues = [];
                    foreach ((array) ($item['issues'] ?? []) as $issue) {
                        $issues[] = [
                            'message' => (string) ($issue['issueMessage'] ?? ''),
                            'severity' => (string) ($issue['severity'] ?? ''),
                        ];
                    }
                    $items[] = [
                        'type' => (string) ($group['richResultType'] ?? ''),
                        'name' => (string) ($item['name'] ?? ''),
                        'issues' => $issues,
                    ];
                }
            }
            $rich = ['verdict' => (string) ($result['richResultsResult']['verdict'] ?? ''), 'items' => $items];
        }

        return [
            'link' => $str($result['inspectionResultLink'] ?? null),
            'index' => [
                'verdict' => (string) ($index['verdict'] ?? ''),
                // Von Google ausformulierter Zustand, z. B. „Gesendet und indexiert".
                'coverageState' => $str($index['coverageState'] ?? null),
                'robotsTxtState' => (string) ($index['robotsTxtState'] ?? ''),
                'indexingState' => (string) ($index['indexingState'] ?? ''),
                'pageFetchState' => (string) ($index['pageFetchState'] ?? ''),
                'lastCrawlTime' => $str($index['lastCrawlTime'] ?? null),
                'crawledAs' => (string) ($index['crawledAs'] ?? ''),
                'googleCanonical' => $str($index['googleCanonical'] ?? null),
                'userCanonical' => $str($index['userCanonical'] ?? null),
                'sitemaps' => $list($index['sitemap'] ?? []),
                // Gekürzt: die Liste kann lang werden, zehn Verweise zeigen das Muster.
                'referringUrls' => array_slice($list($index['referringUrls'] ?? []), 0, 10),
            ],
            'rich' => $rich,
        ];
    }

    /**
     * Führt einen angemeldeten API-Aufruf aus und liefert die dekodierte
     * Antwort. Ein abgelehntes Token (401) wird EINMAL verworfen und neu
     * geholt — etwa, wenn das gespeicherte Token serverseitig widerrufen wurde.
     *
     * @param ?array<string, mixed> $body JSON-Rumpf (nur bei POST)
     * @return array<string, mixed>
     */
    private function request(string $method, string $url, ?array $body = null, bool $retry = true): array
    {
        $headers = ['Authorization: Bearer ' . $this->accessToken(), 'Accept: application/json'];
        $options = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $this->timeout,
        ];
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            $options[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        $options[CURLOPT_HTTPHEADER] = $headers;

        [$status, $data] = $this->send($url, $options);

        if ($status === 401 && $retry) {
            $this->forgetToken();

            return $this->request($method, $url, $body, false);
        }
        if ($status < 200 || $status >= 300) {
            throw self::apiError($status, $data);
        }

        return $data;
    }

    /**
     * Liefert ein gültiges Zugriffstoken — aus der Ablage, solange es noch
     * trägt, sonst frisch von Google.
     */
    private function accessToken(): string
    {
        $cached = $this->readToken();
        if ($cached !== null) {
            return $cached;
        }

        $now = time();
        $assertion = $this->sign([
            'iss' => $this->clientEmail,
            'scope' => self::SCOPE,
            'aud' => self::TOKEN_ENDPOINT,
            'iat' => $now,
            'exp' => $now + self::ASSERTION_LIFETIME,
        ]);

        [$status, $data] = $this->send(self::TOKEN_ENDPOINT, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_POSTFIELDS => http_build_query([
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $assertion,
            ]),
        ]);

        $token = (string) ($data['access_token'] ?? '');
        if ($status < 200 || $status >= 300 || $token === '') {
            // Google meldet hier { error, error_description } — etwa
            // „invalid_grant", wenn der Schlüssel gelöscht oder das Dienstkonto
            // deaktiviert wurde, oder wenn die Serveruhr stark abweicht.
            $detail = trim((string) ($data['error_description'] ?? $data['error'] ?? ('HTTP ' . $status)));
            throw new ApiException('EGSC', 502, 'GSC-AUTH-FAILED', [$detail]);
        }

        $this->writeToken($token, $now + (int) ($data['expires_in'] ?? self::ASSERTION_LIFETIME));

        return $token;
    }

    /**
     * Baut das signierte JWT (Kopf.Nutzlast.Signatur, jeweils Base64-URL).
     *
     * @param array<string, mixed> $claims
     */
    private function sign(array $claims): string
    {
        self::requireOpenSsl();

        $key = openssl_pkey_get_private(self::pem($this->privateKey));
        if ($key === false) {
            throw new ApiException('EGSC', 502, 'GSC-AUTH-FAILED', ['private key unreadable']);
        }

        $input = self::base64Url((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT']))
            . '.' . self::base64Url((string) json_encode($claims, JSON_UNESCAPED_SLASHES));

        $signature = '';
        if (!openssl_sign($input, $signature, $key, OPENSSL_ALGO_SHA256)) {
            throw new ApiException('EGSC', 502, 'GSC-AUTH-FAILED', ['signing failed']);
        }

        return $input . '.' . self::base64Url($signature);
    }

    /**
     * Führt die Anfrage aus und behandelt Transport- und JSON-Fehler
     * einheitlich (analog {@see PageSpeedClient}). Die Bewertung des
     * HTTP-Status bleibt dem Aufrufer, weil Token- und API-Endpunkt Fehler
     * unterschiedlich melden.
     *
     * @param array<int, mixed> $options
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function send(string $url, array $options): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, $options);

        $raw = curl_exec($ch);
        if ($raw === false) {
            $err = curl_error($ch);
            curl_close($ch);
            // Transportfehler (DNS, Verbindung, Timeout, TLS): Google wurde nicht erreicht.
            throw new ApiException('EGSC', 502, 'GSC-UNREACHABLE', [$err]);
        }
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        // Erfolgreiche Antworten ohne Rumpf (204) gelten als leeres Objekt.
        if (trim((string) $raw) === '' && $status >= 200 && $status < 300) {
            return [$status, []];
        }

        $data = json_decode((string) $raw, true);
        if (!is_array($data)) {
            $snippet = trim(preg_replace('/\s+/', ' ', substr((string) $raw, 0, 200)) ?? '');
            throw new ApiException('EGSC', 502, 'GSC-REQUEST-FAILED', [
                'HTTP ' . $status . ': ' . ($snippet === '' ? '(leere Antwort)' : $snippet),
            ]);
        }

        return [$status, $data];
    }

    /**
     * Übersetzt eine Fehlerantwort der API ({ error: { code, message,
     * errors[] } }) in den passenden Fehlerschlüssel.
     *
     * @param array<string, mixed> $data
     */
    private static function apiError(int $status, array $data): ApiException
    {
        $error = is_array($data['error'] ?? null) ? $data['error'] : [];
        $message = (string) ($error['message'] ?? ('HTTP ' . $status));
        $reason = (string) ($error['errors'][0]['reason'] ?? '');

        if ($status === 429 || in_array($reason, ['rateLimitExceeded', 'userRateLimitExceeded', 'quotaExceeded', 'dailyLimitExceeded'], true)) {
            return new ApiException('EGSC', 502, 'GSC-QUOTA-EXCEEDED');
        }
        // Die Search-Console-API ist im Google-Cloud-Projekt des Dienstkontos
        // nicht eingeschaltet — ein häufiger Einrichtungsfehler mit eigener Abhilfe.
        if ($reason === 'accessNotConfigured' || str_contains($message, 'has not been used in project')) {
            return new ApiException('EGSC', 502, 'GSC-API-DISABLED', [$message]);
        }
        if ($status === 401) {
            return new ApiException('EGSC', 502, 'GSC-AUTH-FAILED', [$message]);
        }
        // 403/404 auf eine Property: Das Dienstkonto ist dort nicht als Nutzer eingetragen.
        if ($status === 403 || $status === 404) {
            return new ApiException('EGSC', 502, 'GSC-PROPERTY-FORBIDDEN', [$message]);
        }

        return new ApiException('EGSC', 502, 'GSC-REQUEST-FAILED', [$message]);
    }

    /** Liest das gespeicherte Token, sofern es zu diesem Dienstkonto gehört und noch trägt. */
    private function readToken(): ?string
    {
        if ($this->tokenFile === null || !is_file($this->tokenFile)) {
            return null;
        }
        $data = json_decode((string) @file_get_contents($this->tokenFile), true);
        if (!is_array($data)
            || ($data['account'] ?? '') !== $this->fingerprint()
            || (int) ($data['expires'] ?? 0) - self::TOKEN_MARGIN <= time()) {
            return null;
        }
        $token = (string) ($data['token'] ?? '');

        return $token === '' ? null : $token;
    }

    /**
     * Legt das Token ab (nur für den Eigentümer lesbar). Scheitert das
     * Schreiben, läuft der Befehl trotzdem — dann wird beim nächsten Mal
     * eben neu angemeldet.
     */
    private function writeToken(string $token, int $expires): void
    {
        if ($this->tokenFile === null) {
            return;
        }
        $dir = dirname($this->tokenFile);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            return;
        }
        $tmp = $this->tokenFile . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $json = json_encode(['account' => $this->fingerprint(), 'token' => $token, 'expires' => $expires]);
        if (@file_put_contents($tmp, (string) $json, LOCK_EX) === false) {
            return;
        }
        @chmod($tmp, 0600);
        if (!@rename($tmp, $this->tokenFile)) {
            @unlink($tmp);
        }
    }

    private function forgetToken(): void
    {
        if ($this->tokenFile !== null && is_file($this->tokenFile)) {
            @unlink($this->tokenFile);
        }
    }

    /**
     * Kennung des Dienstkontos samt Schlüssel: Wird der Zugang ausgetauscht,
     * passt ein noch gespeichertes Token nicht mehr und wird verworfen.
     */
    private function fingerprint(): string
    {
        return sha1($this->clientEmail . "\n" . $this->privateKey);
    }

    /** Setzt die einzeilige Base64-Nutzlast wieder in den PEM-Rahmen. */
    private static function pem(string $body): string
    {
        return "-----BEGIN PRIVATE KEY-----\n"
            . chunk_split($body, 64, "\n")
            . "-----END PRIVATE KEY-----\n";
    }

    private static function base64Url(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    /** Ohne OpenSSL lässt sich die Zusicherung nicht signieren. */
    private static function requireOpenSsl(): void
    {
        if (!function_exists('openssl_sign') || !function_exists('openssl_pkey_get_private')) {
            throw new ApiException('EGSC', 501, 'GSC-OPENSSL-MISSING');
        }
    }
}
