<script setup>
// Tagesverlauf EINER Kennzahl der Search Console als Liniendiagramm: der
// aktuelle Zeitraum als durchgezogene Linie, der Vorzeitraum (falls vorhanden)
// gestrichelt und grau dahinter. Bewusst eine Kennzahl je Diagramm — Klicks,
// Impressionen, Klickrate und Position haben unvergleichbare Skalen, und eine
// zweite Y-Achse verleitet zu Fehlschlüssen.
//
// Eigenes SVG statt einer Diagramm-Bibliothek (keine neue Abhängigkeit). Die
// Breite folgt dem Container, damit Schrift und Linienstärke nicht verzerren.
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'

const props = defineProps({
  // [{ date: 'YYYY-MM-DD', value: number|null }] — null = keine Daten an dem Tag
  series: { type: Array, required: true },
  // Vorzeitraum gleicher Länge (Tag n gehört zu Tag n des aktuellen) oder null
  previous: { type: Array, default: null },
  // Position: kleiner ist besser — die Achse steht dann auf dem Kopf (1 oben).
  inverted: { type: Boolean, default: false },
  // Formatiert einen Wert für Achse und Tooltip.
  format: { type: Function, required: true },
  // Formatiert ein Datum (ausführlich für den Tooltip, kurz für die Achse).
  formatDate: { type: Function, required: true },
  formatDay: { type: Function, required: true },
  label: { type: String, required: true }, // Name der Kennzahl
  currentLabel: { type: String, required: true },
  previousLabel: { type: String, required: true },
})

const HEIGHT = 240
const M = { top: 12, right: 14, bottom: 26, left: 52 }

const box = ref(null)
const width = ref(720)
let observer = null
onMounted(() => {
  if (!box.value) return
  width.value = Math.max(320, box.value.clientWidth)
  observer = new ResizeObserver((entries) => {
    width.value = Math.max(320, Math.round(entries[0].contentRect.width))
  })
  observer.observe(box.value)
})
onBeforeUnmount(() => observer?.disconnect())

const innerW = computed(() => width.value - M.left - M.right)
const innerH = HEIGHT - M.top - M.bottom

const values = computed(() =>
  [...props.series, ...(props.previous ?? [])].map((p) => p.value).filter((v) => v !== null && v !== undefined),
)

// „Runde" Schrittweite (1, 2, 5 × Zehnerpotenz) für rund vier Teilstriche.
function niceStep(span) {
  const raw = span / 4
  const pow = Math.pow(10, Math.floor(Math.log10(raw)))
  const n = raw / pow
  return (n <= 1 ? 1 : n <= 2 ? 2 : n <= 5 ? 5 : 10) * pow
}

// Wertebereich der Y-Achse. Mengen und Klickrate beginnen bei null; die
// Position beginnt bei 1 (dem besten Platz) und wächst nach unten.
const domain = computed(() => {
  const max = values.value.length ? Math.max(...values.value) : 0
  if (props.inverted) {
    const step = niceStep(Math.max(max - 1, 1))
    return { min: 1, max: 1 + Math.ceil((max - 1) / step || 1) * step, step }
  }
  if (max <= 0) return { min: 0, max: 1, step: 0.25 }
  const step = niceStep(max)
  return { min: 0, max: Math.ceil(max / step) * step, step }
})

const ticks = computed(() => {
  const { min, max, step } = domain.value
  const out = []
  for (let v = min; v <= max + step / 1000; v += step) out.push(Number(v.toPrecision(10)))
  return out
})

function x(i) {
  const n = props.series.length
  return M.left + (n <= 1 ? innerW.value / 2 : (i / (n - 1)) * innerW.value)
}
function y(v) {
  const { min, max } = domain.value
  const t = (v - min) / (max - min || 1)
  return M.top + (props.inverted ? t : 1 - t) * innerH
}

