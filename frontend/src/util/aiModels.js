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
