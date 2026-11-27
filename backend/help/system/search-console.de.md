---
title: "Search Console anbinden"
summary: "HugoCMS liest die Google Search Console über ein Dienstkonto. Diese Seite erklärt, wie das Dienstkonto angelegt, hinterlegt und einer Webseite zugeordnet wird."
see_also: []
---

## Überblick

Die Anbindung nutzt ein **Dienstkonto** (Service Account) von Google. Ein
Dienstkonto ist ein technisches Konto mit eigener E-Mail-Adresse und einem
Schlüssel; es meldet sich ohne Browser-Anmeldung an. HugoCMS erhält damit
**nur Lesezugriff** — in der Search Console wird nichts geändert.

Die Einrichtung hat drei Teile:

1. Dienstkonto in der Google Cloud anlegen und Schlüsseldatei erzeugen.
2. Schlüsseldatei in HugoCMS hinterlegen (einmal für die ganze Installation).
3. Dienstkonto in der Search Console als Nutzer eintragen und die Property der
   Webseite zuordnen (je Webseite).

Voraussetzungen: eine gültige Pro-Lizenz, ein konfiguriertes Hugo-Projekt und
die PHP-Erweiterung **OpenSSL** auf dem Server.

## 1. Dienstkonto anlegen

1. Die [Google Cloud Console](https://console.cloud.google.com/) öffnen und ein
   Projekt wählen oder anlegen.
2. Unter **APIs und Dienste → Bibliothek** die **Google Search Console API**
   suchen und **aktivieren**. Ohne diesen Schritt lehnt Google jede Abfrage ab.
3. Unter **IAM und Verwaltung → Dienstkonten** ein Dienstkonto erstellen. Der
   Name ist frei wählbar; Rollen im Cloud-Projekt braucht es nicht.
4. Das Dienstkonto öffnen, den Reiter **Schlüssel** wählen und über
   **Schlüssel hinzufügen → Neuen Schlüssel erstellen** eine Datei im Format
   **JSON** erzeugen. Der Browser lädt sie herunter.

Die Schlüsseldatei ist ein Geheimnis: Wer sie besitzt, kann sich als das
Dienstkonto anmelden. Nach dem Hinterlegen sollte sie nicht offen herumliegen.

## 2. Schlüsseldatei hinterlegen

1. In HugoCMS **Konfiguration ändern** öffnen und zum Abschnitt
   **Search Console** springen.
2. Die heruntergeladene JSON-Datei in einem Texteditor öffnen und ihren
   **gesamten Inhalt** in das Feld einfügen.
3. Speichern.

HugoCMS übernimmt aus der Datei nur die Adresse des Dienstkontos und den
privaten Schlüssel und legt beides in der `hugocms.ini` ab (`[services]`,
`gsc_client_email` und `gsc_private_key`). Der private Schlüssel wird danach
nicht mehr angezeigt. Ein leeres Feld lässt ihn unverändert, eine neue
Schlüsseldatei ersetzt ihn.

Ob die Anmeldung gelingt, zeigt der **Systemstatus** über die Schaltfläche
**Prüfen** im Abschnitt „Zugänge".

## 3. Property zuordnen

Das Dienstkonto sieht nur Properties, bei denen es als Nutzer eingetragen ist.

1. Die [Google Search Console](https://search.google.com/search-console) öffnen
   und die Property der Webseite wählen.
2. Unter **Einstellungen → Nutzer und Berechtigungen** einen Nutzer hinzufügen.
3. Die Adresse des Dienstkontos eintragen (sie endet auf
   `.iam.gserviceaccount.com`). Die Berechtigung **Eingeschränkt** genügt.
4. In HugoCMS den **SEO-Check** öffnen, den Reiter **Search Console** wählen
   und die Property zuordnen. Passt eine Property zur Adresse der Webseite, ist
   sie vorausgewählt.

Die Zuordnung nimmt ein Administrator vor, weil die Auswahl alle Properties des
Dienstkontos zeigt. Sie wird in der Konfiguration der Webseite gespeichert
(`[search_console] property`).

## Domain- und URL-Präfix-Property

Die Search Console kennt zwei Arten von Properties:

- **Domain** (`sc-domain:example.com`) umfasst alle Subdomains und Protokolle.
  Wenn vorhanden, ist sie die bessere Wahl.
- **URL-Präfix** (`https://www.example.com/`) umfasst nur Adressen, die genau
  so beginnen.

## KI-Aufträge aus den Chancenlisten

Ist der KI-Assistent eingerichtet, tragen die Einträge der Chancenlisten eine
Schaltfläche, die den Assistenten mit genau diesem Eintrag beauftragt:

- **Schwache Klickrate** — der Assistent überarbeitet nur Titel und
  Beschreibung; der Text der Seite bleibt unverändert.
- **Sinkende Klicks** — der Assistent sucht veraltete Angaben und dünne
  Abschnitte und aktualisiert sie. Was er nicht sicher wissen kann (Preise,
  Termine), ändert er nicht, sondern nennt es zur Prüfung.
- **Suchanfragen kurz vor der ersten Seite** — die Liste nennt je Suchanfrage
  die Seite, die dafür am häufigsten erscheint. Der Assistent baut diese Seite
  für die Suchanfrage aus. Geschrieben wird nur diese eine Datei; sinnvolle
  Verweise von anderen Seiten nennt er als Vorschlag.
- **Mehrere Seiten für dieselbe Suchanfrage** — das Stethoskop startet eine
  Untersuchung: Der Assistent liest die beteiligten Seiten und empfiehlt,
  Schwerpunkte zu trennen, die Seiten zusammenzuführen oder nichts zu ändern.
  Dabei schreibt er nichts. Mit der Umsetzung können Sie ihn anschließend im
  selben Gespräch beauftragen.

Es gilt der eingestellte Schreibmodus des Assistenten. Findet er keinen
sinnvollen Ansatz, schreibt er nichts und begründet das. Die Schaltfläche ist
ausgegraut, wenn sich zur Adresse keine Quelldatei finden lässt.

## Aufträge im Hintergrund erledigen

Neben dem Zauberstab steht eine Schaltfläche mit Uhr: Sie startet den
Assistenten nicht sofort, sondern merkt den Auftrag für den Hintergrundlauf
der Content-Verbesserung vor. Je Chancenliste gibt es zusätzlich „Alle für den
Hintergrundlauf vormerken".

- Der Lauf arbeitet die Aufträge nach denselben Regeln ab wie die übrige
  Content-Verbesserung: Zeitfenster, Tagesmenge und Pause gelten gemeinsam.
- Das Ergebnis liegt als Entwurf in der Freigabe-Warteschlange oder wird im
  Automatikmodus terminiert.
- Der Lauf rechnet mit den dann aktuellen Daten. Besteht der Anlass nicht mehr
  (die Klickrate stimmt inzwischen, die Seite ist indexiert), entfällt der
  Auftrag ohne KI-Aufruf.
- Mehrere Aufträge zu einer Datei werden in einem Durchgang bearbeitet.
- Findet der Assistent nichts zu tun, gilt der Auftrag als erledigt.

Vorgemerkte Seiten stehen in der Liste der Content-Qualität unter „zu
verbessern", gekennzeichnet mit dem Anlass. Der Abgrenzungsvorschlag und die
reinen Erklärungen (Stethoskop) lassen sich nicht vormerken — sie liefern nur
einen Text und bleiben Sofortaufträge.

## Indexierung

Der Unterreiter „Indexierung" zeigt, welche Seiten der Webseite in Googles
Index stehen und aus welchem Grund die übrigen fehlen. Googles eigenen Bericht
„Seitenindexierung" gibt es über die Schnittstelle nicht; HugoCMS prüft deshalb
die Adressen der eigenen Sitemap einzeln und ordnet sie nach Grund.

- **Voraussetzung:** Die Webseite ist gebaut und enthält eine Sitemap.
- **Prüfung starten:** HugoCMS prüft die Adressen in kleinen Paketen, solange
  die Ansicht geöffnet ist. Anhalten ist jederzeit möglich; der nächste Start
  setzt dort fort.
- **Was geprüft wird:** zuerst nie geprüfte Seiten ohne Impressionen, danach
  nicht indexierte Seiten, deren Ergebnis älter als 14 Tage ist. Seiten mit
  Impressionen gelten ohne Prüfung als indexiert; mit dem Häkchen „auch Seiten
  mit Impressionen prüfen" werden sie nachgeholt.
- **Kontingent:** Google erlaubt 2.000 Prüfungen je Tag und Property. Ist es
  erschöpft, hält die Prüfung an; die Ergebnisse bleiben gespeichert.

Ist der KI-Assistent eingerichtet, trägt jede nicht indexierte Zeile eine
Schaltfläche. Der Zauberstab lässt den Assistenten die Ursache suchen und in
der Quelldatei beheben — bei „noindex", einer abweichenden maßgeblichen
Adresse, „Soft 404" und „abgerufen, nicht aufgenommen". Das Stethoskop erklärt
bei allen übrigen Gründen (robots.txt, 404, Serverfehler, Weiterleitung,
Zugriff, noch nicht abgerufen), wo die Ursache liegt, und ändert nichts.

Die Übersicht kennt nur die Adressen der eigenen Sitemap. Adressen, die Google
selbst gefunden hat (alte Pfade, Varianten mit Parametern), zeigt nur der
Bericht in der Search Console.

## Inhaltslücken

Im Dialog „Suchanfragen dieser Seite" und in der aufgeklappten
Search-Console-Zeile über dem Editor sind Suchanfragen mit „fehlt im Text"
gekennzeichnet, wenn mindestens eines ihrer Wörter im Text der Seite nicht
vorkommt. Google zeigt die Seite dafür an, sie beantwortet die Anfrage aber
vermutlich nicht.

Der Vergleich ist bewusst grob: Er prüft Wörter, keine Bedeutung. Eine
Umschreibung im Text erkennt er nicht, und berücksichtigt werden nur
Suchanfragen mit mindestens 10 Impressionen in 28 Tagen (bei längeren
Zeiträumen entsprechend mehr).

Mit „Inhaltslücken mit KI schließen" ordnet der Assistent jede dieser
Suchanfragen ein: Passt sie zum Thema der Seite und fehlt die Antwort, ergänzt
er einen Abschnitt oder eine kurze Frage-Antwort-Passage. Passt sie nicht,
schreibt er dazu nichts und nennt sie als mögliches Thema für eine eigene
Seite.

## Häufige Fehler

- **„Die Search-Console-API ist … nicht eingeschaltet"** — Schritt 2 unter
  „Dienstkonto anlegen" fehlt. Nach dem Aktivieren kann es einige Minuten
  dauern, bis Google die Änderung übernimmt.
- **Die Liste der Properties ist leer** — das Dienstkonto ist noch bei keiner
  Property als Nutzer eingetragen.
- **Eine Property erscheint als „Nicht bestätigt"** — die Property ist in der
  Search Console nicht bestätigt; sie lässt sich nicht zuordnen.
- **„Google hat die Anmeldung des Dienstkontos abgelehnt"** — der Schlüssel
  wurde in der Google Cloud gelöscht, das Dienstkonto ist deaktiviert, oder die
  Uhr des Servers weicht stark ab.