// Linie als Pfad; ein Tag ohne Daten unterbricht sie, statt eine Null
// vorzutäuschen. Ein einzelner Punkt zwischen zwei Lücken bekäme keine
// Strecke — er erscheint deshalb als Punkt (siehe `isolated`).
function path(points) {
  let d = ''
  let open = false
  points.forEach((p, i) => {
    if (p.value === null || p.value === undefined) {
      open = false
      return
    }
    d += `${open ? 'L' : 'M'}${x(i).toFixed(1)},${y(p.value).toFixed(1)}`
    open = true
  })
  return d
}
function isolated(points) {
  const has = (i) => points[i] && points[i].value !== null && points[i].value !== undefined
  return points.map((p, i) => (has(i) && !has(i - 1) && !has(i + 1) ? i : -1)).filter((i) => i >= 0)
}

const currentPath = computed(() => path(props.series))
const previousPath = computed(() => (props.previous ? path(props.previous) : ''))
const currentDots = computed(() => isolated(props.series))

// Datumsbeschriftung: höchstens so viele, wie nebeneinander passen.
const xTicks = computed(() => {
  const n = props.series.length
  if (!n) return []
  const count = Math.max(2, Math.min(n, Math.floor(innerW.value / 90)))
  const out = new Set()
  for (let k = 0; k < count; k++) out.add(Math.round((k * (n - 1)) / (count - 1 || 1)))
  return [...out]
})

// --- Fadenkreuz und Tooltip: der Zeiger wählt den nächstgelegenen Tag ---
const hover = ref(null) // Index oder null
function onMove(e) {
  const rect = box.value.getBoundingClientRect()
  const n = props.series.length
  if (!n) return
  const t = (e.clientX - rect.left - M.left) / (innerW.value || 1)
  hover.value = Math.max(0, Math.min(n - 1, Math.round(t * (n - 1))))
}
// Dieselben Angaben per Tastatur: Pfeiltasten wandern tageweise.
function onKey(e) {
  const n = props.series.length
  if (!n) return
  const cur = hover.value ?? n - 1
  if (e.key === 'ArrowLeft') hover.value = Math.max(0, cur - 1)
  else if (e.key === 'ArrowRight') hover.value = Math.min(n - 1, cur + 1)
  else if (e.key === 'Home') hover.value = 0
  else if (e.key === 'End') hover.value = n - 1
  else if (e.key === 'Escape') hover.value = null
  else return
  e.preventDefault()
}

const tip = computed(() => {
  const i = hover.value
  if (i === null || !props.series[i]) return null
  const cur = props.series[i]
  const prev = props.previous?.[i] ?? null
  const left = x(i)
  return {
    x: left,
    cur,
    prev,
    // Tooltip rechts vom Fadenkreuz, nahe dem rechten Rand links davon.
    flip: left > width.value - 190,
  }
})
function shown(v) {
  return v === null || v === undefined ? '–' : props.format(v)
}
</script>

