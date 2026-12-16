// Hugo-Shortcodes ({{< … >}}, {{% … %}}) im visuellen Markdown-Editor.
//
// Ein Shortcode bleibt im Editor gewöhnlicher, bearbeitbarer Text, wird aber
// weder beim Einlesen noch beim Speichern als Markdown behandelt. Sonst
// bekämen Zeichen mit Markdown-Bedeutung in seinen Angaben einen Schrägstrich
// (klassen="text-[2.5rem]" → "text-\[2.5rem\]").
//
// Verweise mit einem Shortcode als Ziel — [Kontakt]({{< relref "/kontakt" >}})
// — erkennt markdown-it wegen der Leerzeichen nicht als Verweis. Hier werden
// sie zu echten Verweisen, deren Adresse der Shortcode ist.
import { Node } from '@tiptap/core'
import { wrapRule } from './sourceNodes'

const SHORTCODE = '\\{\\{<[\\s\\S]*?>\\}\\}|\\{\\{%[\\s\\S]*?%\\}\\}'
// Verweisziel: mindestens ein Shortcode, davor und danach beliebige
// Adressteile ohne Leerraum und Klammern (etwa „#kontaktformular“).
const TARGET = `[^\\s()<>{]*(?:(?:${SHORTCODE})[^\\s()<>{]*)+`

function matchAt(pattern, text, pos) {
  const re = new RegExp(pattern, 'y')
  re.lastIndex = pos
  return re.exec(text)?.[0] ?? null
}

function shortcodeRule(state, silent) {
  if (!state.src.startsWith('{{', state.pos)) return false
  const source = matchAt(SHORTCODE, state.src.slice(0, state.posMax), state.pos)
  if (source === null) return false
  if (!silent) state.push('text', '', 0).content = source
  state.pos += source.length
  return true
}

// Liest ab der Klammer „[“ einen Verweis mit Shortcode als Ziel. Liefert null,
// wenn dort keiner steht — dann gilt die gewöhnliche Regel von markdown-it.
function parseShortcodeLink(state, start) {
  if (state.src[start] !== '[') return null
  const { parseLinkLabel, parseLinkTitle } = state.md.helpers
  const labelEnd = parseLinkLabel(state, start, true)
  if (labelEnd < 0 || state.src[labelEnd + 1] !== '(') return null
  const href = matchAt(TARGET, state.src, labelEnd + 2)
  if (href === null) return null

  let pos = labelEnd + 2 + href.length
  let title = ''
  const gap = matchAt('\\s+', state.src, pos)
  if (gap !== null) {
    const parsed = parseLinkTitle(state.src, pos + gap.length, state.posMax)
    if (parsed.ok) {
      title = parsed.str
      pos = parsed.pos
    }
    pos += matchAt('\\s*', state.src, pos).length
  }
  if (pos >= state.posMax || state.src[pos] !== ')') return null
  return { labelEnd, href, title, end: pos + 1 }
}

const linkWithShortcode = (original) => (state, silent) => {
  const start = state.pos
  const link = parseShortcodeLink(state, start)
  if (link === null) return original(state, silent)
  if (!silent) {
    const max = state.posMax
    state.pos = start + 1
    state.posMax = link.labelEnd
    const open = state.push('link_open', 'a', 1)
    open.attrs = [['href', link.href]]
    if (link.title !== '') open.attrs.push(['title', link.title])
    state.linkLevel++
    state.md.inline.tokenize(state)
    state.linkLevel--
    state.push('link_close', 'a', -1)
    state.posMax = max
  }
  state.pos = link.end
  return true
}

// Ein Bild mit Shortcode als Adresse läuft wie jedes Bild als Quelltext durch
// (html_inline wird zum Knoten SourceInline, siehe sourceNodes.js).
const imageWithShortcode = (original) => (state, silent) => {
  const start = state.pos
  const link = state.src[start] === '!' ? parseShortcodeLink(state, start + 1) : null
  if (link === null) return original(state, silent)
  if (!silent) state.push('html_inline', '', 0).content = state.src.slice(start, link.end)
  state.pos = link.end
  return true
}

const prepared = new WeakSet()

// Wird von tiptap-markdown vor jedem Einlesen mit derselben Instanz aufgerufen.
function setupShortcodes(md) {
  if (prepared.has(md)) return
  prepared.add(md)
  md.inline.ruler.after('text', 'hugo_shortcode', shortcodeRule)
  wrapRule(md.inline.ruler, 'link', linkWithShortcode)
  wrapRule(md.inline.ruler, 'image', imageWithShortcode)
}

// Ersetzt den Text-Knoten des StarterKit; nur das Speichern unterscheidet sich.
export const ShortcodeText = Node.create({
  name: 'text',
  group: 'inline',
  addStorage() {
    return {
      markdown: {
        serialize(state, node) {
          for (const part of node.text.split(new RegExp(`(${SHORTCODE})`))) {
            if (part === '') continue
            if (new RegExp(`^(?:${SHORTCODE})$`).test(part)) state.text(part, false)
            // Wie tiptap-markdown: getippte spitze Klammern bleiben Text.
            else state.text(part.replace(/</g, '&lt;').replace(/>/g, '&gt;'))
            // Ab hier steht nichts mehr am Absatzanfang (dort maskiert der
            // Serialisierer zusätzlich Zeichen wie „-“ und „#“).
            state.atBlockStart = false
          }
        },
        parse: { setup: setupShortcodes },
      },
    }
  },
})

// Der Serialisierer maskiert Klammern und Anführungszeichen in Adressen; in
// einem Shortcode als Verweisziel wird das hier zurückgenommen.
export function restoreShortcodeTargets(markdown) {
  return markdown.replace(
    new RegExp(`\\]\\(${TARGET}`, 'g'),
    (target) => '](' + target.slice(2).replace(/\\([()"])/g, '$1'),
  )
}
