<script setup>
// Kennzahlen der Search Console zur geöffneten Content-Datei — eine schmale
// Zeile über dem Editor: Klicks, Impressionen, Klickrate und Position der
// letzten 28 Tage. Aufgeklappt zeigt sie die häufigsten Suchanfragen der Seite,
// also die Wörter, mit denen sie tatsächlich gefunden wird.
//
// Reine Zusatzinformation: Scheitert der Abruf (Google nicht erreichbar,
// Zugang entzogen), bleibt die Zeile einfach weg — der Editor darf daran nicht
// hängen. Die Queries werden erst beim Aufklappen geholt.
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { api } from '../../api/client'
import { useAssistantStore } from '../../stores/assistant'
import { useAuthStore } from '../../stores/auth'

const props = defineProps({
  fileId: { type: String, required: true },
})

const { locale } = useI18n()
const assistant = useAssistantStore()
const auth = useAuthStore()

const stats = ref(null) // Antwort von gscpage oder null
const queries = ref(null) // Liste oder null (noch nicht geholt)
const gaps = ref(null) // Zahl der Suchanfragen, die im Text fehlen; null = unbekannt
const open = ref(false)
const loadingQueries = ref(false)

watch(
  () => props.fileId,
  async (id) => {
    stats.value = null
    queries.value = null
    gaps.value = null
    open.value = false
    try {
      const data = await api.get('gscpage', { target: id })
      if (props.fileId === id) stats.value = data
    } catch {
      // siehe oben: stillschweigend ohne Zeile
    }
  },
  { immediate: true },
)

async function toggle() {
  open.value = !open.value
  if (!open.value || queries.value !== null || loadingQueries.value) return
  const id = props.fileId
  loadingQueries.value = true
  try {
    const data = await api.get('gscpage', { target: id, queries: 1 })
    if (props.fileId === id) {
      queries.value = data.queries ?? []
      gaps.value = data.gaps ?? null
    }
  } catch {
    if (props.fileId === id) queries.value = []
  } finally {
    loadingQueries.value = false
  }
}

// Inhaltslücken vom Assistenten schließen lassen — fester Rahmen wie die Zeile
// selbst (28 Tage, ohne Filter). Er liest die GESPEICHERTE Datei.
function closeGaps() {
  assistant.searchTask('gaps', { url: stats.value.url }, {}, locale.value)
}

const intFmt = computed(() => new Intl.NumberFormat(locale.value))
const decFmt = computed(
  () => new Intl.NumberFormat(locale.value, { minimumFractionDigits: 1, maximumFractionDigits: 1 }),
)
const pctFmt = computed(
  () => new Intl.NumberFormat(locale.value, { style: 'percent', minimumFractionDigits: 1, maximumFractionDigits: 1 }),
)
const none = (v) => v === null || v === undefined
const fmt = {
  int: (v) => (none(v) ? '–' : intFmt.value.format(v)),
  pct: (v) => (none(v) ? '–' : pctFmt.value.format(v)),
  dec: (v) => (none(v) ? '–' : decFmt.value.format(v)),
}
</script>

