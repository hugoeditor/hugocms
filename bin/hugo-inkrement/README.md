# hugo-inkrement

Inkrementeller Hugo-Bau: Gerendert werden nur neue und geänderte Seiten samt
der Seiten, die von ihnen abhängen. Alle übrigen Ausgabedateien bleiben
unberührt im Zielverzeichnis liegen.

Das Werkzeug ist ein einzelnes Python-Skript (nur Standardbibliothek, Python
ab 3.8) und zwei Hugo-Vorlagen. Es braucht Hugo ab 0.124; geprüft mit 0.164.0
und 0.170.1.

## Aufruf

```
hugo-inkrement.py -s <Projekt> [-d <Ziel>] [--hugo <Programm>] [Schalter] [-- <Hugo-Schalter>]
```

| Schalter | Wirkung |
|---|---|
| ohne | inkrementell bauen; beim ersten Lauf vollständig |
| `--dry-run` | nur anzeigen, was gebaut würde; nichts wird verändert |
| `--full` | vollständigen Bau erzwingen |
| `--verify` | Ziel mit einem vollständigen Referenzbau vergleichen (Code 3 bei Abweichungen) |
| `--verify-ignore REGEX` | Zeilen, die beim Vergleich nicht zählen |
| `--flush` | zurückgestellte Listenseiten sofort rendern |
| `--status` | Bauzustand anzeigen |
| `--rehash` | Vorfilter übergehen, alle Dateien neu hashen |
| `--allow-mass-delete` | Schutzgrenze beim Entfernen veralteter Dateien aufheben |
| `--wait` | auf einen laufenden Bau warten statt abzubrechen |
| `--json`, `--quiet` | Zusammenfassung als JSON bzw. bei Erfolg keine Ausgabe |
| `--state-dir`, `--settings` | Ablage des Bauzustands, Einstellungsdatei |

Hugo wird gesucht über `--hugo`, die Umgebungsvariable `HUGO_INKREMENT_HUGO`,
`<Projekt>/hugo/hugo` und den Suchpfad. Ohne `-d` gilt `publishDir` des Projekts.

Beendigungscodes: 0 Erfolg (auch „nichts zu tun“), 1 Bau gescheitert,
2 Aufruf oder Konfiguration falsch, 3 Abweichungen bei `--verify`,
75 ein anderer Lauf ist aktiv.

### In HugoCMS

In der Mount-Datei der Webseite:

```ini
[hugo]
source = /pfad/zum/projekt
incremental = true
```

Dieselbe Einstellung schaltet die Oberfläche unter Projekteinstellungen →
„Inkrementell veröffentlichen“.

Veröffentlichen-Knopf, Cron und Shop-Anbindung bauen dann über dieses
Werkzeug. Gebaut wird direkt im Ziel, das Zwischenverzeichnis entfällt
(siehe Grenzen). Fehlt `python3`, baut HugoCMS wie bisher vollständig.

## Ablauf

1. **Sperre.** Je Projekt läuft nur ein Bau (`flock` auf `.hugo-inkrement/lock`).
2. **Dateien erfassen.** Alle Mounts des Projekts werden durchlaufen. Größe und
   Änderungszeit dienen als Vorfilter; nur bei Abweichung wird die Datei
   gelesen und per SHA-256 verglichen. Eine Datei, die nur angefasst wurde
   (`touch`), gilt als unverändert.
3. **Einordnen.**
   - Inhaltsdateien: neu, verändert (nur Text oder auch Kopfdaten), gelöscht.
   - Globale Dateien (Konfiguration, `layouts`, `data`, `i18n`, `assets`,
     Theme, Hugo-Programm, das Werkzeug selbst): Jede Änderung führt zu einem
     vollständigen Bau.
   - Statische Dateien: Hugo gleicht sie in jedem Lauf selbst ab; gerendert
     wird dafür nichts.
4. **Nichts geändert:** Hugo wird nicht gestartet.
5. **Plan.** Aus den geänderten Dateien entstehen nach den Regeln (unten) die
   logischen Pfade der zu rendernden Seiten. Daraus wird eine
   Segment-Konfiguration erzeugt und Hugo mit `--renderSegments` gestartet.
6. **Nachprüfung gegen Hugos eigene Angaben.** Jeder Lauf rendert ein Manifest
   (`layouts/index.hugoinkrement.hugoinkrement`), in dem Hugo je Seite logischen Pfad,
   Quelldatei, Ausgabeadressen, Terme und Übersetzungen meldet. Damit wird
   geprüft:
   - Kommt durch die Änderung ein Pfad hinzu, den der Plan nicht kannte (neuer
     Term, abweichender Pfad einer neuen Seite), folgt ein **Nachlauf** nur
     für diese Pfade.
   - Haben sich Menüs, Sprachen oder Taxonomien geändert, folgt ein
     vollständiger Bau.
   - Jede geplante Seite muss tatsächlich neu geschrieben sein. Sonst folgt
     ein vollständiger Bau.
