<?php

declare(strict_types=1);

namespace HugoCMS\FileManager;

use HugoCMS\FileManager\Pro\Audit\AuditService;
use HugoCMS\FileManager\Pro\SearchConsoleClient;
use HugoCMS\FileManager\Pro\SeoSuccessClient;
use HugoCMS\FileManager\SourceGuesser;
use HugoCMS\FileManager\Auth\AuthInterface;
use HugoCMS\FileManager\Auth\FileTypeAwareInterface;
use HugoCMS\FileManager\Auth\SessionCleaner;
use HugoCMS\FileManager\Auth\SiteAwareInterface;
use HugoCMS\FileManager\Auth\UserAdminInterface;
use HugoCMS\FileManager\Pro\Auth\UserStore;
use HugoCMS\FileManager\Cron\Heartbeat;
use HugoCMS\FileManager\Exception\ApiException;
use HugoCMS\FileManager\Review\FrontMatter;
use HugoCMS\FileManager\Review\ReviewStore;
use HugoCMS\FileManager\Shop\ShopActivity;
use HugoCMS\FileManager\Shop\ShopKey;
use HugoCMS\FileManager\Shop\ShopSync;
use HugoCMS\FileManager\Shop\SiteConfig;
use HugoCMS\FileManager\Shop\SiteConfigWriter;
use RuntimeException;
use Throwable;

/**
 * Einstiegspunkt des Backends. Wird in einer selbst geschriebenen
 * index.php konfiguriert:
 *
 *   $connector = new Connector(['auth' => new SingleUser(...)]);
 *   $connector->mount('seiten', '/pfad/zu/content', ['label' => 'Inhalte']);
 *   $connector->run();
 */
final class Connector
{
    /** Pro-Funktionen (eigene Lizenz, siehe backend/core/Pro/LICENSE). */
    use Pro\ProCommands;

    private readonly AuthInterface $auth;
    private readonly MountResolver $resolver;
    private readonly FileService $files;
    private readonly ?string $cors;
    private readonly Logger $logger;
    /** Konfiguriertes Sitzungsverzeichnis (für die Rechteprüfung in whoami). */
    private readonly ?string $sessionDir;

    /**
     * Pfad zur hugocms.ini, sofern der Connector daraus aufgebaut wurde.
     * null bei programmatischer Konfiguration (custom.php). Nur wenn gesetzt,
     * lässt sich die Konfiguration im laufenden Betrieb ändern (reconfigure).
     */
    private readonly ?string $configPath;

    /** Hinweise zur Einrichtung (z. B. fehlende Verzeichnisse), an den Client gemeldet. */
    private array $setupWarnings = [];

    /**
     * Webseiten-spezifischer Teil des Hugo-Aufrufs (source, destination,
     * minify, clean) — aus der [hugo]-Sektion der Mount-Konfiguration oder der
     * Option "hugo". null = diese Webseite hat keine Hugo-Konfiguration.
     */
    private ?array $hugo = null;

    /**
     * Zentraler Pfad zum Hugo-Programm — aus der [hugo]-Sektion der
     * hugocms.ini oder der Option "hugoBin". Installationsweit nur einer.
     * null = kein Hugo konfiguriert. Build ist nur möglich, wenn sowohl
     * $hugoBin als auch der Webseiten-Teil $hugo gesetzt sind.
     */
    private ?string $hugoBin = null;

    /**
     * Global aktiviertes --cleanDestinationDir ([hugo] clean in der hugocms.ini).
     * Ergänzt das webseitenbezogene clean-Flag aus der Mount-Konfiguration: Beim
     * Build genügt eine der beiden Quellen, damit das Zielverzeichnis geleert wird.
     */
    private bool $hugoClean = false;

    /**
     * KI-Assistent-Konfiguration aus der [ai]-Sektion der hugocms.ini.
     * apiKey=null → Assistent deaktiviert. writeMode: readonly|confirm|auto.
     *
     * modelCron/modelAudit: getrennte Modelle für Cron-Verbesserer bzw.
     * Content-Qualitätsprüfung (fallen ohne Angabe auf `model` zurück).
     *
     * models: in der INI hinterlegte Auswahlliste der Oberfläche (leer = die
     * fest verdrahtete Liste des Clients gilt).
     *
     * @var array{apiKey: ?string, model: string, modelCron: string, modelAudit: string, writeMode: string, models: list<string>}
     */
    private array $ai = [
        'apiKey' => null,
        'model' => AiModels::DEFAULT,
        'modelCron' => AiModels::DEFAULT,
        'modelAudit' => AiModels::DEFAULT,
        'writeMode' => 'confirm',
        'models' => [],
    ];

    /**
     * Externe Pro-Dienste aus der [services]-Sektion der hugocms.ini:
     * der seo-success-Dienst (ein Schlüssel für Spracheingabe UND Live-Analyse)
     * sowie der (globale) Google-Schlüssel für den PageSpeed-Check.
     * serviceKey/serviceUrl = null → seo-success-Funktionen aus.
     * pagespeedKey = null → PageSpeed ohne eigenen Schlüssel (kleines Kontingent).
     * gscClientEmail/gscPrivateKey = null → Search Console nicht eingerichtet
     * (Google-Dienstkonto; beide Angaben gehören zusammen).
     *
     * @var array{serviceKey: ?string, serviceUrl: ?string, pagespeedKey: ?string, gscClientEmail: ?string, gscPrivateKey: ?string}
     */
    private array $services = [
        'serviceKey' => null, 'serviceUrl' => null, 'pagespeedKey' => null,
        'gscClientEmail' => null, 'gscPrivateKey' => null,
    ];

    /**
     * Zu messende Live-Adresse des PageSpeed-Checks — PRO WEBSEITE, daher aus der
     * Mount-Konfiguration ([pagespeed] url), nicht aus der zentralen hugocms.ini.
     * null → noch keine gespeichert; das Panel schlägt dann die aus der
     * Hugo-baseURL erkannte Adresse vor. Beim Messstart wird der Wert geschrieben.
     */
    private ?string $pagespeedUrl = null;

    /**
     * Zu prüfende Live-Adresse der Live-Analyse (seo-success) — PRO WEBSEITE, aus
     * der Mount-Konfiguration ([live_analysis] url). Eigene Sektion, unabhängig von
     * [pagespeed]. null → noch keine gespeichert; das Panel schlägt dann die aus
     * der Hugo-baseURL erkannte Adresse vor. Beim Start wird der Wert geschrieben.
     */
    private ?string $liveAnalysisUrl = null;

    /**
     * Search-Console-Property DIESER WEBSEITE aus der Mount-Konfiguration
     * ([search_console] property) — „sc-domain:…" oder eine URL-Präfix-Adresse.
     * null → noch keine zugeordnet; das Panel bietet dann die Auswahl an. Das
     * Dienstkonto selbst ist global ({@see $services}).
     */
    private ?string $searchConsoleProperty = null;

    /**
     * Globale [user]-Vorgaben aus der hugocms.ini (Sitzungsdauer, Inhaltsbreite,
     * Werkzeugleiste). Sie gelten vor der Anmeldung und beim Einzelbenutzer;
     * beim Mehrbenutzer bringt jedes Konto eigene Werte mit — die liefert der
     * Treiber (siehe {@see userPrefs()}).
     */
    private array $user = [
        'sessionLifetime' => 28800,
        'contentWidth' => 1200,
        'toolbarCollapsed' => false,
        'updateLastmod' => null,
        'showHidden' => false,
        'uploadFormat' => null,
    ];

    /** Zwischenspeicher der wirksamen Einstellungen (einmal je Request). */
    private ?array $userPrefs = null;

    /**
     * E-Mail-Versand aus der [mail]-Sektion der hugocms.ini (Gesundheitscheck-
     * Benachrichtigung). configured=false → kein Versand möglich.
     *
     * @var array{configured: bool, host: ?string, port: int, security: string, user: ?string, pass: ?string, from: ?string, to: ?string}
     */
    private array $mail = ['configured' => false, 'host' => null, 'port' => 587, 'security' => 'tls', 'user' => null, 'pass' => null, 'from' => null, 'to' => null];

    /**
     * SEO-Bericht aus der [seo_report]-Sektion der hugocms.ini — GLOBAL, also
     * für alle Webseiten dieser Installation. Ergänzt die fest verdrahteten
     * Ausschlüsse des Audits um weitere public-relative Pfad-Präfixe und
     * einzelne Dateien. Ziel des Konfigurationsformulars (cmdReconfigure).
     *
     * @var array{excludePrefixes: list<string>, excludeFiles: list<string>}
     */
    private array $seoReport = ['excludePrefixes' => [], 'excludeFiles' => []];

    /** [system]-Sektion der hugocms.ini (Einstiegspunkte der Verzeichnisauswahl). */
    private array $system = ['browseRoots' => []];

    /** @var list<string> [editor] extra_editable, wie konfiguriert (auch Endungen, die schon eingebaut sind). */
    private array $extraEditable = [];

    /** @var list<string> Endungen, die der Texteditor öffnet (Standard + [editor] extra_editable). */
    private array $editableTypes = [];

    /**
     * Automatikmodus des Cron-Verbesserers aus der [improve]-Sektion der
     * Mount-Konfiguration (pro Webseite). Ist `auto` an, terminiert der Cron
     * jeden erzeugten Entwurf gleich selbst — zufällig verteilt im Tagesfenster,
     * höchstens `perDay` Stück je Tag.
     *
     * @var array{auto: bool, windowStart: string, windowEnd: string, perDay: int, skipWeekends: bool}
     */
    private array $improve = ['auto' => false, 'windowStart' => '07:00', 'windowEnd' => '16:00', 'perDay' => 3, 'skipWeekends' => true];

    /**
     * Pausenschalter der drei Cron-Skripte aus der [cron]-Sektion der
     * Mount-Konfiguration (pro Webseite). Ist ein Schalter an, tut das
     * zugehörige CLI-Skript beim Start nichts — so lässt sich ein Cron-Job
     * aussetzen, ohne die Crontab des Hosters zu ändern.
     *
     * @var array{pauseBuild: bool, pauseImprove: bool, pauseHealthcheck: bool}
     */
    private array $cronPause = ['pauseBuild' => false, 'pauseImprove' => false, 'pauseHealthcheck' => false];

    /**
     * Bilder dieser Webseite ([images] der Mount-Konfiguration): Vorgabe-
     * Zielformat im Upload-Dialog (leer = Format beibehalten).
     *
     * @var array{uploadFormat: string}
     */
    private array $images = ['uploadFormat' => ''];

    /**
     * Rubrik „Fragen & Antworten“ dieser Webseite ([questions] der Mount-
     * Konfiguration, Pro): Schalter der Annahme und Abschnitt unter dem
     * Content-Ordner. Die Befehle dazu stehen in {@see ProCommands}.
     *
     * @var array{enabled: bool, section: string}
     */
    private array $questions = ['enabled' => false, 'section' => MountConfig::QUESTIONS_SECTION_DEFAULT];

    /**
     * Shop-Erweiterung (Anbindung an OpensourceERP) aus der [shop]-Sektion der
     * Mount-Konfiguration: Schalter, Freigaben und vom Zugang nur Hash,
     * Kennung und Erzeugungszeit, nie der Schlüssel selbst ({@see ShopKey}).
     * Ohne Mount-Datei (custom.php) bleibt die Erweiterung aus.
     *
     * @var array{enabled: bool, keyHash: ?string, keyHint: ?string, keyCreated: ?string, contentDir: ?string, categoryGroups: ?string, images: ?string, thumbnails: ?string, downloads: ?string, signingKey: ?string}
     */
    private array $shop = ['enabled' => false, 'keyHash' => null, 'keyHint' => null, 'keyCreated' => null,
                           'contentDir' => null, 'categoryGroups' => null, 'images' => null, 'thumbnails' => null,
                           'downloads' => null, 'signingKey' => null, 'configApply' => true];

    /**
     * Automatischer Commit rund um die zeitgesteuerte Veröffentlichung, aus der
     * [git]-Sektion der Mount-Konfiguration (pro Webseite). Ist `autoCommit` an
     * und das Quellverzeichnis ein Repository, committet der Cron nach dem
     * Einspielen fälliger Freigaben mit `commitMessage` (+ Datum) und sichert
     * VOR dem Build offene Änderungen mit `commitMessagePending` (+ Datum).
     *
     * `changelog` steuert getrennt davon das Änderungsprotokoll — die Seite
     * changelog.md im Content-Mount, die bei JEDEM Versionsstand fortgeschrieben
     * wird, nicht nur bei denen des Cron.
     *
     * `changelogPaths` sind ihre Zielpfade im Content-Mount. Mehrere für
     * mehrsprachige Projekte: Dort liegt der Inhalt je Sprache in einem eigenen
     * Verzeichnis, und eine Seite im Wurzelverzeichnis gehörte zu keiner davon.
     *
     * `tagLabel` ist das Wort vor der Versionsnummer im Änderungsprotokoll
     * („Ausgabe 12“). Im Dialog schickt der Client es mit; beim Cron gibt es
     * keinen Client, deshalb steht es in der Mount-Konfiguration.
     *
     * @var array{autoCommit: bool, commitMessage: string, commitMessagePending: string, changelog: bool, changelogPaths: list<string>, tagLabel: string}
     */
    private array $gitAuto = [
        'autoCommit' => false,
        'commitMessage' => MountConfig::GIT_COMMIT_MESSAGE_DEFAULT,
        'commitMessagePending' => MountConfig::GIT_COMMIT_MESSAGE_PENDING_DEFAULT,
        'changelog' => true,
        'changelogPaths' => [MountConfig::GIT_CHANGELOG_PATH_DEFAULT],
        'tagLabel' => MountConfig::GIT_TAG_LABEL_DEFAULT,
    ];

    /**
     * Dasselbe aus der [seo_report]-Sektion der Mount-Konfiguration — nur für
     * DIESE Webseite. Bewusst getrennt gehalten statt beim Laden vermischt: Die
     * Aufrufreihenfolge von Config und mountsFromFile ist nicht festgelegt, und
     * das Konfigurationsformular darf ausschließlich die globale Sektion
     * überschreiben. Zusammengelegt wird erst in {@see auditStore}.
     *
     * @var array{excludePrefixes: list<string>, excludeFiles: list<string>}
     */
    private array $seoReportSite = ['excludePrefixes' => [], 'excludeFiles' => []];

    /**
     * Roher Pro-Lizenzschlüssel dieser WEBSEITE (aus der [license]-Sektion der
     * Mount-Konfiguration) oder null. Schaltet die Pro-Funktionen frei (derzeit
     * Git). Da die Lizenz pro Webseite gilt, steht sie in mounts/<hash>.ini —
     * nicht installationsweit. Lazy zu einer License-Instanz aufgelöst.
     */
    private ?string $licenseKey = null;

    /** Zwischengespeicherte License-Instanz (an die Domain der Anfrage gebunden). */
    private ?License $licenseObj = null;

    /**
     * Pfad der geladenen Mount-Konfiguration (mounts/<hash>.ini bzw. Rückfall
     * mounts.ini). Ziel der Lizenz-Aktivierung. null bei programmatischer
     * Konfiguration (custom.php) — dann ist keine Aktivierung möglich.
     */
    private ?string $mountsPath = null;

    /**
     * Verzeichnis der Hilfe-/Wissensdatenbank (Markdown je Sektion/Sprache).
     * Standard: backend/help (relativ zu backend/core). Frei, nicht Pro.
     */
    private readonly string $helpDir;

    public function __construct(array $options)
    {
        // Hauptkonfiguration (hugocms.ini) ggf. zuerst einlesen — daraus
        // stammen Log-Ziel, Sitzungsverzeichnis und Authentifizierung. Das
        // reine Einlesen hat keine Seiteneffekte; Fehler hier (Datei fehlt /
        // ungültig) werden direkt als JSON beantwortet, da der Logger und die
        // Fehler-Handler noch nicht stehen.
        $authConfig = null;
        $authOptions = [];
        $extraEditable = []; // zusätzliche Editor-Endungen aus [editor]
        $sessionPath = null;
        $this->configPath = isset($options['config']) ? (string) $options['config'] : null;
        if (isset($options['config'])) {
            $cfg = Config::load((string) $options['config']);

            // Sitzungsverzeichnis VOR dem ersten session_start() setzen
            // (dieses erfolgt bei der Auth-Erzeugung weiter unten). Fehlt das
            // Verzeichnis, bleibt es bei PHP-Voreinstellung — mit Hinweis.
            $sessionPath = $cfg['session']['path'];
            if ($sessionPath !== null) {
                if (is_dir($sessionPath)) {
                    session_save_path($sessionPath);
                } else {
                    $this->setupWarnings[] = ['key' => 'SESSION-DIR-MISSING', 'params' => [$sessionPath]];
                }
            }

            // Log nur aus der Datei übernehmen, wenn nicht explizit gesetzt.
            $options['log'] ??= $cfg['log']['file'];
            $options['logLevel'] ??= $cfg['log']['level'] ?? 'error';
            $options['logMaxBytes'] ??= $cfg['log']['maxBytes'] ?? 1_048_576;
            $options['logKeep'] ??= $cfg['log']['keep'] ?? 3;
            $options['hugoBin'] ??= $cfg['hugoBin'];
            $this->hugoClean = $cfg['hugoClean'];
            $this->ai = $cfg['ai'];
            $this->services = $cfg['services'];
            $this->user = $cfg['user'];
            $this->mail = $cfg['mail'];
            $this->seoReport = $cfg['seoReport'];
            $extraEditable = $cfg['editor']['extraEditable'];
            $this->system = $cfg['system'];
            $authConfig = $cfg['auth'];
            // Globale [user]-Einstellungen an den Auth-Treiber durchreichen
            // (z. B. Sitzungsdauer für SingleUser).
            $authOptions = ['sessionLifetime' => $cfg['user']['sessionLifetime']];
        }
        $this->sessionDir = $sessionPath;

        // Logger und Fehler-Handler: danach werden auch Fehler in der Auth-
        // Erzeugung, in mount() und im weiteren Konstruktor erfasst.
        $this->logger = new Logger(
            $options['log'] ?? null,
            $options['logLevel'] ?? 'error',
            (int) ($options['logMaxBytes'] ?? 1_048_576),
            (int) ($options['logKeep'] ?? 3),
        );
        $this->registerErrorHandlers();

        // Fehlt das Log-Verzeichnis, schreibt der Logger ins Server-Log — Hinweis.
        $logFile = $options['log'] ?? null;
        if ($logFile !== null && !is_dir(dirname($logFile))) {
            $this->setupWarnings[] = ['key' => 'LOG-DIR-MISSING', 'params' => [dirname($logFile)]];
        }

        // Authentifizierung: entweder direkt übergeben oder aus der
        // Konfiguration über die AuthFactory erzeugen (driver-abhängig).
        if (!isset($options['auth']) && $authConfig !== null) {
            $factory = new AuthFactory();
            foreach ((array) ($options['authDrivers'] ?? []) as $name => $driverFactory) {
                $factory->register((string) $name, $driverFactory);
            }
            $options['auth'] = $factory->create($authConfig, $this->configPath, $authOptions);
        }

        if (!isset($options['auth']) || !$options['auth'] instanceof AuthInterface) {
            throw new ApiException('ECONFIG', 500, 'AUTH-MISSING');
        }

        $this->auth = $options['auth'];

        // Treiber, deren Entscheidungen an der aufgerufenen Webseite hängen
        // (Mehrbenutzer: Zuordnung und Pro-Schranke), bekommen den Kontext hier.
        // Der Lizenzstatus kommt als Rückruf, weil die Mount-Konfiguration erst
        // nach dem Konstruktor geladen wird (mountsFromFile).
        // Bezugsgröße ist der HOST, nicht der volle SiteKey: Daran hängt schon
        // die Lizenz, und ein Umzug des Endpunkts von /cms-api nach /hugocms-api
        // soll keine Zuordnung entwerten.
        if ($this->auth instanceof SiteAwareInterface) {
            $this->auth->bindSite(
                SiteKey::host($_SERVER),
                fn (): bool => $this->license()->isPro(),
            );
        }

        $this->resolver = new MountResolver();
        $this->extraEditable = $extraEditable;
        $this->editableTypes = $options['editable'] ?? array_values(array_unique([...FileService::DEFAULT_EDITABLE, ...$extraEditable]));
        $this->files = new FileService(
            $this->resolver,
            $this->editableTypes,
            $options['maxEditableBytes'] ?? 5_242_880,
            $options['maxUploadBytes'] ?? 52_428_800,
            // Dateityp-Einschränkung des angemeldeten Kontos — die Entscheidung
            // fällt im Treiber; ohne Anmeldung (Cron) gibt es keine.
            fn (): ?array => $this->auth instanceof FileTypeAwareInterface
                ? $this->auth->allowedFileTypes()
                : null,
        );
        $this->cors = $options['cors'] ?? null;

        // Programmatische Hugo-Konfiguration (custom.php); die [hugo]-Sektion
        // einer später geladenen Mount-Datei hat Vorrang.
        if (isset($options['hugo']) && is_array($options['hugo'])) {
            $this->hugo = $options['hugo'];
            // Abwärtskompatibel: trug die programmatische Konfiguration den
            // Programmpfad noch im Webseiten-Teil, als zentralen bin übernehmen.
            if (!isset($options['hugoBin']) && isset($options['hugo']['bin'])) {
                $options['hugoBin'] = (string) $options['hugo']['bin'];
            }
        }
        $this->hugoBin = isset($options['hugoBin']) ? (string) $options['hugoBin'] : null;

        // Programmatisch gesetzter Lizenzschlüssel (custom.php). Im INI-Betrieb
        // stammt er aus der Mount-Konfiguration (siehe mountsFromFile).
        if (isset($options['licenseKey'])) {
            $this->licenseKey = (string) $options['licenseKey'];
        }

        // Hilfe-Verzeichnis: Option "help" oder Standard backend/help.
        $this->helpDir = isset($options['help'])
            ? (string) $options['help']
            : dirname(__DIR__) . '/help';
    }

    /**
     * Registriert einen Mount. Gibt $this für Verkettung zurück.
     */
    public function mount(string $name, string $path, array $options = []): self
    {
        $this->resolver->add(new Mount(
            name: $name,
            path: $path,
            label: $options['label'] ?? $name,
            permissions: $options['permissions'] ?? null,
            accept: $options['accept'] ?? null,
            readonly: $options['readonly'] ?? false,
        ));

        return $this;
    }

    /**
     * Registriert Mounts aus einer INI-Konfigurationsdatei. Jede [Sektion] ist
     * ein Mount (Sektionsname = ID); relative Pfade gelten relativ zur Datei.
     * Format und Felder siehe MountConfig. Lässt sich mit mount() kombinieren.
     * Gibt $this für Verkettung zurück.
     */
    public function mountsFromFile(string $configPath): self
    {
        $config = MountConfig::load($configPath);
        foreach ($config['mounts'] as $spec) {
            try {
                $this->mount($spec['name'], $spec['path'], $spec['options']);
            } catch (ApiException $e) {
                if ($e->messageKey() !== 'MOUNT-PATH-PROTECTED') {
                    throw $e;
                }
                // Ein Mount, der das backend/ erreicht, wird übersprungen statt
                // die ganze Installation lahmzulegen — der Administrator muss
                // die Mount-Datei von Hand korrigieren können und sieht den
                // Hinweis nach der Anmeldung.
                $this->logger->warning('Mount "' . $spec['name'] . '" übersprungen: enthält das backend/ oder liegt darin.');
                $this->addSetupWarning('MOUNT-PROTECTED-SKIPPED', [$spec['name']]);
            }
        }
        // Pro-Lizenz dieser Webseite und das Ziel künftiger Aktivierungen.
        $this->mountsPath = $configPath;
        if ($config['license'] !== null) {
            $this->licenseKey = $config['license'];
        }
        if ($config['hugo'] !== null) {
            $this->hugo = $config['hugo'];
            // Die Webseite ist auf Veröffentlichen ausgelegt (source gesetzt),
            // aber das zentrale Hugo-Programm fehlt in der hugocms.ini —
            // sichtbar machen, sonst verschwindet der Knopf kommentarlos.
            if ($this->hugoBin === null) {
                $this->addSetupWarning('HUGO-BIN-NOT-CONFIGURED');
            }
        }
        // Gespeicherte PageSpeed-Adresse dieser Webseite (falls schon gesetzt).
        $this->pagespeedUrl = $config['pagespeed'];
        // Gespeicherte Live-Analyse-Adresse dieser Webseite (falls schon gesetzt).
        $this->liveAnalysisUrl = $config['liveAnalysis'];
        // Zugeordnete Search-Console-Property dieser Webseite (falls schon gewählt).
        $this->searchConsoleProperty = $config['searchConsole'];
        // Ausschlüsse des SEO-Berichts NUR für diese Webseite; sie ergänzen die
        // globalen aus der hugocms.ini (siehe auditStore).
        $this->seoReportSite = $config['seoReport'];
        // Automatikmodus des Cron-Verbesserers (Fenster + Tagesmenge).
        $this->improve = $config['improve'];
        // Pausenschalter der drei Cron-Skripte.
        $this->cronPause = $config['cron'];
        // Automatischer Commit nach der Veröffentlichung.
        $this->gitAuto = $config['git'];
        // Zugang der Shop-Anbindung.
        $this->shop = $config['shop'];
        // Vorgabe-Zielformat für hochgeladene Bilder.
        $this->images = $config['images'];
        // Rubrik „Fragen & Antworten“ (Schalter, Abschnitt).
        $this->questions = $config['questions'];
        foreach ($config['warnings'] as $warning) {
            $this->addSetupWarning($warning['key'], $warning['params']);
        }

        return $this;
    }

    /**
     * Fügt einen Einrichtungs-Hinweis hinzu, der über whoami an den Client
     * gemeldet wird (z. B. Rückfall auf die Standard-mounts.ini). Für Hinweise
     * aus der Boot-Schicht, die nicht im Konstruktor entstehen.
     */
    public function addSetupWarning(string $key, array $params = []): self
    {
        $this->setupWarnings[] = ['key' => $key, 'params' => array_values($params)];

        return $this;
    }

    /**
     * Schreibt eine Warnung ins Log — etwa den ausführlichen Kontext zu einem
     * an den Client gemeldeten Kurzhinweis. Für Meldungen aus der Boot-Schicht.
     */
    public function logWarning(string $message): self
    {
        $this->logger->warning($message);

        return $this;
    }

    /**
     * Schreibt eine Meldung auf Stufe „debug" ins Log — für erwartbare,
     * betrieblich unkritische Vorgänge (z. B. Rückfall auf die Standard-
     * mounts.ini), die pro Request anfallen und das Log sonst zumüllen.
     */
    public function logDebug(string $message): self
    {
        $this->logger->debug($message);

        return $this;
    }