<template>
  <div v-if="stats?.applicable" class="gsc-pagebar">
    <div class="gsc-pagebar-line">
      <v-icon icon="mdi-google" size="16" />
      <span class="gsc-pagebar-label">{{ $t('searchConsole.page.label', [stats.range.days]) }}</span>

      <template v-if="stats.found">
        <span class="gsc-pagebar-item"><strong>{{ fmt.int(stats.clicks) }}</strong> {{ $t('searchConsole.perf.metric.clicks') }}</span>
        <span class="gsc-pagebar-item"><strong>{{ fmt.int(stats.impressions) }}</strong> {{ $t('searchConsole.perf.metric.impressions') }}</span>
        <span class="gsc-pagebar-item"><strong>{{ fmt.pct(stats.ctr) }}</strong> {{ $t('searchConsole.perf.metric.ctr') }}</span>
        <span class="gsc-pagebar-item">{{ $t('searchConsole.perf.metric.position') }} <strong>{{ fmt.dec(stats.position) }}</strong></span>
        <v-spacer />
        <button class="gsc-pagebar-btn" :aria-expanded="open" @click="toggle">
          <v-icon :icon="open ? 'mdi-chevron-up' : 'mdi-chevron-down'" size="16" />
          {{ $t('searchConsole.page.queries') }}
        </button>
      </template>
      <span v-else class="gsc-pagebar-none">{{ $t('searchConsole.page.none') }}</span>
    </div>

    <div v-if="open" class="gsc-pagebar-detail">
      <div class="gsc-pagebar-url">{{ stats.url }}</div>
      <v-progress-linear v-if="loadingQueries" indeterminate height="2" color="primary" />
      <p v-else-if="queries && !queries.length" class="gsc-pagebar-none">{{ $t('searchConsole.page.noQueries') }}</p>
      <table v-else-if="queries">
        <thead>
          <tr>
            <th>{{ $t('searchConsole.perf.column.query') }}</th>
            <th class="num">{{ $t('searchConsole.perf.metric.clicks') }}</th>
            <th class="num">{{ $t('searchConsole.perf.metric.impressions') }}</th>
            <th class="num">{{ $t('searchConsole.perf.metric.ctr') }}</th>
            <th class="num">{{ $t('searchConsole.perf.metric.position') }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="q in queries" :key="q.key">
            <td>
              {{ q.key }}
              <span v-if="q.missing" class="gsc-pagebar-missing" :title="$t('searchConsole.gaps.missingHint')">
                {{ $t('searchConsole.gaps.missing') }}
              </span>
            </td>
            <td class="num">{{ fmt.int(q.clicks) }}</td>
            <td class="num">{{ fmt.int(q.impressions) }}</td>
            <td class="num">{{ fmt.pct(q.ctr) }}</td>
            <td class="num">{{ fmt.dec(q.position) }}</td>
          </tr>
        </tbody>
      </table>
      <div v-if="queries && gaps > 0" class="gsc-pagebar-gaps">
        <span>{{ $t('searchConsole.gaps.count', [gaps]) }}</span>
        <button
          v-if="auth.ai.enabled"
          class="gsc-pagebar-btn gsc-pagebar-ai"
          :disabled="assistant.busy"
          @click="closeGaps"
        >
          <v-icon icon="mdi-auto-fix" size="16" />
          {{ $t('searchConsole.gaps.close') }}
        </button>
      </div>
    </div>
  </div>
</template>

<style scoped>
.gsc-pagebar {
  border-bottom: 1px solid var(--mint-border);
  background: var(--mint-panel);
  font-size: 0.8rem;
  color: var(--mint-text);
}
.gsc-pagebar-line {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 4px 14px;
  padding: 4px 12px;
}
.gsc-pagebar-label, .gsc-pagebar-none { color: var(--mint-text-muted); }
.gsc-pagebar-item strong { font-variant-numeric: tabular-nums; }
.gsc-pagebar-btn {
  display: inline-flex;
  align-items: center;
  gap: 2px;
  border: none;
  background: none;
  padding: 2px 4px;
  font: inherit;
  color: var(--mint-text);
  cursor: pointer;
}
.gsc-pagebar-btn:hover:not(:disabled) { text-decoration: underline; }
.gsc-pagebar-btn:disabled { color: #b6b6b3; cursor: default; }
.gsc-pagebar-ai { gap: 4px; color: var(--mint-green); }
.gsc-pagebar-gaps { display: flex; align-items: center; gap: 12px; padding-top: 6px; color: var(--mint-text-muted); }
.gsc-pagebar-missing {
  margin-left: 6px;
  padding: 0 6px;
  border: 1px solid var(--mint-border);
  border-radius: 10px;
  font-size: 0.72rem;
  color: var(--mint-text-muted);
  white-space: nowrap;
  cursor: help;
}

.gsc-pagebar-detail { padding: 2px 12px 8px; max-height: 240px; overflow-y: auto; }
.gsc-pagebar-url { color: var(--mint-text-muted); word-break: break-all; margin-bottom: 4px; }
.gsc-pagebar-detail p { margin: 0; }
table { width: 100%; border-collapse: collapse; }
th, td { padding: 3px 8px; border-bottom: 1px solid var(--mint-border); text-align: left; }
th { font-weight: 600; color: var(--mint-text-muted); }
.num { text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; width: 1%; }
</style>
