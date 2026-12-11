# CLAUDE.md — Arbeitshinweise für HugoCMS

Webbasierter Dateimanager für Hugo-Websites. Backend in PHP, Frontend Vue 3 +
Vuetify 3 + Vite. Diese Datei fasst zusammen, was beim Arbeiten *im Code* nicht
offensichtlich ist — die ausführliche Funktionsübersicht steht in der README.

## Architektur-Prinzipien (nicht verletzen ohne Rückfrage)

- **PHP ohne Composer.** Es gibt bewusst keine `composer.json`. Keine externen
  PHP-Abhängigkeiten einführen; Eigenes über den PSR-4-Autoloader in
  `backend/core/autoload.php`. HTTP nach außen (z. B. Claude-API) über **cURL**,
  nicht über ein SDK (siehe `AnthropicClient.php`).
- **Schlankes, zustandsloses Backend.** Ein Request → eine JSON-Antwort
  (`Connector::run()` → `match` über `cmd`). Kein langlaufender Zustand, keine
  SSE/Streaming-Sonderwege — das würde die Hosting-Kompatibilität (Shared
  Hosting, Worker-/Puffergrenzen) brechen.
- **Breite Hosting-Kompatibilität.** Läuft auf einfachem PHP; `bin/install.sh`
  nutzt das Kopierverfahren **ohne Symlinks**. Nichts einbauen, das eine
  kontrollierte Serverumgebung voraussetzt.
- **Lizenzgrenze Pro.** Der Kern steht unter der AGPL, die Verzeichnisse
  `backend/core/Pro/` und `frontend/src/pro/` unter der Pro-Lizenz
  (`LICENSE-PRO`). Code, der einen Pro-Schlüssel voraussetzt, gehört NUR
  dorthin; neue Pro-PHP-Dateien tragen den Lizenzkopf mit
  `SPDX-License-Identifier: LicenseRef-HugoCMS-Pro` (Vorlage: jede Datei in
  `Pro/`). Pro-Befehle des Connectors leben im Trait `Pro\ProCommands`,
  nicht in `Connector.php`; `Connector::run()` verteilt nur. Der Kern darf
  Pro-Klassen aufrufen, nie von ihnen abhängen. Neue Frontend-Abhängigkeiten
  in `docs/drittkomponenten.md` eintragen und `npm run licenses` ausführen.
- **Mount-Sicherheit ist die Grenze.** Jeder Pfad wird über `MountResolver` als
  undurchsichtige ID adressiert und in seinen Mount eingesperrt (`..` verboten).
  Neue Datei-Operationen IMMER über `FileService`/`MountResolver` führen, damit
  Einsperrung, `permissions`/`readonly` und erlaubte Endungen greifen. Der
  KI-Assistent (`AssistantService`) nutzt genau diese Schicht.

## Zentrale Bausteine

- **`Config`** liest UND schreibt die `hugocms.ini` (zentrale Kapsel:
  `updateSections` erhält nicht genannte Sektionen wörtlich, schreibt atomar).
  Setup, Reconfigure und Account-Änderung gehen alle über `Config` — INI nie an
  anderer Stelle von Hand zusammenbauen.
- **Auth ist treiberabstrahiert.** `AuthInterface` (Impl. `SingleUser`); die
  Persistenz der Anmeldedaten macht der Treiber selbst (`changeCredentials`),
  nicht der Connector. Für Mehrbenutzer einen neuen Treiber bauen, nicht den
  Connector erweitern.
- **Geheimnisse**: Passwort-Hashes und der Shop-Schlüssel (nur als Hash
  gespeichert) werden nie an den Client zurückgegeben. Die Schlüssel der
  `hugocms.ini` (`[ai] api_key`, Dienst-/PageSpeed-Schlüssel, SMTP-Passwort)
  liefert `config` ausschließlich an Administratoren (`config.manage`) zum
  Vorbefüllen der Konfigurations-Ansicht (Passwortfeld mit Augen-Symbol);
  Redakteure bekommen nur „…Configured"-Flags. Beim Speichern gilt weiterhin
  „Feld leer = unverändert".