    /**
     * Liest die Anfrage, führt den Befehl aus und gibt JSON zurück.
     */
    public function run(): void
    {
        $this->applyCors();

        try {
            $request = $this->parseRequest();
            $cmd = (string) ($request['cmd'] ?? '');

            $data = match ($cmd) {
                'whoami' => $this->cmdWhoami(),
                'login' => $this->cmdLogin($request),
                'logout' => $this->cmdLogout(),
                'mounts' => $this->cmdMounts(),
                'list' => $this->cmdList($request),
                'read' => $this->cmdRead($request),
                'write' => $this->cmdWrite($request),
                'mkdir' => $this->cmdMkdir($request),
                'newfile' => $this->cmdNewFile($request),
                'rename' => $this->cmdRename($request),
                'delete' => $this->cmdDelete($request),
                'copy' => $this->cmdCopy($request),
                'move' => $this->cmdMove($request),
                'upload' => $this->cmdUpload($request),
                'writeimage' => $this->cmdWriteImage($request),
                'convertimage' => $this->cmdConvertImage($request),
                'download' => $this->cmdDownload($request),
                'raw' => $this->cmdRaw($request),
                'thumb' => $this->cmdThumb($request),
                'search' => $this->cmdSearch($request),
                'draftsearch' => $this->cmdDraftSearch($request),
                'linkscan' => $this->cmdLinkScan($request),
                'trashlist' => $this->cmdTrashList(),
                'restore' => $this->cmdRestore($request),
                'emptytrash' => $this->cmdEmptyTrash($request),
                'build' => $this->cmdBuild(),
                'buildcancel' => $this->cmdBuildCancel(),
                'previewbuild' => $this->cmdPreviewBuild($request),
                'preview' => $this->cmdPreview($request),
                'assistant' => $this->cmdAssistant($request),
                'assistantping' => $this->cmdAssistantPing(),
                'assistantimprove' => $this->cmdAssistantImprove($request),
                'assistantfix' => $this->cmdAssistantFix($request),
                'assistantfixmany' => $this->cmdAssistantFixMany($request),
                'assistantsearch' => $this->cmdAssistantSearch($request),
                'speech' => $this->cmdSpeech($request),
                'serviceverify' => $this->cmdServiceVerify($request),
                'pagespeed' => $this->cmdPageSpeed($request),
                'pagespeedlatest' => $this->cmdPageSpeedLatest(),
                'liveanalyze' => $this->cmdLiveAnalyze($request),
                'liveanalyzestatus' => $this->cmdLiveAnalyzeStatus($request),
                'liveanalyzecancel' => $this->cmdLiveAnalyzeCancel($request),
                'liveanalyzelatest' => $this->cmdLiveAnalyzeLatest(),
                'liveanalyzehistory' => $this->cmdLiveAnalyzeHistory($request),
                'liveanalyzeexport' => $this->cmdLiveAnalyzeExport($request),
                'gscsites' => $this->cmdGscSites(),
                'gscproperty' => $this->cmdGscProperty($request),
                'gscperformance' => $this->cmdGscPerformance($request),
                'gscinspect' => $this->cmdGscInspect($request),
                'gscsitemaps' => $this->cmdGscSitemaps(),
                'gscopportunities' => $this->cmdGscOpportunities($request),
                'gscpage' => $this->cmdGscPage($request),
                'gscpagemap' => $this->cmdGscPageMap(),
                'gscindex' => $this->cmdGscIndex(),
                'gscindexcheck' => $this->cmdGscIndexCheck($request),
                'gsctaskqueue' => $this->cmdGscTaskQueue($request),
                'config' => $this->cmdConfig(),
                'reconfigure' => $this->cmdReconfigure($request),
                'mountadmin' => $this->cmdMountAdmin(),
                'mountadd' => $this->cmdMountAdd($request),
                'mountupdate' => $this->cmdMountUpdate($request),
                'mountdelete' => $this->cmdMountDelete($request),
                'browsedirs' => $this->cmdBrowseDirs($request),
                'aimodels' => $this->cmdAiModels(),
                'projectconfig' => $this->cmdProjectConfig(),
                'projectreconfigure' => $this->cmdProjectReconfigure($request),
                'improveauto' => $this->cmdImproveAuto($request),
                'setuserprefs' => $this->cmdSetUserPrefs($request),
                'users' => $this->cmdUsers(),
                'usercreate' => $this->cmdUserCreate($request),
                'userupdate' => $this->cmdUserUpdate($request),
                'userpassword' => $this->cmdUserPassword($request),
                'userdelete' => $this->cmdUserDelete($request),
                'account' => $this->cmdAccount($request),
                'license' => $this->cmdLicense(),
                'activate' => $this->cmdActivate($request),
                'status' => $this->cmdStatus(),
                'statuscheck' => $this->cmdStatusCheck(),
                'statuslog' => $this->cmdStatusLog($request),
                'statuslogrotate' => $this->cmdStatusLogRotate(),
                'systemupdatecheck' => $this->cmdSystemUpdateCheck(),
                'systemupdate' => $this->cmdSystemUpdate($request),
                'help' => $this->cmdHelp($request),
                'gitstatus' => $this->cmdGitStatus(),
                'gitlog' => $this->cmdGitLog($request),
                'gitdiff' => $this->cmdGitDiff($request),
                'gitcommit' => $this->cmdGitCommit($request),
                'gitchangelog' => $this->cmdGitChangelog($request),
                'gitpush' => $this->cmdGitPush(),
                'gitreset' => $this->cmdGitReset($request),
                'gitrestorepreview' => $this->cmdGitRestorePreview($request),
                'gitrestore' => $this->cmdGitRestore($request),
                'gitrestorefile' => $this->cmdGitRestoreFile($request),
                'audit' => $this->cmdAudit(),
                'auditlist' => $this->cmdAuditList(),
                'auditget' => $this->cmdAuditGet($request),
                'auditdelete' => $this->cmdAuditDelete($request),
                'auditdeleteothers' => $this->cmdAuditDeleteOthers(),
                'auditignore' => $this->cmdAuditIgnore($request),
                'auditcontent' => $this->cmdAuditContent($request),
                'auditcontentlist' => $this->cmdAuditContentList(),
                'auditcontentget' => $this->cmdAuditContentGet($request),
                'auditcontentreport' => $this->cmdAuditContentReport($request),
                'auditcontentrequeue' => $this->cmdAuditContentRequeue($request),
                'auditcontentqueue' => $this->cmdAuditContentQueue($request),
                'auditcontentupdate' => $this->cmdAuditContentUpdate($request),
                'auditcontentdelete' => $this->cmdAuditContentDelete($request),
                'reviewsave' => $this->cmdReviewSave($request),
                'reviewlist' => $this->cmdReviewList(),
                'reviewget' => $this->cmdReviewGet($request),
                'reviewapprove' => $this->cmdReviewApprove($request),
                'reviewdiscard' => $this->cmdReviewDiscard($request),
                // Rubrik „Fragen & Antworten“ (Pro): questiontoken und
                // questionsubmit ruft das Formular der Webseite OHNE Anmeldung
                // auf, die übrigen ein angemeldeter Benutzer.
                'questiontoken' => $this->cmdQuestionToken(),
                'questionsubmit' => $this->cmdQuestionSubmit($request),
                'questionlist' => $this->cmdQuestionList(),
                'questionapprove' => $this->cmdQuestionApprove($request),
                'questiondiscard' => $this->cmdQuestionDiscard($request),
                'questionsetup' => $this->cmdQuestionSetup($request),
                'questionsettings' => $this->cmdQuestionSettings($request),
                // Shop-Erweiterung: shopbuild bis shopcommit ruft
                // OpensourceERP mit Schlüssel auf, die übrigen ein angemeldeter
                // Administrator in den Projekteinstellungen.
                'shopbuild' => $this->cmdShopBuild(),
                'shopbuildstatus' => $this->cmdShopBuildStatus(),
                'shopsiteconfig' => $this->cmdShopSiteConfig(),
                'shopsiteconfigapply' => $this->cmdShopSiteConfigApply($request),
                'shopmanifest' => $this->cmdShopManifest($request),
                'shopupload' => $this->cmdShopUpload($request),
                'shopmediaupload' => $this->cmdShopMediaUpload($request),
                'shopcommit' => $this->cmdShopCommit($request),
                'shopkeycreate' => $this->cmdShopKeyCreate(),
                'shopkeydelete' => $this->cmdShopKeyDelete(),
                'shopsigningkeyset' => $this->cmdShopSigningKeySet($request),
                'shopsigningkeydelete' => $this->cmdShopSigningKeyDelete(),
                'shopsettingsset' => $this->cmdShopSettingsSet($request),
                'shopbrowsedirs' => $this->cmdShopBrowseDirs($request),
                default => throw ApiException::badRequest('UNKNOWN-COMMAND', [$cmd]),
            };

            Response::ok($data);
        } catch (ApiException $e) {
            // Ablehnungen der Besucher-Befehle (Formular der Rubrik „Fragen &
            // Antworten“) nur auf Debug-Stufe: Sie sind der Normalfall bei Spam
            // und würden das Log sonst mit Warnungen fluten.
            $context = ['code' => $e->errorCode(), 'cmd' => $cmd ?? null];
            if (in_array($cmd ?? null, ['questiontoken', 'questionsubmit'], true)) {
                $this->logger->debug($e->getMessage(), $context);
            } else {
                $this->logger->warning($e->getMessage(), $context);
            }
            Response::fromException($e);
        } catch (Throwable $e) {
            $this->logger->exception($e);
            Response::error('EINTERNAL', null, 500);
        }
    }

    /**
     * Fängt Fehler ab, die AUSSERHALB von run() entstehen — vor allem
     * Konfigurationsfehler in mount() (etwa ein nicht existierender Pfad) und
     * fatale PHP-Fehler. Ohne diese Handler endeten solche Fälle als nackter
     * HTTP 500 ohne jede Spur; jetzt stehen sie im Log und kommen als
     * sauberes JSON beim Client an.
     */
    private function registerErrorHandlers(): void
    {
        set_exception_handler(function (Throwable $e): void {
            if ($e instanceof ApiException) {
                $this->logger->error('Unbehandelt: ' . $e->getMessage(), [
                    'code' => $e->errorCode(),
                    'at' => $e->getFile() . ':' . $e->getLine(),
                ]);
                Response::fromException($e);
            }
            $this->logger->exception($e);
            Response::error('EINTERNAL', null, 500);
        });

        // Warnungen/Notices protokollieren, aber PHP normal weiterarbeiten lassen.
        set_error_handler(function (int $no, string $message, string $file, int $line): bool {
            if (!(error_reporting() & $no)) {
                return false; // mit @ unterdrückt
            }
            $this->logger->warning($message, ['at' => $file . ':' . $line]);
            return false;
        });

        // Fatale Fehler (z. B. fehlende Erweiterung) beim Shutdown festhalten.
        register_shutdown_function(function (): void {
            $err = error_get_last();
            if ($err !== null && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
                $this->logger->error('Fataler Fehler: ' . $err['message'], ['at' => $err['file'] . ':' . $err['line']]);
                if (!headers_sent()) {
                    Response::error('EFATAL', null, 500);
                }
            }
        });
    }

    /**
     * Protokolliert eine Ausnahme im Anwendungslog (immer auf Stufe „error",
     * also unabhängig von der konfigurierten Log-Stufe sichtbar). Gedacht für
     * CLI-Einstiegspunkte (Cron), die Ausnahmen selbst abfangen und dadurch den
     * globalen set_exception_handler NICHT auslösen — ohne diesen Aufruf stünde
     * der Fehler nur auf STDERR (Cron-Mail), nicht in hugocms.log.
     */
    public function logException(Throwable $e): void
    {
        if ($e instanceof ApiException) {
            $this->logger->error('Cron abgebrochen: ' . $e->getMessage(), [
                'code' => $e->errorCode(),
                'at' => $e->getFile() . ':' . $e->getLine(),
            ]);
            return;
        }
        $this->logger->exception($e);
    }

    // --- Befehle -----------------------------------------------------------

    private function cmdWhoami(): array
    {
        // Kritische Rechte VOR dem Login melden: Ist das Sitzungsverzeichnis
        // nicht les-/beschreibbar, kann PHP die Anmelde-Session nicht
        // speichern. Der Login scheint zu klappen, die Folgeanfrage hat aber
        // keine Session mehr und endet mit einem irreführenden 401. Hier wird
        // stattdessen die wahre Ursache gemeldet.
        if ($this->sessionDir !== null && is_dir($this->sessionDir)
            && (!is_readable($this->sessionDir) || !is_writable($this->sessionDir))) {
            throw new ApiException('ESESSION', 500, null, [$this->sessionDir]);
        }

        // Die Hugo-baseURL einmal ermitteln (liest die Projekt-Konfiguration von
        // der Platte) und für beide Felder unten nutzen.
        $baseUrl = $this->hugo !== null
            ? AuditService::detectBaseUrl((string) $this->hugo['source'])
            : null;

        return [
            'authenticated' => $this->auth->isAuthenticated(),
            'user' => $this->auth->currentUser(),
            'warnings' => $this->setupWarnings,
            // CSRF-Token für alle Schreibbefehle (Header X-CSRF-Token).
            'csrf' => $this->csrfToken(),
            // Ist ein Hugo-Aufruf möglich? Nötig sind das zentrale Programm
            // (hugocms.ini) UND der Webseiten-Teil (source) der Mount-Konfig.
            'buildable' => $this->hugo !== null && $this->hugoBin !== null,
            // Endungen für die Auswahl beim Anlegen einer neuen Datei.
            'editableTypes' => $this->userEditableTypes(),
            // Zielformate, in die GD dieses Servers Bilder umwandeln kann
            // (Upload-Dialog und „Umwandeln“); leer = Funktion ausgeblendet.
            'imageFormats' => FileService::imageFormats(),
            // Vorgabe des Upload-Dialogs ([images] upload_format dieser
            // Webseite); der Client prüft sie gegen imageFormats.
            'imageUploadFormat' => $this->images['uploadFormat'],
            // Grenzen eines Uploads (php.ini und eigene); der Client teilt
            // viele Dateien danach auf mehrere Anfragen auf.
            'uploadLimits' => $this->files->uploadLimits(),
            // Lässt sich die Konfiguration im laufenden Betrieb EINSEHEN? Das
            // setzt nur voraus, dass der Connector aus einer hugocms.ini
            // aufgebaut wurde. Ob das Konto auch SPEICHERN darf, sagt
            // `manageConfig` — der Dialog sperrt seine Felder danach.
            'reconfigurable' => $this->configPath !== null,
            // Die Einstellungen DIESER Webseite (SEO-Ausschlüsse, Verbesserer,
            // Cron-Pausen, Auto-Commit, Analyse-Adressen) stehen JEDEM
            // angemeldeten Konto offen — sie gehören zur redaktionellen Arbeit
            // an der Webseite, nicht zur Verwaltung der Installation.
            // Voraussetzung ist nur, dass die Mounts aus einer Datei stammen
            // (bei programmatischer Konfiguration über custom.php gibt es keine
            // Datei zum Schreiben).
            'projectConfigurable' => $this->mountsPath !== null,
            // KI-Assistent: aktiv, wenn ein API-Schlüssel konfiguriert ist.
            'ai' => [
                'enabled' => $this->ai['apiKey'] !== null,
                'model' => $this->ai['model'],
                'writeMode' => $this->ai['writeMode'],
                // Auswahlliste des Assistenten-Panels. Leer = der Client nutzt
                // seine eigene Liste (siehe util/aiModels.js).
                'models' => $this->ai['models'],
            ],
            // Einstellungen aus [user]: die des angemeldeten Kontos, sonst die
            // globalen Vorgaben. Der Client merkt darin selbst nach, was der
            // Benutzer mit der Maus einstellt (Befehl setuserprefs).
            'ui' => $this->uiState(),
            // Kontenverwaltung: nur beim Mehrbenutzer-Treiber und nur für
            // Administratoren. Der Client blendet den Menüpunkt danach ein.
            'manageUsers' => $this->auth instanceof UserAdminInterface
                && $this->auth->can('users.manage'),
            // Darf dieses Konto konfigurieren? Bewusst getrennt von
            // `reconfigurable`, das zusätzlich eine schreibbare hugocms.ini
            // verlangt: Der Konfigurationsdialog sperrt darüber seine Felder,
            // auch wenn er auf anderem Weg geöffnet wird.
            'manageConfig' => $this->auth->can('config.manage'),
            // Pro-Edition (Git u. Ä.). 'configured' meldet einen hinterlegten,
            // ggf. ungültigen Schlüssel (falsche Domain) — für einen Hinweis im
            // Client. Der Schlüssel selbst wird nie zurückgegeben.
            'license' => $this->license()->info(),
            // Lässt sich eine Lizenz aktivieren? Nur, wenn eine Mount-Datei
            // geladen wurde (mounts/<hash>.ini bzw. mounts.ini) — dorthin wird
            // geschrieben. Bei custom.php (programmatisch) nicht möglich, und
            // nur für Konten, die konfigurieren dürfen.
            'licensable' => $this->mountsPath !== null && $this->auth->can('config.manage'),
            // Git ist nur nutzbar, wenn die Webseite ein Hugo-Projekt hat
            // (dort liegt das Repository) UND eine gültige Pro-Lizenz vorliegt.
            'git' => $this->hugo !== null && $this->license()->isPro(),
            // Das SEO-Audit hat dieselbe Voraussetzung wie Git: Pro-Lizenz und
            // ein konfiguriertes Hugo-Projekt (für public/ und content/).
            'audit' => $this->hugo !== null && $this->license()->isPro(),
            // Die LLM-Content-Prüfung braucht zusätzlich einen konfigurierten
            // KI-Schlüssel ([ai] api_key).
            'auditContent' => $this->hugo !== null && $this->license()->isPro() && $this->ai['apiKey'] !== null,
            // Spracheingabe (Pro): der seo-success-Dienst muss konfiguriert sein
            // ([services] service_key/service_url, Rückfall speech_*) UND eine
            // gültige Pro-Lizenz vorliegen. Unabhängig vom Hugo-Projekt.
            'speech' => $this->license()->isPro()
                && $this->services['serviceKey'] !== null
                && $this->services['serviceUrl'] !== null,
            // PageSpeed-Check (Pro): dieselbe Voraussetzung wie das SEO-Audit —
            // Pro-Lizenz und ein Hugo-Projekt (für die baseURL-Vorbelegung). Die
            // zu messende Adresse wird IM Panel eingegeben und dort gespeichert,
            // ist also KEIN Freischalt-Merkmal (das Panel ist immer sichtbar).
            'pagespeed' => $this->hugo !== null && $this->license()->isPro(),
            // Gespeicherte bzw. aus der Hugo-baseURL erkannte Live-Adresse für die
            // Vorbelegung des PageSpeed-Eingabefeldes.
            'pagespeedUrl' => $this->pagespeedUrl ?? '',
            'pagespeedUrlDetected' => $baseUrl ?? '',
            // Live-Analyse (Pro): braucht — anders als PageSpeed — zusätzlich den
            // konfigurierten seo-success-Dienst (ein Schlüssel für Sprache und
            // Analyse). Unabhängig vom PageSpeed-Reiter; der Benutzer wählt.
            'liveAnalysis' => $this->hugo !== null && $this->license()->isPro()
                && $this->services['serviceKey'] !== null
                && $this->services['serviceUrl'] !== null,
            // Gespeicherte Live-Analyse-Adresse dieser Webseite (eigene Sektion).
            'liveAnalysisUrl' => $this->liveAnalysisUrl ?? '',
            // Search Console (Pro): Pro-Lizenz, Hugo-Projekt und ein global
            // hinterlegtes Google-Dienstkonto. Die Property ist — wie die
            // PageSpeed-Adresse — KEIN Freischalt-Merkmal: Sie wird im Panel
            // gewählt (nur Administratoren, siehe cmdGscProperty).
            'searchConsole' => $this->hugo !== null && $this->license()->isPro()
                && $this->services['gscClientEmail'] !== null,
            'searchConsoleProperty' => $this->searchConsoleProperty ?? '',
            // Aus der Hugo-baseURL erkannte Adresse — gemeinsame Vorbelegung für
            // PageSpeed UND Live-Analyse (Eigenschaft der Webseite, nicht der Prüfung).
            'siteUrlDetected' => $baseUrl ?? '',
            // Der Rechnername der baseURL (z. B. dev.opensourceerp.dev) benennt
            // die Webseite im Browser-Tab. Leer, wenn das Projekt keine baseURL
            // führt — der Client bleibt dann beim allgemeinen Titel.
            'siteHost' => $baseUrl !== null ? (parse_url($baseUrl, PHP_URL_HOST) ?: '') : '',
            // Gestaffelte Veröffentlichung: Entwürfe zur Freigabe setzen
            // Hugos draft/publishDate voraus, also ein konfiguriertes Hugo-
            // Projekt. Keine Pro-Bindung — der Entwurf-Modus ist eine allgemeine
            // Sicherheitsfunktion (auch der Editor-Button nutzt ihn).
            'review' => $this->hugo !== null,
            // Hyperlink-Suche: durchsucht den Content- und den gebauten Ordner
            // dieser Webseite, setzt also ein Hugo-Projekt voraus. Ein Hugo-
            // Programm braucht sie nicht (sie baut nichts), daher nicht an
            // `buildable` gebunden. Keine Pro-Bindung — sie läuft rein lokal.
            'linkScan' => $this->hugo !== null,
            // Shop-Erweiterung (Anbindung an OpensourceERP) eingeschaltet? Kein
            // Pro-Merkmal; ohne Hugo-Projekt gibt es nichts zu beliefern.
            'shop' => $this->hugo !== null && $this->shop['enabled'],
            // Rubrik „Fragen & Antworten“ (Pro): nimmt das Formular der
            // Webseite Beiträge an? Der Client holt nur dann die Zahl der
            // wartenden Beiträge für das Abzeichen in der Werkzeugleiste.
            'questions' => $this->hugo !== null && $this->license()->isPro() && $this->questions['enabled'],
            // Automatikmodus des Cron-Verbesserers dieser Webseite. Der Client
            // zeigt ihn als Schalter in der Liste „zu verbessern“ und in den
            // Projekteinstellungen. `effectivePerDay` ist die Menge, die im
            // gewählten Fenster tatsächlich Platz hat — sie kann kleiner sein
            // als der eingestellte Wert, und die Oberfläche soll die wahre Zahl
            // nennen, nicht die gewünschte.
            'improve' => $this->improve + ['effectivePerDay' => $this->improveSlotPlan()['perDay']],
            // Pausenzustand der drei Cron-Skripte. Die Views (Freigabe-
            // Warteschlange, „zu verbessern“) zeigen daraus einen Hinweis, wenn
            // die zuständige Aufgabe ausgesetzt ist.
            'cronPause' => $this->cronPause,
            // Warum eine Funktion (noch) nicht nutzbar ist. Die Flags oben sagen
            // nur ob — für den Pro-Hinweis muss der Client aber wissen, ob die
            // Lizenz fehlt oder eine andere Voraussetzung. Siehe featureMatrix().
            'features' => $this->featureMatrix(),
        ];
    }

    /**
     * Zustand jeder gesperrten Funktion: nutzbar ja/nein und, falls nein, WAS
     * fehlt. `blockers` listet alle offenen Voraussetzungen (nicht nur die
     * erste), damit der Client ehrlich anzeigen kann, was eine Aktivierung der
     * Pro-Lizenz allein noch nicht löst.
     *
     * Werte in `blockers`: 'pro' (keine gültige Lizenz für diese Domain),
     * 'project' (kein Hugo-Projekt konfiguriert), 'aiKey' (kein [ai] api_key),
     * 'service' (Dienst für Live-Analyse/Spracheingabe nicht konfiguriert),
     * 'gsc' (kein Google-Dienstkonto für die Search Console hinterlegt).
     *
     * @return array<string, array{available: bool, blockers: list<string>}>
     */
    private function featureMatrix(): array
    {
        $pro = $this->license()->isPro();
        $project = $this->hugo !== null;
        $aiKey = $this->ai['apiKey'] !== null;
        $service = $this->services['serviceKey'] !== null && $this->services['serviceUrl'] !== null;

        // Voraussetzungen je Funktion, in der Reihenfolge, in der sie dem
        // Benutzer genannt werden — die Lizenz zuerst, denn sie ist der Grund,
        // aus dem die Funktion überhaupt beworben wird.
        $needs = [
            'git' => ['pro' => $pro, 'project' => $project],
            'audit' => ['pro' => $pro, 'project' => $project],
            'auditContent' => ['pro' => $pro, 'project' => $project, 'aiKey' => $aiKey],
            'pagespeed' => ['pro' => $pro, 'project' => $project],
            'liveAnalysis' => ['pro' => $pro, 'project' => $project, 'service' => $service],
            'searchConsole' => ['pro' => $pro, 'project' => $project, 'gsc' => $this->services['gscClientEmail'] !== null],
            'speech' => ['pro' => $pro, 'service' => $service],
            'questions' => ['pro' => $pro, 'project' => $project],
        ];

        $out = [];
        foreach ($needs as $feature => $conditions) {
            $blockers = array_keys(array_filter($conditions, static fn (bool $met): bool => !$met));
            $out[$feature] = ['available' => $blockers === [], 'blockers' => array_values($blockers)];
        }

        return $out;
    }

    private function cmdLogin(array $request): array
    {
        // Login ohne CSRF-Prüfung (siehe requireMethod): Vor der Anmeldung hat
        // der Client kein sitzungsgebundenes Token. Geschützt ist der Login
        // durch Benutzername + Passwort. Das frische Token der angemeldeten
        // Sitzung wird zurückgegeben, damit nachfolgende Schreibbefehle sofort
        // ein gültiges Token besitzen — auch nach einem Sitzungsablauf.
        $this->requireMethod('POST', false);
        $ok = $this->auth->attemptLogin(
            (string) ($request['username'] ?? ''),
            (string) ($request['password'] ?? ''),
        );
        if (!$ok) {
            throw ApiException::unauthorized('LOGIN-FAILED');
        }

        // Der Client holt nach dem Login KEIN whoami nach — die erste Anfrage
        // danach kann noch das alte Sitzungs-Cookie tragen und käme als „nicht
        // angemeldet" zurück. Deshalb liefert der Login denselben vollständigen
        // Zustand: Alles, was vom angemeldeten Konto abhängt (Einstellungen,
        // Verwaltungsrechte, welche Dialoge offenstehen), ist damit auf einen
        // Schlag richtig. Einzelne Felder hier nachzupflegen ginge schief,
        // sobald whoami um eines erweitert wird.
        $this->userPrefs = null;

        return $this->cmdWhoami();
    }

    private function cmdLogout(): array
    {
        $this->requireMethod('POST');
        $this->auth->logout();

        return ['authenticated' => false];
    }

    private function cmdMounts(): array
    {
        $this->requireAuth();

        $mounts = [];
        foreach ($this->resolver->all() as $mount) {
            $mounts[] = [
                ...$mount->describe(),
                'id' => $this->resolver->encodeId($mount->name(), ''),
            ];
        }

        return ['mounts' => $mounts];
    }

    private function cmdList(array $request): array
    {
        $this->requireAuth();
        $target = $this->resolver->resolve($this->requireParam($request, 'target'));
        $this->requirePermission($target['mount'], 'read');

        $cwd = $this->files->entryInfo($target['mount'], $target['rel'], $target['abs']);
        // Lesbarer Pfad (mount/rel) — als Kontext für den KI-Assistenten.
        $cwd['path'] = $target['rel'] === ''
            ? $target['mount']->name()
            : $target['mount']->name() . '/' . $target['rel'];
        // Liegt das angezeigte Verzeichnis im Hugo-Content-Ordner? Nur dort
        // bietet der Dateimanager die Seitenvorschau an — alles andere ergibt
        // keine eigene Seite.
        $cwd['contentDir'] = $this->isHugoContentPath($target['abs']);

        return [
            'cwd' => $cwd,
            'entries' => $this->files->listDir($target['mount'], $target['rel'], $target['abs'], $this->showHidden()),
        ];
    }

    /**
     * Versteckte Dateien zeigen? Nur wenn das Konto es wünscht (show_hidden)
     * UND darf (AuthInterface::HIDDEN_FILES). Nimmt ein Administrator die
     * Freigabe zurück, gilt ein gespeichertes show_hidden = true nicht mehr.
     */
    private function showHidden(): bool
    {
        return $this->userPrefs()['showHidden'] && $this->auth->can(AuthInterface::HIDDEN_FILES);
    }

    private function cmdRead(array $request): array
    {
        $this->requireAuth();
        $target = $this->resolver->resolve($this->requireParam($request, 'target'));
        $this->requirePermission($target['mount'], 'read');

        $data = $this->files->readText($target['mount'], $target['abs']);
        // Lesbarer Pfad (mount/rel) — der KI-Assistent referenziert Dateien so.
        $data['path'] = $target['rel'] === ''
            ? $target['mount']->name()
            : $target['mount']->name() . '/' . $target['rel'];
        // Liegt die Datei im Hugo-Content-Ordner? Dann ergänzt der Editor beim
        // Öffnen fehlendes Front Matter.
        $data['contentFile'] = $this->isHugoContentPath($target['abs']);

        return $data;
    }

    private function cmdWrite(array $request): array
    {
        $this->requireAuth();
        $this->requireMethod('POST');
        $target = $this->resolver->resolve($this->requireParam($request, 'target'), false);
        $this->requirePermission($target['mount'], 'write');

        $content = $request['content'] ?? null;
        if (!is_string($content)) {
            throw ApiException::badRequest('PARAM-MISSING', ['content']);
        }

        // Optionaler Konfliktschutz: mtime des Standes, den der Client geladen
        // hat. Fehlt der Parameter, wird ohne Prüfung geschrieben.
        $mtime = $request['mtime'] ?? null;
        if ($mtime !== null && !is_int($mtime)) {
            throw ApiException::badRequest('PARAM-INVALID', ['mtime']);
        }

        return $this->files->writeText($target['mount'], $target['rel'], $target['abs'], $content, $mtime);
    }

    private function cmdMkdir(array $request): array
    {
        $this->requireAuth();
        $this->requireMethod('POST');
        $parent = $this->resolver->resolve($this->requireParam($request, 'target'));
        $this->requirePermission($parent['mount'], 'mkdir');

        return $this->files->makeDir(
            $parent['mount'],
            $parent['rel'],
            $parent['abs'],
            $this->requireParam($request, 'name'),
        );
    }

    private function cmdNewFile(array $request): array
    {
        $this->requireAuth();
        $this->requireMethod('POST');
        $parent = $this->resolver->resolve($this->requireParam($request, 'target'));
        $this->requirePermission($parent['mount'], 'write');

        $info = $this->files->makeFile(
            $parent['mount'],
            $parent['rel'],
            $parent['abs'],
            $this->requireParam($request, 'name'),
        );
        // Entsteht die Datei im Hugo-Content-Ordner? Dann schreibt der Client
        // ihr das Front-Matter-Template (der Zielordner entscheidet).
        $info['contentFile'] = $this->isHugoContentPath($parent['abs']);

        return $info;
    }

    private function cmdRename(array $request): array
    {
        $this->requireAuth();
        $this->requireMethod('POST');
        $target = $this->resolver->resolve($this->requireParam($request, 'target'));
        $this->requirePermission($target['mount'], 'rename');

        return $this->files->rename(
            $target['mount'],
            $target['rel'],
            $target['abs'],
            $this->requireParam($request, 'name'),
        );
    }

    private function cmdDelete(array $request): array
    {
        $this->requireAuth();
        $this->requireMethod('POST');

        $count = 0;
        foreach ($this->requireIdList($request, 'targets') as $id) {
            $target = $this->resolver->resolve($id);
            $this->requirePermission($target['mount'], 'delete');
            $this->files->trash($target['mount'], $target['rel'], $target['abs']);
            $count++;
        }

        return ['deleted' => $count];
    }

    private function cmdCopy(array $request): array
    {
        return $this->transfer($request, 'copy');
    }

    private function cmdMove(array $request): array
    {
        return $this->transfer($request, 'move');
    }

    /** Gemeinsamer Kern von copy und move (Zielordner + Quellenliste). */
    private function transfer(array $request, string $op): array
    {
        $this->requireAuth();
        $this->requireMethod('POST');

        $dest = $this->resolver->resolve($this->requireParam($request, 'dest'));
        if (!is_dir($dest['abs'])) {
            throw ApiException::denied('DEST-NOT-DIRECTORY');
        }
        $this->requirePermission($dest['mount'], $op);

        $entries = [];
        foreach ($this->requireIdList($request, 'sources') as $id) {
            $src = $this->resolver->resolve($id);
            // Über Mounts hinweg nicht erlaubt (eigene Wurzeln/Rechte).
            if ($src['mount']->name() !== $dest['mount']->name()) {
                throw ApiException::badRequest('CROSS-MOUNT-NOT-ALLOWED');
            }
            $this->requirePermission($src['mount'], $op);

            $entries[] = $op === 'copy'
                ? $this->files->copy($dest['mount'], $src['abs'], $dest['rel'], $dest['abs'])
                : $this->files->move($dest['mount'], $src['rel'], $src['abs'], $dest['rel'], $dest['abs']);
        }

        return ['count' => count($entries), 'entries' => $entries];
    }

    // --- Stufe 3: Upload und Auslieferung -----------------------------------