7. **Aufräumen.** Ausgabedateien, die der vorige Stand kannte und der neue
   nicht mehr, werden entfernt (gelöschte Seiten, geänderte Adressen, Aliase,
   verwaiste Blätterseiten, gelöschte statische Dateien).
8. **Zustand festschreiben** — in einer Transaktion und nur nach Erfolg.

Der Bauzustand liegt in `<Projekt>/.hugo-inkrement/state.sqlite` und übersteht
Neustarts. Das Verzeichnis trägt eine eigene `.gitignore`.

## Regeln für Abhängigkeiten

Hugo legt nicht offen, welche Seite welche andere liest. Das Werkzeug arbeitet
deshalb mit Regeln, getrennt nach Art der Änderung:

| Regel | rendert zusätzlich |
|---|---|
| `self` | die Seite selbst |
| `translations` | die Seite in allen Sprachen |
| `ancestors` | alle übergeordneten Abschnitte bis zur Startseite |
| `parent`, `home` | nur den direkten Abschnitt bzw. nur die Startseite |
| `terms` | die Termseiten der Seite (Kategorien, Tags) |
| `taxonomies` | die Übersichtsseiten dieser Taxonomien |
| `section` | den ganzen obersten Abschnitt der Seite |
| `siblings` | alle Seiten unter demselben Abschnitt |
| `sitemap`, `404`, `robots` | Sitemap, Fehlerseite, robots.txt |
| `all` | vollständiger Bau |

Vorgabe:

```json
{
  "rules": {
    "body": ["self", "ancestors", "terms"],
    "meta": ["self", "translations", "ancestors", "terms", "taxonomies", "sitemap", "404"]
  }
}
```

`body` gilt, wenn sich nur der Text geändert hat; `meta`, wenn sich Kopfdaten
geändert haben, die Seite neu ist, gelöscht wurde oder zeitgesteuert fällig
wird. Bei mehrsprachigen Webseiten werden Listenseiten nur in der Sprache der
geänderten Seite gerendert.

## Einstellungen

Optional in `<Projekt>/hugo-inkrement.json`:

| Schlüssel | Vorgabe | Bedeutung |
|---|---|---|
| `rules` | siehe oben | Regeln je Änderungsart |
| `always` | `[]` | Pfadmuster, die bei jedem Lauf mit Änderungen mitgerendert werden |
| `defer_paths` | `[]` | teure Listenseiten, die gesammelt gerendert werden: logische Pfade (`"/"`, `"/produkt"`) oder Seitenarten (`"kind:sitemap"`) |
| `defer_seconds` | `0` | Frist dafür; 0 schaltet das Zurückstellen aus |
| `max_ratio` | `0.4` | Anteil geänderter Inhaltsdateien, ab dem vollständig gebaut wird |
| `max_patterns` | `3000` | Zahl der Pfadmuster, ab der vollständig gebaut wird |
| `mass_delete_ratio` | `0.25` | Schutzgrenze: Mehr veraltete Dateien werden nicht gelöscht |
| `global_ignore` | `[]` | Dateimuster, die nie einen vollständigen Bau auslösen |
| `global_ignore_added` | `[]` | Dateimuster, bei denen neue Dateien keinen vollständigen Bau auslösen |
| `extra_global` | `[]` | weitere Dateien oder Verzeichnisse, deren Änderung vollständig baut |
| `hugo_args` | `[]` | zusätzliche Schalter für Hugo, etwa `["--minify"]` |
| `verify_ignore` | `[]` | reguläre Ausdrücke für `--verify` |

### Zurückstellen teurer Listenseiten

Listenseiten, die alle Seiten durchlaufen (Startseite mit Suchindex, ein
Abschnitt mit Tausenden Einträgen, Sitemap), kosten oft mehr als alle
geänderten Seiten zusammen. Mit

```json
{ "defer_paths": ["/", "/produkt", "kind:sitemap"], "defer_seconds": 1800 }
```

werden sie nicht bei jeder Änderung gerendert, sondern gesammelt: spätestens
beim ersten Lauf, der 1800 Sekunden nach der ersten Zurückstellung startet. Bis
dahin zeigen diese Seiten den alten Stand. Das Nachholen braucht einen Aufruf
(Cron oder nächster Bau); `--flush` holt sofort nach.

