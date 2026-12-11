// Die vom KI-Assistenten unterstützten Claude-Modelle — der RÜCKFALL, wenn die
// hugocms.ini keine eigene Liste vorgibt ([ai] models). Der Aktualisieren-Knopf
// im Konfigurationsdialog holt die aktuelle Liste von der API und schreibt sie
// dorthin; danach gilt sie statt dieser. Bei der Ersteinrichtung gibt es weder
// INI noch API-Schlüssel — dort ist diese Liste die einzige Quelle.
//
// Die Liste ist geschlossen: Das Backend nimmt nur diese Modelle an
// (backend/core/AiModels.php, dort bei Änderungen mitpflegen). Kennungen
// älterer Generationen aus bestehenden Installationen bildet es auf das
// aktuelle Modell ihrer Reihe ab.
export const AI_MODELS = [
  'claude-opus-5-5', // Standard des Assistenten
  'claude-fable-5-2', // stärkstes Modell, doppelter Preis — für schwierige Fälle
  'claude-sonnet-5-5', // ausgewogen: nahe an Opus, günstiger
  'claude-haiku-5-5', // schnell und sehr günstig für einfache Aufgaben
]

// Standardmodell (entspricht AiModels::DEFAULT im Backend).
export const DEFAULT_AI_MODEL = AI_MODELS[0]

// Anzeigenamen der unterstützten Modelle. Nur für die Darstellung: gespeichert,
// gesendet und verglichen wird überall die Kennung. Eigennamen, daher ohne
// Einträge in den Übersetzungsdateien.
const AI_MODEL_LABELS = {
  'claude-opus-5-5': 'Claude Opus 5.5',
  'claude-fable-5-2': 'Claude Fable 5.2',
  'claude-sonnet-5-5': 'Claude Sonnet 5.5',
  'claude-haiku-5-5': 'Claude Haiku 5.5',
}

// Anzeigename zu einer Modell-Kennung. Kennungen älterer Generationen stehen
// noch in gespeicherten Einträgen (Content-Qualität, Freigabe-Warteschlange);
// sie werden nach demselben Muster lesbar gemacht (claude-opus-4-8 →
// „Claude Opus 4.8“, ein Datums-Suffix fällt weg). Was nicht ins Muster passt,
// bleibt unverändert; ein leerer Wert ergibt eine leere Zeichenkette.
export function modelLabel(id) {
  if (!id) return ''
  if (AI_MODEL_LABELS[id]) return AI_MODEL_LABELS[id]
  const m = /^claude-([a-z]+)-(\d+)(?:-(\d{1,2}))?(?:-\d{8})?$/.exec(id)
  if (!m) return id
  const reihe = m[1].charAt(0).toUpperCase() + m[1].slice(1)
  return `Claude ${reihe} ${m[2]}${m[3] ? '.' + m[3] : ''}`
}

// Einträge für ein Auswahlfeld (v-select): Wert = Kennung, Titel = Anzeigename.
export function modelItems(ids) {
  return ids.map((id) => ({ value: id, title: modelLabel(id) }))
}