    /**
     * Nimmt multipart-Uploads entgegen (Feld files[], Ziel = Verzeichnis-ID).
     * Optional `format` (webp, jpg, png, avif): Rasterbilder werden beim
     * Ablegen in dieses Format umgewandelt (siehe FileService::storeUpload).
     */
    private function cmdUpload(array $request): array
    {
        $this->requireAuth();
        $this->requireMethod('POST');
        $target = $this->resolver->resolve($this->requireParam($request, 'target'));
        $this->requirePermission($target['mount'], 'upload');
        if (!is_dir($target['abs'])) {
            throw ApiException::badRequest('NOT-A-DIRECTORY');
        }
        $format = (string) ($request['format'] ?? '');

        $entries = [];
        foreach ($this->uploadedFiles() as $file) {
            $entries[] = $this->files->storeUpload($target['mount'], $target['rel'], $target['abs'], $file, $format);
        }

        return ['count' => count($entries), 'entries' => $entries];
    }

    /**
     * Legt neben einem Rasterbild eine Fassung in einem anderen Format an
     * (GD; `format` = webp, jpg, png, avif). Das Original bleibt bestehen,
     * deshalb genügt — wie bei der Kopie aus dem Bild-Editor — das Recht `write`.
     */
    private function cmdConvertImage(array $request): array
    {
        $this->requireAuth();
        $this->requireMethod('POST');
        $target = $this->resolver->resolve($this->requireParam($request, 'target'));
        $this->requirePermission($target['mount'], 'write');

        return $this->files->convertImage(
            $target['mount'],
            $target['rel'],
            $target['abs'],
            (string) ($request['format'] ?? ''),
        );
    }

    /**
     * Speichert ein im Bild-Editor bearbeitetes Rasterbild zurück. Nimmt die
     * Bilddaten als base64 (optional mit data-URL-Präfix) entgegen; $mode
     * entscheidet über Überschreiben der Quelldatei oder Anlegen einer Kopie.
     */
    private function cmdWriteImage(array $request): array
    {
        $this->requireAuth();
        $this->requireMethod('POST');
        $target = $this->resolver->resolve($this->requireParam($request, 'target'));
        $this->requirePermission($target['mount'], 'write');

        $data = $request['data'] ?? null;
        if (!is_string($data) || $data === '') {
            throw ApiException::badRequest('PARAM-MISSING', ['data']);
        }
        // data-URL-Präfix (data:image/png;base64,…) abtrennen, falls vorhanden.
        if (str_starts_with($data, 'data:') && ($comma = strpos($data, ',')) !== false) {
            $data = substr($data, $comma + 1);
        }
        $binary = base64_decode($data, true);
        if ($binary === false || $binary === '') {
            throw ApiException::badRequest('PARAM-INVALID', ['data']);
        }

        $mode = (string) ($request['mode'] ?? 'overwrite');
        $copyName = isset($request['name']) ? (string) $request['name'] : null;

        return $this->files->writeImage(
            $target['mount'],
            $target['rel'],
            $target['abs'],
            $binary,
            $mode,
            $copyName,
        );
    }

    /** Liefert eine Datei als Download (attachment) aus. */
    private function cmdDownload(array $request): never
    {
        $abs = $this->resolveReadableFile($request);
        $this->streamFile($abs, $this->files->mimeOf($abs), 'attachment');
    }

    /**
     * Liefert eine Datei inline aus — für den Bildbetrachter. Nur Bilder
     * werden inline gesendet; alles andere als attachment, damit kein im
     * Mount liegendes HTML/JS im Admin-Kontext gerendert wird.
     */
    private function cmdRaw(array $request): never
    {
        $abs = $this->resolveReadableFile($request);
        $mime = $this->files->mimeOf($abs);
        $disposition = str_starts_with($mime, 'image/') ? 'inline' : 'attachment';
        $this->streamFile($abs, $mime, $disposition);
    }

