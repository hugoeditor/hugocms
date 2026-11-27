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

const props = defineProps({
  fileId: { type: String, required: true },
})

const { locale } = useI18n()

const stats = ref(null) // Antwort von gscpage oder null
const queries = ref(null) // Liste oder null (noch nicht geholt)
const open = ref(false)
const loadingQueries = ref(false)

watch(
  () => props.fileId,
  async (id) => {
    stats.value = null
    queries.value = null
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
    if (props.fileId === id) queries.value = data.queries ?? []
  } catch {
    if (props.fileId === id) queries.value = []
  } finally {
    loadingQueries.value = false
  }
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
            <td>{{ q.key }}</td>
            <td class="num">{{ fmt.int(q.clicks) }}</td>
            <td class="num">{{ fmt.int(q.impressions) }}</td>
            <td class="num">{{ fmt.pct(q.ctr) }}</td>
            <td class="num">{{ fmt.dec(q.position) }}</td>
          </tr>
        </tbody>
      </table>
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
.gsc-pagebar-btn:hover { text-decoration: underline; }

.gsc-pagebar-detail { padding: 2px 12px 8px; max-height: 240px; overflow-y: auto; }
.gsc-pagebar-url { color: var(--mint-text-muted); word-break: break-all; margin-bottom: 4px; }
.gsc-pagebar-detail p { margin: 0; }
table { width: 100%; border-collapse: collapse; }
th, td { padding: 3px 8px; border-bottom: 1px solid var(--mint-border); text-align: left; }
th { font-weight: 600; color: var(--mint-text-muted); }
.num { text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; width: 1%; }
</style>