## Messwerte

| Webseite | vollständig | eine Seite, Vorgaberegeln | nur die Seite |
|---|---|---|---|
| autoprofis24.de (1.147 Seiten, 8 Sprachen, Entwicklungsrechner) | 5,4 s | 0,8 s | 0,5 s |
| solar-spar.de (23.772 Seiten, linada) | 91 s | 47 s | 10 s |

Bei solar-spar.de entfallen von den 47 s rund 17 s auf `/produkt` (RSS mit
95 MB) und 19 s auf die Startseite (Suchindex mit 11 MB). Ohne Änderung
endet ein Lauf nach 0,15 s, ohne Hugo zu starten.

Vergleich mit einem vollständigen Referenzbau nach inkrementellen Läufen:
bei autoprofis24.de alle 3.134 Dateien gleich (ohne die `<description>`-Zeilen,
siehe Grenzen), bei solar-spar.de 49.015 von 49.018 — die drei Abweichungen
sind reihenfolge- und zeitabhängige Ausgaben der Webseite.

Einlesen und Indexieren fallen in jedem Lauf vollständig an (solar-spar.de:
7,4 s); gespart wird nur beim Rendern.

## Grenzen und Risiken

- **Hugo liest immer alles.** `--renderSegments` überspringt nur das Rendern.
  Der Sockel aus Einlesen und Indexieren wächst mit der Seitenzahl.
- **Abhängigkeiten sind Regeln, kein Wissen.** Zeigt eine Vorlage Daten einer
  fremden Seite an einer Stelle, die keine Regel erfasst (ähnliche Beiträge,
  „neueste Artikel“ in jeder Seitenleiste, `GetPage` in Shortcodes, Verweise
  per `ref` nach einer Adressänderung), bleibt diese Stelle bis zum nächsten
  vollständigen Bau alt. `--verify` zeigt solche Lücken; danach die Regeln
  erweitern (`section`, `siblings`, `always`) oder regelmäßig `--full` bauen.
- **Kein Zwischenverzeichnis.** Gebaut wird direkt im Ziel. Scheitert Hugo
  mitten im Lauf, können einzelne Seiten schon neu sein. Der Zustand bleibt
  dann unverändert, der nächste Lauf wiederholt alles Offene.
- **Reihenfolgeabhängige Vorlagen.** Vorlagen, die sich über den Lauf hinweg
  etwas merken („nur beim ersten Vorkommen ausgeben“), liefern im Teilbau
  andere Bytes als im Vollbau. Bei autoprofis24.de betrifft das die
  `<description>`-Zeilen in `index.xml`.
- **Zeitabhängige Vorlagen** (`now`, Alter, Jahreszahl) ändern ihre Ausgabe
  ohne Dateiänderung; das erfasst nur ein vollständiger Bau.
- **Terminierte Seiten.** `publishDate`, `date` und `expiryDate` werden aus den
  Kopfdaten gelesen und lösen zum Termin einen Lauf aus — aber nur, wenn das
  Werkzeug dann aufgerufen wird (Cron). Zeitangaben ohne Zone gelten als UTC.
- **Nicht im Manifest:** Seiten mit `build.list: never` und kopflose Bündel
  meldet Hugo nicht. Sie werden bei Änderung gerendert, ihre Ausgabedateien
  aber nicht nachverfolgt und beim Löschen nicht entfernt.
- **Seitenressourcen** gelöschter Bündel (Bilder im Seitenordner) bleiben im
  Ziel liegen.
- **Neue Dateien unter `assets`** lösen in der Vorgabe einen vollständigen Bau
  aus, weil Vorlagen sie per `resources.Match` oder `fileExists` finden
  können. Mit `global_ignore_added` lässt sich das für einzelne Verzeichnisse
  abschalten.
- **Blätterseiten.** Schrumpft eine paginierte Liste, werden überzählige
  `page/N/` der gerenderten Listen entfernt. Geprüft ist das nur an einer
  Webseite ohne Paginierung.
- **Projekte nur mit `config/_default/`** ohne Konfigurationsdatei im
  Projektstamm werden nicht unterstützt.
- **Hugo-Eigenheit:** Mehrere `includes`-Einträge mit je zwei Feldern wertet
  Hugo 0.164/0.170 nicht zuverlässig aus. Das Werkzeug schreibt deshalb je
  Segment genau einen Eintrag mit Pfad-Aufzählung, und der Sprachfilter heißt
  ab 0.153 `sites.matrix`, davor `lang`.