- **KI-Assistent**: `AssistantService` (Tool-Loop, 3 Schreibmodi
  readonly/confirm/auto), `AnthropicClient` (cURL). Modell-Default
  `claude-opus-5-5`. Unterstützt werden nur die vier Modelle in `AiModels`
  (Opus 5.5, Fable 5.2, Sonnet 5.5, Haiku 5.5; Rückfall-Liste des Clients in
  `frontend/src/util/aiModels.js`) — ältere Kennungen bildet
  `AiModels::resolve()` auf den Nachfolger ab. Diese Modelle lehnen ein
  erzwungenes Werkzeug (`tool_choice` tool/any) und abgeschaltetes Thinking
  ab. Tools sind dünne Hüllen um `FileService`.

## Verifikation

- Backend: `php -l backend/core/<Datei>.php` nach jeder Änderung.
- Frontend: `npm run --prefix frontend build` (oder `scripts/build.sh`).
- Release: `scripts/packaging.sh` (committet + pusht das `hugocms-release`-Repo;
  `--no-push` / `--no-commit` zum Einschränken).
- Es gibt kein PHP-Test-Framework; Logik bei Bedarf mit kleinen Wegwerf-Skripten
  gegen den Autoloader prüfen (siehe bisherige Round-Trip-Tests).

## Konventionen

- **Sprache**: Kommentare, Commit-Messages und UI-Texte auf klarem Hochdeutsch
  (siehe globale `~/.claude/CLAUDE.md`). Fachbegriffe (Mount, Commit, Cache)
  bleiben.
- **Ausgelieferte Shell-Skripte auf Englisch**: Skripte, die mit
  `hugocms-release` ausgeliefert werden (z. B. unter `bin/`), sind für
  Profi-Admins gedacht — ihr Kommentar- und Terminal-Ausgabe-Text ist
  **englisch**. Interne Entwicklungsskripte unter `scripts/` (z. B.
  `packaging.sh`) bleiben auf Deutsch.
- **Erzeugte Mount-Datei mehrsprachig**: Der lesbare Text der von `install.sh`
  erzeugten `mounts/<hash>.ini` (die `label`-Werte im CMS-Dateibaum, die
  Kopfzeilen und der `[hugo]`-Kommentar) folgt `install.sh --lang=en|de`
  (**Default `en`**) über EINE Übersetzungstabelle — die Block-Vorlagen liegen
  nur einmal vor. Die Sektions-IDs (`[content]` usw.) sind intern und bleiben
  sprachunabhängig. Die Host-Kopfzeile `; HugoCMS – Mounts f(ür|or) <HOST> (…)`
  ist ein **geparster Vertrag**; die Parser in `bin/sites.sh` und
  `bin/crontab-entries.sh` erkennen sie in beiden Sprachen.
- **i18n**: jede nutzersichtbare Zeichenkette in `frontend/src/i18n/de.js` UND
  `en.js`. Backend-Fehler tragen nur Codes/Schlüssel; der Client übersetzt.
- **INI-Schlüssel englisch**: Sektions- und Schlüsselnamen in allen INI-Dateien
  (hugocms.ini, Mount- und Kontodateien) sind englisch; Nutzersichtbares steht
  in Werten wie `label`. Ausnahme aus Kompatibilität: Bestehende Mount-Dateien
  tragen noch `[projekt]` (neu: `[project]`) — nicht umbenennen, nicht
  auswerten.
- **`*.ini`** ist gitignored (instanzspezifisch); nur `*.ini.beispiel` gehört
  ins Repo.

## Verhalten

- **Niemals eigenständig committen oder pushen** (`git add`/`commit`/`push`) —
  nur auf ausdrückliche Aufforderung.
- Bei Architekturentscheidungen, die die obigen Prinzipien berühren, vorher
  Rücksprache halten statt Annahmen zu treffen.