<template>
  <div class="gsc-chart">
    <!-- Legende nur bei zwei Reihen; eine einzelne benennt schon die Überschrift. -->
    <div v-if="previous" class="gsc-chart-legend nemo-noselect">
      <span><i class="gsc-key" />{{ currentLabel }}</span>
      <span><i class="gsc-key gsc-key--prev" />{{ previousLabel }}</span>
    </div>

    <div
      ref="box"
      class="gsc-chart-box"
      tabindex="0"
      role="img"
      :aria-label="label"
      @pointermove="onMove"
      @pointerleave="hover = null"
      @keydown="onKey"
      @blur="hover = null"
    >
      <svg :width="width" :height="HEIGHT" :viewBox="`0 0 ${width} ${HEIGHT}`">
        <!-- Hilfslinien und Y-Beschriftung: zurückhaltend, durchgezogen -->
        <g v-for="t in ticks" :key="t">
          <line class="gsc-grid" :x1="M.left" :x2="width - M.right" :y1="y(t)" :y2="y(t)" />
          <text class="gsc-axis" :x="M.left - 8" :y="y(t)" text-anchor="end" dominant-baseline="middle">
            {{ format(t) }}
          </text>
        </g>
        <text
          v-for="i in xTicks"
          :key="`x${i}`"
          class="gsc-axis"
          :x="x(i)"
          :y="HEIGHT - 8"
          :text-anchor="i === 0 ? 'start' : i === series.length - 1 ? 'end' : 'middle'"
        >
          {{ formatDay(series[i].date) }}
        </text>

        <path v-if="previousPath" class="gsc-line gsc-line--prev" :d="previousPath" />
        <path class="gsc-line" :d="currentPath" />
        <circle v-for="i in currentDots" :key="`d${i}`" class="gsc-dot" :cx="x(i)" :cy="y(series[i].value)" r="3" />

        <!-- Fadenkreuz -->
        <g v-if="tip">
          <line class="gsc-cross" :x1="tip.x" :x2="tip.x" :y1="M.top" :y2="HEIGHT - M.bottom" />
          <circle
            v-if="tip.prev && tip.prev.value !== null"
            class="gsc-dot gsc-dot--prev"
            :cx="tip.x"
            :cy="y(tip.prev.value)"
            r="4"
          />
          <circle v-if="tip.cur.value !== null" class="gsc-dot" :cx="tip.x" :cy="y(tip.cur.value)" r="4" />
        </g>
      </svg>

      <!-- Tooltip: Wert zuerst, Bezeichnung dahinter -->
      <div
        v-if="tip"
        class="gsc-tip"
        :class="{ 'gsc-tip--flip': tip.flip }"
        :style="{ left: `${tip.x}px` }"
      >
        <div class="gsc-tip-row">
          <i class="gsc-key" />
          <strong>{{ shown(tip.cur.value) }}</strong>
          <span>{{ formatDate(tip.cur.date) }}</span>
        </div>
        <div v-if="tip.prev" class="gsc-tip-row">
          <i class="gsc-key gsc-key--prev" />
          <strong>{{ shown(tip.prev.value) }}</strong>
          <span>{{ formatDate(tip.prev.date) }}</span>
        </div>
      </div>
    </div>
  </div>
</template>

<style scoped>
.gsc-chart-legend {
  display: flex;
  gap: 16px;
  font-size: 0.78rem;
  color: var(--mint-text-muted);
  margin-bottom: 4px;
}
.gsc-chart-legend span { display: inline-flex; align-items: center; gap: 6px; }

/* Linienschlüssel statt Farbkästchen — er spiegelt die Linie samt Strichart. */
.gsc-key {
  display: inline-block;
  width: 18px;
  border-top: 2px solid var(--mint-green);
}
.gsc-key--prev { border-top: 2px dashed #9c9c98; }

.gsc-chart-box {
  position: relative;
  width: 100%;
  outline: none;
  touch-action: pan-y;
}
.gsc-chart-box:focus-visible { box-shadow: 0 0 0 2px var(--mint-green-soft); border-radius: 4px; }
.gsc-chart-box svg { display: block; }

.gsc-grid { stroke: #e6e6e3; stroke-width: 1; }
.gsc-axis { fill: var(--mint-text-muted); font-size: 11px; }
.gsc-line {
  fill: none;
  stroke: var(--mint-green);
  stroke-width: 2;
  stroke-linejoin: round;
  stroke-linecap: round;
}
.gsc-line--prev { stroke: #9c9c98; stroke-width: 1.5; stroke-dasharray: 5 4; }
/* Weißer Ring, damit der Punkt auf der Linie lesbar bleibt. */
.gsc-dot { fill: var(--mint-green); stroke: #fff; stroke-width: 2; }
.gsc-dot--prev { fill: #9c9c98; }
.gsc-cross { stroke: var(--mint-border-strong); stroke-width: 1; }

.gsc-tip {
  position: absolute;
  top: 6px;
  transform: translateX(10px);
  background: #fff;
  border: 1px solid var(--mint-border);
  border-radius: var(--mint-radius);
  box-shadow: 0 2px 8px rgba(0, 0, 0, 0.12);
  padding: 6px 10px;
  font-size: 0.78rem;
  white-space: nowrap;
  pointer-events: none;
  z-index: 2;
}
.gsc-tip--flip { transform: translateX(calc(-100% - 10px)); }
.gsc-tip-row { display: flex; align-items: center; gap: 8px; padding: 1px 0; }
.gsc-tip-row strong { color: var(--mint-text); min-width: 44px; }
.gsc-tip-row span { color: var(--mint-text-muted); }
</style>