    /**
     * Liefert eine verkleinerte Bildvorschau (GD). Ohne GD, bei SVG oder bei
     * sehr großen Bildern (Dekomprimierungs-Schutz) wird das Original inline
     * ausgeliefert — die Vorschau ist dann nur nicht verkleinert.
     */
    private function cmdThumb(array $request): never
    {
        $abs = $this->resolveReadableFile($request);
        $mime = $this->files->mimeOf($abs);
        if (!str_starts_with($mime, 'image/')) {
            throw ApiException::badRequest('NOT-AN-IMAGE');
        }

        $size = max(16, min(1024, (int) ($request['size'] ?? 256)));
        $info = @getimagesize($abs);
        $tooBig = $info !== false && ((int) $info[0] * (int) $info[1]) > 40_000_000;
        if ($mime === 'image/svg+xml' || !function_exists('imagecreatefromstring') || $tooBig) {
            $this->streamFile($abs, $mime, 'inline');
        }

        $etag = '"' . sha1($abs . filemtime($abs) . filesize($abs) . 't' . $size) . '"';
        $this->maybeNotModified($etag);

        $data = @file_get_contents($abs);
        $src = $data === false ? false : @imagecreatefromstring($data);
        if ($src === false) {
            $this->streamFile($abs, $mime, 'inline'); // unbekanntes Format: Original
        }

        $w = imagesx($src);
        $h = imagesy($src);
        $scale = min(1.0, $size / max($w, $h));
        $tw = max(1, (int) round($w * $scale));
        $th = max(1, (int) round($h * $scale));

        $dst = imagecreatetruecolor($tw, $th);
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 0, 0, 0, 127));
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $tw, $th, $w, $h);

        header('Content-Type: image/png');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, max-age=3600');
        header('ETag: ' . $etag);
        imagepng($dst);
        exit;
    }

    // --- Stufe 4: Suche und Papierkorb ---------------------------------------

    /** Rekursive Namenssuche ab einem Verzeichnis (Teilstring, max. 200 Treffer). */
    private function cmdSearch(array $request): array
    {
        $this->requireAuth();
        $target = $this->resolver->resolve($this->requireParam($request, 'target'));
        $this->requirePermission($target['mount'], 'read');
        if (!is_dir($target['abs'])) {
            throw ApiException::badRequest('NOT-A-DIRECTORY');
        }
        // Zwei Kriterien wie in Nemo: Dateiname (Teilstring oder Muster mit
        // */?) und Text im Inhalt. Mindestens eines muss angegeben sein; ein
        // angegebenes braucht mindestens zwei Zeichen, sonst trifft es fast
        // alles und der Lauf verpufft im Treffer-Limit.
        $q = trim($this->optionalParam($request, 'q'));
        $text = trim($this->optionalParam($request, 'text'));
        if ($q === '' && $text === '') {
            throw ApiException::badRequest('PARAM-MISSING', ['q']);
        }
        if ($q !== '' && mb_strlen($q) < 2) {
            throw ApiException::badRequest('PARAM-INVALID', ['q']);
        }
        if ($text !== '' && mb_strlen($text) < 2) {
            throw ApiException::badRequest('PARAM-INVALID', ['text']);
        }

        $found = $this->files->search($target['mount'], $target['rel'], $target['abs'], $q, $text);

        return ['query' => $q, 'text' => $text, 'entries' => $found['entries'], 'truncated' => $found['truncated']];
    }

    /**
     * Entwurfsfilter: listet ab dem aktuellen Verzeichnis rekursiv alle
     * Content-Dateien mit `draft: true` im Front Matter — also Seiten, die Hugo
     * nicht veröffentlicht.
     *
     * NICHT zu verwechseln mit den Freigabe-Entwürfen der gestaffelten
     * Veröffentlichung ({@see cmdReviewList}): Die liegen im Index-Store und
     * betreffen vorgeschlagene Fassungen, hier geht es um das Front Matter der
     * Datei selbst.
     *
     * Antwortform wie {@see cmdSearch}, damit der Client dieselbe
     * Ergebnisansicht nutzt.
     */
    private function cmdDraftSearch(array $request): array
    {
        $this->requireAuth();
        $target = $this->resolver->resolve($this->requireParam($request, 'target'));
        $this->requirePermission($target['mount'], 'read');
        if (!is_dir($target['abs'])) {
            throw ApiException::badRequest('NOT-A-DIRECTORY');
        }

        // Front Matter jeder Content-Datei lesen — bei großen Bäumen spürbar.
        @set_time_limit(120);

        $results = $this->files->findDrafts($target['mount'], $target['rel'], $target['abs']);

        return ['entries' => $results, 'truncated' => count($results) >= FileService::SEARCH_LIMIT];
    }

    /**
     * Hyperlink-Suche in den Hugo-Quellen (content/) und im gebauten Ergebnis
     * (public/) — ein SEGMENT je Aufruf. Der Client ruft den Befehl mit dem
     * zurückgegebenen `cursor` erneut auf, bis `done` gesetzt ist; so bleibt das
     * Backend zustandslos und kein einzelner Request läuft in ein Zeitlimit.
     *
     * Gefunden wird nicht nur die eingegebene Adresse, sondern auch, was ihr
     * ähnlich sieht — darum geht es: falsch geschriebene Links aufspüren.
     * Jeder Treffer trägt seine Dateimanager-ID, sofern die Datei in einem Mount
     * liegt; Serverpfade verlassen das Backend nie.
     */
    private function cmdLinkScan(array $request): array
    {
        $this->requireAuth();
        if ($this->hugo === null) {
            throw new ApiException('ECONFIG', 409, 'LINKSCAN-NO-PROJECT');
        }
        $q = trim($this->requireParam($request, 'url'));
        if (mb_strlen($q) < 2) {
            throw ApiException::badRequest('PARAM-INVALID', ['url']);
        }
        $cursor = max(0, (int) ($request['cursor'] ?? 0));

        $source = (string) $this->hugo['source'];
        $public = (string) ($this->hugo['destination'] ?? $source . '/public');
        $contentName = AuditService::detectContentDir($source);
        $publicName = self::projectRelativeName($source, $public);

        // Ein Segment ist klein bemessen; das Zeitlimit deckt einen langsamen
        // Datenträger ab, nicht den ganzen Lauf (der verteilt sich auf viele
        // Aufrufe).
        @set_time_limit(60);

        $result = (new LinkScanner(
            $source . '/' . $contentName,
            $contentName,
            $public,
            $publicName,
            new SourceGuesser($source, $contentName),
        ))->scan($q, $cursor);

        // Treffer um die Dateimanager-IDs ergänzen (je Datei einmal aufgelöst):
        // `fileId` für die Fundstelle selbst, `sourceFileId` für die Hugo-Quelle
        // einer gebauten Seite — wie beim SEO-Check, wo ein Fund ebenfalls zur
        // bearbeitbaren Quelle führt statt nur zum Erzeugnis.
        $ids = [];
        foreach ($result['matches'] as &$match) {
            $rel = (string) $match['file'];
            if (!array_key_exists($rel, $ids)) {
                $abs = $match['area'] === 'public'
                    ? $public . '/' . ltrim(substr($rel, strlen($publicName)), '/')
                    : $source . '/' . $rel;
                $ids[$rel] = $this->resolveFileId($abs);
            }
            $match['fileId'] = $ids[$rel];

            $src = $match['sourceFile'] ?? null;
            if (is_string($src) && $src !== '') {
                if (!array_key_exists($src, $ids)) {
                    $ids[$src] = $this->resolveFileId($source . '/' . $src);
                }
                $match['sourceFileId'] = $ids[$src];
            } else {
                $match['sourceFileId'] = null;
            }
        }
        unset($match);

        return ['query' => $q, ...$result];
    }

    /**
     * Name eines Ordners relativ zur Projektwurzel, für die Anzeige im Client.
     * Liegt er außerhalb des Projekts (eigenes destination), bleibt sein
     * Basisname übrig — ein absoluter Serverpfad wird nie ausgegeben.
     */
    private static function projectRelativeName(string $source, string $dir): string
    {
        $sourceReal = realpath($source);
        $dirReal = realpath($dir);
        if ($sourceReal !== false && $dirReal !== false && str_starts_with($dirReal, $sourceReal . '/')) {
            return trim(str_replace('\\', '/', substr($dirReal, strlen($sourceReal))), '/');
        }

        return basename($dir);
    }

    /** Papierkörbe aller Mounts mit Löschrecht (zusammengeführt). */
    private function cmdTrashList(): array
    {
        $this->requireAuth();

        $entries = [];
        foreach ($this->resolver->all() as $mount) {
            if (!$mount->allows('delete') || !$this->auth->can('file.delete')) {
                continue;
            }
            $entries = [...$entries, ...$this->files->listTrash($mount)];
        }
        usort($entries, static fn (array $a, array $b): int => $b['deletedAt'] <=> $a['deletedAt']);

        return ['entries' => $entries];
    }

    /** Stellt Papierkorb-Einträge an ihrem Ursprungsort wieder her. */
    private function cmdRestore(array $request): array
    {
        $this->requireAuth();
        $this->requireMethod('POST');
        $mount = $this->resolver->get($this->requireParam($request, 'mount'));
        // Wiederherstellen schreibt in den Mount.
        $this->requirePermission($mount, 'write');

        $entries = [];
        foreach ($this->requireIdList($request, 'names') as $trashName) {
            $entries[] = $this->files->restoreFromTrash($mount, $trashName);
        }

        return ['count' => count($entries), 'entries' => $entries];
    }

    /** Leert die Papierkörbe (optional nur einen Mount) — endgültig. */
    private function cmdEmptyTrash(array $request): array
    {
        $this->requireAuth();
        $this->requireMethod('POST');

        $mounts = isset($request['mount']) && is_string($request['mount']) && $request['mount'] !== ''
            ? [$this->resolver->get($request['mount'])]
            : array_values($this->resolver->all());

        $count = 0;
        foreach ($mounts as $mount) {
            if (!$mount->allows('delete') || !$this->auth->can('file.delete')) {
                continue;
            }
            $count += $this->files->emptyTrash($mount);
        }

        return ['removed' => $count];
    }

    // --- Hugo-Aufruf (Veröffentlichen) ---------------------------------------

    /**
     * Ruft Hugo für die konfigurierte Webseite auf ([hugo]-Sektion der
     * Mount-Konfiguration bzw. Option "hugo"). Ein fehlgeschlagener Lauf ist
     * KEIN API-Fehler: Die Antwort trägt success=false samt Hugo-Ausgabe,
     * damit der Client sie vollständig anzeigen kann.
     */
    private function cmdBuild(): array
    {
        $this->requireAuth();
        $this->requireMethod('POST');
        if (!$this->auth->can('build')) {
            throw ApiException::denied('OPERATION-NOT-ALLOWED', ['build']);
        }
        // Die Sitzung vor dem langen Lauf freigeben: PHP sperrt sie sonst bis
        // zum Ende der Anfrage, und jede weitere Anfrage desselben Browsers —
        // auch der Abbruch (buildcancel) — wartete so lange. Gelesen wird die
        // Sitzung danach weiter aus dem Speicher, geschrieben nichts mehr.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        return $this->runHugoBuild(true, 'manual');
    }

    /**
     * Bricht den laufenden Hugo-Lauf dieser Webseite ab — gleich, wer ihn
     * gestartet hat (Knopf, Cron, Shop-Anbindung). Die veröffentlichte Webseite
     * bleibt unverändert: Der abgebrochene Lauf verwirft sein
     * Zwischenverzeichnis ({@see StagedBuild}). Ein direkter Lauf ohne
     * Zwischenverzeichnis lässt sich nicht abbrechen, weil er das Ziel halb
     * gebaut zurückließe.
     *
     * Das Ergebnis des Laufs (cancelled=true) erhält, wer ihn gestartet hat;
     * diese Anfrage meldet nur, ob das Signal zugestellt wurde.
     *
     * @return array{cancelled: bool}
     */
    private function cmdBuildCancel(): array
    {
        $this->requireAuth();
        $this->requireMethod('POST');
        if (!$this->auth->can('build')) {
            throw ApiException::denied('OPERATION-NOT-ALLOWED', ['build']);
        }
        if ($this->hugo === null) {
            throw new ApiException('ECONFIG', 500, 'HUGO-NOT-CONFIGURED');
        }
        $cancelled = $this->buildLock()->cancel();
        if ($cancelled) {
            $this->logger->info('Hugo-Lauf auf Anforderung abgebrochen (buildcancel).');
        }

        return ['cancelled' => $cancelled];
    }

    /**
     * Baut die Vorschau EINER Content-Seite und gibt das Token zurück, unter
     * dem sie abrufbar ist ({@see cmdPreview}).
     *
     * Anzeigen lässt sich wahlweise der gespeicherte Stand, ein noch nicht
     * gespeicherter Text aus dem Editor (`content`) oder ein Freigabe-Entwurf
     * (`draftKey`). In allen Fällen bleibt die Datei auf der Platte unberührt —
     * der Text wird dem Projekt beim Bauen nur überlagert.
     *
     * Zwei Schritte, weil der Editor-Text zu groß für eine Adresszeile ist: Der
     * Bau läuft als POST, das Ergebnis holt ein GET in einem eigenen Fenster.
     */
    private function cmdPreviewBuild(array $request): array
    {
        $this->requireAuth();
        $this->requireMethod('POST');
        if ($this->hugo === null) {
            throw new ApiException('ECONFIG', 409, 'PREVIEW-NO-PROJECT');
        }
        if ($this->hugoBin === null) {
            throw new ApiException('ECONFIG', 500, 'HUGO-BIN-NOT-CONFIGURED');
        }

        // Zwei Wege: ein Freigabe-Entwurf (dann liefert er Pfad UND Inhalt —
        // die Datei muss dafür live noch nicht existieren) oder eine Datei aus
        // dem Dateimanager, wahlweise mit ungespeichertem Editor-Text.
        $draftKey = (string) ($request['draftKey'] ?? '');
        if ($draftKey !== '') {
            $draft = $this->reviewStore()->get($draftKey);
            $mount = $this->resolver->get((string) ($draft['mount'] ?? ''));
            $abs = $mount->root() . '/' . (string) ($draft['rel'] ?? '');
            $content = (string) ($draft['proposedContent'] ?? '');
        } else {
            $r = $this->resolver->resolve($this->requireParam($request, 'id'), true);
            // Lesen genügt: Geschrieben wird nichts, auch nicht mit Editor-Text.
            if (!$r['mount']->allows('read')) {
                throw ApiException::denied('OPERATION-NOT-ALLOWED', ['read']);
            }
            $abs = $r['abs'];
            $content = is_string($request['content'] ?? null)
                ? (string) $request['content']
                : (string) $this->files->readText($r['mount'], $abs)['content'];
        }

        $rel = $this->relativeToHugoContent($abs);

        // Sprache nur für das Hinweisband der Vorschau; die Seite selbst baut
        // Hugo in der Sprache des Projekts.
        $locale = strtolower(trim((string) ($request['locale'] ?? 'de')));

        // Drei kurze Hugo-Läufe (Konfiguration, Adressliste, Bau).
        @set_time_limit(120);

        $token = $this->previewService()->build($rel, $content, $locale);

        return [
            'token' => $token,
            // Fertige Adresse für den Client — er kennt den Endpunkt-Pfad
            // ohnehin, aber so bleibt die Zusammensetzung an einer Stelle.
            'url' => '?cmd=preview&token=' . $token,
        ];
    }

    /**
     * Liefert eine gebaute Vorschau als HTML aus — nur an eine angemeldete
     * Sitzung und nur einmal je Token.
     *
     * Die Seite liegt bewusst NICHT im Web-Wurzelverzeichnis, sondern unter
     * backend/var/preview/. Für Suchmaschinen ist sie damit nicht auffindbar;
     * X-Robots-Tag und das eingefügte meta-robots sichern den Fall ab, dass
     * jemand die Adresse weitergibt oder die Datei speichert.
     */
    private function cmdPreview(array $request): never
    {
        $this->requireAuth();
        $this->requireMethod('GET');

        $html = $this->previewService()->fetch((string) ($request['token'] ?? ''));

        header('Content-Type: text/html; charset=utf-8');
        header('X-Robots-Tag: noindex, nofollow, noarchive, nosnippet, noimageindex');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store, max-age=0, private');
        header('Content-Length: ' . (string) strlen($html));
        echo $html;
        exit;
    }

    /**
     * Pfad einer Content-Datei relativ zum Hugo-Content-Ordner
     * ("blog/beitrag.md"). Bewusst ohne realpath auf die Datei selbst: Ein
     * Freigabe-Entwurf kann eine Seite betreffen, die es live noch nicht gibt.
     */
    private function relativeToHugoContent(string $abs): string
    {
        $content = $this->hugoContentDirReal();
        $normalized = preg_replace('#/+#', '/', $abs) ?? $abs;
        if ($content === null || !str_starts_with($normalized, $content . '/')) {
            throw ApiException::badRequest('PREVIEW-NOT-CONTENT');
        }
        $rel = substr($normalized, strlen($content) + 1);
        // Ausbrüche über .. kann es hinter MountResolver nicht geben; die
        // Prüfung kostet nichts und hält den Pfad auch für den Entwurfsweg dicht.
        if ($rel === '' || str_contains($rel, '../')) {
            throw ApiException::badRequest('PREVIEW-NOT-CONTENT');
        }

        return $rel;
    }

    /** Vorschau-Dienst für die konfigurierte Webseite. */
    private function previewService(): PreviewService
    {
        if ($this->hugo === null || $this->hugoBin === null) {
            throw new ApiException('ECONFIG', 409, 'PREVIEW-NO-PROJECT');
        }
        $source = (string) $this->hugo['source'];

        return new PreviewService(
            $this->hugoBin,
            $source,
            __DIR__ . '/../var/preview/' . sha1($source),
            $this->logger,
        );
    }

    /**
     * Räumt abgelaufene Sitzungsdateien weg. Aufgerufen vom Cron; im Web
     * erledigt das der Sitzungsstart selbst (siehe SessionCleaner).
     *
     * Läuft der Cron unter einem anderen Konto als der Webserver, fehlen die
     * Rechte — dann bleibt es folgenlos bei 0. Deshalb ist der Web-Weg der
     * verlässliche und dieser hier die kostenlose Zugabe.
     */
    public function purgeSessions(): int
    {
        if ($this->sessionDir === null || !is_dir($this->sessionDir)) {
            return 0;
        }
        $removed = SessionCleaner::purge($this->sessionDir);
        if ($removed > 0) {
            $this->logger->info(sprintf('Abgelaufene Sitzungsdateien entfernt: %d', $removed));
        }

        return $removed;
    }

    /**
     * CLI-Einstieg (Cron): baut die Webseite ohne Web-Authentifizierung. Zweck
     * ist die zeitgesteuerte Veröffentlichung der gestaffelten Freigabe.
     *
     * Standardmäßig wird NUR gebaut, wenn tatsächlich fällige terminierte
     * Freigaben anfielen — läuft der Cron alle paar Minuten, spart das den
     * Hugo-Lauf, solange nichts zu veröffentlichen ist. Mit $force=true (CLI:
     * --force) wird immer gebaut; das braucht, wer sich auf Hugos eigenes
     * Front-Matter-`publishDate` verlässt, dessen Fälligkeit ein Build erst
     * sichtbar macht (Hugo läuft ohne --buildFuture).
     *
     * Keine Pro-Lizenz nötig; setzt nur die Hugo-Konfiguration voraus.
     *
     * @return array<string, mixed>
     */
    public function buildSite(bool $force = false): array
    {
        if (!empty($this->cronPause['pauseBuild'])) {
            return $this->cronPausedResult('build');
        }

        return $this->withCronHeartbeat(
            'build',
            function () use ($force): array {
                // Vor allem anderen: offene (noch unversionierte) Änderungen im
                // Quellverzeichnis sichern, damit sie NICHT im späteren
                // Veröffentlichungs-Commit landen. Läuft bei jedem Cron-Lauf,
                // auch ohne fällige Freigabe (dann bleibt es beim Vorab-Commit).
                $committedPending = $this->maybeCommitPending();

                // Fällige Freigaben anwenden und daran messen, ob der Build sich
                // lohnt. Ein Fehler beim Anwenden darf einen erzwungenen Build
                // nicht verhindern (dann wird trotzdem gebaut).
                $applied = [];
                try {
                    $applied = $this->applyDueDrafts()['applied'] ?? [];
                } catch (Throwable $e) {
                    $this->logger->warning('Fällige Austausche nicht angewendet: ' . $e->getMessage());
                }

                // Eine übernommene Lieferung der Shop-Anbindung zählt wie eine
                // fällige Freigabe: sie will gebaut werden.
                $shopPending = $this->hugo !== null && ShopSync::buildPending($this->shopVarDir());

                if (!$force && $applied === [] && !$shopPending) {
                    $this->logger->info('Cron-Build übersprungen — keine fälligen Freigaben.');

                    return ['skipped' => true, 'applied' => 0, 'committedPending' => $committedPending];
                }

                // Freigaben sind bereits angewendet — nicht erneut anwenden.
                $result = $this->runHugoBuild(false, 'cron');
                $result['applied'] = count($applied);
                // Anlass des Laufs für die Ausgabe des Cron-Skripts
                $result['shopDelivery'] = $shopPending;
                $result['committedPending'] = $committedPending;

                // Optionaler Commit nach der Veröffentlichung: nur wenn wirklich
                // Freigaben eingespielt wurden (ein reiner --force-Build ohne
                // fällige Freigaben löst keinen Commit aus).
                if ($applied !== []) {
                    $result['committed'] = $this->maybeAutoCommit();
                }

                return $result;
            },
            // Übersprungen gilt als erfolgreicher Lauf (der Cron hat geprüft und
            // nichts zu tun gefunden). Ein Hugo-Lauf mit exitCode != 0 wirft
            // nicht, ist für den Cron aber ein Fehlschlag — sonst meldete der
            // Status „erfolgreich“, während die Webseite nicht mehr gebaut wird.
            static function (array $r): array {
                // Ein Commit, der lief, aber nicht zustande kam (z. B. fehlende
                // git-Identität), macht den Lauf NICHT zum Fehlschlag — der
                // Hugo-Build ist ja gelungen. Er wird aber im Statustext
                // sichtbar gemacht, nicht nur im Log. Voraussetzung ist ein
                // ausdrückliches success=false; ein nicht versuchter Commit
                // (sauberer Arbeitsbaum, kein Repo, Schalter aus) liefert null.
                $commitNote = '';
                if (isset($r['committedPending']['success']) && $r['committedPending']['success'] === false) {
                    $commitNote .= '; Vorab-Commit fehlgeschlagen (siehe Log)';
                }
                if (isset($r['committed']['success']) && $r['committed']['success'] === false) {
                    $commitNote .= '; Veröffentlichungs-Commit fehlgeschlagen (siehe Log)';
                }

                if (!empty($r['skipped'])) {
                    $note = 'Übersprungen — keine fälligen Freigaben';
                    if (!empty($r['committedPending']['success'])) {
                        $note .= '; offene Änderungen committet';
                    }

                    return [true, $note . $commitNote];
                }

                return [
                    (bool) ($r['success'] ?? false),
                    sprintf(
                        '%d Freigabe(n), Hugo Code %d',
                        (int) ($r['applied'] ?? 0),
                        (int) ($r['exitCode'] ?? 0),
                    ) . $commitNote,
                ];
            },
        );
    }

    /**
     * Einheitliche Antwort eines pausierten Cron-Laufs. Es wird KEIN Herzschlag
     * vermerkt — der Lauf hat ja nichts getan, und im Systemstatus soll er nicht
     * als „erfolgreich gelaufen“ erscheinen. Ein Log-Eintrag hält die Pause
     * fest, damit ein stiller Cron nicht rätselhaft wirkt.
     *
     * @return array{paused: true}
     */
    private function cronPausedResult(string $job): array
    {
        $this->logger->info(sprintf('Cron-Aufgabe „%s“ ist pausiert — kein Lauf.', $job));

        return ['paused' => true];
    }

    /**
     * Speicher der Cron-Herzschläge dieser Webseite. null ohne Hugo-Projekt —
     * dann gibt es für diese Webseite auch keine Cron-Aufgaben.
     */
    private function cronHeartbeat(): ?Heartbeat
    {
        if ($this->hugo === null) {
            return null;
        }

        return new Heartbeat(__DIR__ . '/../var/cron/' . sha1((string) $this->hugo['source']));
    }

    /**
     * Führt einen Cron-Einstieg aus und vermerkt den Lauf im Herzschlag — auch
     * dann, wenn er mit einer Ausnahme endet (der Fehler gehört gerade in den
     * Status). Die Ausnahme wird unverändert weitergereicht, das CLI-Skript
     * behandelt sie wie bisher. Probeläufe rufen diese Hülle NICHT auf: sie
     * verändern nichts und dürfen den Takt nicht verfälschen.
     *
     * @param \Closure(): array<string, mixed>          $run       der eigentliche Lauf
     * @param \Closure(array<string, mixed>): array{0: bool, 1: string} $summarize Erfolg + Kurztext
     * @return array<string, mixed>
     */
    private function withCronHeartbeat(string $job, \Closure $run, \Closure $summarize): array
    {
        $startedAt = gmdate('c');
        $start = hrtime(true);
        try {
            $result = $run();
        } catch (Throwable $e) {
            $this->cronHeartbeat()?->record(
                $job,
                false,
                '',
                $e instanceof ApiException ? $e->errorCode() . ' – ' . $e->getMessage() : $e->getMessage(),
                (hrtime(true) - $start) / 1e9,
                $startedAt,
            );

            throw $e;
        }

        [$success, $summary] = $summarize($result);
        $this->cronHeartbeat()?->record(
            $job,
            $success,
            $summary,
            null,
            (hrtime(true) - $start) / 1e9,
            $startedAt,
        );

        return $result;
    }

    /**
     * Führt den eigentlichen Hugo-Lauf aus ([hugo]-Sektion bzw. Option "hugo").
     * Ein fehlgeschlagener Lauf ist KEIN API-Fehler: Die Antwort trägt
     * success=false samt Hugo-Ausgabe, damit sie vollständig angezeigt werden
     * kann. Nur die Vorbedingungen (fehlende Konfiguration/Programm/Quelle)
     * und ein gescheiterter Tausch des Zwischenverzeichnisses
     * (HUGO-PUBLISH-FAILED) werfen eine Ausnahme.
     *
     * Hugo baut in ein Zwischenverzeichnis neben dem Ziel; erst ein
     * erfolgreicher Lauf ersetzt die veröffentlichte Fassung ({@see StagedBuild}).
     *
     * $applyDrafts=false überspringt das Anwenden fälliger Freigaben — für
     * Aufrufer, die das bereits selbst erledigt haben ({@see buildSite()}, das
     * daraus erst entscheidet, ob überhaupt gebaut wird).
     *
     * Läufe derselben Webseite laufen nacheinander, nie gleichzeitig: Knopf,
     * Cron und Shop-Anbindung teilen sich eine Sperre ({@see BuildLock}). Wer
     * später kommt, wartet und baut dann den neuesten Stand.
     *
     * $trigger (manual, cron, shop) steht im gespeicherten Stand des Laufs.
     *
     * Ein über das Zwischenverzeichnis laufender Hugo-Aufruf lässt sich mit
     * {@see cmdBuildCancel()} abbrechen; das Ergebnis trägt dann
     * cancelled=true (und success=false).
     *
     * @return array{success: bool, cancelled: bool, exitCode: int, output: string, seconds: float}
     */
    private function runHugoBuild(bool $applyDrafts = true, string $trigger = 'manual'): array
    {
        if ($this->hugo === null) {
            throw new ApiException('ECONFIG', 500, 'HUGO-NOT-CONFIGURED');
        }

        // Fällige terminierte Austausche zuerst anwenden (verzögerter Austausch
        // der gestaffelten Veröffentlichung), damit der Build die neuen Fassungen
        // sieht. Ein Fehler hier darf den Build nicht verhindern.
        if ($applyDrafts) {
            try {
                $this->applyDueDrafts();
            } catch (Throwable $e) {
                $this->logger->warning('Fällige Austausche nicht angewendet: ' . $e->getMessage());
            }
        }

        if ($this->hugoBin === null) {
            throw new ApiException('ECONFIG', 500, 'HUGO-BIN-NOT-CONFIGURED');
        }
        $bin = $this->hugoBin;
        $source = (string) $this->hugo['source'];
        $dest = (string) ($this->hugo['destination'] ?? $source . '/public');
        if (!is_file($bin) || !is_executable($bin)) {
            throw new ApiException('ECONFIG', 500, 'HUGO-BIN-MISSING', [$bin]);
        }
        if (!is_dir($source)) {
            throw new ApiException('ECONFIG', 500, 'HUGO-SOURCE-MISSING', [$source]);
        }

        // clean (global über [hugo] clean in der hugocms.ini oder je Webseite
        // über die Mount-Konfiguration) entspricht --cleanDestinationDir: Im
        // Ziel bleibt nichts, was Hugo nicht selbst erzeugt — außer versteckten
        // Verzeichnissen wie .well-known/. Standard: aus.
        $clean = $this->hugoClean || !empty($this->hugo['clean']);

        // Gebaut wird in ein Zwischenverzeichnis; das Ziel wird erst nach einem
        // erfolgreichen Lauf getauscht ({@see StagedBuild}). Ein gescheiterter
        // Lauf lässt die veröffentlichte Webseite so unverändert online. Nur
        // ohne Schreibrechte neben dem Ziel baut Hugo wie früher direkt hinein.
        $staged = new StagedBuild($dest);
        if (!$staged->available()) {
            $staged = null;
            $this->logger->warning("Kein Zwischenverzeichnis möglich (übergeordnetes Verzeichnis von {$dest} nicht beschreibbar) — Hugo baut direkt ins Ziel.");
        }

        // Bewusst OHNE --buildFuture/--buildDrafts: künftige publishDate und
        // draft:true bleiben so unveröffentlicht — genau die Staffelung.
        // --cleanDestinationDir braucht nur der direkte Lauf; das
        // Zwischenverzeichnis ist ohnehin leer.
        $argv = [$bin];
        if ($staged === null && $clean) {
            $argv[] = '--cleanDestinationDir';
        }
        array_push($argv, '-s', $source, '-d', $staged?->stagingDir() ?? $dest);
        if (!empty($this->hugo['minify'])) {
            $argv[] = '--minify';
        }

        // Inkrementeller Bau ([hugo] incremental): bin/hugo-inkrement rendert
        // nur neue und geänderte Seiten samt ihrer Abhängigkeiten. Das geht nur
        // direkt im Ziel — ein leeres Zwischenverzeichnis enthielte nur die
        // gerenderten Seiten. Veraltete Dateien entfernt das Werkzeug selbst,
        // --cleanDestinationDir entfällt. --wait: Ein von Hand gestarteter Lauf
        // des Werkzeugs hält dessen eigene Sperre; darauf wird gewartet.
        $incremental = $this->incrementalArgv($bin, $source, $dest);
        if ($incremental !== null) {
            $staged = null;
            $argv = $incremental;
        }

        $lock = $this->buildLock();
        $lock->acquire();
        try {
            $lock->recordStart($trigger);
            // Dieser Lauf baut, was bis jetzt übernommen wurde. Kommt während
            // des Laufs eine neue Lieferung, setzt sie die Markierung erneut.
            $shopVarDir = $this->shopVarDir();
            $shopPending = ShopSync::buildPending($shopVarDir);
            ShopSync::clearBuildPending($shopVarDir);

            $start = hrtime(true);
            $lines = [];
            $exitCode = 1;
            $publishError = null;
            $cancelled = false;
            try {
                $staged?->prepare();
                // Abbrechbar ist nur der Lauf über das Zwischenverzeichnis.
                [$exitCode, $lines] = $this->execHugo($argv, $staged !== null ? $lock : null);
                // Abgebrochen ist der Lauf nur, wenn Hugo dadurch auch
                // gescheitert ist — kam der Abbruch zu spät, wird veröffentlicht.
                $cancelled = $lock->takeCancelled() && $exitCode !== 0;
                if ($exitCode === 0) {
                    $staged?->publish($clean);
                } else {
                    $staged?->discard();
                }
            } catch (RuntimeException $e) {
                $publishError = $e;
                $staged?->discard();
            }
            $seconds = round((hrtime(true) - $start) / 1e9, 2);
            $success = $exitCode === 0 && $publishError === null;

            // Ausgabe begrenzen (Logs können lang werden): die letzten 200 Zeilen.
            $output = implode("\n", array_slice($lines, -200));
            if ($success) {
                $this->logger->info("Hugo-Lauf erfolgreich ({$seconds}s, {$trigger}): {$source} -> {$dest}");
            } elseif ($cancelled) {
                $this->logger->info("Hugo-Lauf abgebrochen ({$seconds}s, {$trigger}) — die bisherige Fassung bleibt online.");
            } elseif ($publishError !== null) {
                $this->logger->error("Hugo-Lauf nicht veröffentlicht ({$trigger}): " . $publishError->getMessage() . ' — die bisherige Fassung bleibt online.');
            } else {
                $this->logger->warning("Hugo-Lauf fehlgeschlagen (Code {$exitCode}, {$trigger}): {$output}");
            }

            $result = [
                'success' => $success,
                'cancelled' => $cancelled,
                'exitCode' => $exitCode,
                'output' => $output,
                'seconds' => $seconds,
            ];
            $lock->recordFinish($result);
            // Gescheitert: die Lieferung bleibt vorgemerkt, damit der nächste
            // Lauf sie baut, sobald der Fehler behoben ist
            if ($shopPending && !$success) {
                ShopSync::markBuildPending($shopVarDir);
            }
            // Hugo lief durch (oder kam gar nicht zum Zug), aber Zwischen-
            // verzeichnis oder Tausch scheiterten: kein Hugo-Fehler, sondern
            // eine Frage der Schreibrechte am Server
            if ($publishError !== null) {
                throw new ApiException('EIO', 500, 'HUGO-PUBLISH-FAILED', [$dest]);
            }

            return $result;
        } finally {
            $lock->release();
        }
    }

    /**
     * Aufruf des inkrementellen Baus, wenn die Webseite ihn eingeschaltet hat
     * ([hugo] incremental) und Werkzeug und python3 vorhanden sind — sonst
     * null, dann läuft der gewöhnliche vollständige Bau.
     *
     * @return ?list<string> Programm und Argumente
     */
    private function incrementalArgv(string $bin, string $source, string $dest): ?array
    {
        if (empty($this->hugo['incremental'])) {
            return null;
        }
        [$tool, $python] = $this->incrementalTool();
        if ($tool === null || $python === null) {
            $this->logger->warning('Inkrementeller Bau eingeschaltet, aber '
                . ($tool !== null ? 'python3 fehlt' : 'bin/hugo-inkrement fehlt') . ' — es wird vollständig gebaut.');

            return null;
        }
        $argv = [$python, $tool, '-s', $source, '-d', $dest, '--hugo', $bin, '--wait'];
        if (!empty($this->hugo['minify'])) {
            array_push($argv, '--', '--minify');
        }

        return $argv;
    }

    /**
     * Werkzeug und Python des inkrementellen Baus; je null, wenn es fehlt.
     *
     * @return array{0: ?string, 1: ?string} Pfad des Werkzeugs, Pfad von python3
     */
    private function incrementalTool(): array
    {
        $tool = __DIR__ . '/../../bin/hugo-inkrement/hugo-inkrement.py';
        $python = function_exists('exec') ? trim((string) @exec('command -v python3 2>/dev/null')) : '';

        return [
            is_file($tool) ? (string) realpath($tool) : null,
            $python !== '' ? $python : null,
        ];
    }

    /**
     * Stand des inkrementellen Baus für die Projekteinstellungen:
     *   ok        einstellbar und lauffähig
     *   no-hugo   die Mount-Datei hat keine [hugo]-Sektion mit source — der
     *             Schalter hätte keine Wirkung und ist gesperrt
     *   no-tool   bin/hugo-inkrement fehlt — es würde vollständig gebaut
     *   no-python python3 fehlt — es würde vollständig gebaut
     *
     * @param array<string, array<string, string>> $raw Mount-Datei ({@see Config::raw})
     */
    private function incrementalState(array $raw): string
    {
        if (trim((string) ($raw['hugo']['source'] ?? '')) === '') {
            return 'no-hugo';
        }
        [$tool, $python] = $this->incrementalTool();

        return $tool === null ? 'no-tool' : ($python === null ? 'no-python' : 'ok');
    }

    /**
     * Startet Hugo und wartet auf das Ende. Ausgabe und Fehlerausgabe kommen
     * zusammen zurück, zeilenweise wie bei exec().
     *
     * Mit $lock läuft Hugo als eigener Prozess OHNE Shell dazwischen
     * (proc_open mit Argumentliste) — nur so ist die gemerkte Prozessnummer die
     * von Hugo selbst und {@see BuildLock::cancel()} trifft den richtigen
     * Prozess. Fehlt proc_open (gesperrt auf manchem Shared Hosting), läuft
     * Hugo wie früher über exec() und lässt sich nicht abbrechen.
     *
     * @param list<string> $argv Programm und Argumente
     * @return array{0: int, 1: list<string>} Beendigungscode und Ausgabezeilen
     */
    private function execHugo(array $argv, ?BuildLock $lock): array
    {
        if ($lock !== null && function_exists('proc_open')) {
            $pipes = [];
            $proc = @proc_open($argv, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
            if (is_resource($proc)) {
                $status = proc_get_status($proc);
                $output = '';
                $exitCode = 1;
                try {
                    if (!empty($status['pid'])) {
                        $lock->recordProcess((int) $status['pid']);
                    }
                    // Nicht bis zum Ende der Ausgabe lesen, sondern bis zum
                    // Ende von HUGO: Ein Hilfsprozess, den Hugo gestartet hat
                    // (PostCSS, Asciidoctor …), hält die Ausgabe sonst nach
                    // einem Abbruch weiter offen, und der Lauf wartete auf ihn.
                    stream_set_blocking($pipes[1], false);
                    while (true) {
                        $read = [$pipes[1]];
                        $write = $except = null;
                        @stream_select($read, $write, $except, 0, 200_000);
                        $output .= (string) stream_get_contents($pipes[1]);
                        $status = proc_get_status($proc);
                        if (!$status['running']) {
                            // Den Code liefert nur die erste Abfrage nach dem
                            // Ende verlässlich; ein Signal zählt wie in der
                            // Shell als 128 + Signalnummer.
                            $exitCode = $status['signaled'] ? 128 + (int) $status['termsig'] : (int) $status['exitcode'];
                            $output .= (string) stream_get_contents($pipes[1]);
                            break;
                        }
                    }
                } finally {
                    $lock->clearProcess();
                }
                fclose($pipes[1]);
                proc_close($proc);
                $output = rtrim($output, "\r\n");

                return [$exitCode, $output === '' ? [] : preg_split('/\r?\n/', $output)];
            }
        }

        $lines = [];
        $exitCode = 1;
        exec(implode(' ', array_map('escapeshellarg', $argv)) . ' 2>&1', $lines, $exitCode);

        return [$exitCode, $lines];
    }

    /**
     * Sperre und gespeicherter Stand der Hugo-Läufe dieser Webseite, unter
     * var/build/<sha1(Quelle)> — dieselbe Ablage je Webseite wie Vorschau und
     * Cron.
     */
    private function buildLock(): BuildLock
    {
        return new BuildLock(__DIR__ . '/../var/build/' . sha1((string) ($this->hugo['source'] ?? '')));
    }

    // --- Shop-Anbindung (OpensourceERP) --------------------------------------

    /**
     * Verlangt den Schlüssel der Shop-Anbindung für DIESE Webseite.
     *
     * Die Webseite steht schon fest, bevor diese Prüfung läuft — HugoCMS hat
     * sie aus Host und Endpunkt bestimmt und ihre Mount-Datei geladen. Ein
     * Schlüssel gilt deshalb nur für die Webseite, zu der er gehört.
     *
     * Keine Sitzung, kein CSRF-Token: Es ruft kein Browser, sondern ein Server.
     * Unverschlüsselt nimmt der Zugang nichts an, außer über die
     * Loopback-Adresse ({@see ShopKey::transportSecure()}).
     *
     * Ist die Shop-Erweiterung ausgeschaltet, antwortet die Anbindung nur mit
     * SHOP-DISABLED — ohne den Schlüssel überhaupt zu prüfen.
     *
     * Ein gültiger Aufruf wird als Kontakt vermerkt ({@see ShopActivity}) —
     * der Systemstatus zeigt so, wann OpensourceERP zuletzt durchkam.
     */
    private function requireShopKey(string $cmd): void
    {
        if (!$this->shop['enabled']) {
            throw ApiException::denied('SHOP-DISABLED');
        }
        if (!ShopKey::transportSecure($_SERVER)) {
            throw new ApiException('EINSECURE', 403, 'SHOP-HTTPS-REQUIRED');
        }
        if ($this->shop['keyHash'] === null) {
            throw ApiException::unauthorized('SHOP-KEY-NOT-SET');
        }
        if (!ShopKey::verify($this->shop['keyHash'], ShopKey::fromRequest($_SERVER))) {
            // Nur protokollieren, woher — der vorgelegte Wert gehört nicht ins Log
            $this->logger->warning('Shop-Anbindung: ungültiger Schlüssel von ' . ($_SERVER['REMOTE_ADDR'] ?? '?'));
            throw ApiException::unauthorized('SHOP-KEY-INVALID');
        }
        $this->shopActivity()->contact($cmd);
    }

    private function shopActivity(): ShopActivity
    {
        return new ShopActivity($this->shopVarDir());
    }

    /**
     * Führt einen Schritt einer Shop-Aufgabe aus. Scheitert er, endet die
     * Aufgabe im Systemstatus mit genau dieser Meldung — OpensourceERP bricht
     * danach ab und meldet sich nicht mehr.
     *
     * @param callable(): array<string, mixed> $step
     * @return array<string, mixed>
     */
    private function shopStep(string $task, callable $step): array
    {
        try {
            return $step();
        } catch (ApiException $e) {
            $this->shopActivity()->finish($task, false, [], [
                'code' => $e->errorCode(),
                'key' => $e->messageKey(),
                'params' => $e->params(),
            ]);
            throw $e;
        } catch (Throwable $e) {
            $this->shopActivity()->finish($task, false, [], ['code' => 'EINTERNAL', 'key' => null, 'params' => []]);
            throw $e;
        }
    }

    /**
     * Baut die Webseite auf Anstoß von OpensourceERP.
     *
     * Läuft wie der Knopf „Veröffentlichen“ in dieser Anfrage und antwortet
     * mit dem Ergebnis — ein Stateless-Backend ohne Hintergrundprozesse.
     * OpensourceERP ruft den Befehl aus seinem eigenen Hintergrundlauf auf und
     * wartet dort; der Browser wartet nirgends.
     *
     * Der Pausenschalter für den Cron-Bau gilt auch hier: Wer das Bauen
     * aussetzt, will auch keine Läufe von außen.
     */
    private function cmdShopBuild(): array
    {
        $this->requireShopKey('shopbuild');
        $this->requireMethod('POST', false);
        $activity = $this->shopActivity();
        if (!empty($this->cronPause['pauseBuild'])) {
            $activity->finish('build', true, ['paused' => true]);

            return ['paused' => true];
        }

        // Ein Vollbau großer Shops dauert; dieselbe Grenze wie bei den
        // übrigen langen Web-Aufträgen.
        @set_time_limit(600);

        return $this->shopStep('build', function () use ($activity): array {
            $activity->progress('build', [], [], true);
            $result = $this->runHugoBuild(true, 'shop');
            $activity->finish('build', $result['success'], [
                'seconds' => $result['seconds'],
                'exitCode' => $result['exitCode'],
            ], $result['success'] ? null : [
                'code' => 'EBUILD',
                'key' => 'SHOP-BUILD-FAILED',
                'params' => [$result['exitCode'], self::hugoErrorLine($result['output'])],
            ]);

            return ['paused' => false] + $result;
        });
    }

    /**
     * Die aussagekräftigste Zeile einer gescheiterten Hugo-Ausgabe für den
     * Systemstatus: die erste ERROR-Zeile, sonst die letzte nicht leere Zeile
     * (etwa wenn die Shell das Programm nicht starten konnte). Die vollständige
     * Ausgabe steht im Log.
     */
    private static function hugoErrorLine(string $output): string
    {
        $lines = array_values(array_filter(array_map('trim', explode("\n", $output)), 'strlen'));
        $line = '';
        foreach ($lines as $candidate) {
            if (str_starts_with($candidate, 'ERROR')) {
                $line = trim(substr($candidate, 5));
                break;
            }
        }
        if ($line === '' && $lines !== []) {
            $line = end($lines);
        }

        return mb_strlen($line) > 400 ? mb_substr($line, 0, 400) . ' …' : $line;
    }

    /**
     * Baustand dieser Webseite für OpensourceERP: läuft gerade ein Hugo-Lauf,
     * wie ging der letzte aus. Dient zugleich als Verbindungstest.
     */
    private function cmdShopBuildStatus(): array
    {
        $this->requireShopKey('shopbuildstatus');
        $buildable = $this->hugo !== null && $this->hugoBin !== null;

        return [
            'buildable' => $buildable,
            'paused' => !empty($this->cronPause['pauseBuild']),
            'running' => $buildable && $this->buildLock()->isRunning(),
            'buildPending' => $this->hugo !== null && ShopSync::buildPending($this->shopVarDir()),
            'last' => $buildable ? $this->buildLock()->last() : null,
            // Freigaben: wohin die Anbindung schreiben darf, festgelegt von
            // einem Administrator in den Projekteinstellungen. OpensourceERP
            // legt die Dateien genau dort ab, statt erst am Abgleich zu
            // scheitern; null = unbrauchbar eingetragen oder kein Online-Shop,
            // nichts freigegeben
            'grants' => $this->shopGrants(),
            // Online-Shop auf dieser Webseite: nur dann gibt es die fünf
            // Freigaben des Shops. OpensourceERP unterscheidet damit „nicht
            // freigeschaltet“ von „unbrauchbar eingetragen“
            'onlineShop' => $this->shop['onlineShop'],
            // Dieselben Freigaben als Bereiche, für OpensourceERP vor dem
            // 2026-10-09: Es liest areas, und ohne sie ließe es jede Datei
            // aus — die Übernahme löschte dann die vorige Lieferung. Entfällt,
            // sobald alle Installationen aktualisiert sind.
            'areas' => array_values(array_filter([
                $this->shop['contentDir'] !== null ? $this->shop['contentDir'] . '/' : null,
                $this->shop['categoryGroups'],
                ShopSync::PACKAGE_DIR . '/',
            ])),
            // Endungen im Webseiten-Paket; Produktseiten sind immer Markdown
            'accept' => ShopSync::ACCEPT,
            // Hugo-Version dieser Installation (null, wenn kein Hugo eingerichtet):
            // OpensourceERP richtet den Vorspann seiner Paketseiten danach aus —
            // Hugo ab 0.145 kennt für Bauoptionen nur noch „build“, davor nur
            // „_build“
            'hugo' => $this->hugoVersionInfo()['version'],
            // Medien aus der Bibliothek von OpensourceERP (seit 2026-10-15):
            // Produkt- und Vorschaubilder sowie Downloads kommen mit der
            // Lieferung in ihre Freigaben, stückweise über shopmediaupload.
            // Die früheren Befehle shopthumbnails und shopdownloads gibt es
            // seit 2026-11-18 nicht mehr
            'media' => [
                'accepted' => true,
                'chunkBytes' => ShopSync::chunkBytes(),
                'maxBytes' => ShopSync::MAX_MEDIA_BYTES,
                // Eine Lieferung ohne Medien lässt die Medien der vorigen
                // stehen (ShopSync::commit) — OpensourceERP schaltet die
                // Übertragung der Medien je Kanal nur ab, wenn es dies liest
                'keepWithoutMedia' => true,
                'images' => ShopSync::MEDIA_IMAGE_EXT,
                'downloads' => ShopSync::MEDIA_DOWNLOAD_EXT,
            ],
            // Signierte PHP-Einstiegspunkte: ready, sobald ein Administrator den
            // öffentlichen Schlüssel von OpensourceERP hinterlegt hat und PHP
            // Signaturen prüfen kann. Der Schlüssel selbst geht nicht mit —
            // OpensourceERP kennt seinen eigenen.
            'signedPhp' => [
                'ready' => ShopSync::signedPhpReady($this->shop['signingKey']),
                'paths' => ShopSync::SIGNED_PHP,
            ],
        ];
    }

    /**
     * Hugo-Konfiguration dieser Webseite für die Konfigurationsprüfung in
     * OpensourceERP (seit 2026-10-30, {@see SiteConfig}): ein Auszug der von
     * Hugo aufgelösten Konfiguration, Hugos Warnungen beim Laden und ob die
     * Übersichtsseiten der Taxonomien vorhanden sind. OpensourceERP vergleicht
     * das mit Kanalkarte und Portaleinstellungen — fehlende Mounts des
     * Pakets, abgeschaltete Taxonomie-Seiten, nicht angemeldete Taxonomie der
     * Shop-Kategorien, abweichende Adressen. HugoCMS bewertet nicht.
     */
    private function cmdShopSiteConfig(): array
    {
        $this->requireShopKey('shopsiteconfig');
        if ($this->hugo === null || $this->hugoBin === null) {
            throw new ApiException('ECONFIG', 409, 'HUGO-NOT-CONFIGURED');
        }
        $bin = $this->hugoBin;
        $source = (string) $this->hugo['source'];
        if (!is_file($bin) || !is_executable($bin)) {
            throw new ApiException('ECONFIG', 500, 'HUGO-BIN-MISSING', [$bin]);
        }
        if (!is_dir($source)) {
            throw new ApiException('ECONFIG', 500, 'HUGO-SOURCE-MISSING', [$source]);
        }

        return [
            'hugo' => $this->hugoVersionInfo()['version'],
            'grants' => $this->shopGrants(),
            // Ergänzen der Konfiguration (shopsiteconfigapply, seit 2026-11-12):
            // allowed = in den Projekteinstellungen freigegeben, supported =
            // eine einzelne JSON-Datei im Wurzelverzeichnis. Ein OpensourceERP,
            // das dies liest, bietet die Übernahme an; fehlt das Feld (älteres
            // HugoCMS), bleibt es bei den Hinweisen
            'apply' => ['allowed' => $this->shop['configApply']] + SiteConfigWriter::target($source),
        ] + SiteConfig::read($bin, $source);
    }

    /**
     * Ergänzt die Hugo-Konfiguration der Webseite um das, was die
     * Konfigurationsprüfung von OpensourceERP beanstandet (seit 2026-11-12,
     * {@see SiteConfigWriter}). OpensourceERP schickt benannte Korrekturen,
     * keine Konfiguration; Schlüssel und Werte legt HugoCMS fest und prüft
     * sie. Nur, wenn ein Administrator es in den Projekteinstellungen nicht
     * abgeschaltet hat ([shop] config_apply, Vorgabe: ein).
     *
     * @param array<string, mixed> $request fixes: Liste aus op und den Feldern der Korrektur
     * @return array<string, mixed> file, applied, changed, backup
     */
    private function cmdShopSiteConfigApply(array $request): array
    {
        $this->requireShopKey('shopsiteconfigapply');
        // Schlüssel statt Sitzung: kein CSRF-Token, wie bei shopcommit
        $this->requireMethod('POST', false);
        if (!$this->shop['configApply']) {
            throw ApiException::denied('SHOP-SITECONFIG-APPLY-OFF');
        }
        if ($this->hugo === null || $this->hugoBin === null) {
            throw new ApiException('ECONFIG', 409, 'HUGO-NOT-CONFIGURED');
        }
        $bin = $this->hugoBin;
        $source = (string) $this->hugo['source'];
        if (!is_file($bin) || !is_executable($bin)) {
            throw new ApiException('ECONFIG', 500, 'HUGO-BIN-MISSING', [$bin]);
        }
        if (!is_dir($source)) {
            throw new ApiException('ECONFIG', 500, 'HUGO-SOURCE-MISSING', [$source]);
        }

        $fixes = is_array($request['fixes'] ?? null) ? array_values($request['fixes']) : [];
        $result = SiteConfigWriter::apply($bin, $source, $this->shopVarDir(), ShopSync::PACKAGE_DIR, $fixes);
        if ($result['changed']) {
            $this->logger->info('Shop-Anbindung: Hugo-Konfiguration ergänzt (' . $result['file'] . ': '
                . implode(', ', $result['applied']) . '), Sicherung ' . $result['backup']);
        }

        return $result;
    }

    /**
     * Erzeugt einen neuen Schlüssel für die Shop-Anbindung dieser Webseite.
     *
     * Die Antwort trägt den Schlüssel — das einzige Mal überhaupt: gespeichert
     * wird nur sein Hash. Ein vorhandener Schlüssel wird dabei ersetzt und gilt
     * sofort nicht mehr.
     */
    private function cmdShopKeyCreate(): array
    {
        $this->requireShopKeyAdmin();
        $this->requireShopEnabled();

        $key = ShopKey::generate();
        $created = gmdate('c');
        $this->writeShopSection([
            'key_hash' => ShopKey::hash($key),
            'key_hint' => ShopKey::hint($key),
            'key_created' => $created,
        ]);
        $this->logger->info('Shop-Anbindung: neuer Schlüssel erzeugt (…' . ShopKey::hint($key) . ')');

        return ['key' => $key, 'hint' => ShopKey::hint($key), 'created' => $created];
    }

    /** Entfernt den Schlüssel der Shop-Anbindung; OpensourceERP ist danach ausgesperrt. */
    private function cmdShopKeyDelete(): array
    {
        $this->requireShopKeyAdmin();

        $this->writeShopSection(['key_hash' => null, 'key_hint' => null, 'key_created' => null]);
        $this->logger->info('Shop-Anbindung: Schlüssel entfernt');

        return ['removed' => true];
    }

    /**
     * Hinterlegt den öffentlichen Signaturschlüssel von OpensourceERP.
     *
     * Erst damit nimmt die Anbindung die PHP-Einstiegspunkte des Pakets an,
     * und nur signiert ({@see ShopSync::SIGNED_PHP}). Bewusst nur für
     * Administratoren und nie über die shop*-Befehle: sonst könnte der
     * Schlüssel der Anbindung sich seinen eigenen Prüfschlüssel setzen.
     */
    private function cmdShopSigningKeySet(array $request): array
    {
        $this->requireShopKeyAdmin();
        $this->requireShopEnabled();

        $key = ShopSync::normalizeSigningKey((string) ($request['key'] ?? ''));
        if ($key === null) {
            throw ApiException::badRequest('SHOP-SIGNING-KEY-INVALID', [(string) $this->mountsPath]);
        }

        $this->writeShopSection(['signing_key' => $key]);
        $this->logger->info('Shop-Anbindung: Signaturschlüssel von OpensourceERP hinterlegt (…' . substr($key, -6) . ')');

        return ['signingKey' => $key, 'signingAvailable' => ShopSync::signingAvailable()];
    }

    /** Entfernt den Signaturschlüssel; PHP nimmt die Anbindung danach nicht mehr an. */
    private function cmdShopSigningKeyDelete(): array
    {
        $this->requireShopKeyAdmin();

        $this->writeShopSection(['signing_key' => null]);
        $this->logger->info('Shop-Anbindung: Signaturschlüssel von OpensourceERP entfernt');

        return ['removed' => true];
    }

    /**
     * Schaltet die Shop-Erweiterung dieser Webseite ein oder aus und legt die
     * Freigaben fest — wohin OpensourceERP schreiben darf. Nur für
     * Administratoren und nie über die shop*-Befehle: sonst könnte sich der
     * Schlüssel der Anbindung selbst mehr erlauben.
     *
     * Jedes Feld ist optional; was fehlt, bleibt. Wer Freigaben speichert,
     * entfernt damit auch das abgelöste [shop] areas. Ausschalten lässt
     * Schlüssel und Freigaben stehen — wieder eingeschaltet, geht es weiter
     * wie zuvor.
     *
     * onlineShop schaltet die fünf Freigaben des Shops frei; aus heißt: nur das
     * Kundenportal-Paket, die eingetragenen Pfade bleiben für später stehen.
     *
     * @param array<string, mixed> $request enabled, onlineShop, configApply, contentDir, categoryGroups, images, thumbnails, downloads
     * @return array<string, mixed> Stand wie projectconfig.shop
     */
    private function cmdShopSettingsSet(array $request): array
    {
        $this->requireShopKeyAdmin();

        $changes = [];
        if (array_key_exists('onlineShop', $request)) {
            $changes['online_shop'] = filter_var($request['onlineShop'], FILTER_VALIDATE_BOOLEAN) ? 'true' : 'false';
        }
        // Eigener Schalter, unabhängig von den Freigaben: darf OpensourceERP
        // die Hugo-Konfiguration ergänzen (shopsiteconfigapply)?
        $configApply = null;
        if (array_key_exists('configApply', $request)) {
            $configApply = filter_var($request['configApply'], FILTER_VALIDATE_BOOLEAN) ? 'true' : 'false';
        }
        $grants = $this->shopGrants();
        foreach (MountConfig::SHOP_GRANTS as $key => [$field, $file]) {
            if (!array_key_exists($field, $request)) {
                continue;
            }
            $value = is_string($request[$field]) ? $request[$field] : '';
            $path = MountConfig::shopGrantPath($value, $file);
            if ($path === null) {
                throw ApiException::badRequest('SHOP-GRANT-INVALID', [['t' => 'projectConfig.shopGrant.' . $field], $value]);
            }
            $changes[$key] = $path;
            $grants[$field] = $path;
        }
        // Gleiche Namen, anderes Verzeichnis: Läge beides zusammen, überschrieben
        // die Vorschaubilder die Produktbilder
        if ($grants['images'] !== null && $grants['images'] === $grants['thumbnails']) {
            throw ApiException::badRequest('SHOP-GRANTS-SAME', [
                ['t' => 'projectConfig.shopGrant.images'],
                ['t' => 'projectConfig.shopGrant.thumbnails'],
            ]);
        }
        if ($changes !== []) {
            $changes['areas'] = null;
        }
        if ($configApply !== null) {
            $changes['config_apply'] = $configApply;
        }
        if (array_key_exists('enabled', $request)) {
            $changes['enabled'] = filter_var($request['enabled'], FILTER_VALIDATE_BOOLEAN) ? 'true' : 'false';
            // Neue Anbindung (noch kein Schlüssel, kein Schalter): ausdrücklich
            // ohne Online-Shop anfangen — ohne den Eintrag gälte der Rückfall
            // „Shop“ für Anbindungen von vor dem Schalter
            $raw = Config::raw((string) $this->mountsPath)['shop'] ?? [];
            if ($changes['enabled'] === 'true' && $this->shop['keyHash'] === null
                && !array_key_exists('online_shop', $changes) && !array_key_exists('online_shop', is_array($raw) ? $raw : [])) {
                $changes['online_shop'] = 'false';
            }
        }

        $before = $this->shop;
        $this->writeShopSection($changes);
        if ($before['enabled'] !== $this->shop['enabled']) {
            $this->logger->info('OpensourceERP-Anbindung ' . ($this->shop['enabled'] ? 'eingeschaltet' : 'ausgeschaltet'));
        }
        if ($before['configApply'] !== $this->shop['configApply']) {
            $this->logger->info('Shop-Anbindung: Ergänzen der Hugo-Konfiguration ' . ($this->shop['configApply'] ? 'erlaubt' : 'nicht mehr erlaubt'));
        }
        if ($before['onlineShop'] !== $this->shop['onlineShop']) {
            $this->logger->info('Online-Shop auf dieser Webseite ' . ($this->shop['onlineShop'] ? 'freigegeben' : 'nicht mehr freigegeben'));
        }
        $changed = [];
        foreach (MountConfig::SHOP_GRANTS as $key => [$field]) {
            if ($before[$field] !== $this->shop[$field]) {
                $changed[] = $key . ' = ' . $this->shop[$field];
            }
        }
        if ($changed !== []) {
            $this->logger->info('Shop-Anbindung: Freigaben geändert (' . implode(', ', $changed) . ')');
        }

        return $this->shopConfigState();
    }

    /**
     * shopbrowsedirs — Verzeichnisauswahl für die Freigaben, begrenzt auf die
     * Hugo-Quelle dieser Webseite: Freigeben lässt sich nur, was darin liegt.
     * Nur für Administratoren, die Antwort nennt Serverpfade.
     */
    private function cmdShopBrowseDirs(array $request): array
    {
        $this->requireConfigAdmin();
        if ($this->mountsPath === null) {
            throw new ApiException('ECONFIG', 409, 'PROJECT-CONFIG-UNAVAILABLE');
        }
        if ($this->hugo === null) {
            throw new ApiException('ECONFIG', 500, 'HUGO-NOT-CONFIGURED');
        }

        return (new DirectoryBrowser([(string) $this->hugo['source']], [], $this->resolver))
            ->list((string) ($request['path'] ?? ''));
    }

    /**
     * Freigaben der Shop-Anbindung, wie OpensourceERP und die
     * Projekteinstellungen sie sehen: relativ zur Hugo-Quelle, null =
     * unbrauchbar eingetragen. Das Paketverzeichnis steht fest.
     *
     * @return array{contentDir: ?string, categoryGroups: ?string, images: ?string, thumbnails: ?string, downloads: ?string, package: string}
     */
    private function shopGrants(): array
    {
        return [
            'contentDir' => $this->shop['contentDir'],
            'categoryGroups' => $this->shop['categoryGroups'],
            'images' => $this->shop['images'],
            'thumbnails' => $this->shop['thumbnails'],
            'downloads' => $this->shop['downloads'],
            'package' => ShopSync::PACKAGE_DIR,
        ];
    }

    /**
     * Stand der Shop-Erweiterung für die Projekteinstellungen. Vom Schlüssel
     * nur, ob einer hinterlegt ist — er selbst ist nirgends gespeichert. Den
     * Serverpfad der Hugo-Quelle (für die Verzeichnisauswahl der Freigaben)
     * bekommen nur Administratoren.
     *
     * @return array<string, mixed>
     */
    private function shopConfigState(): array
    {
        $state = [
            'enabled' => $this->shop['enabled'],
            'onlineShop' => $this->shop['onlineShop'],
            'configApply' => $this->shop['configApply'],
            'set' => $this->shop['keyHash'] !== null,
            'hint' => $this->shop['keyHint'],
            'created' => $this->shop['keyCreated'],
            'grants' => $this->shopGrants(),
            // Öffentlicher Signaturschlüssel von OpensourceERP — kein
            // Geheimnis, darf deshalb zurück an die Oberfläche
            'signingKey' => $this->shop['signingKey'],
            'signingAvailable' => ShopSync::signingAvailable(),
            'signedPhp' => ShopSync::SIGNED_PHP,
        ];
        if ($this->hugo !== null && $this->auth->can('config.manage')) {
            $source = realpath((string) $this->hugo['source']);
            $state['source'] = $source !== false ? $source : (string) $this->hugo['source'];
        }

        return $state;
    }

    /** Schlüssel und Signaturschlüssel gibt es nur bei eingeschalteter Erweiterung. */
    private function requireShopEnabled(): void
    {
        if (!$this->shop['enabled']) {
            throw new ApiException('ECONFLICT', 409, 'SHOP-DISABLED');
        }
    }

    /**
     * Schlüssel verwalten dürfen nur Administratoren ({@see requireConfigAdmin})
     * — anders als die übrigen Projekteinstellungen, die auch Redakteure
     * ändern: Ein Schlüssel ist ein Zugang, keine redaktionelle Einstellung.
     */
    private function requireShopKeyAdmin(): void
    {
        $this->requireConfigAdmin();
        $this->requireMethod('POST');
        if ($this->mountsPath === null) {
            throw new ApiException('ECONFIG', 409, 'PROJECT-CONFIG-UNAVAILABLE');
        }
    }

    /**
     * Ändert Einträge der [shop]-Sektion (null entfernt einen) und lädt den
     * Stand neu. Alles Übrige bleibt, wie es dasteht — updateSections ersetzt
     * die Sektion sonst als Ganzes.
     *
     * Der Schalter wird dabei immer ausdrücklich geschrieben: Fehlt er, hängt
     * er am Schlüssel ({@see MountConfig}), und wer den Schlüssel entfernt,
     * schaltete die Erweiterung sonst ungewollt mit aus.
     *
     * @param array<string, ?string> $changes
     */
    private function writeShopSection(array $changes): void
    {
        $section = Config::raw((string) $this->mountsPath)['shop'] ?? [];
        $section = is_array($section) ? $section : [];
        $section['enabled'] = $this->shop['enabled'] ? 'true' : 'false';
        foreach ($changes as $key => $value) {
            if ($value === null) {
                unset($section[$key]);
            } else {
                $section[$key] = $value;
            }
        }
        Config::updateSections((string) $this->mountsPath, ['shop' => $section]);
        $this->shop = MountConfig::load((string) $this->mountsPath)['shop'];
    }

    /** Laufzeitdaten der Shop-Anbindung dieser Webseite, unter var/shop/<sha1(Quelle)>. */
    private function shopVarDir(): string
    {
        return __DIR__ . '/../var/shop/' . sha1((string) ($this->hugo['source'] ?? ''));
    }

    private function shopSync(): ShopSync
    {
        if ($this->hugo === null) {
            throw new ApiException('ECONFIG', 500, 'HUGO-NOT-CONFIGURED');
        }

        return new ShopSync((string) $this->hugo['source'], $this->shopVarDir(), $this->shop['contentDir'],
            $this->shop['categoryGroups'], $this->shop['signingKey'],
            $this->shop['images'], $this->shop['thumbnails'], $this->shop['downloads']);
    }

    /**
     * Abgleich einer Lieferung aus OpensourceERP: nimmt das Verzeichnis der
     * Dateien (Pfad und Prüfsumme) und nennt, was fehlt oder abweicht.
     */
    private function cmdShopManifest(array $request): array
    {
        $this->requireShopKey('shopmanifest');
        $this->requireMethod('POST', false);

        // Der Abgleich eröffnet eine Lieferung — auch eine zuvor abgebrochene
        // beginnt damit von vorn.
        return $this->shopStep('sync', function () use ($request): array {
            $result = $this->shopSync()->manifest($request['files'] ?? null);
            $this->shopActivity()->progress('sync', [
                'total' => $result['total'],
                'needed' => count($result['needed']),
                'stored' => 0,
            ], [], true);

            return $result;
        });
    }

    /** Übertragung einer Portion Dateien in die Bereitstellung — noch nicht in die Webseite. */
    private function cmdShopUpload(array $request): array
    {
        $this->requireShopKey('shopupload');
        $this->requireMethod('POST', false);

        return $this->shopStep('sync', function () use ($request): array {
            $result = $this->shopSync()->upload((string) ($request['syncId'] ?? ''), $request['files'] ?? null);
            $this->shopActivity()->progress('sync', [], ['stored' => $result['stored']]);

            return $result;
        });
    }

    /**
     * Ein Stück einer Mediendatei (Produktbild, Vorschaubild, Download) aus der
     * Bibliothek von OpensourceERP: Binärdaten als Datei-Upload `chunk`
     * (multipart/form-data), dazu die Felder `syncId`, `path` und `offset`.
     * Vollständig angekommen und geprüft, liegt die Datei sofort in ihrer
     * Freigabe ({@see ShopSync::uploadMedia()}).
     */
    private function cmdShopMediaUpload(array $request): array
    {
        $this->requireShopKey('shopmediaupload');
        $this->requireMethod('POST', false);

        return $this->shopStep('sync', function () use ($request): array {
            $result = $this->shopSync()->uploadMedia(
                (string) ($request['syncId'] ?? ''),
                $request['path'] ?? null,
                $request['offset'] ?? null,
                $_FILES['chunk'] ?? null,
            );
            if ($result['complete']) {
                $this->shopActivity()->progress('sync', [], ['stored' => 1]);
            }

            return $result;
        });
    }

    /**
     * Übernahme: schreibt die Lieferung in die Webseite, löscht nicht mehr
     * Geliefertes und setzt die Bau-Markierung. Gebaut wird danach — vom Cron
     * oder auf Anstoß mit shopbuild.
     */
    private function cmdShopCommit(array $request): array
    {
        $this->requireShopKey('shopcommit');
        $this->requireMethod('POST', false);
        @set_time_limit(300);

        return $this->shopStep('sync', function () use ($request): array {
            $result = $this->shopSync()->commit((string) ($request['syncId'] ?? ''));
            $this->logger->info(sprintf(
                'Shop-Anbindung: Lieferung übernommen (%d geschrieben, %d gelöscht, %d unverändert)',
                $result['written'],
                $result['deleted'],
                $result['unchanged'],
            ));
            $this->shopActivity()->finish('sync', true, [
                'written' => $result['written'],
                'deleted' => $result['deleted'],
                'unchanged' => $result['unchanged'],
            ]);

            return $result;
        });
    }

    /**
     * KI-Assistent: führt einen Gesprächszug mit Claude aus (Werkzeugaufrufe
     * laufen über FileService/MountResolver, also mit denselben Rechten und
     * derselben Einsperrung wie alle Datei-Befehle).
     */
    private function cmdAssistant(array $request): array
    {
        $this->requireAuth();
        $this->requireMethod('POST');
        if ($this->ai['apiKey'] === null) {
            throw new ApiException('ECONFIG', 409, 'AI-NOT-CONFIGURED');
        }

        $messages = $request['messages'] ?? null;
        if (!is_array($messages) || $messages === []) {
            throw ApiException::badRequest('PARAM-MISSING', ['messages']);
        }
        $locale = (string) ($request['locale'] ?? 'de');
        // „draft" ist ein Ja mit Aufschub: ausführen, aber als Entwurf zur
        // Freigabe statt live (siehe AssistantService::resolvePending).
        $confirm = $request['confirm'] ?? null;
        if ($confirm !== null && !in_array($confirm, ['allow', 'draft', 'reject'], true)) {
            throw ApiException::badRequest('PARAM-INVALID', ['confirm']);
        }
        // Optionaler Kontext: im Editor geöffnete Datei und im Dateimanager
        // angezeigtes Verzeichnis (jeweils lesbarer Pfad).
        $openFilePath = trim((string) ($request['openFilePath'] ?? '')) ?: null;
        $openDirPath = trim((string) ($request['openDirPath'] ?? '')) ?: null;

        // Sitzungsbezogene Auswahl aus dem Panel: übersteuert Modell und
        // Schreibmodus nur für diesen Lauf (die INI bleibt unberührt). Ein
        // ungültiger Schreibmodus fällt auf den konfigurierten zurück; ein
        // leeres oder nicht unterstütztes Modell ebenso.
        $writeModeReq = strtolower(trim((string) ($request['writeMode'] ?? '')));
        $writeModeOverride = in_array($writeModeReq, self::AI_WRITE_MODES, true) ? $writeModeReq : null;
        $modelOverride = trim((string) ($request['model'] ?? ''));
        $modelOverride = AiModels::isSupported($modelOverride) ? $modelOverride : null;
        // „Nicht mehr fragen": Der Benutzer hat die Bestätigungen für den Rest
        // dieses Auftrags vorab erteilt. Gilt nur für diesen Zug — der Client
        // schickt den Schalter mit, solange der Auftrag läuft, und lässt ihn
        // danach weg (zustandsloses Backend).
        $autoConfirm = !empty($request['autoConfirm']);

        // Termin für einen Entwurf („Termin festlegen" statt bloßem „Später
        // veröffentlichen"). Wie bei der Freigabe in der Warteschlange zählt nur
        // ein KÜNFTIGER Zeitpunkt; alles andere heißt „ohne Termin ablegen".
        $publishTs = $confirm === 'draft' && is_string($request['publishDate'] ?? null)
            ? strtotime(trim((string) $request['publishDate']))
            : false;
        $draftPublishAt = ($publishTs !== false && $publishTs > time()) ? gmdate('c', $publishTs) : null;

        // Der Werkzeug-Loop kann mehrere API-Aufrufe nacheinander machen, und
        // ein einzelner Schreibvorgang läuft bei langen Seiten mehrere Minuten
        // (der AnthropicClient streamt und bricht erst bei echtem Stillstand
        // ab). Großzügig bemessen; die harte Grenze setzt ohnehin der Webserver.
        @set_time_limit(600);

        return $this->assistantService($writeModeOverride, $modelOverride, 'ai', $draftPublishAt, $autoConfirm)->run(
            $messages,
            $confirm === null ? null : (string) $confirm,
            $locale,
            $openFilePath,
            $openDirPath,
        );
    }

    /**
     * assistantping — Bereitschaftsprüfung des KI-Assistenten. Ein GET auf
     * /v1/models (ohne Token-Verbrauch) verifiziert, dass die Claude-API
     * erreichbar und der hinterlegte Schlüssel gültig ist. Erfolg → ready:true;
     * bei Problemen wirft ping() den passenden Fehler (Erreichbarkeit/Schlüssel).
     *
     * @return array{ready: bool}
     */
    private function cmdAssistantPing(): array
    {
        $this->requireAuth();
        if ($this->ai['apiKey'] === null) {
            throw new ApiException('ECONFIG', 409, 'AI-NOT-CONFIGURED');
        }

        (new AnthropicClient((string) $this->ai['apiKey']))->ping();

        return ['ready' => true];
    }

    /**
     * Baut den KI-Assistenten mit der aktuellen [ai]-Konfiguration. Nur bei
     * vorhandenem API-Schlüssel aufrufen (der Client verlangt einen). Das
     * Werkzeug get_file_report wird nur eingehängt, wenn Pro-Lizenz und
     * Hugo-Projekt vorliegen (sonst gibt es keinen Audit-/Content-Bericht).
     */
    private function assistantService(?string $writeModeOverride = null, ?string $modelOverride = null, string $draftOrigin = 'ai', ?string $draftPublishAt = null, bool $autoConfirm = false): AssistantService
    {
        // Interaktiver Assistent nutzt `model`; der Cron-Verbesserer reicht sein
        // eigenes Modell (`model_cron`) als Override durch.
        $model = $modelOverride ?? $this->ai['model'];
        // get_file_report und der Bearbeitungs-Vermerk brauchen beide das
        // Content-Qualitäts-Feature (Pro-Lizenz + Hugo-Projekt).
        $contentAware = $this->hugo !== null && $this->license()->isPro();
        $fileReport = $contentAware
            ? fn (string $fileId): array => $this->buildFileReportById($fileId)
            : null;
        // Der Vermerk hält fest, welches Modell die Verbesserung geschrieben hat.
        $onWrite = $contentAware
            ? fn (string $fileId) => $this->markFileImproved($fileId, $model)
            : null;

        // Entwurfsweg der gestaffelten Veröffentlichung. Er wird bereitgestellt,
        // sobald ein Hugo-Projekt existiert — ohne eines gibt es kein
        // draft/publishDate und damit keine Warteschlange. GENUTZT wird er
        // entweder immer (Modus auto: Cron oder so konfigurierter interaktiver
        // Assistent) oder auf ausdrücklichen Wunsch je Schreibvorgang (Modus
        // confirm, Antwort „draft" — „später veröffentlichen"). Diese
        // Unterscheidung trifft der AssistantService anhand des Schreibmodus.
        // $draftPublishAt terminiert den so entstehenden Entwurf gleich mit
        // („Termin festlegen" im Bestätigungsfeld); ohne Angabe landet er
        // undatiert in der Warteschlange.
        $mode = $writeModeOverride ?? $this->ai['writeMode'];
        $draftSink = $this->hugo !== null
            ? fn (Mount $m, string $rel, string $abs, string $content) => $this->stashDraft($m, $rel, $abs, $content, $draftOrigin, $model, $draftPublishAt)
            : null;

        return new AssistantService(
            new AnthropicClient((string) $this->ai['apiKey']),
            $model,
            $mode,
            $this->resolver,
            $this->files,
            $fileReport,
            $onWrite,
            $draftSink,
            // Vorab erteilte Bestätigung („nicht mehr fragen"): setzt nur die
            // Bestätigungspause aus, nicht den Schreibmodus — der bestimmt
            // weiterhin, ob live geschrieben oder ein Entwurf abgelegt wird.
            $autoConfirm,
        );
    }

    /**
     * Speicherverzeichnis der Freigabe-Entwürfe (je Webseite getrennt).
     * Setzt ein Hugo-Projekt voraus (der Schlüssel leitet sich aus source ab).
     */
    private function reviewStore(): ReviewStore
    {
        if ($this->hugo === null) {
            throw new ApiException('ECONFIG', 409, 'REVIEW-NO-PROJECT');
        }

        return new ReviewStore(__DIR__ . '/../var/review/' . sha1((string) $this->hugo['source']));
    }

    /**
     * Legt einen Freigabe-Entwurf für die Datei (mount/rel) ab: hält den
     * vollständigen Vorschlag fest, ohne die Live-Datei zu berühren. Ein bereits
     * offener Entwurf derselben Datei wird ersetzt.
     *
     * `author` hält fest, wer den Entwurf ausgelöst hat — beim manuellen Entwurf
     * und beim interaktiven Assistenten der angemeldete Benutzer, im Cron null
     * (dort gibt es keine Session). Der Client beschriftet damit die Herkunft.
     *
     * Mit `$publishAt` (ISO 8601, künftig) entsteht der Entwurf gleich
     * TERMINIERT — als hätte der Benutzer ihn in der Warteschlange freigegeben
     * und datiert. Die Live-Datei bleibt bis zum Termin unverändert; getauscht
     * wird sie vom verzögerten Austausch ({@see applyDueDrafts()}).
     */
    private function stashDraft(Mount $mount, string $rel, string $abs, string $content, string $origin, ?string $model = null, ?string $publishAt = null): void
    {
        $exists = is_file($abs);
        $user = $this->auth->currentUser();
        $this->reviewStore()->put([
            // Nur setzen, wenn terminiert — ein leeres Feld gälte der
            // Warteschlange sonst als „geplant, aber ohne Zeitpunkt".
            ...($publishAt !== null ? ['publishAt' => $publishAt] : []),
            'key' => ReviewStore::keyFor($mount->name(), $rel),
            'mount' => $mount->name(),
            'rel' => $rel,
            'fileId' => $this->resolver->encodeId($mount->name(), $rel),
            'origin' => $origin,
            'author' => is_string($user['name'] ?? null) ? (string) $user['name'] : null,
            'isNew' => !$exists,
            'proposedContent' => $content,
            'baseMtime' => $exists ? (int) (filemtime($abs) ?: 0) : null,
            'createdAt' => gmdate('c'),
            'model' => $model,
        ]);
    }

    /**
     * reviewsave — legt den übergebenen Inhalt manuell als Freigabe-Entwurf ab
     * (der Entwurf-Button neben „Speichern"). Schreibt NICHT in die Live-Datei.
     */
    private function cmdReviewSave(array $request): array
    {
        $this->requireAuth();
        $this->requireMethod('POST');
        $r = $this->resolver->resolve($this->requireParam($request, 'target'), false);
        $this->requirePermission($r['mount'], 'write');

        $content = $request['content'] ?? null;
        if (!is_string($content)) {
            throw ApiException::badRequest('PARAM-MISSING', ['content']);
        }
        $this->stashDraft($r['mount'], $r['rel'], $r['abs'], $content, 'user');

        return ['saved' => true, 'key' => ReviewStore::keyFor($r['mount']->name(), $r['rel'])];
    }

    /** reviewlist — offene Entwürfe (ohne Inhalt) für die Freigabe-Warteschlange. */
    private function cmdReviewList(): array
    {
        $this->requireAuth();

        return ['drafts' => $this->reviewStore()->list()];
    }

    /**
     * reviewget — vollständiger Entwurf samt aktuellem Live-Inhalt (für die
     * Diff-Ansicht). Bei neuen Seiten fehlt das Original (original = null).
     */
    private function cmdReviewGet(array $request): array
    {
        $this->requireAuth();
        $draft = $this->reviewStore()->get($this->requireParam($request, 'key'));

        $original = null;
        try {
            $r = $this->resolver->resolve((string) ($draft['fileId'] ?? ''), true);
            $original = (string) $this->files->readText($r['mount'], $r['abs'])['content'];
        } catch (Throwable) {
            $original = null; // Quelle fehlt/nicht lesbar (neue Seite o. Ä.)
        }
        $draft['original'] = $original;

        return $draft;
    }

    /**
     * reviewapprove — gibt einen Entwurf frei. Zwei Fälle:
     *
     *  - OHNE (bzw. mit vergangenem) `publishDate`: sofort — der Entwurf wird in
     *    die Live-Datei geschrieben (draft:false) und entfernt.
     *  - MIT künftigem `publishDate` (ISO 8601): terminiert — der Entwurf bleibt
     *    mit dem Feld `publishAt` im Speicher, die Live-Datei bleibt UNVERÄNDERT.
     *    Die alte Fassung bleibt so bis zum Termin veröffentlicht; ein Build
     *    tauscht die Datei erst, wenn der Zeitpunkt erreicht ist (verzögerter
     *    Austausch, {@see applyDueDrafts()}). Kein `publishDate` im Front Matter.
     *
     * Mit force=true entfällt die Konfliktprüfung gegen den Live-Stand (nur beim
     * sofortigen Schreiben relevant).
     */
    private function cmdReviewApprove(array $request): array
    {
        $this->requireAuth();
        $this->requireMethod('POST');
        $draft = $this->reviewStore()->get($this->requireParam($request, 'key'));

        $r = $this->resolver->resolve((string) ($draft['fileId'] ?? ''), false);
        $this->requirePermission($r['mount'], 'write');

        // Künftiger Termin? Dann nur vormerken (verzögerter Austausch), nicht schreiben.
        $publishDate = $request['publishDate'] ?? null;
        $swapTs = is_string($publishDate) && trim($publishDate) !== '' ? strtotime(trim($publishDate)) : false;
        if ($swapTs !== false && $swapTs > time()) {
            $draft['publishAt'] = gmdate('c', $swapTs);
            $this->reviewStore()->put($draft);
            $this->logger->info(sprintf(
                'Freigabe terminiert: %s/%s (Austausch %s)',
                (string) ($draft['mount'] ?? ''),
                (string) ($draft['rel'] ?? ''),
                $draft['publishAt'],
            ));

            return ['scheduled' => true, 'key' => (string) $draft['key'], 'publishAt' => $draft['publishAt']];
        }

        // Sofort: Konfliktschutz gegen den zwischenzeitlichen Live-Stand.
        $force = (bool) ($request['force'] ?? false);
        $expected = (!$force && is_int($draft['baseMtime'] ?? null)) ? (int) $draft['baseMtime'] : null;
        $meta = $this->applyDraftLive($draft, $r, $expected);

        $this->logger->info(sprintf(
            'Entwurf freigegeben: %s/%s',
            (string) ($draft['mount'] ?? ''),
            (string) ($draft['rel'] ?? ''),
        ));

        return ['approved' => true, 'key' => (string) $draft['key'], 'file' => $meta];
    }

    /**
     * Schreibt den Inhalt eines Entwurfs in seine Live-Datei (draft:false, KEIN
     * publishDate), vermerkt KI-/Cron-Bearbeitungen und entfernt den Entwurf.
     * Gemeinsame Logik der sofortigen Freigabe und des terminierten Austauschs.
     *
     * @param array<string, mixed>                       $draft
     * @param array{mount: Mount, abs: string, rel: string} $r
     */
    private function applyDraftLive(array $draft, array $r, ?int $expectedMtime = null): array
    {
        $content = FrontMatter::setDraft((string) ($draft['proposedContent'] ?? ''), false);
        $meta = $this->files->writeText($r['mount'], $r['rel'], $r['abs'], $content, $expectedMtime);

        if (in_array((string) ($draft['origin'] ?? ''), ['ai', 'cron'], true)) {
            $model = is_string($draft['model'] ?? null) ? (string) $draft['model'] : null;
            $this->markFileImproved((string) ($draft['fileId'] ?? ''), $model);
        }

        $this->reviewStore()->delete((string) $draft['key']);

        return $meta;
    }

    /**
     * Verzögerter Austausch der gestaffelten Veröffentlichung: schreibt alle
     * terminierten Entwürfe, deren `publishAt` erreicht ist, in ihre Live-Datei
     * und entfernt sie. Bis dahin bleibt die alte Fassung unverändert und wird
     * weiter gebaut. Wird vor jedem Build ausgeführt ({@see runHugoBuild()}), im
     * Web wie im Cron. Ein Fehler an einer Datei bricht die übrigen nicht ab.
     *
     * @return array{applied: list<array{key: string, rel: string}>}
     */
    public function applyDueDrafts(): array
    {
        if ($this->hugo === null) {
            return ['applied' => []];
        }
        $store = $this->reviewStore();
        $now = time();
        $applied = [];
        foreach ($store->list() as $meta) {
            $publishAt = $meta['publishAt'] ?? null;
            if (!is_string($publishAt) || $publishAt === '') {
                continue; // noch offen zur Freigabe (kein Termin)
            }
            $ts = strtotime($publishAt);
            if ($ts === false || $ts > $now) {
                continue; // Termin noch nicht erreicht
            }
            $key = (string) ($meta['key'] ?? '');
            try {
                $draft = $store->get($key); // vollständig inkl. proposedContent
                $r = $this->resolver->resolve((string) ($draft['fileId'] ?? ''), false);
                if (!$r['mount']->allows('write')) {
                    $this->logger->warning("Terminierter Austausch übersprungen (Mount schreibgeschützt): {$key}");
                    continue;
                }
                // Cron kann keine Konflikte bestätigen — der terminierte Stand
                // gewinnt; eine zwischenzeitliche Live-Änderung wird nur vermerkt.
                if (is_int($draft['baseMtime'] ?? null) && is_file($r['abs']) && (int) @filemtime($r['abs']) !== (int) $draft['baseMtime']) {
                    $this->logger->warning(sprintf('Terminierter Austausch überschreibt zwischenzeitliche Änderung: %s/%s', (string) ($draft['mount'] ?? ''), (string) ($draft['rel'] ?? '')));
                }
                $this->applyDraftLive($draft, $r);
                $applied[] = ['key' => $key, 'rel' => (string) ($draft['rel'] ?? '')];
                $this->logger->info(sprintf('Terminierter Austausch: %s/%s', (string) ($draft['mount'] ?? ''), (string) ($draft['rel'] ?? '')));
            } catch (Throwable $e) {
                $this->logger->warning("Terminierter Austausch fehlgeschlagen ({$key}): " . $e->getMessage());
            }
        }

        return ['applied' => $applied];
    }

    /** reviewdiscard — verwirft einen Entwurf; die Live-Datei bleibt unberührt. */
    private function cmdReviewDiscard(array $request): array
    {
        $this->requireAuth();
        $this->requireMethod('POST');
        $key = $this->requireParam($request, 'key');
        $this->reviewStore()->get($key); // 404, falls unbekannt
        $this->reviewStore()->delete($key);

        return ['discarded' => true, 'key' => $key];
    }

    /**
     * Bringt die Antwort von /v1/verify in die Form, die der Client erwartet.
     * Gemeinsam genutzt von {@see cmdServiceVerify()} (Konfigurationsdialog,
     * Kontingentanzeige der Live-Analyse) und {@see cmdStatusCheck()}
     * (Systemstatus) — beide sollen dieselben Zahlen zeigen.
     *
     * @param array<string, mixed> $info
     * @return array{valid: bool, name: string, quotaLimit: ?int, quotaUsed: ?float, quotaRemaining: ?float, quotaExceeded: bool, features: array<string, bool>}
     */
    private static function normalizeServiceInfo(array $info): array
    {
        return [
            'valid' => true,
            'name' => (string) ($info['name'] ?? ''),
            // quotaLimit === null bedeutet beim Dienst „unbegrenzt“ — nicht 0.
            'quotaLimit' => isset($info['quotaLimit']) ? (int) $info['quotaLimit'] : null,
            'quotaUsed' => isset($info['quotaUsed']) ? (float) $info['quotaUsed'] : null,
            'quotaRemaining' => isset($info['quotaRemaining']) ? (float) $info['quotaRemaining'] : null,
            'quotaExceeded' => (bool) ($info['quotaExceeded'] ?? false),
            // Je Schlüssel freigeschaltete Dienst-Funktionen (z. B. transcribe,
            // crux). Der Systemstatus listet die aktiven auf.
            'features' => self::serviceFeatures($info['features'] ?? null),
        ];
    }

    /**
     * Reduziert die `features`-Map aus /v1/verify auf boolesche Flags. Der Dienst
     * meldet sie als key→bool; wir übernehmen jeden bekannten wie unbekannten
     * Namen, aber nur echte Boolean-Werte. So erscheint eine künftige Funktion
     * (etwa `crux`) automatisch im Status, sobald der Dienst sie meldet — ohne
     * hier nachzuziehen.
     *
     * @param mixed $features
     * @return array<string, bool>
     */
    private static function serviceFeatures(mixed $features): array
    {
        if (!is_array($features)) {
            return [];
        }
        $out = [];
        foreach ($features as $name => $enabled) {
            if (is_string($name) && is_bool($enabled)) {
                $out[$name] = $enabled;
            }
        }

        return $out;
    }

    /** Baut den SMTP-Mailer aus der [mail]-Konfiguration (setzt configured voraus). */
    private function buildMailer(): Mailer
    {
        return new Mailer(
            (string) $this->mail['host'],
            (int) $this->mail['port'],
            (string) $this->mail['security'],
            $this->mail['user'],
            $this->mail['pass'],
            (string) $this->mail['from'],
        );
    }

    /**
     * Liefert die aktuellen, ROHEN (nicht aufgelösten) Konfigurationswerte aus
     * der hugocms.ini zum Vorbefüllen des Umkonfigurations-Formulars. Die
     * Anmeldedaten ([auth]) werden bewusst NICHT zurückgegeben.
     */
    private function cmdConfig(): array
    {
        // Nur LESEN — das darf jedes angemeldete Konto. Für Redakteure enthält
        // die Antwort keine Geheimnisse (Schlüssel und Passwörter erscheinen
        // nur als „…Configured"-Flag). Administratoren (config.manage) bekommen
        // die hinterlegten Schlüssel und das SMTP-Passwort zusätzlich im
        // Klartext — zum erneuten Kopieren und zur Fehlersuche; die Ansicht
        // zeigt sie in Passwortfeldern mit Augen-Symbol. Geschrieben wird
        // über cmdReconfigure, und das verlangt config.manage.
        $this->requireAuth();
        if ($this->configPath === null) {
            throw new ApiException('ECONFIG', 409, 'RECONFIGURE-UNAVAILABLE');
        }
        $raw = Config::raw($this->configPath);

        $secrets = [];
        if ($this->auth->can('config.manage')) {
            $secrets = [
                'aiApiKey'     => trim((string) ($raw['ai']['api_key'] ?? '')),
                'speechKey'    => trim((string) ($raw['services']['service_key'] ?? $raw['services']['speech_key'] ?? '')),
                'pagespeedKey' => trim((string) ($raw['services']['pagespeed_key'] ?? '')),
                'mailPass'     => trim((string) ($raw['mail']['smtp_pass'] ?? '')),
            ];
        }

        return [
            ...$secrets,
            // Anmeldeverfahren. `authUserCount` sagt dem Dialog, ob beim Wechsel
            // auf multiuser noch ein Konto aus dem Einzelbenutzer entsteht oder
            // ob bereits Konten liegen (dann gelten die).
            'authDriver'    => strtolower(trim((string) ($raw['auth']['driver'] ?? 'singleuser'))),
            'authDrivers'   => self::AUTH_DRIVERS,
            'authUserCount' => count((new UserStore(dirname($this->configPath) . '/users'))->all()),
            'sessionPath' => $raw['session']['path'] ?? '',
            'logFile'     => $raw['log']['file'] ?? '',
            'logLevel'    => $raw['log']['level'] ?? 'warning',
            'hugoBin'     => $raw['hugo']['bin'] ?? '',
            'hugoClean'   => filter_var($raw['hugo']['clean'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'logLevels'   => self::LOG_LEVELS,
            // KI-Assistent: Status + Modus/Modelle; der API-Schlüssel selbst nur
            // für Administratoren (siehe $secrets oben).
            // Cron-/Audit-Modell leer = „wie Assistenten-Modell" (Fallback).
            'aiConfigured' => trim((string) ($raw['ai']['api_key'] ?? '')) !== '',
            // Ältere Kennungen aus dem Bestand erscheinen gleich als ihr
            // unterstützter Nachfolger — so, wie sie auch wirken.
            'aiModel'      => AiModels::resolve((string) ($raw['ai']['model'] ?? '')),
            'aiModelCron'  => trim((string) ($raw['ai']['model_cron'] ?? '')) === '' ? '' : AiModels::resolve((string) $raw['ai']['model_cron']),
            'aiModelAudit' => trim((string) ($raw['ai']['model_audit'] ?? '')) === '' ? '' : AiModels::resolve((string) $raw['ai']['model_audit']),
            'aiWriteMode'  => $raw['ai']['write_mode'] ?? 'confirm',
            'aiWriteModes' => self::AI_WRITE_MODES,
            // Hinterlegte Modell-Auswahl (leer = der Client nutzt seine eigene
            // Liste). Der Aktualisieren-Knopf im Dialog füllt sie über /aimodels.
            'aiModels'     => Config::normalizeModels($raw['ai']['models'] ?? ''),
            // seo-success-Dienst (Pro): Status + Basis-URL; der Schlüssel selbst
            // nur für Administratoren. Leere URL → der Client füllt den Standard
            // vor. Neue Namen (service_*) mit Rückfall auf die alten (speech_*).
            'speechConfigured' => trim((string) ($raw['services']['service_key'] ?? $raw['services']['speech_key'] ?? '')) !== '',
            'speechUrl'        => $raw['services']['service_url'] ?? $raw['services']['speech_url'] ?? '',
            // PageSpeed-Check: Status des optionalen (globalen) Google-Schlüssels
            // (der Schlüssel selbst nur für Administratoren). Die zu messende Live-Adresse steht
            // dagegen pro Webseite in der Mount-Konfiguration und wird im Panel
            // gesetzt, nicht hier.
            'pagespeedConfigured' => trim((string) ($raw['services']['pagespeed_key'] ?? '')) !== '',
            // Search Console: ob ein Google-Dienstkonto hinterlegt ist, und
            // dessen Adresse — sie ist kein Geheimnis, der Administrator muss
            // sie in der Search Console als Nutzer eintragen. Der private
            // Schlüssel wird NIE zurückgegeben, auch nicht an Administratoren:
            // Er lässt sich nur durch Einfügen einer neuen Schlüsseldatei ersetzen.
            'gscConfigured' => trim((string) ($raw['services']['gsc_client_email'] ?? '')) !== ''
                && trim((string) ($raw['services']['gsc_private_key'] ?? '')) !== '',
            'gscClientEmail' => trim((string) ($raw['services']['gsc_client_email'] ?? '')),
            // E-Mail-Versand (Gesundheitscheck): alle Werte; das Passwort selbst
            // nur für Administratoren, mailPassConfigured für alle.
            'mailHost'           => $raw['mail']['smtp_host'] ?? '',
            'mailPort'           => $raw['mail']['smtp_port'] ?? '',
            'mailSecurity'       => $raw['mail']['smtp_security'] ?? '',
            'mailSecurities'     => self::MAIL_SECURITIES,
            'mailUser'           => $raw['mail']['smtp_user'] ?? '',
            'mailFrom'           => $raw['mail']['from'] ?? '',
            'mailTo'             => $raw['mail']['to'] ?? '',
            'mailPassConfigured' => trim((string) ($raw['mail']['smtp_pass'] ?? '')) !== '',
            // SEO-Bericht: zusätzliche Ausschluss-Präfixe (eine je Zeile fürs
            // Formular). Die fest verdrahteten Ausschlüsse stehen NICHT darin.
            'seoExcludePrefixes' => implode("\n", Config::normalizeExcludePrefixes(
                (string) ($raw['seo_report']['exclude_prefixes'] ?? ''),
            )),
            // SEO-Bericht: einzelne ausgeschlossene Dateien (eine je Zeile).
            'seoExcludeFiles' => implode("\n", Config::normalizeExcludeFiles(
                (string) ($raw['seo_report']['exclude_files'] ?? ''),
            )),
            // Texteditor: zusätzlich freigegebene Endungen (kommagetrennt) und
            // die eingebauten, damit der Dialog sie im Hinweis nennen kann.
            'editorExtraEditable' => implode(', ', Config::normalizeExtensions(
                (string) ($raw['editor']['extra_editable'] ?? ''),
            )),
            'editorDefaultEditable' => FileService::DEFAULT_EDITABLE,
            // Verzeichnisauswahl: freigegebene Einstiegspunkte (eine je Zeile);
            // leer = abgeleitet.
            'systemBrowseRoots' => implode("\n", Config::normalizeBrowseRoots(
                (string) ($raw['system']['browse_roots'] ?? ''),
            )),
        ];
    }

    /**
     * Schreibt die hugocms.ini im laufenden Betrieb neu — Sitzungsverzeichnis,
     * Logdatei, Log-Stufe und Hugo-Programm. Die [auth]-Sektion bleibt über
     * Config::updateSections wörtlich erhalten. Pfadänderungen (Session/Log)
     * greifen erst beim nächsten Request.
     */
    private function cmdReconfigure(array $request): array
    {
        $this->requireConfigAdmin();
        $this->requireMethod('POST');
        if ($this->configPath === null) {
            throw new ApiException('ECONFIG', 409, 'RECONFIGURE-UNAVAILABLE');
        }

        $sessionPath = self::cleanConfigValue($request['sessionPath'] ?? '', 'sessionPath', true);
        $logFile     = self::cleanConfigValue($request['logFile'] ?? '', 'logFile', true);
        $logLevel    = strtolower(trim((string) ($request['logLevel'] ?? '')));
        if (!in_array($logLevel, self::LOG_LEVELS, true)) {
            throw ApiException::badRequest('SETUP-LOG-LEVEL-INVALID', [implode(', ', self::LOG_LEVELS)]);
        }
        $hugoBin = self::cleanConfigValue($request['hugoBin'] ?? '', 'hugoBin', false);
        $hugoClean = filter_var($request['hugoClean'] ?? false, FILTER_VALIDATE_BOOLEAN);

        // Anmeldeverfahren (optional; fehlt das Feld, bleibt alles wie es ist).
        $authSection = $this->authSectionForDriver($request['authDriver'] ?? null);

        // KI-Assistent. Der API-Schlüssel ist ein Geheimnis: ein leeres Feld
        // lässt den bestehenden unverändert; nur eine Eingabe ersetzt ihn.
        $aiWriteMode = strtolower(trim((string) ($request['aiWriteMode'] ?? 'confirm')));
        if (!in_array($aiWriteMode, self::AI_WRITE_MODES, true)) {
            $aiWriteMode = 'confirm';
        }
        $aiModel = self::cleanConfigValue($request['aiModel'] ?? '', 'aiModel', false);
        $aiModelCron = self::cleanConfigValue($request['aiModelCron'] ?? '', 'aiModelCron', false);
        $aiModelAudit = self::cleanConfigValue($request['aiModelAudit'] ?? '', 'aiModelAudit', false);
        $aiKeyNew = self::cleanConfigValue($request['aiApiKey'] ?? '', 'aiApiKey', false);
        $existingAi = Config::raw($this->configPath)['ai'] ?? [];
        $apiKey = $aiKeyNew !== '' ? $aiKeyNew : trim((string) ($existingAi['api_key'] ?? ''));
        // Nur unterstützte Modelle landen in der INI; ein älteres aus dem
        // Bestand wird dabei auf das aktuelle seiner Reihe umgeschrieben.
        $model = AiModels::resolve($aiModel !== '' ? $aiModel : (string) ($existingAi['model'] ?? ''));

        // Cron-/Audit-Modell nur schreiben, wenn ausdrücklich gewählt; leer
        // bedeutet „wie Assistenten-Modell" — dann bleibt der Schlüssel weg und
        // Config::aiSection() fällt auf `model` zurück.
        $aiSection = ['api_key' => $apiKey, 'model' => $model];
        if ($aiModelCron !== '') {
            $aiSection['model_cron'] = AiModels::resolve($aiModelCron);
        }
        if ($aiModelAudit !== '') {
            $aiSection['model_audit'] = AiModels::resolve($aiModelAudit);
        }
        $aiSection['write_mode'] = $aiWriteMode;
        // Die abgerufene Modell-Liste gehört nicht ins Formular; sie wird hier
        // aus dem Bestand übernommen, sonst löschte jedes Speichern sie.
        $existingModels = Config::normalizeModels($existingAi['models'] ?? '');
        if ($existingModels !== []) {
            $aiSection['models'] = implode(',', $existingModels);
        }

        // Spracheingabe (Pro-Dienst). Der Schlüssel ist ein Geheimnis: ein leeres
        // Feld lässt den bestehenden unverändert. Die URL ist die Basis-Adresse
        // des Dienstes (der Endpunkt wird beim Aufruf angehängt); fehlt sie,
        // gilt der Standard.
        $speechUrl = self::cleanConfigValue($request['speechUrl'] ?? '', 'speechUrl', false);
        if ($speechUrl === '') {
            $speechUrl = 'https://api.hugocms.com/';
        }
        $speechKeyNew = self::cleanConfigValue($request['speechKey'] ?? '', 'speechKey', false);
        $existingServices = Config::raw($this->configPath)['services'] ?? [];
        // Bestand mit Rückfall lesen (service_* neu, speech_* alt), damit
        // „leer = unverändert" den vorhandenen Schlüssel unter beiden Namen erhält.
        $speechKey = $speechKeyNew !== '' ? $speechKeyNew : trim((string) ($existingServices['service_key'] ?? $existingServices['speech_key'] ?? ''));

        // PageSpeed-Check: der (globale) Google-Schlüssel ist ein Geheimnis
        // (leeres Feld = unverändert) UND optional. Die zu messende Adresse steht
        // pro Webseite in der Mount-Konfiguration und wird im Panel gesetzt, nicht
        // hier.
        $pagespeedKeyNew = self::cleanConfigValue($request['pagespeedKey'] ?? '', 'pagespeedKey', false);
        $pagespeedKey = $pagespeedKeyNew !== '' ? $pagespeedKeyNew : trim((string) ($existingServices['pagespeed_key'] ?? ''));

        // [services] aus beiden Diensten zusammensetzen — jeder Schlüssel nur bei
        // Bedarf, damit keine leeren Einträge in der INI landen. Ohne jeglichen
        // Wert entfällt die Sektion.
        $servicesSection = [];
        if ($speechKey !== '') {
            // Neutrale Namen schreiben; ein etwaiger alter speech_*-Eintrag
            // verschwindet, weil updateSections die Sektion vollständig ersetzt.
            $servicesSection['service_key'] = $speechKey;
            $servicesSection['service_url'] = $speechUrl;
        }
        if ($pagespeedKey !== '') {
            $servicesSection['pagespeed_key'] = $pagespeedKey;
        }

        // Search Console: Google-Dienstkonto. Eingefügt wird die JSON-
        // Schlüsseldatei; übernommen werden daraus nur Adresse und privater
        // Schlüssel (einzeilig, siehe SearchConsoleClient::parseKeyFile). Leeres
        // Feld = unverändert; `gscRemove` entfernt den Zugang ausdrücklich.
        $gscKeyFile = trim((string) ($request['gscKeyFile'] ?? ''));
        $gscEmail = trim((string) ($existingServices['gsc_client_email'] ?? ''));
        $gscKey = trim((string) ($existingServices['gsc_private_key'] ?? ''));
        if ($gscKeyFile !== '') {
            $parsed = SearchConsoleClient::parseKeyFile($gscKeyFile);
            $gscEmail = $parsed['clientEmail'];
            $gscKey = $parsed['privateKey'];
        } elseif (filter_var($request['gscRemove'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $gscEmail = $gscKey = '';
        }
        if ($gscEmail !== '' && $gscKey !== '') {
            $servicesSection['gsc_client_email'] = $gscEmail;
            $servicesSection['gsc_private_key'] = $gscKey;
        }

        // E-Mail-Versand (Gesundheitscheck). Das SMTP-Passwort ist ein Geheimnis:
        // ein leeres Feld lässt das bestehende unverändert. Die Sektion wird nur
        // geschrieben, wenn Server, Absender und Empfänger gesetzt sind — sonst
        // ist der Versand aus. Nutzer/Passwort nur bei gesetztem Nutzer (sonst
        // keine Authentifizierung, offenes Relay).
        $mailHost = self::cleanConfigValue($request['mailHost'] ?? '', 'mailHost', false);
        $mailFrom = self::cleanConfigValue($request['mailFrom'] ?? '', 'mailFrom', false);
        $mailTo   = self::cleanConfigValue($request['mailTo'] ?? '', 'mailTo', false);
        $mailUser = self::cleanConfigValue($request['mailUser'] ?? '', 'mailUser', false);
        $mailSecurity = strtolower(trim((string) ($request['mailSecurity'] ?? 'tls')));
        if (!in_array($mailSecurity, self::MAIL_SECURITIES, true)) {
            $mailSecurity = 'tls';
        }
        $mailPort = (int) ($request['mailPort'] ?? 0);
        $mailPassNew = self::cleanConfigValue($request['mailPass'] ?? '', 'mailPass', false);
        $existingMail = Config::raw($this->configPath)['mail'] ?? [];
        $mailPass = $mailPassNew !== '' ? $mailPassNew : trim((string) ($existingMail['smtp_pass'] ?? ''));

        $mailSection = null;
        if ($mailHost !== '' && $mailFrom !== '' && $mailTo !== '') {
            $mailSection = [
                'smtp_host'     => $mailHost,
                'smtp_security' => $mailSecurity,
                'from'          => $mailFrom,
                'to'            => $mailTo,
            ];
            if ($mailPort > 0) {
                $mailSection['smtp_port'] = (string) $mailPort;
            }
            if ($mailUser !== '') {
                $mailSection['smtp_user'] = $mailUser;
                if ($mailPass !== '') {
                    $mailSection['smtp_pass'] = $mailPass;
                }
            }
        }

        // SEO-Bericht: zusätzliche Ausschlüsse (global). Dieselbe Sektion gibt es
        // webseitenspezifisch in der Mount-Konfiguration (cmdProjectReconfigure).
        $seoSection = self::seoReportSection($request);

        // [hugo]: Programmpfad und optional clean = true (--cleanDestinationDir).
        // Ohne Programm keine Sektion (kein Build); clean nur schreiben, wenn
        // gesetzt, damit die INI ohne Bedarf schlank bleibt.
        $hugoSection = null;
        if ($hugoBin !== '') {
            $hugoSection = ['bin' => $hugoBin];
            if ($hugoClean) {
                $hugoSection['clean'] = 'true';
            }
        }

        $sections = [
            'session' => ['path' => $sessionPath],
            'log'     => ['file' => $logFile, 'level' => $logLevel],
            'hugo'    => $hugoSection,
            // Ohne API-Schlüssel keine [ai]-Sektion (Assistent aus).
            'ai'      => $apiKey === '' ? null : $aiSection,
            // Ohne konfigurierten Dienst keine [services]-Sektion.
            'services' => $servicesSection === [] ? null : $servicesSection,
            // Ohne Server/Absender/Empfänger keine [mail]-Sektion (Versand aus).
            'mail'    => $mailSection,
            // Ohne zusätzliche Präfixe/Dateien keine [seo_report]-Sektion.
            'seo_report' => $seoSection,
        ];
        // [editor] nur anfassen, wenn das Formular das Feld mitschickt — ein
        // älterer Client soll eine von Hand gepflegte Freigabe nicht löschen.
        // Ungültige Einträge verwirft die Normalisierung; ohne Eintrag entfällt
        // die Sektion.
        // [system] wie [editor]: nur anfassen, wenn das Formular das Feld schickt.
        if (array_key_exists('systemBrowseRoots', $request)) {
            $roots = Config::normalizeBrowseRoots((string) $request['systemBrowseRoots']);
            $sections['system'] = $roots === [] ? null : ['browse_roots' => implode(', ', $roots)];
        }
        if (array_key_exists('editorExtraEditable', $request)) {
            $extra = Config::normalizeExtensions((string) $request['editorExtraEditable']);
            $sections['editor'] = $extra === [] ? null : ['extra_editable' => implode(', ', $extra)];
        }
        // [auth] NUR bei einem Treiberwechsel mitgeben. Den Schlüssel immer zu
        // setzen wäre gefährlich: updateSections deutet null als „Sektion
        // entfernen" — die Anmeldedaten wären damit weg.
        if ($authSection !== null) {
            $sections = ['auth' => $authSection] + $sections;
        }
        Config::updateSections($this->configPath, $sections);
        $this->logger->info('Konfiguration aktualisiert (reconfigure).');

        return ['ok' => true];
    }

    /**
     * Baut die [seo_report]-Sektion aus den Formularfeldern seoExcludePrefixes /
     * seoExcludeFiles. Das Formular liefert sie frei (komma-/zeilengetrennt);
     * abgelegt wird normalisiert und kommagetrennt. Jeder Schlüssel nur bei
     * Bedarf, damit keine leeren Einträge in der INI landen; ohne jeden Eintrag
     * null — {@see Config::updateSections} entfernt die Sektion dann.
     *
     * Gemeinsam genutzt von der globalen hugocms.ini ({@see cmdReconfigure}) und
     * der webseitenspezifischen Mount-Konfiguration ({@see cmdProjectReconfigure}):
     * Beide Ebenen sollen dieselbe Schreibweise erzeugen. Die fest verdrahteten
     * Ausschlüsse bleiben im Code ({@see AuditRunner}) — hier nur die Zusätze.
     *
     * @param array<string, mixed> $request
     * @return ?array<string, string>
     */
    private static function seoReportSection(array $request): ?array
    {
        $prefixes = Config::normalizeExcludePrefixes((string) ($request['seoExcludePrefixes'] ?? ''));
        $files = Config::normalizeExcludeFiles((string) ($request['seoExcludeFiles'] ?? ''));

        $section = [];
        if ($prefixes !== []) {
            $section['exclude_prefixes'] = implode(', ', $prefixes);
        }
        if ($files !== []) {
            $section['exclude_files'] = implode(', ', $files);
        }

        return $section === [] ? null : $section;
    }

    /**
     * Fragt die verfügbaren Modelle bei der Anthropic-API ab (/v1/models) und
     * hinterlegt sie als `models` in der [ai]-Sektion der hugocms.ini. Danach
     * bestückt diese Liste die Auswahlfelder; ohne Eintrag gilt die fest
     * verdrahtete Liste des Clients.
     *
     * Gearbeitet wird mit dem GESPEICHERTEN Schlüssel: ein im Dialog frisch
     * eingetippter, noch nicht gespeicherter Schlüssel ist hier nicht bekannt.
     * Die übrige [ai]-Sektion bleibt wörtlich erhalten.
     *
     * @return array{models: list<string>}
     */
    private function cmdAiModels(): array
    {
        $this->requireConfigAdmin();
        $this->requireMethod('POST');
        if ($this->configPath === null) {
            throw new ApiException('ECONFIG', 409, 'RECONFIGURE-UNAVAILABLE');
        }
        if ($this->ai['apiKey'] === null) {
            throw new ApiException('ECONFIG', 409, 'AI-NOT-CONFIGURED');
        }

        $models = (new AnthropicClient((string) $this->ai['apiKey']))->listModels();

        // Bestand der Sektion übernehmen und nur `models` setzen —
        // updateSections ersetzt die Sektion als Ganzes.
        $aiSection = Config::raw($this->configPath)['ai'] ?? [];
        $aiSection = is_array($aiSection) ? $aiSection : [];
        $aiSection['models'] = implode(',', $models);
        Config::updateSections($this->configPath, ['ai' => $aiSection]);

        return ['models' => $models];
    }

    /**
     * Aktuelle Projekteinstellungen dieser WEBSEITE aus ihrer Mount-Konfiguration
     * — zum Vorbefüllen des Dialogs „Projekteinstellungen". Gegenstück zu
     * {@see cmdConfig}, das die globale hugocms.ini liest. Geliefert werden nur
     * Felder, die der Dialog auch schreiben darf: Die Mount-Sektionen selbst,
     * die Pfade aus [hugo] und die Lizenz bleiben außen vor.
     *
     * @return array<string, mixed>
     */
    private function cmdProjectConfig(): array
    {
        $this->requireAuth();
        if ($this->mountsPath === null) {
            throw new ApiException('ECONFIG', 409, 'PROJECT-CONFIG-UNAVAILABLE');
        }
        $raw = Config::raw($this->mountsPath);

        return [
            // Eine Zeile je Eintrag fürs Formular (wie im globalen Dialog).
            'seoExcludePrefixes' => implode("\n", Config::normalizeExcludePrefixes(
                (string) ($raw['seo_report']['exclude_prefixes'] ?? ''),
            )),
            'seoExcludeFiles' => implode("\n", Config::normalizeExcludeFiles(
                (string) ($raw['seo_report']['exclude_files'] ?? ''),
            )),
            // Automatikmodus des Cron-Verbesserers: bereits geprüft und
            // normalisiert aus der geladenen Konfiguration, nicht roh aus der
            // INI — so zeigt das Formular genau die Werte, die auch gelten.
            'improveAuto' => (bool) $this->improve['auto'],
            'improveWindowStart' => (string) $this->improve['windowStart'],
            'improveWindowEnd' => (string) $this->improve['windowEnd'],
            'improvePerDay' => (int) $this->improve['perDay'],
            'improveSkipWeekends' => (bool) $this->improve['skipWeekends'],
            // Was im Fenster tatsächlich Platz hat (siehe improveSlotPlan).
            'improveEffectivePerDay' => $this->improveSlotPlan()['perDay'],
            // Pausenschalter der drei Cron-Skripte.
            'pauseBuild' => (bool) $this->cronPause['pauseBuild'],
            'pauseImprove' => (bool) $this->cronPause['pauseImprove'],
            'pauseHealthcheck' => (bool) $this->cronPause['pauseHealthcheck'],
            // Automatischer Commit nach der Veröffentlichung.
            'autoCommit' => (bool) $this->gitAuto['autoCommit'],
            'commitMessage' => (string) $this->gitAuto['commitMessage'],
            'commitMessagePending' => (string) $this->gitAuto['commitMessagePending'],
            // Änderungsprotokoll (unabhängig vom Auto-Commit des Cron).
            'changelog' => (bool) $this->gitAuto['changelog'],
            // Zielpfade im Content-Mount, im Formular als kommagetrennte Liste.
            'changelogPath' => implode(', ', $this->changelogPaths()),
            // Wort vor der Versionsnummer im Protokoll (Cron-Läufe).
            'tagLabel' => (string) $this->gitAuto['tagLabel'],
            // Ist die Quelle ein Git-Repository? Für den Hinweis im Formular.
            'gitRepo' => $this->sourceIsGitRepo(),
            // Shop-Erweiterung: Schalter, Freigaben, ob ein Schlüssel
            // hinterlegt ist. Der Schlüssel selbst ist nirgends gespeichert
            // und kommt nie zurück.
            'shop' => $this->shopConfigState(),
            // Vorgabe-Zielformat beim Hochladen von Bildern (leer = beibehalten).
            'imageUploadFormat' => $this->images['uploadFormat'],
            // Inkrementeller Bau ([hugo] incremental) und ob er hier
            // einstellbar und lauffähig ist ({@see incrementalState}).
            'incremental' => filter_var($raw['hugo']['incremental'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'incrementalState' => $this->incrementalState($raw),
        ];
    }

    /**
     * Schreibt die [seo_report]-Sektion der Mount-Konfiguration dieser Webseite.
     * Die Mount-Sektionen, [hugo], [license] und [pagespeed] bleiben über
     * Config::updateSections wörtlich erhalten — hier wird ausschließlich die
     * eine Sektion ersetzt oder (wenn leer) entfernt.
     *
     * Die geschriebenen Ausschlüsse ERGÄNZEN die globalen aus der hugocms.ini und
     * die fest verdrahteten; sie können nichts davon zurückholen (siehe
     * {@see auditStore}).
     */
    private function cmdProjectReconfigure(array $request): array
    {
        $this->requireAuth();
        $this->requireMethod('POST');
        if ($this->mountsPath === null) {
            throw new ApiException('ECONFIG', 409, 'PROJECT-CONFIG-UNAVAILABLE');
        }

        $seoSection = self::seoReportSection($request);
        $improveSection = $this->improveSectionFrom($request);
        $cronSection = $this->cronSectionFrom($request);
        $gitSection = $this->gitSectionFrom($request);
        // [images]: leer = Format beibehalten → Sektion entfernen (null).
        $uploadFormat = MountConfig::imageUploadFormat($request['imageUploadFormat'] ?? '');
        Config::updateSections($this->mountsPath, [
            'seo_report' => $seoSection,
            'improve' => $improveSection,
            'cron' => $cronSection,
            'git' => $gitSection,
            'images' => $uploadFormat === '' ? null : ['upload_format' => $uploadFormat],
        ]);
        // [hugo] incremental: nur dieser eine Schlüssel — source, destination
        // und der Rest der Sektion bleiben wörtlich stehen. Fehlt das Feld in
        // der Anfrage (ältere Oberfläche) oder die Sektion, ändert sich nichts.
        if (array_key_exists('incremental', $request)
            && trim((string) (Config::raw($this->mountsPath)['hugo']['source'] ?? '')) !== '') {
            $incremental = filter_var($request['incremental'], FILTER_VALIDATE_BOOLEAN);
            Config::setSectionKey($this->mountsPath, 'hugo', 'incremental', $incremental ? 'true' : null);
        }
        // Für den weiteren Verlauf DIESES Requests sofort wirksam (der Audit
        // liest die Ausschlüsse aus dem Connector, nicht erneut aus der Datei).
        $this->seoReportSite = [
            'excludePrefixes' => Config::normalizeExcludePrefixes($seoSection['exclude_prefixes'] ?? ''),
            'excludeFiles' => Config::normalizeExcludeFiles($seoSection['exclude_files'] ?? ''),
        ];
        $this->reloadImprove();
        // Pausenzustand und Auto-Commit für DIESEN Request nachziehen, sonst
        // meldete ein direkt folgendes projectconfig/whoami noch die alten Werte.
        $reloaded = MountConfig::load($this->mountsPath);
        $this->cronPause = $reloaded['cron'];
        $this->gitAuto = $reloaded['git'];
        $this->images = $reloaded['images'];
        if ($this->hugo !== null && isset($reloaded['hugo']['incremental'])) {
            $this->hugo['incremental'] = $reloaded['hugo']['incremental'];
        }
        $this->logger->info('Projekteinstellungen aktualisiert (projectreconfigure).');

        return ['ok' => true];
    }

    /**
     * Baut die [cron]-Sektion aus den Formularfeldern der Projekteinstellungen.
     * Immer vollständig (nie null), damit der Pausenzustand in der Datei
     * ablesbar bleibt. Der Pausenzustand wird ausschließlich hierüber geändert
     * (das Kontrollkästchen im Projektformular); der Systemstatus zeigt ihn nur
     * an und verweist zum Umstellen hierher.
     *
     * @param array<string, mixed> $request
     * @return array<string, string>
     */
    private function cronSectionFrom(array $request): array
    {
        return [
            'pause_build' => !empty($request['pauseBuild']) ? 'true' : 'false',
            'pause_improve' => !empty($request['pauseImprove']) ? 'true' : 'false',
            'pause_healthcheck' => !empty($request['pauseHealthcheck']) ? 'true' : 'false',
        ];
    }

    /**
     * Bereinigt die Zielpfade des Änderungsprotokolls aus dem Formular zu einem
     * INI-Wert: kommagetrennt, ohne führenden Schrägstrich, ohne `..` und ohne
     * Doppelte. Bleibt nichts übrig, wird die Vorgabe geschrieben — ein leeres
     * Feld heißt „wie bisher“, nicht „nirgendwohin“.
     *
     * Die endgültige Prüfung macht {@see MountConfig} beim Einlesen; hier geht
     * es darum, dass in der Datei nichts Unbrauchbares landet.
     */
    private static function changelogPathValue(mixed $raw): string
    {
        $clean = [];
        foreach (explode(',', (string) $raw) as $entry) {
            $rel = trim(str_replace('\\', '/', $entry), " \t/");
            if ($rel === '' || str_contains($rel, '..')) {
                continue;
            }
            $clean[$rel] = true;
        }

        return $clean === []
            ? MountConfig::GIT_CHANGELOG_PATH_DEFAULT
            : implode(', ', array_keys($clean));
    }

    /**
     * Die WIRKSAMEN [user]-Einstellungen: die des angemeldeten Benutzers, sonst
     * die globalen Vorgaben aus der hugocms.ini.
     *
     * Wo die Einstellungen liegen, weiß allein der Auth-Treiber — beim
     * Einzelbenutzer in der hugocms.ini, beim Mehrbenutzer in der Datei des
     * jeweiligen Kontos. Einmal je Request ermittelt.
     *
     * @return array{sessionLifetime: int, contentWidth: int, toolbarCollapsed: bool, updateLastmod: ?bool, showHidden: bool, uploadFormat: ?string}
     */
    private function userPrefs(): array
    {
        if ($this->userPrefs !== null) {
            return $this->userPrefs;
        }
        if ($this->auth->isAuthenticated() && $this->auth->supportsPreferences()) {
            // Was die Kontodatei nicht führt, fällt auf die globalen Vorgaben
            // der hugocms.ini zurück.
            return $this->userPrefs = Config::userSection($this->auth->loadPreferences(), $this->user);
        }

        return $this->userPrefs = $this->user;
    }

    /**
     * Schreibt die Einstellungen der [user]-Sektion — beim Einzelbenutzer in die
     * hugocms.ini, beim Mehrbenutzer in die Datei des angemeldeten Kontos:
     *
     *   contentWidth     Breite des Hauptfensters in px (content_width)
     *   toolbarCollapsed Werkzeugleiste eingeklappt (toolbar_collapsed)
     *   sessionLifetime  Sitzungsdauer in STUNDEN (session_lifetime)
     *   updateLastmod    lastmod beim Speichern setzen (update_lastmod);
     *                    null entfernt den Schlüssel = im Editor nachfragen
     *   showHidden       versteckte Dateien zeigen (show_hidden); true nur mit
     *                    dem Recht AuthInterface::HIDDEN_FILES
     *   uploadFormat     zuletzt im Upload-Dialog gewähltes Bildformat
     *                    (upload_format); '' = beibehalten, null entfernt den
     *                    Schlüssel = Vorgabe der Webseite
     *
     * Jedes Feld ist einzeln optional; nur mitgegebene Felder werden
     * geschrieben, die übrigen [user]-Werte bleiben unberührt. Die ersten
     * beiden schickt die Oberfläche selbsttätig (Ende eines Greifrand-Zugs,
     * Umschalten der Werkzeugleiste), die letzten beiden stammen aus dem
     * Konto-Dialog.
     */
    private function cmdSetUserPrefs(array $request): array
    {
        $this->requireAuth();
        $this->requireMethod('POST');

        $changes = [];

        if (array_key_exists('contentWidth', $request)) {
            $width = $request['contentWidth'];
            if (!is_int($width) && !(is_string($width) && ctype_digit($width))) {
                throw ApiException::badRequest('PARAM-INVALID', ['contentWidth']);
            }
            $width = (int) $width;
            if ($width < Config::MIN_CONTENT_WIDTH || $width > Config::MAX_CONTENT_WIDTH) {
                throw ApiException::badRequest('PARAM-INVALID', ['contentWidth']);
            }
            $changes['content_width'] = (string) $width;
        }

        if (array_key_exists('toolbarCollapsed', $request)) {
            $collapsed = $request['toolbarCollapsed'];
            if (!is_bool($collapsed)) {
                throw ApiException::badRequest('PARAM-INVALID', ['toolbarCollapsed']);
            }
            $changes['toolbar_collapsed'] = $collapsed ? 'true' : 'false';
        }

        if (array_key_exists('sessionLifetime', $request)) {
            $hours = $request['sessionLifetime'];
            if (!is_int($hours) && !is_float($hours) && !(is_string($hours) && is_numeric($hours))) {
                throw ApiException::badRequest('PARAM-INVALID', ['sessionLifetime']);
            }
            $hours = (float) $hours;
            if ($hours < self::MIN_SESSION_LIFETIME_HOURS || $hours > self::MAX_SESSION_LIFETIME_HOURS) {
                throw ApiException::badRequest('PARAM-INVALID', ['sessionLifetime']);
            }
            // Ganze Stunden ohne Nachkommastellen schreiben — die INI bleibt so
            // lesbar wie von Hand gepflegt.
            $changes['session_lifetime'] = $hours == (int) $hours
                ? (string) (int) $hours
                : rtrim(rtrim(number_format($hours, 2, '.', ''), '0'), '.');
        }

        if (array_key_exists('updateLastmod', $request)) {
            $lastmod = $request['updateLastmod'];
            if ($lastmod !== null && !is_bool($lastmod)) {
                throw ApiException::badRequest('PARAM-INVALID', ['updateLastmod']);
            }
            // null entfernt den Schlüssel: Der Editor fragt dann wieder nach.
            $changes['update_lastmod'] = $lastmod === null ? null : ($lastmod ? 'true' : 'false');
        }

        if (array_key_exists('showHidden', $request)) {
            $showHidden = $request['showHidden'];
            if (!is_bool($showHidden)) {
                throw ApiException::badRequest('PARAM-INVALID', ['showHidden']);
            }
            // Einschalten nur mit Freigabe; ausschalten darf jedes Konto.
            if ($showHidden && !$this->auth->can(AuthInterface::HIDDEN_FILES)) {
                throw ApiException::denied('HIDDEN-FILES-NOT-ALLOWED');
            }
            $changes['show_hidden'] = $showHidden ? 'true' : 'false';
        }

        if (array_key_exists('uploadFormat', $request)) {
            $uploadFormat = $request['uploadFormat'];
            if ($uploadFormat === null) {
                // null entfernt den Schlüssel: Es gilt wieder die Vorgabe der Webseite.
                $changes['upload_format'] = null;
            } elseif ($uploadFormat === '') {
                $changes['upload_format'] = Config::UPLOAD_FORMAT_KEEP;
            } elseif (is_string($uploadFormat) && MountConfig::imageUploadFormat($uploadFormat) !== '') {
                $changes['upload_format'] = MountConfig::imageUploadFormat($uploadFormat);
            } else {
                throw ApiException::badRequest('PARAM-INVALID', ['uploadFormat']);
            }
        }

        if ($changes === []) {
            throw ApiException::badRequest('PARAM-MISSING', ['contentWidth']);
        }

        if (!$this->auth->supportsPreferences()) {
            throw new ApiException('ECONFIG', 409, 'RECONFIGURE-UNAVAILABLE');
        }
        $this->auth->savePreferences($changes);
        $this->userPrefs = null; // beim nächsten Zugriff frisch vom Treiber
        $this->logger->info('Benutzereinstellungen gespeichert: ' . implode(', ', array_keys($changes)));

        return ['ok' => true, 'ui' => $this->uiState()];
    }

    /**
     * Endungen, die das angemeldete Konto als neue Datei anlegen und bearbeiten
     * darf: die Editor-Endungen (Standard + [editor] extra_editable), bei einem
     * eingeschränkten Konto geschnitten mit dessen Liste. Daraus speist sich die
     * Auswahl der Dateiendung beim Anlegen; die Einschränkung des Orts (accept)
     * wendet der Client zusätzlich an. Der Server prüft beim Anlegen ohnehin
     * beides erneut (FileService::makeFile).
     *
     * @return list<string>
     */
    private function userEditableTypes(): array
    {
        $types = $this->editableTypes;
        if ($this->auth instanceof FileTypeAwareInterface) {
            $allowed = $this->auth->allowedFileTypes();
            if ($allowed !== null) {
                $types = array_intersect($types, $allowed);
            }
        }

        return array_values($types);
    }

    /**
     * Die für den Client sichtbaren [user]-Werte. Genau dieser Block steckt auch
     * in der whoami-Antwort, damit beide Wege denselben Zustand melden.
     *
     * @return array<string, mixed>
     */
    private function uiState(): array
    {
        $prefs = $this->userPrefs();

        return [
            'contentWidth' => $prefs['contentWidth'],
            'toolbarCollapsed' => $prefs['toolbarCollapsed'],
            // Sitzungsdauer in STUNDEN — so steht sie in der INI und so zeigt
            // der Konto-Dialog sie an (intern rechnet der Connector in Sekunden).
            'sessionLifetimeHours' => round($prefs['sessionLifetime'] / 3600, 2),
            // Dreiwertig: null = beim Speichern nach lastmod-Aktualisierung
            // fragen; true/false = ohne Nachfrage anwenden.
            'updateLastmod' => $prefs['updateLastmod'],
            // Dreiwertig: null = Vorgabe der Webseite (imageUploadFormat),
            // '' = Format beibehalten, sonst das zuletzt gewählte Zielformat.
            'uploadFormat' => $prefs['uploadFormat'],
            // Versteckte Dateien: wirksamer Zustand und ob das Konto ihn
            // überhaupt schalten darf (sonst zeigt die Oberfläche den Schalter
            // deaktiviert).
            'showHidden' => $this->showHidden(),
            'hiddenAllowed' => $this->auth->isAuthenticated() && $this->auth->can(AuthInterface::HIDDEN_FILES),
        ];
    }

    // ---- Orte verwalten (Mounts dieser Webseite, nur Administratoren) --------
    //
    // Geschrieben wird in die Mount-Datei dieser Webseite (mounts/<hash>.ini
    // bzw. der Rückfall mounts.ini) über Config::updateSections — die übrigen
    // Sektionen bleiben wörtlich erhalten. Umbenennen ändert nur `label`: Die
    // Sektions-ID steckt in den Datei-IDs des Clients und bleibt deshalb fest.

    /**
     * Alle Dateitypen, die HugoCMS verarbeitet: was der Texteditor öffnet
     * (Standard + [editor] extra_editable) und die Bildformate für Hochladen
     * und Bild-Editor. Vorschläge für die Dateityp-Einschränkung je Konto und
     * für „Alle Dateitypen erlauben“ (accept) in der Orte-Verwaltung — eine
     * per extra_editable freigeschaltete Endung erscheint so in beiden.
     *
     * Ohne $withExtra die redaktionelle Grundausstattung: eingebaute
     * Editor-Endungen und Bildformate OHNE alles, was in extra_editable steht
     * (oft Skripte wie sh, die nur Administratoren brauchen). Ausdrücklich auch
     * dann ohne, wenn eine Endung zugleich eingebaut ist (etwa js): Wer sie in
     * extra_editable einträgt, kennzeichnet sie damit als nicht für Redakteure.
     *
     * @return list<string>
     */
    private function availableFileTypes(bool $withExtra = true): array
    {
        if ($withExtra) {
            return array_values(array_unique([...$this->editableTypes, ...self::IMAGE_TYPES]));
        }
        $base = array_unique([...FileService::DEFAULT_EDITABLE, ...self::IMAGE_TYPES]);

        return array_values(array_diff($base, $this->extraEditable));
    }

    /** Maximale Länge eines Ortsnamens (label). */
    private const MOUNT_LABEL_MAX = 80;

    /** Mount-Datei zum Schreiben, nur für Administratoren. */
    private function requireMountAdmin(): string
    {
        $this->requireConfigAdmin();
        if ($this->mountsPath === null) {
            throw new ApiException('ECONFIG', 409, 'MOUNTS-NOT-EDITABLE');
        }

        return $this->mountsPath;
    }

    /**
     * mountadmin — die Orte dieser Webseite mit Serverpfad (nur für
     * Administratoren; der Pfad verlässt das Backend sonst nie).
     */
    private function cmdMountAdmin(): array
    {
        $path = $this->requireMountAdmin();

        return $this->mountAdminState($path);
    }

    private function mountAdminState(string $path): array
    {
        $mounts = [];
        foreach (MountConfig::load($path)['mounts'] as $spec) {
            $real = realpath($spec['path']);
            $mounts[] = [
                'name' => $spec['name'],
                'label' => $spec['options']['label'] ?? $spec['name'],
                'path' => $real !== false ? $real : $spec['path'],
                'missing' => $real === false || !is_dir($real),
                'readonly' => !empty($spec['options']['readonly']),
                'accept' => $spec['options']['accept'] ?? [],
                // Ohne Schlüssel gelten alle Rechte — ausgeschrieben, damit der
                // Dialog die Häkchen direkt setzen kann.
                'permissions' => $spec['options']['permissions'] ?? Mount::ALL_PERMISSIONS,
            ];
        }

        return [
            'mounts' => $mounts,
            'allPermissions' => Mount::ALL_PERMISSIONS,
            // Für „Alle Dateitypen erlauben“ bzw. „Dateitypen für den
            // Redakteur erlauben“ im accept-Feld eines Orts.
            'fileTypes' => $this->availableFileTypes(),
            'editorFileTypes' => $this->availableFileTypes(false),
            // Was „Dateitypen für den Redakteur erlauben“ wieder entfernt.
            'extraFileTypes' => $this->extraEditable,
            // Rückfall-Datei: gilt für ALLE Webseiten ohne eigene Datei — der
            // Dialog weist darauf hin.
            'shared' => basename($path) === 'mounts.ini',
            // Vorgabe für das Verzeichnisfeld eines neuen Orts.
            'defaultPath' => $this->directoryBrowser()->defaultPath(),
        ];
    }

    /** mountadd — neuen Ort anlegen: Name (label) und Verzeichnis. */
    private function cmdMountAdd(array $request): array
    {
        $file = $this->requireMountAdmin();
        $this->requireMethod('POST');

        $label = $this->cleanMountLabel($request['label'] ?? '');
        if (trim((string) ($request['path'] ?? '')) === '') {
            throw ApiException::badRequest('PARAM-MISSING', ['path']);
        }
        // Nur Verzeichnisse unterhalb der Einstiegspunkte — wie im Dialog.
        $dir = $this->directoryBrowser()->resolve((string) $request['path']);
        if ($this->resolver->isProtected($dir)) {
            throw ApiException::denied('MOUNT-DIR-PROTECTED', [$dir]);
        }

        $existing = MountConfig::load($file)['mounts'];
        foreach ($existing as $spec) {
            if (realpath($spec['path']) === $dir) {
                throw ApiException::badRequest('MOUNT-PATH-DUPLICATE', [$spec['options']['label'] ?? $spec['name']]);
            }
        }
        $this->assertMountLabelFree($file, $label);
        $raw = Config::raw($file);
        $name = MountConfig::newMountName($dir, array_map('strval', array_keys($raw)));

        Config::updateSections($file, [$name => ['path' => $dir, 'label' => $label]]);
        $this->logger->info('Ort angelegt: ' . $name . ' → ' . $dir);

        return $this->mountAdminState($file);
    }

    /**
     * mountupdate — Name und Einschränkungen eines Orts ändern. Jedes Feld ist
     * optional; nur genannte werden geschrieben, übrige Schlüssel der Sektion
     * (auch von Hand ergänzte) bleiben erhalten:
     *
     *   label        sichtbarer Name
     *   readonly     true = nur Lesen (überschreibt permissions); false
     *                entfernt den Schlüssel
     *   permissions  Liste aus Mount::ALL_PERMISSIONS, muss „read“ enthalten;
     *                alle Rechte = Schlüssel entfernen (Vorgabe)
     *   accept       erlaubte Endungen; leer = Schlüssel entfernen (alle)
     *
     * Schlüssel mit Vorgabewert werden entfernt statt geschrieben: Die Mount-
     * Datei liest „false“ in Anführungszeichen als wahr (INI_SCANNER_TYPED).
     */
    private function cmdMountUpdate(array $request): array
    {
        $file = $this->requireMountAdmin();
        $this->requireMethod('POST');

        [$name, $section] = $this->mountSection($file, (string) ($request['name'] ?? ''));

        if (array_key_exists('label', $request)) {
            $section['label'] = $this->cleanMountLabel($request['label']);
            $this->assertMountLabelFree($file, $section['label'], $name);
        }
        if (array_key_exists('readonly', $request)) {
            if (!is_bool($request['readonly'])) {
                throw ApiException::badRequest('PARAM-INVALID', ['readonly']);
            }
            unset($section['readonly']);
            if ($request['readonly']) {
                $section['readonly'] = 'true';
            }
        }
        if (array_key_exists('permissions', $request)) {
            $perms = $request['permissions'];
            if (!is_array($perms)) {
                throw ApiException::badRequest('PARAM-INVALID', ['permissions']);
            }
            $perms = array_values(array_unique(array_map(static fn ($p) => strtolower(trim((string) $p)), $perms)));
            foreach ($perms as $perm) {
                if (!in_array($perm, Mount::ALL_PERMISSIONS, true)) {
                    throw ApiException::badRequest('MOUNT-PERMISSION-INVALID', [$perm]);
                }
            }
            // Ohne Lesen wäre der Ort nicht einmal auflistbar.
            if (!in_array('read', $perms, true)) {
                throw ApiException::badRequest('MOUNT-PERMISSION-READ');
            }
            unset($section['permissions']);
            if (count($perms) < count(Mount::ALL_PERMISSIONS)) {
                // In der Reihenfolge von ALL_PERMISSIONS — die Datei bleibt lesbar.
                $section['permissions'] = implode(', ', array_values(array_intersect(Mount::ALL_PERMISSIONS, $perms)));
            }
        }
        if (array_key_exists('accept', $request)) {
            if (!is_array($request['accept'])) {
                throw ApiException::badRequest('PARAM-INVALID', ['accept']);
            }
            $accept = UserStore::normalizeFileTypes(array_map('strval', $request['accept']));
            unset($section['accept']);
            if ($accept !== []) {
                $section['accept'] = implode(', ', $accept);
            }
        }

        Config::updateSections($file, [strtolower($name) => $section]);
        $this->logger->info('Ort geändert: ' . $name . ' (' . implode(', ', array_keys($request)) . ')');

        return $this->mountAdminState($file);
    }

    /**
     * mountdelete — Ort entfernen. Nur der Eintrag verschwindet; die Dateien
     * im Verzeichnis bleiben unberührt. Der letzte Ort bleibt: Ohne Mount
     * lehnt das Backend die Webseite ab (MOUNTS-NO-SECTION).
     */
    private function cmdMountDelete(array $request): array
    {
        $file = $this->requireMountAdmin();
        $this->requireMethod('POST');

        [$name] = $this->mountSection($file, (string) ($request['name'] ?? ''));
        if (count(MountConfig::load($file)['mounts']) <= 1) {
            throw new ApiException('ECONFLICT', 409, 'MOUNT-LAST');
        }
        Config::updateSections($file, [strtolower($name) => null]);
        $this->logger->info('Ort entfernt: ' . $name);

        return $this->mountAdminState($file);
    }

    /** browsedirs — Verzeichnisauswahl für neue Orte (nur Administratoren). */
    private function cmdBrowseDirs(array $request): array
    {
        $this->requireMountAdmin();

        return $this->directoryBrowser()->list((string) ($request['path'] ?? ''));
    }

    private function directoryBrowser(): DirectoryBrowser
    {
        // Ableitung ohne browse_roots: Hugo-Projekt und vorhandene Orte.
        $hints = [];
        if ($this->hugo !== null && isset($this->hugo['source'])) {
            $hints[] = (string) $this->hugo['source'];
        }
        foreach ($this->resolver->all() as $mount) {
            $hints[] = $mount->root();
        }

        return new DirectoryBrowser($this->system['browseRoots'], $hints, $this->resolver);
    }

    /**
     * Rohe Sektion eines vorhandenen Orts (Schlüssel wörtlich, z. B. ein
     * relativer path bleibt relativ) samt der Schreibweise ihres Namens.
     *
     * @return array{0: string, 1: array<string, string>}
     */
    private function mountSection(string $file, string $name): array
    {
        if ($name === '' || MountConfig::isReserved($name)) {
            throw ApiException::badRequest('MOUNT-UNKNOWN', [$name]);
        }
        foreach (Config::raw($file) as $section => $values) {
            if (is_array($values) && strtolower((string) $section) === strtolower($name)) {
                return [(string) $section, array_map('strval', $values)];
            }
        }
        throw ApiException::notFound('MOUNT-UNKNOWN', [$name]);
    }

    /**
     * Zwei Orte mit demselben Namen wären in der Orte-Liste nicht zu
     * unterscheiden. Verglichen wird ohne Belang der Groß-/Kleinschreibung;
     * ein Ort ohne label heißt wie seine Sektion.
     *
     * @param ?string $except Sektion, die umbenannt wird (ihr eigener Name zählt nicht)
     */
    private function assertMountLabelFree(string $file, string $label, ?string $except = null): void
    {
        $key = mb_strtolower($label);
        foreach (MountConfig::load($file)['mounts'] as $spec) {
            if ($except !== null && strcasecmp($spec['name'], $except) === 0) {
                continue;
            }
            if (mb_strtolower(trim((string) ($spec['options']['label'] ?? $spec['name']))) === $key) {
                throw ApiException::badRequest('MOUNT-LABEL-TAKEN', [$label]);
            }
        }
    }

    private function cleanMountLabel(mixed $label): string
    {
        $label = trim((string) $label);
        if ($label === '' || mb_strlen($label) > self::MOUNT_LABEL_MAX
            || preg_match('/["\x00-\x1F]/u', $label) === 1
        ) {
            throw ApiException::badRequest('MOUNT-LABEL-INVALID', [self::MOUNT_LABEL_MAX]);
        }

        return $label;
    }

    // ---- Kontenverwaltung (nur Mehrbenutzer, nur Rolle admin) --------------
    //
    // Der Connector reicht die Befehle nur durch: WER was darf, entscheidet der
    // Treiber (UserAdminInterface). Bringt der Treiber die Schnittstelle nicht
    // mit — etwa der Einzelbenutzer —, gibt es diese Befehle schlicht nicht.

    /**
     * Bereitet den Wechsel des Anmeldeverfahrens vor und liefert die zu
     * schreibende [auth]-Sektion — oder null, wenn sich nichts ändert (dann
     * bleibt die Sektion wörtlich stehen).
     *
     * Zum Mehrbenutzer hin bleiben `username` und `password_hash` erhalten:
     * Daraus baut die AuthFactory beim nächsten Aufruf das erste
     * Administratorkonto, sofern users/ noch leer ist.
     *
     * Zurück zum Einzelbenutzer wandern die Anmeldedaten des GERADE
     * angemeldeten Kontos in die [auth]-Sektion. Ohne diesen Schritt gälte
     * wieder der alte Stand aus der Zeit vor der Umstellung — wer sein Passwort
     * seither geändert hat, käme nicht mehr herein. Die Kontodateien bleiben
     * liegen; ein erneuter Wechsel zum Mehrbenutzer findet sie unverändert vor.
     *
     * @return ?array<string, string>
     */
    private function authSectionForDriver(mixed $requested): ?array
    {
        if ($requested === null) {
            return null; // Feld nicht mitgeschickt — Verfahren unverändert
        }
        $driver = strtolower(trim((string) $requested));
        if (!in_array($driver, self::AUTH_DRIVERS, true)) {
            throw ApiException::badRequest('AUTH-DRIVER-UNKNOWN', [$driver]);
        }
        $raw = Config::raw((string) $this->configPath)['auth'] ?? [];
        $current = strtolower(trim((string) ($raw['driver'] ?? 'singleuser')));
        if ($driver === $current) {
            return null;
        }

        if ($driver === 'multiuser') {
            return array_merge($raw, ['driver' => 'multiuser']);
        }

        // → singleuser: Das eigene Konto wird zum Einzelbenutzer.
        $name = (string) ($this->auth->currentUser()['name'] ?? '');
        $account = (new UserStore(dirname((string) $this->configPath) . '/users'))->load($name);
        if ($account === null) {
            throw new ApiException('ECONFIG', 409, 'AUTH-SINGLEUSER-NO-ACCOUNT');
        }

        return array_merge($raw, [
            'driver' => 'singleuser',
            'username' => $account['name'],
            'password_hash' => $account['hash'],
        ]);
    }

    /**
     * Verlangt die Befugnis, die INSTALLATION zu konfigurieren: hugocms.ini
     * (Anmeldeverfahren, Verzeichnisse, Log, Hugo, Schlüssel) und die Lizenz.
     * Beim Einzelbenutzer trifft das immer zu — es gibt nur ein Konto. Beim
     * Mehrbenutzer ist es der Rolle „admin" vorbehalten: Ein Redakteur soll
     * Inhalte pflegen, nicht das Anmeldeverfahren umstellen oder Schlüssel
     * austauschen.
     *
     * NICHT betroffen sind die Einstellungen einer einzelnen WEBSEITE
     * (projectconfig/projectreconfigure) — die gehören zur redaktionellen
     * Arbeit und stehen jedem angemeldeten Konto offen.
     */
    private function requireConfigAdmin(): void
    {
        $this->requireAuth();
        if (!$this->auth->can('config.manage')) {
            throw ApiException::denied('CONFIG-ADMIN-REQUIRED');
        }
    }

    /**
     * Ändert die Anmeldedaten (Name, optional Passwort). Das aktuelle Passwort
     * muss zur Bestätigung mitgegeben werden. Die eigentliche Persistenz
     * übernimmt der Auth-Treiber (changeCredentials) — der Connector kennt
     * weder das Speicherformat noch den Treibertyp. Nach Erfolg wird die
     * Sitzung beendet; die Anmeldung erfolgt mit den neuen Daten erneut.
     */
    private function cmdAccount(array $request): array
    {
        $this->requireAuth();
        $this->requireMethod('POST');
        if (!$this->auth->supportsCredentialChange()) {
            throw new ApiException('ECONFIG', 409, 'ACCOUNT-NOT-SUPPORTED');
        }

        // Identität bestätigen: das BISHERIGE Passwort muss stimmen.
        $currentPassword = (string) ($request['currentPassword'] ?? '');
        if ($currentPassword === '' || !$this->auth->verifyPassword($currentPassword)) {
            throw new ApiException('EAUTH', 403, 'CURRENT-PASSWORD-WRONG');
        }

        $username = self::cleanConfigValue($request['username'] ?? '', 'username', true);
        $newPassword = (string) ($request['password'] ?? '');
        if ($newPassword !== '' && strlen($newPassword) < self::MIN_PASSWORD_LENGTH) {
            throw ApiException::badRequest('SETUP-PASSWORD-TOO-SHORT', [self::MIN_PASSWORD_LENGTH]);
        }

        // Persistenz dem Treiber überlassen (leeres Passwort = unverändert).
        $this->auth->changeCredentials($username, $newPassword !== '' ? $newPassword : null);
        $this->logger->info('Anmeldedaten geändert (account).');

        // Anmeldedaten geändert → Sitzung beenden; Neuanmeldung mit neuen Daten.
        $this->auth->logout();

        return ['ok' => true, 'reauth' => true];
    }

    // --- Hilfe / Wissensdatenbank (frei) -----------------------------------

    /**
     * Liefert ein Hilfethema (Markdown + Metadaten) aus backend/help. Frei
     * verfügbar (nur Anmeldung nötig), damit die Hilfe die ganze App abdecken
     * kann. Sprache aus "locale" (Standard de) mit Rückfall auf Englisch.
     */
    private function cmdHelp(array $request): array
    {
        $this->requireAuth();
        $section = $this->requireParam($request, 'section');
        $id = $this->requireParam($request, 'id');
        $locale = (string) ($request['locale'] ?? 'de');

        return (new HelpService($this->helpDir))->topic($section, $id, $locale);
    }

    // --- Pro-Lizenz --------------------------------------------------------

    /**
     * Lazy aufgelöste License-Instanz dieser Webseite, an die Domain der Anfrage
     * gebunden ({@see SiteKey::host}). Der Schlüssel stammt aus der Mount-Konfig.
     */
    private function license(): License
    {
        return $this->licenseObj ??= new License($this->licenseKey, SiteKey::host($_SERVER));
    }

    /** Liefert den Lizenzstatus (Edition, Lizenznehmer, Domain) — ohne Schlüssel. */
    private function cmdLicense(): array
    {
        $this->requireAuth();

        return $this->license()->info();
    }

    /**
     * status — Systemstatus dieser Webseite: welche Schlüssel hinterlegt sind,
     * welche Lizenz gilt, welche Cron-Aufgaben laufen und was diese demnächst
     * abzuarbeiten haben. Rein lokal: kein Aufruf nach außen, damit die Ansicht
     * sofort steht. Die Schlüssel selbst verlassen den Server nie — nur, ob
     * einer hinterlegt ist (siehe {@see cmdStatusCheck()} für die Netzprüfung).
     */
    private function cmdStatus(): array
    {
        $this->requireAuth();

        return [
            'keys' => [
                // Der KI-Schlüssel trägt beide Modelle: das interaktive und das
                // des Cron-Verbesserers (sie dürfen sich unterscheiden).
                'ai' => [
                    'configured' => $this->ai['apiKey'] !== null,
                    'model' => $this->ai['model'],
                    'modelCron' => $this->ai['modelCron'],
                ],
                'service' => [
                    'configured' => $this->services['serviceKey'] !== null,
                    'url' => $this->services['serviceUrl'],
                ],
                // PageSpeed lässt sich nicht folgenlos prüfen — jeder Testaufruf
                // wäre ein echter Lauf gegen das Kontingent. Nur „hinterlegt“.
                'pagespeed' => [
                    'configured' => $this->services['pagespeedKey'] !== null,
                    'verifiable' => false,
                ],
                // Search Console: Dienstkonto-Adresse und die dieser Webseite
                // zugeordnete Property (beides keine Geheimnisse).
                'gsc' => [
                    'configured' => $this->services['gscClientEmail'] !== null,
                    'account' => $this->services['gscClientEmail'],
                    'property' => $this->searchConsoleProperty,
                ],
                'mail' => [
                    'configured' => (bool) $this->mail['configured'],
                    'host' => $this->mail['host'],
                    'to' => $this->mail['to'],
                ],
            ],
            'license' => $this->license()->info(),
            'hugo' => $this->hugoVersionInfo(),
            'cron' => $this->cronStatusList(),
            'tasks' => $this->pendingCronTasks(),
            'shop' => $this->shopStatus(),
            // Software-Update aus der Oberfläche: nur Administratoren sehen die
            // Karte — die Voraussetzungen nennen Serverpfade.
            'update' => $this->auth->can('config.manage') ? $this->updateService()->capabilities() : null,
            // Webseitenprojekt: Basisverzeichnis und Konfigurationsdatei — wie
            // das Update nur für Administratoren (Serverpfade).
            'project' => $this->auth->can('config.manage') ? $this->projectInfo() : null,
        ];
    }

    /**
     * Angaben zum Webseitenprojekt für den Systemstatus: der absolute Pfad des
     * Hugo-Programms ([hugo] bin der hugocms.ini), das Basisverzeichnis
     * (Hugo-Quelle aus [hugo] source) sowie Pfad und Inhalt der
     * Konfigurationsdatei dieser Webseite (mounts/<hash>.ini) — rein zur
     * Anzeige. Geheimnisse (Lizenzschlüssel, Hashes, Passwörter) reisen nicht
     * mit; an ihrer Stelle steht `secret: true` ohne Wert.
     *
     * @return array{hugoBin: ?string, baseDir: ?string, configFile: ?string, sections: list<array{name: string, entries: list<array{key: string, value: ?string, secret: bool}>}>}
     */
    private function projectInfo(): array
    {
        $sections = [];
        if ($this->mountsPath !== null) {
            try {
                $raw = Config::raw($this->mountsPath);
            } catch (ApiException) {
                // Der Status darf an einer unlesbaren Datei nicht scheitern.
                $raw = [];
            }
            foreach ($raw as $name => $values) {
                $entries = [];
                foreach ($values as $key => $value) {
                    $secret = ($name === 'license' && $key === 'key')
                        || preg_match('/(_hash|pass|secret|token)/i', $key) === 1;
                    $entries[] = [
                        'key' => $key,
                        'value' => $secret ? null : $value,
                        'secret' => $secret,
                    ];
                }
                $sections[] = ['name' => $name, 'entries' => $entries];
            }
        }

        return [
            // Absoluter Pfad des Hugo-Programms; realpath bereinigt „../“ aus
            // der relativen Angabe. Fehlt die Datei, bleibt der hinterlegte Pfad.
            'hugoBin' => $this->hugoBin === null
                ? null
                : (realpath($this->hugoBin) ?: $this->hugoBin),
            'baseDir' => $this->hugo['source'] ?? null,
            'configFile' => $this->mountsPath === null
                ? null
                : (realpath($this->mountsPath) ?: $this->mountsPath),
            'sections' => $sections,
        ];
    }

    /**
     * Shop-Anbindung (OpensourceERP) für den Systemstatus: ob ein Schlüssel
     * hinterlegt ist, wann OpensourceERP zuletzt durchkam, was gerade läuft und
     * wie die letzte Aufgabe ausging. Ohne Hugo-Projekt gibt es keine Anbindung.
     *
     * @return array<string, mixed>|null
     */
    private function shopStatus(): ?array
    {
        if ($this->hugo === null) {
            return null;
        }

        return [
            'enabled' => $this->shop['enabled'],
            'configured' => $this->shop['keyHash'] !== null,
            // Umfang der Anbindung: nur Kundenportal oder auch Online-Shop
            // (Produktseiten, Medien), und ob die PHP-Einstiege des Pakets
            // signiert angenommen werden (Signaturschlüssel hinterlegt)
            'onlineShop' => $this->shop['onlineShop'],
            'signedPhp' => ShopSync::signedPhpReady($this->shop['signingKey']),
        ] + $this->shopActivity()->state();
    }

    /**
     * Version des hinterlegten Hugo-Binärprogramms für die Versionsangaben im
     * Systemstatus. Ein lokaler Prozessaufruf (`hugo version`), kein Aufruf nach
     * außen. Schlägt er fehl — kein Binärprogramm hinterlegt, Datei fehlt, `exec`
     * auf dem Hosting gesperrt — bleibt `version` null; der Status selbst darf
     * daran nie scheitern.
     *
     * @return array{configured: bool, version: ?string, extended: bool, platform: ?string}
     */
    private function hugoVersionInfo(): array
    {
        $info = [
            'configured' => $this->hugoBin !== null,
            'version' => null,
            'extended' => false,
            'platform' => null,
        ];

        $bin = $this->hugoBin;
        if ($bin === null || !is_file($bin) || !is_executable($bin) || !function_exists('exec')) {
            return $info;
        }

        $lines = [];
        $exitCode = 1;
        @exec(escapeshellarg($bin) . ' version 2>&1', $lines, $exitCode);
        if ($exitCode !== 0) {
            return $info;
        }

        // Ausgabeform: „hugo v0.151.0-<hash>+extended linux/amd64 BuildDate=…“.
        // Nur die reine Versionsnummer anzeigen; Commit-Kürzel und Baudatum sind
        // für den Überblick ohne Wert.
        $first = trim((string) ($lines[0] ?? ''));
        if (preg_match('/^hugo v(\d\S*)/', $first, $m) === 1) {
            $info['version'] = (string) preg_replace('/[-+].*$/', '', $m[1]);
            $info['extended'] = str_contains($m[1], '+extended');
        }
        if (preg_match('~\s([a-z0-9]+/[a-z0-9]+)\s~i', $first, $m) === 1) {
            $info['platform'] = $m[1];
        }

        return $info;
    }

    /**
     * Cron-Aufgaben für den Systemstatus: der Herzschlag jeder Aufgabe, ergänzt
     * um ihren Pausenzustand (für das Kontrollkästchen und die Ampel).
     *
     * @return list<array<string, mixed>>
     */
    private function cronStatusList(): array
    {
        $pauseField = [
            'build' => 'pauseBuild',
            'improve' => 'pauseImprove',
            'healthcheck' => 'pauseHealthcheck',
        ];

        return array_map(function (array $entry) use ($pauseField): array {
            $field = $pauseField[$entry['job']] ?? null;
            $entry['paused'] = $field !== null && !empty($this->cronPause[$field]);

            return $entry;
        }, $this->cronHeartbeat()?->all() ?? []);
    }

    /**
     * Was die Cron-Aufgaben demnächst abzuarbeiten haben. Zwei getrennte
     * Warteschlangen: terminierte Freigaben (der nächste Build tauscht sie ein,
     * sobald ihr Zeitpunkt erreicht ist) und der Arbeitsvorrat des
     * KI-Verbesserers. Ohne Hugo-Projekt gibt es beides nicht.
     *
     * @return array{scheduled: list<array<string, mixed>>, improve: list<array<string, mixed>>}
     */
    private function pendingCronTasks(): array
    {
        if ($this->hugo === null) {
            return ['scheduled' => [], 'improve' => []];
        }

        // Terminierte Freigaben, nächster Termin zuerst — das ist die
        // Reihenfolge, in der sie live gehen.
        $scheduled = [];
        foreach ($this->reviewStore()->list() as $draft) {
            $publishAt = $draft['publishAt'] ?? null;
            if (!is_string($publishAt) || $publishAt === '') {
                continue; // wartet auf Freigabe, nicht auf den Cron
            }
            $scheduled[] = [
                'key' => (string) ($draft['key'] ?? ''),
                'mount' => $draft['mount'] ?? '',
                'rel' => $draft['rel'] ?? '',
                'publishAt' => $publishAt,
                'origin' => $draft['origin'] ?? 'user',
                'author' => $draft['author'] ?? null,
                'due' => strtotime($publishAt) !== false && strtotime($publishAt) <= time(),
            ];
        }
        usort($scheduled, static fn (array $a, array $b): int => strcmp((string) $a['publishAt'], (string) $b['publishAt']));

        // Arbeitsvorrat des Verbesserers in genau der Reihenfolge, in der der
        // Cron ihn abarbeitet (pendingImproveList), damit die Anzeige der
        // tatsächlichen Bearbeitung entspricht.
        $improve = array_map(
            static fn (array $e): array => [
                'mount' => $e['mount'] ?? '',
                'rel' => $e['rel'] ?? '',
                'score' => $e['score'] ?? null,
                'checkedAt' => $e['checkedAt'] ?? null,
            ],
            $this->pendingImproveList(),
        );

        return ['scheduled' => $scheduled, 'improve' => $improve];
    }

    /**
     * statuscheck — prüft die hinterlegten Zugänge tatsächlich gegen ihren
     * Dienst (Knopf „Schlüssel prüfen“ im Systemstatus). Bewusst getrennt von
     * {@see cmdStatus()}: Jede Prüfung ist ein Aufruf nach außen, den niemand
     * ungefragt bei jedem Öffnen auslösen soll.
     *
     * Ein fehlgeschlagener Einzelcheck ist KEIN Fehler des Befehls — genau das
     * ist ja das Ergebnis. Jeder Eintrag trägt deshalb seinen eigenen Status.
     */
    private function cmdStatusCheck(): array
    {
        $this->requireAuth();
        $this->requireMethod('POST');

        return [
            'ai' => $this->probe(
                $this->ai['apiKey'] !== null,
                fn () => (new AnthropicClient((string) $this->ai['apiKey']))->ping(),
            ),
            // Ohne Dienst-Adresse gibt es nichts zu fragen — dann gilt der
            // Zugang als nicht konfiguriert, nicht als fehlerhaft. Die Antwort
            // trägt Kontingent und Verbrauch, die der Status mit anzeigt.
            'service' => $this->probe(
                $this->services['serviceKey'] !== null && $this->services['serviceUrl'] !== null,
                fn (): array => self::normalizeServiceInfo((new SeoSuccessClient(
                    (string) $this->services['serviceUrl'],
                    (string) $this->services['serviceKey'],
                ))->verify()),
            ),
            'mail' => $this->probe(
                (bool) $this->mail['configured'],
                fn () => $this->buildMailer()->verify(),
            ),
            // Search Console: Anmeldung des Dienstkontos und Zahl der
            // erreichbaren Properties. Das Auflisten verbraucht nichts —
            // anders als PageSpeed ist der Zugang daher folgenlos prüfbar.
            'gsc' => $this->probe(
                $this->services['gscClientEmail'] !== null,
                fn (): array => ['properties' => count($this->searchConsoleClient()->listSites())],
            ),
        ];
    }

    /**
     * statuslog — die letzten Zeilen eines Logstands für die Protokollansicht
     * im Systemstatus. Der Basispfad kommt ausschließlich aus der Konfiguration
     * ([log] file); der Client bestimmt nur, WIE VIELE Zeilen (`lines`) und
     * WELCHEN Stand (`index`) er sehen will — 0 die aktuelle Datei, N > 0 den
     * rotierten Stand „.N“. Freie Pfade sind bewusst ausgeschlossen.
     *
     * Der Antwort liegt unter `archives` die Liste der vorhandenen Stände bei,
     * damit das Auswahlfeld ohne zweiten Aufruf gefüllt ist.
     */
    private function cmdStatusLog(array $request): array
    {
        $this->requireAuth();

        $lines = (int) ($request['lines'] ?? 200);
        $index = (int) ($request['index'] ?? 0);

        $out = $this->logger->tail($lines, $index);
        $out['archives'] = $this->logger->archives();

        return $out;
    }

    /**
     * statuslogrotate — rotiert die Logdatei auf ausdrücklichen Wunsch sofort,
     * unabhängig von der Größenschwelle. Der laufende Stand wandert zur .1, die
     * älteren rücken nach, der älteste fällt weg (siehe Logger::rotate).
     */
    private function cmdStatusLogRotate(): array
    {
        $this->requireAuth();

        return ['rotated' => $this->logger->rotate()];
    }

    /**
     * systemupdatecheck — steht ein neuer Release-Stand oder eine neuere
     * Hugo-Fassung bereit? Fragt nach außen (git fetch, GitHub-API) und läuft
     * deshalb wie {@see cmdStatusCheck()} nur auf Knopfdruck.
     */
    private function cmdSystemUpdateCheck(): array
    {
        $this->requireConfigAdmin();
        $this->requireMethod('POST');
        @set_time_limit(60);

        return $this->updateService()->check();
    }

    /**
     * systemupdate — führt `bin/update.sh` des Release-Repos aus: `scope`
     * all (Release ziehen, Webseiten auffrischen, Hugo erneuern), hugo (nur
     * das Hugo-Programm) oder sites (Release und Webseiten). Ein Aufruf, eine
     * Antwort mit der Skriptausgabe — kein Streaming.
     *
     * Während des Laufs hält der Befehl die Bausperre der Webseite, damit kein
     * Hugo-Lauf in den Austausch des Binärprogramms gerät. Der Pull tauscht
     * auch die PHP-Dateien aus; danach wird hier nichts mehr nachgeladen, nur
     * noch geantwortet.
     */
    private function cmdSystemUpdate(array $request): array
    {
        $this->requireConfigAdmin();
        $this->requireMethod('POST');
        $scope = strtolower(trim((string) ($request['scope'] ?? 'all')));

        // Pull, Kopieren und der Hugo-Download zusammen — großzügig bemessen.
        @set_time_limit(300);

        $lock = $this->hugo !== null ? $this->buildLock() : null;
        $lock?->acquire();
        try {
            return $this->updateService()->run($scope);
        } finally {
            $lock?->release();
        }
    }

    /**
     * Der Update-Dienst arbeitet auf dem Release-Repo — dem Elternverzeichnis
     * von backend/.
     */
    private function updateService(): UpdateService
    {
        return new UpdateService(dirname(__DIR__, 2), $this->logger);
    }

    /**
     * Führt eine einzelne Zugangsprüfung aus und übersetzt sie in einen
     * Statuseintrag. Nicht konfiguriert → 'skipped'; Ausnahme → 'error' samt
     * Fehlerschlüssel, den der Client übersetzt.
     *
     * Liefert die Prüfung ein Array, reist es als `info` mit — so kann ein
     * Dienst über das bloße „erreichbar“ hinaus etwas mitteilen (der
     * seo-success-Dienst etwa Kontingent und Verbrauch).
     *
     * @return array{status: string, key: ?string, message: ?string, info: ?array<string, mixed>}
     */
    private function probe(bool $configured, \Closure $check): array
    {
        if (!$configured) {
            return ['status' => 'skipped', 'key' => null, 'message' => null, 'info' => null];
        }
        try {
            $info = $check();

            return [
                'status' => 'ok',
                'key' => null,
                'message' => null,
                'info' => is_array($info) ? $info : null,
            ];
        } catch (ApiException $e) {
            return ['status' => 'error', 'key' => $e->messageKey(), 'message' => $e->getMessage(), 'info' => null];
        } catch (Throwable $e) {
            return ['status' => 'error', 'key' => null, 'message' => $e->getMessage(), 'info' => null];
        }
    }

    /**
     * Aktiviert eine Pro-Lizenz für DIESE Webseite: prüft den Schlüssel gegen
     * die aktuelle Domain und schreibt ihn in die [license]-Sektion der
     * geladenen Mount-Konfiguration (mounts/<hash>.ini). Die übrigen Sektionen
     * (Mounts, [hugo]) bleiben wörtlich erhalten. Ein ungültiger Schlüssel
     * (falsche Domain, Signatur) wird abgelehnt, bevor etwas persistiert wird.
     * Die Edition greift ab dem nächsten Request.
     */
    private function cmdActivate(array $request): array
    {
        $this->requireConfigAdmin();
        $this->requireMethod('POST');
        if ($this->mountsPath === null) {
            // Programmatische Konfiguration (custom.php): keine Datei zum Schreiben.
            throw new ApiException('ECONFIG', 409, 'ACTIVATION-UNAVAILABLE');
        }

        $key = trim((string) ($request['key'] ?? ''));
        if ($key === '') {
            throw ApiException::badRequest('PARAM-MISSING', ['key']);
        }

        $domain = SiteKey::host($_SERVER);
        $decoded = License::decode($key, $domain);
        if ($decoded === null) {
            // Bewusst keine Unterscheidung Signatur/Domain nach außen.
            throw new ApiException('ELICENSE', 422, 'LICENSE-INVALID');
        }

        Config::updateSections($this->mountsPath, ['license' => ['key' => $key]]);
        $this->logger->info("Pro-Lizenz aktiviert für {$decoded['licensee']} @ {$decoded['domain']}.");

        // Status mit dem frisch eingetragenen Schlüssel zurückgeben.
        return (new License($key, $domain))->info();
    }

    /**
     * Legt globale und webseitenspezifische Ausschlussliste zusammen (beide
     * bereits von {@see Config} normalisiert). Rein additiv und entdoppelt —
     * eine Ebene kann die andere nicht aufheben, nur erweitern.
     *
     * @param list<string> $global
     * @param list<string> $site
     * @return list<string>
     */
    private static function mergeExcludes(array $global, array $site): array
    {
        return array_values(array_unique([...$global, ...$site]));
    }

    /**
     * Gibt eine Abbildung als solche aus: leer als JSON-Objekt statt als leere
     * Liste (wie `byCategory` im Audit-Bericht).
     *
     * @param array<string, mixed> $map
     */
    private static function mapOrObject(array $map): array|\stdClass
    {
        return $map === [] ? new \stdClass() : $map;
    }

    /**
     * Realpfad des Hugo-Content-Ordners (source/<contentDir>) oder null, wenn
     * diese Webseite kein Hugo-Projekt ist bzw. der Ordner (noch) nicht
     * existiert. Der contentDir-Name kommt aus der Hugo-Konfiguration
     * ({@see AuditService::detectContentDir}), Standard "content".
     */
    private function hugoContentDirReal(): ?string
    {
        if ($this->contentDirResolved) {
            return $this->contentDirReal;
        }
        $this->contentDirResolved = true;
        if ($this->hugo === null) {
            return $this->contentDirReal = null;
        }
        $source = realpath((string) $this->hugo['source']);
        if ($source === false) {
            return $this->contentDirReal = null;
        }
        $real = realpath($source . '/' . AuditService::detectContentDir($source));

        return $this->contentDirReal = ($real === false ? null : $real);
    }

    /**
     * Liegt der absolute Pfad im Hugo-Content-Ordner (der Ordner selbst oder
     * darunter)? Grundlage dafür, dass der Editor nur echten Content-Dateien
     * das Front-Matter-Template voranstellt bzw. ergänzt.
     */
    private function isHugoContentPath(string $abs): bool
    {
        $content = $this->hugoContentDirReal();
        if ($content === null) {
            return false;
        }

        return $abs === $content || str_starts_with($abs, $content . '/');
    }

    /**
     * Übersetzt einen absoluten Serverpfad in eine Dateimanager-ID, falls er
     * innerhalb eines Mounts liegt; sonst null. Nutzt dieselbe ID-Kodierung wie
     * der Dateimanager ({@see MountResolver::encodeId}).
     */
    private function resolveFileId(string $absPath): ?string
    {
        $real = realpath($absPath);
        if ($real === false) {
            return null;
        }
        foreach ($this->resolver->all() as $mount) {
            $root = $mount->root();
            if ($real === $root) {
                return $this->resolver->encodeId($mount->name(), '');
            }
            if (str_starts_with($real, $root . DIRECTORY_SEPARATOR)) {
                $rel = str_replace('\\', '/', substr($real, strlen($root) + 1));

                return $this->resolver->encodeId($mount->name(), $rel);
            }
        }

        return null;
    }

    /**
     * Prüft einen Konfigurationswert: trimmt ihn, lehnt INI-sprengende Zeichen
     * (Anführungszeichen, Zeilenumbruch) ab. Pflichtfelder dürfen nicht leer
     * sein; optionale Felder geben '' zurück.
     */
    private static function cleanConfigValue(mixed $value, string $fieldKey, bool $required): string
    {
        $v = trim((string) $value);
        if ($v === '') {
            if ($required) {
                throw ApiException::badRequest('SETUP-FIELD-REQUIRED', [['t' => 'fields.' . $fieldKey]]);
            }
            return '';
        }
        if (preg_match('/["\r\n]/', $v) === 1) {
            throw ApiException::badRequest('SETUP-FIELD-INVALID-CHARS', [['t' => 'fields.' . $fieldKey]]);
        }

        return $v;
    }

    /** Gemeinsam für download/raw/thumb: Ziel auflösen, Leserecht, Datei. */
    private function resolveReadableFile(array $request): string
    {
        $this->requireAuth();
        $target = $this->resolver->resolve($this->requireParam($request, 'target'));
        $this->requirePermission($target['mount'], 'read');
        if (!is_file($target['abs'])) {
            throw ApiException::notFound('FILE-NOT-FOUND');
        }

        return $target['abs'];
    }

    /** Streamt eine Datei mit Cache-Validierung (ETag/304) und beendet. */
    private function streamFile(string $abs, string $mime, string $disposition): never
    {
        $etag = '"' . sha1($abs . filemtime($abs) . filesize($abs)) . '"';
        $this->maybeNotModified($etag);

        $encoded = rawurlencode(basename($abs));
        header('Content-Type: ' . $mime);
        header('Content-Length: ' . (string) filesize($abs));
        header("Content-Disposition: {$disposition}; filename=\"{$encoded}\"; filename*=UTF-8''{$encoded}");
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, max-age=3600');
        header('ETag: ' . $etag);
        readfile($abs);
        exit;
    }

    /** Beantwortet die Anfrage mit 304, wenn der Client den Stand schon hat. */
    private function maybeNotModified(string $etag): void
    {
        if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
            http_response_code(304);
            header('ETag: ' . $etag);
            exit;
        }
    }

    /**
     * Normalisiert $_FILES['files'] (Einzeldatei oder files[]-Array) zu einer
     * Liste von Einzeleinträgen.
     *
     * @return list<array{name: mixed, tmp_name: mixed, error: mixed, size: mixed}>
     */
    private function uploadedFiles(): array
    {
        $raw = $_FILES['files'] ?? null;
        if ($raw === null) {
            throw ApiException::badRequest('PARAM-MISSING', ['files']);
        }

        if (!is_array($raw['name'] ?? null)) {
            return [$raw];
        }

        $list = [];
        foreach (array_keys($raw['name']) as $i) {
            $list[] = [
                'name' => $raw['name'][$i] ?? '',
                'tmp_name' => $raw['tmp_name'][$i] ?? '',
                'error' => $raw['error'][$i] ?? UPLOAD_ERR_NO_FILE,
                'size' => $raw['size'][$i] ?? 0,
            ];
        }
        if ($list === []) {
            throw ApiException::badRequest('PARAM-MISSING', ['files']);
        }

        return $list;
    }

    // --- Hilfen ------------------------------------------------------------

    private function requireAuth(): void
    {
        if (!$this->auth->isAuthenticated()) {
            throw ApiException::unauthorized();
        }
    }

    private function requirePermission(Mount $mount, string $permission): void
    {
        if (!$mount->allows($permission) || !$this->auth->can('file.' . $permission)) {
            throw ApiException::denied('OPERATION-NOT-ALLOWED', [$permission]);
        }
    }

    private function requireMethod(string $method, bool $checkCsrf = true): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== $method) {
            throw new ApiException('EMETHOD', 405, 'METHOD-REQUIRED', [$method]);
        }
        // Alle Schreibbefehle laufen hier durch — CSRF zentral prüfen. Der Login
        // ist die einzige Ausnahme ($checkCsrf=false): Vor der Anmeldung kann der
        // Client kein gültiges Token der (ggf. neuen) Sitzung besitzen.
        if ($method === 'POST' && $checkCsrf) {
            $this->requireCsrf();
        }
    }

    /**
     * Liefert das sitzungsgebundene CSRF-Token (erzeugt es beim ersten Zugriff).
     * Ohne aktive Session (auth-Implementierung ohne PHP-Session) gibt es
     * keines — dann entfällt auch die Prüfung.
     */
    private function csrfToken(): ?string
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return null;
        }
        if (!isset($_SESSION['hugocms_csrf']) || !is_string($_SESSION['hugocms_csrf'])) {
            $_SESSION['hugocms_csrf'] = bin2hex(random_bytes(32));
        }

        return $_SESSION['hugocms_csrf'];
    }

    /** Verlangt bei Schreibbefehlen das Token aus whoami (Header X-CSRF-Token). */
    private function requireCsrf(): void
    {
        $expected = $this->csrfToken();
        if ($expected === null) {
            return; // keine Session — kein sitzungsgebundenes Token möglich
        }
        $sent = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
        if ($sent === '' || !hash_equals($expected, $sent)) {
            throw new ApiException('ECSRF', 403);
        }
    }

    private function requireParam(array $request, string $name): string
    {
        $value = $request[$name] ?? null;
        if (!is_string($value) || $value === '') {
            throw ApiException::badRequest('PARAM-MISSING', [$name]);
        }

        return $value;
    }

    /** Wie requireParam(), aber ein fehlender Parameter ergibt die leere Zeichenkette. */
    private function optionalParam(array $request, string $name): string
    {
        $value = $request[$name] ?? '';
        if (!is_string($value)) {
            throw ApiException::badRequest('PARAM-INVALID', [$name]);
        }

        return $value;
    }

    /**
     * Liest eine Liste von IDs (akzeptiert auch eine einzelne ID als String).
     *
     * @return list<string>
     */
    private function requireIdList(array $request, string $name): array
    {
        $value = $request[$name] ?? null;
        if (is_string($value) && $value !== '') {
            $value = [$value];
        }
        $ids = [];
        if (is_array($value)) {
            foreach ($value as $v) {
                if (is_string($v) && $v !== '') {
                    $ids[] = $v;
                }
            }
        }
        if ($ids === []) {
            throw ApiException::badRequest('PARAM-MISSING', [$name]);
        }

        return $ids;
    }

    /**
     * Vereinheitlicht GET-, Formular- und JSON-Eingaben zu einem Array.
     */
    private function parseRequest(): array
    {
        $request = array_merge($_GET, $_POST);

        $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
        if (str_contains($contentType, 'application/json')) {
            $body = file_get_contents('php://input');
            if ($body !== false && $body !== '') {
                $decoded = json_decode($body, true);
                if (is_array($decoded)) {
                    $request = array_merge($request, $decoded);
                }
            }
        }

        return $request;
    }

    private function applyCors(): void
    {
        if ($this->cors === null || headers_sent()) {
            return;
        }
        header('Access-Control-Allow-Origin: ' . $this->cors);
        header('Access-Control-Allow-Credentials: true');
        header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
        header('Access-Control-Allow-Headers: Content-Type');

        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
            http_response_code(204);
            exit;
        }
    }
}
