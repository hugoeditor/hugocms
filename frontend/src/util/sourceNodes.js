// Quelltext-Knoten im visuellen Markdown-Editor: Was der Editor nicht als
// bearbeitbares Element kennt — HTML, Tabellen und Bilder —, läuft als
// Quelltext unverändert hindurch. Ohne diese Knoten schreibt tiptap-markdown
// HTML maskiert zurück (&lt;div&gt;), zieht Tabellen zu Fließtext zusammen und
// lässt Bilder fallen; beim Speichern wäre der Inhalt zerstört.
//
//   SourceBlock   eigener Absatz: <div>…</div>, <script>, <!-- … -->, Tabelle
//   SourceInline  im Fließtext: einzelner Tag (<small>, <br>, </a>) oder Bild
// Der Text zwischen zwei Inline-Tags bleibt damit bearbeitbar, die Tags selbst
// sind unteilbar. HTML wird nur angezeigt, nie ausgeführt: Der Quelltext steckt
// in einem Attribut und erscheint als Textinhalt.
import { Node, mergeAttributes } from '@tiptap/core'

const BLOCK_ATTR = 'data-hugocms-source-block'
const INLINE_ATTR = 'data-hugocms-source-inline'

// Ersetzt eine Regel von markdown-it durch eine Hülle um dieselbe Regel.
// markdown-it bietet dafür keinen öffentlichen Zugriff auf die alte Funktion.
export function wrapRule(ruler, name, wrap) {
  const rule = ruler.__rules__.find((r) => r.name === name)
  ruler.at(name, wrap(rule.fn), { alt: rule.alt })
}

// Tabelle: statt der vielen Einzel-Token ein einziges mit dem Quelltext.
// getLines entfernt dabei den Einzug umgebender Listen und Zitate.
const tableAsSource = (original) => (state, startLine, endLine, silent) => {
  const count = state.tokens.length
  if (!original(state, startLine, endLine, silent)) return false
  if (silent) return true
  state.tokens.length = count
  const token = state.push('html_block', '', 0)
  token.content = state.getLines(startLine, state.line, state.blkIndent, true)
  token.map = [startLine, state.line]
  return true
}

// Bild: den Quelltext am Token vermerken. Die Verweisform ![Alt][Name] wird
// ausgeschrieben, weil der Editor die Definition „[Name]: …“ nicht behält.
const imageWithSource = (original) => (state, silent) => {
  const start = state.pos
  if (!original(state, silent)) return false
  if (silent) return true
  const token = state.tokens[state.tokens.length - 1]
  const source = state.src.slice(start, state.pos)
  const title = token.attrGet('title')
  token.meta = {
    source: source.endsWith(')')
      ? source
      : `![${token.content}](${token.attrGet('src')}${title ? ` "${title.replace(/"/g, '\\"')}"` : ''})`,
  }
  return true
}

const prepared = new WeakSet()

// Wird von tiptap-markdown vor jedem Einlesen aufgerufen, immer mit derselben
// markdown-it-Instanz.
function setupSourceTokens(md) {
  if (prepared.has(md)) return
  prepared.add(md)
  const escape = md.utils.escapeHtml
  // Nur der Parser erkennt HTML; die Option html von tiptap-markdown bleibt
  // aus, damit nichts davon als echtes Element in den Editor gelangt.
  md.set({ html: true })
  wrapRule(md.block.ruler, 'table', tableAsSource)
  wrapRule(md.inline.ruler, 'image', imageWithSource)
  const inline = (source) => `<span ${INLINE_ATTR}="${escape(source)}"></span>`
  md.renderer.rules.html_block = (tokens, i) =>
    `<div ${BLOCK_ATTR}="${escape(tokens[i].content.replace(/\n+$/, ''))}"></div>`
  md.renderer.rules.html_inline = (tokens, i) => inline(tokens[i].content)
  md.renderer.rules.image = (tokens, i) => inline(tokens[i].meta.source)
  // tiptap-markdown entfernt einen Zeilenumbruch, der direkt auf ein Element
  // folgt; aus „</a>⏎oder“ würde „</a>oder“. Im Editor ist ein weicher Umbruch
  // ohnehin ein Leerzeichen.
  md.renderer.rules.softbreak = () => ' '
}

function sourceAttribute(name) {
  return {
    source: {
      default: '',
      parseHTML: (element) => element.getAttribute(name) ?? '',
      renderHTML: ({ source }) => ({ [name]: source }),
    },
  }
}

export const SourceBlock = Node.create({
  name: 'sourceBlock',
  group: 'block',
  atom: true,
  selectable: true,
  draggable: true,

  addOptions() {
    return { hint: '' }
  },
  addAttributes() {
    return sourceAttribute(BLOCK_ATTR)
  },
  parseHTML() {
    return [{ tag: `div[${BLOCK_ATTR}]` }]
  },
  renderHTML({ node, HTMLAttributes }) {
    return ['div', mergeAttributes({ class: 'source-block', title: this.options.hint }, HTMLAttributes), node.attrs.source]
  },
  renderText({ node }) {
    return node.attrs.source
  },
  addStorage() {
    return {
      markdown: {
        serialize(state, node) {
          // text(…, false): unmaskiert, aber mit dem Einzug umgebender Listen
          // und Zitate vor jeder Zeile.
          state.text(node.attrs.source, false)
          state.closeBlock(node)
        },
        parse: { setup: setupSourceTokens },
      },
    }
  },
})

export const SourceInline = Node.create({
  name: 'sourceInline',
  group: 'inline',
  inline: true,
  atom: true,
  selectable: true,

  addOptions() {
    return { hint: '' }
  },
  addAttributes() {
    return sourceAttribute(INLINE_ATTR)
  },
  parseHTML() {
    return [{ tag: `span[${INLINE_ATTR}]` }]
  },
  renderHTML({ node, HTMLAttributes }) {
    return ['span', mergeAttributes({ class: 'source-inline', title: this.options.hint }, HTMLAttributes), node.attrs.source]
  },
  renderText({ node }) {
    return node.attrs.source
  },
  addStorage() {
    return {
      markdown: {
        serialize(state, node) {
          state.text(node.attrs.source, false)
        },
        parse: {},
      },
    }
  },
})

// Klartext eines Knotens ohne eigenen Textinhalt, für die Zwischenablage.
export function leafText(node) {
  if (node.type.name === 'hardBreak') return '\n'
  return node.attrs.source ?? ''
}
