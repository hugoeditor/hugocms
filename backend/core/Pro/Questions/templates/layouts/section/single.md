{{- /* Fragen & Antworten (HugoCMS Pro): Markdown-Fassung einer Frage.

       Wirkt nur, wenn die Webseite für Einzelseiten ein Ausgabeformat
       "markdown" eingeschaltet hat (outputs.page) – sonst bleibt die Datei
       ungenutzt. Die Frage steht im Seitenkopf, nicht im Text; ohne diese
       Vorlage enthielte die Markdown-Fassung nur die Antwort.

       Besuchertext steht als Zitat (jede Zeile beginnt mit "> "), damit er in
       der Markdown-Fassung keine eigene Struktur bilden kann. */ -}}
{{- $t := partial "questions/texts.html" . -}}
# {{ .Title }}

*Source: {{ .Permalink }}{{ if not .Date.IsZero }} · {{ .Date.Format "2006-01-02" }}{{ end }}*

## {{ $t.question }}{{ with .Params.asker }} ({{ . }}){{ end }}

> {{ (.Params.question | default .Title) | replaceRE "\r?\n" "\n> " }}

## {{ $t.answer }} ({{ $t.team }})

{{ with trim .RenderShortcodes "\n\r\t " }}{{ . }}{{ else }}{{ $t.notAnswered }}{{ end }}
{{- range sort (.Resources.ByType "page") "Date" }}{{ if not .Draft }}

## {{ $t.reply }}{{ with .Params.author }} ({{ . }}){{ end }}, {{ .Date.Format "2006-01-02" }}

> {{ .Params.reply | default "" | replaceRE "\r?\n" "\n> " }}
{{- with trim .RenderShortcodes "\n\r\t " }}

### {{ $t.answer }} ({{ $t.team }})

{{ . }}
{{- end }}
{{- end }}{{ end }}
