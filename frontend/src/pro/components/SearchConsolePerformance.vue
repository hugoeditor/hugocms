<script setup>
// Leistungsdaten der zugeordneten Search-Console-Property: Filterzeile, vier
// Kennzahlen mit Vergleich zum Vorzeitraum, Tagesverlauf der gewählten
// Kennzahl sowie die Tabellen „Suchanfragen" und „Seiten". Aus einer Seite
// führt ein Klick in die Hugo-Quelldatei oder zu den Suchanfragen dieser Seite.
import { computed, nextTick, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useFilesStore } from '../../stores/files'
import { useSearchConsoleStore } from '../stores/searchConsole'
import { useAssistantStore } from '../../stores/assistant'
import { useAuthStore } from '../../stores/auth'
import { errorText } from '../../i18n/apiMessage'
import { countryName } from '../util/countryCodes'
import SearchConsoleChart from './SearchConsoleChart.vue'
import SearchConsoleTable from './SearchConsoleTable.vue'
import SearchConsoleInspect from './SearchConsoleInspect.vue'
import SearchConsoleSitemaps from './SearchConsoleSitemaps.vue'
import SearchConsoleOpportunities from './SearchConsoleOpportunities.vue'
import SearchConsoleIndexing from './SearchConsoleIndexing.vue'

const { t, locale } = useI18n()
const files = useFilesStore()
const gsc = useSearchConsoleStore()

// Fehler bleibt stehen, bis die nächste Aktion ihn ersetzt.
const error = ref(null)

const RANGES = [7, 28, 90, 180, 365]
const TYPES = ['web', 'image', 'video', 'news']
const DEVICES = ['', 'DESKTOP', 'MOBILE', 'TABLET']
const METRICS = ['clicks', 'impressions', 'ctr', 'position']

const metric = ref('clicks') // im Verlauf gezeigte Kennzahl
const table = ref('queries') // 'queries' | 'pages' | 'opportunities' | 'indexing' | 'inspect' | 'sitemaps'
const inspector = ref(null)
const showDays = ref(false) // Tageswerte als Tabelle statt als Diagramm
const detailOpen = ref(false)

async function load(options) {
  error.value = null
  try {
    await gsc.fetchPerformance(options)
  } catch (e) {
    error.value = errorText(t, e)
  }
}
// Daten eines früheren Besuchs bleiben stehen; geladen wird nur, wenn nichts da ist.
onMounted(() => {
  if (!gsc.overview) load()
})

function setFilter(name, value) {
  if (gsc.filters[name] === value) return
  gsc.filters[name] = value
  load()
}

// --- Formatierung (sprachabhängig) ---
const intFmt = computed(() => new Intl.NumberFormat(locale.value))
const decFmt = computed(
  () => new Intl.NumberFormat(locale.value, { minimumFractionDigits: 1, maximumFractionDigits: 1 }),
)
const pctFmt = computed(
  () => new Intl.NumberFormat(locale.value, { style: 'percent', minimumFractionDigits: 1, maximumFractionDigits: 1 }),
)
const formatters = computed(() => {
  const none = (v) => v === null || v === undefined
  return {
    clicks: (v) => (none(v) ? '–' : intFmt.value.format(v)),
    impressions: (v) => (none(v) ? '–' : intFmt.value.format(v)),
    ctr: (v) => (none(v) ? '–' : pctFmt.value.format(v)),
    position: (v) => (none(v) ? '–' : decFmt.value.format(v)),
  }
})
// Die Tagesdaten sind reine Kalenderdaten — als UTC lesen, sonst rutscht der
// Tag in westlichen Zeitzonen um eins zurück.
function parseDay(iso) {
  return new Date(`${iso}T00:00:00Z`)
}
function formatDate(iso) {
  return parseDay(iso).toLocaleDateString(locale.value, {
    weekday: 'short', day: 'numeric', month: 'short', year: 'numeric', timeZone: 'UTC',
  })
}
function formatDay(iso) {
  return parseDay(iso).toLocaleDateString(locale.value, { day: 'numeric', month: 'short', timeZone: 'UTC' })
}
function formatRange(range) {
  const opts = { day: 'numeric', month: 'short', year: 'numeric', timeZone: 'UTC' }
  return `${parseDay(range.start).toLocaleDateString(locale.value, opts)} – ${parseDay(range.end).toLocaleDateString(locale.value, opts)}`
}

const overview = computed(() => gsc.overview)
const previous = computed(() => overview.value?.previous ?? null)
const fetchedAt = computed(() =>
  overview.value?.fetchedAt ? new Date(overview.value.fetchedAt).toLocaleString(locale.value) : '',
)

// Veränderung gegenüber dem Vorzeitraum je Kennzahl: Mengen in Prozent,
// Klickrate in Prozentpunkten, Position in Plätzen. `good` sagt, ob die
// Richtung erfreulich ist — bei der Position ist KLEINER besser.
const tiles = computed(() =>
  METRICS.map((m) => {
    const cur = overview.value?.totals?.[m] ?? null
    const prev = previous.value?.totals?.[m] ?? null
    let delta = null
    if (cur !== null && prev !== null) {
      const diff = cur - prev
      let text
      if (m === 'ctr') {
        text = t('searchConsole.perf.deltaPoints', [decFmt.value.format(Math.abs(diff) * 100)])
      } else if (m === 'position') {
        text = decFmt.value.format(Math.abs(diff))
      } else if (prev > 0) {
        text = pctFmt.value.format(Math.abs(diff) / prev)
      } else {
        text = null // aus null lässt sich kein Prozentwert bilden
      }
      if (text !== null) {
        const flat = Math.abs(diff) < (m === 'ctr' ? 0.0005 : m === 'position' ? 0.05 : 0.5)
        delta = {
          text,
          direction: flat ? 'flat' : diff > 0 ? 'up' : 'down',
          good: flat ? null : m === 'position' ? diff < 0 : diff > 0,
          previous: formatters.value[m](prev),
        }
      }
    }
    return { id: m, value: formatters.value[m](cur), delta }
  }),
)

const chartSeries = computed(() =>
  (overview.value?.series ?? []).map((d) => ({ date: d.date, value: d[metric.value] })),
)
const chartPrevious = computed(() =>
  previous.value ? previous.value.series.map((d) => ({ date: d.date, value: d[metric.value] })) : null,
)
// Tageswerte für die Tabellenansicht, jüngster Tag zuerst.
const dayRows = computed(() => (overview.value?.series ?? []).slice().reverse())

const countryItems = computed(() =>
  gsc.countries
    .map((c) => ({ value: c.key, title: countryName(c.key, locale.value) }))
    .sort((a, b) => a.title.localeCompare(b.title, locale.value)),
)

const currentTable = computed(() => (table.value === 'queries' ? gsc.queries : gsc.pages))

// Editor als Überlagerung öffnen — der SEO-Check bleibt darunter stehen (wie
// beim Sprung aus einem Fund des SEO-Berichts).
async function openFile(row) {
  error.value = null
  try {
    await files.openFileById(row.fileId)
  } catch (e) {
    error.value = errorText(t, e)
  }
}

// Aus der Seitentabelle in die URL-Prüfung wechseln und die Adresse prüfen.
// Die Prüf-Ansicht entsteht erst mit dem Reiterwechsel — daher nextTick.
async function inspectRow(row) {
  table.value = 'inspect'
  await nextTick()
  inspector.value?.run(row.key)
}

// Inhaltslücken der Seite im Dialog vom Assistenten schließen lassen. Der Server
// ermittelt die fehlenden Suchanfragen selbst neu (gleiche Filter); der Dialog
// schließt, damit das Assistenten-Fenster frei liegt.
const assistant = useAssistantStore()
const auth = useAuthStore()
function closeGaps() {
  const page = gsc.detail.page
  detailOpen.value = false
  assistant.searchTask('gaps', { url: page }, gsc.filters, locale.value)
}

// Dasselbe als Vormerkung für den Hintergrundlauf der Content-Verbesserung.
const gapsQueued = ref('') // Adresse, deren Lücken in dieser Sitzung vorgemerkt wurden
async function queueGaps() {
  const page = gsc.detail.page
  error.value = null
  try {
    const res = await gsc.queueTasks([{ kind: 'gaps', url: page }], gsc.filters)
    if (res.queued) gapsQueued.value = page
    else {
      detailOpen.value = false
      error.value = t('errors.' + (res.failed?.[0]?.error ?? 'GSC-TASK-NO-SOURCE'), [page])
    }
  } catch (e) {
    detailOpen.value = false
    error.value = errorText(t, e)
  }
}

async function showQueries(row) {
  detailOpen.value = true
  error.value = null
  try {
    await gsc.fetchPageQueries(row.key)
  } catch (e) {
    detailOpen.value = false
    error.value = errorText(t, e)
  }
}
</script>

<template>
  <div class="gsc-perf">
    <v-alert
      v-if="error"
      type="error"
      density="compact"
      class="mb-3 nemo-alert"
      tile
      closable
      @click:close="error = null"
    >
      {{ error }}
    </v-alert>

    <!-- Filterzeile: gilt für alles darunter. Zeitraum zuerst. -->
    <div class="gsc-filters nemo-noselect">
      <div class="gsc-ranges">
        <button
          v-for="d in RANGES"
          :key="d"
          class="gsc-chip-btn"
          :class="{ active: gsc.filters.days === d }"
          @click="setFilter('days', d)"
        >
          {{ $t(`searchConsole.perf.range.d${d}`) }}
        </button>
      </div>
      <label class="gsc-select">
        <span>{{ $t('searchConsole.perf.filter.type') }}</span>
        <select :value="gsc.filters.type" @change="setFilter('type', $event.target.value)">
          <option v-for="ty in TYPES" :key="ty" :value="ty">{{ $t(`searchConsole.perf.type.${ty}`) }}</option>
        </select>
      </label>
      <label class="gsc-select">
        <span>{{ $t('searchConsole.perf.filter.device') }}</span>
        <select :value="gsc.filters.device" @change="setFilter('device', $event.target.value)">
          <option v-for="dv in DEVICES" :key="dv" :value="dv">
            {{ $t(`searchConsole.perf.device.${dv || 'all'}`) }}
          </option>
        </select>
      </label>
      <label v-if="countryItems.length" class="gsc-select">
        <span>{{ $t('searchConsole.perf.filter.country') }}</span>
        <select :value="gsc.filters.country" @change="setFilter('country', $event.target.value)">
          <option value="">{{ $t('searchConsole.perf.allCountries') }}</option>
          <option v-for="c in countryItems" :key="c.value" :value="c.value">{{ c.title }}</option>
        </select>
      </label>
      <v-spacer />
      <button
        class="gsc-chip-btn"
        :disabled="gsc.perfLoading"
        :title="$t('searchConsole.perf.refreshHint')"
        @click="load({ refresh: true })"
      >
        <v-icon icon="mdi-refresh" size="16" class="mr-1" />{{ $t('searchConsole.perf.refresh') }}
      </button>
    </div>

    <!-- Erster Abruf: noch nichts anzuzeigen -->
    <div v-if="!overview && gsc.perfLoading" class="nemo-empty">
      <v-progress-circular indeterminate size="40" width="3" color="primary" />
      <p>{{ $t('searchConsole.perf.loading') }}</p>
    </div>

    <!-- Beim Nachladen bleibt die bisherige Anzeige abgeblendet stehen. -->
    <div v-else-if="overview" class="gsc-body" :class="{ 'gsc-body--busy': gsc.perfLoading }">
      <p class="gsc-meta">
        {{ $t('searchConsole.perf.rangeInfo', [formatRange(overview.range)]) }}
        <template v-if="previous"> · {{ $t('searchConsole.perf.compareInfo', [formatRange(previous.range)]) }}</template>
        · {{ $t('searchConsole.perf.fetchedAt', [fetchedAt]) }}
      </p>

      <!-- Kennzahlen; ein Klick wählt die Kennzahl des Verlaufs. -->
      <div class="gsc-tiles nemo-noselect">
        <button
          v-for="tile in tiles"
          :key="tile.id"
          class="gsc-tile"
          :class="{ active: metric === tile.id }"
          :aria-pressed="metric === tile.id"
          @click="metric = tile.id"
        >
          <span class="gsc-tile-label">{{ $t(`searchConsole.perf.metric.${tile.id}`) }}</span>
          <span class="gsc-tile-value">{{ tile.value }}</span>
          <span v-if="tile.delta" class="gsc-tile-delta" :title="$t('searchConsole.perf.previousValue', [tile.delta.previous])">
            <v-icon
              :icon="tile.delta.direction === 'up' ? 'mdi-arrow-up' : tile.delta.direction === 'down' ? 'mdi-arrow-down' : 'mdi-minus'"
              :color="tile.delta.good === null ? undefined : tile.delta.good ? 'success' : 'error'"
              size="14"
            />
            {{ tile.delta.text }}
            <span class="gsc-tile-word">
              {{ tile.delta.good === null
                ? $t('searchConsole.perf.unchanged')
                : tile.delta.good ? $t('searchConsole.perf.better') : $t('searchConsole.perf.worse') }}
            </span>
          </span>
          <span v-else class="gsc-tile-delta">&nbsp;</span>
        </button>
      </div>

      <!-- Verlauf der gewählten Kennzahl -->
      <section class="gsc-card">
        <div class="gsc-card-head">
          <span class="gsc-card-title">
            {{ $t('searchConsole.perf.chartTitle', [$t(`searchConsole.perf.metric.${metric}`)]) }}
          </span>
          <v-spacer />
          <button class="gsc-chip-btn" @click="showDays = !showDays">
            <v-icon :icon="showDays ? 'mdi-chart-line' : 'mdi-table'" size="16" class="mr-1" />
            {{ showDays ? $t('searchConsole.perf.asChart') : $t('searchConsole.perf.asTable') }}
          </button>
        </div>
        <p v-if="metric === 'position'" class="gsc-meta">{{ $t('searchConsole.perf.positionHint') }}</p>

        <SearchConsoleChart
          v-if="!showDays"
          :series="chartSeries"
          :previous="chartPrevious"
          :inverted="metric === 'position'"
          :format="formatters[metric]"
          :format-date="formatDate"
          :format-day="formatDay"
          :label="$t(`searchConsole.perf.metric.${metric}`)"
          :current-label="$t('searchConsole.perf.currentPeriod')"
          :previous-label="$t('searchConsole.perf.previousPeriod')"
        />
        <div v-else class="gsc-days">
          <table>
            <thead>
              <tr>
                <th class="gsc-days-date">{{ $t('searchConsole.perf.column.date') }}</th>
                <th v-for="m in METRICS" :key="m">{{ $t(`searchConsole.perf.metric.${m}`) }}</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="d in dayRows" :key="d.date">
                <td class="gsc-days-date">{{ formatDate(d.date) }}</td>
                <td v-for="m in METRICS" :key="m">{{ formatters[m](d[m]) }}</td>
              </tr>
            </tbody>
          </table>
        </div>
      </section>

      <!-- Suchanfragen und Seiten -->
      <section class="gsc-card">
        <div class="gsc-subtabs nemo-noselect">
          <button class="gsc-subtab" :class="{ active: table === 'queries' }" @click="table = 'queries'">
            <v-icon icon="mdi-magnify" size="16" class="mr-1" />{{ $t('searchConsole.perf.tabQueries') }}
          </button>
          <button class="gsc-subtab" :class="{ active: table === 'pages' }" @click="table = 'pages'">
            <v-icon icon="mdi-file-document-outline" size="16" class="mr-1" />{{ $t('searchConsole.perf.tabPages') }}
          </button>
          <button class="gsc-subtab" :class="{ active: table === 'opportunities' }" @click="table = 'opportunities'">
            <v-icon icon="mdi-lightbulb-on-outline" size="16" class="mr-1" />{{ $t('searchConsole.perf.tabOpportunities') }}
          </button>
          <button class="gsc-subtab" :class="{ active: table === 'indexing' }" @click="table = 'indexing'">
            <v-icon icon="mdi-database-check-outline" size="16" class="mr-1" />{{ $t('searchConsole.perf.tabIndexing') }}
          </button>
          <button class="gsc-subtab" :class="{ active: table === 'inspect' }" @click="table = 'inspect'">
            <v-icon icon="mdi-database-search-outline" size="16" class="mr-1" />{{ $t('searchConsole.perf.tabInspect') }}
          </button>
          <button class="gsc-subtab" :class="{ active: table === 'sitemaps' }" @click="table = 'sitemaps'">
            <v-icon icon="mdi-sitemap-outline" size="16" class="mr-1" />{{ $t('searchConsole.perf.tabSitemaps') }}
          </button>
        </div>
        <SearchConsoleInspect v-if="table === 'inspect'" ref="inspector" @open-file="openFile" />
        <SearchConsoleSitemaps v-else-if="table === 'sitemaps'" />
        <SearchConsoleIndexing v-else-if="table === 'indexing'" @open-file="openFile" @inspect="inspectRow" />
        <SearchConsoleOpportunities
          v-else-if="table === 'opportunities'"
          :formatters="formatters"
          @open-file="openFile"
          @show-queries="showQueries"
          @inspect="inspectRow"
        />
        <SearchConsoleTable
          v-else-if="currentTable"
          :key="table"
          :rows="currentTable.rows"
          :kind="table === 'queries' ? 'query' : 'page'"
          :truncated="currentTable.truncated"
          :formatters="formatters"
          @open-file="openFile"
          @show-queries="showQueries"
          @inspect="inspectRow"
        />
      </section>
    </div>

    <!-- Suchanfragen einer Seite -->
    <v-dialog v-model="detailOpen" max-width="860" scrollable>
      <v-card>
        <v-card-title class="gsc-detail-title">
          <span>{{ $t('searchConsole.perf.pageQueriesTitle') }}</span>
          <v-spacer />
          <v-btn icon="mdi-close" variant="text" density="comfortable" @click="detailOpen = false" />
        </v-card-title>
        <v-card-subtitle class="gsc-detail-url">{{ gsc.detail.page }}</v-card-subtitle>
        <v-card-text>
          <div v-if="gsc.detail.loading" class="gsc-detail-loading">
            <v-progress-circular indeterminate size="28" width="3" color="primary" />
          </div>
          <SearchConsoleTable
            v-else
            :rows="gsc.detail.rows"
            kind="query"
            plain
            :truncated="gsc.detail.truncated"
            :formatters="formatters"
          />
        </v-card-text>
        <!-- Inhaltslücken: Suchanfragen, deren Wörter im Text der Seite fehlen. -->
        <v-card-actions v-if="!gsc.detail.loading && gsc.detail.gaps !== null" class="gsc-detail-gaps">
          <span v-if="gsc.detail.gaps > 0">{{ $t('searchConsole.gaps.count', [gsc.detail.gaps]) }}</span>
          <span v-else>{{ $t('searchConsole.gaps.none') }}</span>
          <v-spacer />
          <v-btn
            v-if="auth.ai.enabled && gsc.detail.gaps > 0 && gsc.detail.fileId"
            variant="text"
            size="small"
            :prepend-icon="gapsQueued === gsc.detail.page ? 'mdi-clock-check-outline' : 'mdi-clock-plus-outline'"
            :disabled="gapsQueued === gsc.detail.page"
            @click="queueGaps"
          >
            {{ $t(gapsQueued === gsc.detail.page ? 'searchConsole.queue.done' : 'searchConsole.queue.one') }}
          </v-btn>
          <v-btn
            v-if="auth.ai.enabled && gsc.detail.gaps > 0 && gsc.detail.fileId"
            variant="tonal"
            color="primary"
            size="small"
            prepend-icon="mdi-auto-fix"
            :disabled="assistant.busy"
            @click="closeGaps"
          >
            {{ $t('searchConsole.gaps.close') }}
          </v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>
  </div>
</template>

<style scoped>
.gsc-filters {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 10px;
  margin-bottom: 12px;
}
.gsc-ranges { display: flex; flex-wrap: wrap; gap: 4px; }
.gsc-chip-btn {
  display: inline-flex;
  align-items: center;
  border: 1px solid var(--mint-border);
  border-radius: var(--mint-radius);
  background: #fff;
  padding: 4px 10px;
  font-size: 0.82rem;
  color: var(--mint-text);
  cursor: pointer;
  white-space: nowrap;
}
.gsc-chip-btn:hover:not(:disabled) { background: var(--mint-panel-hover); }
.gsc-chip-btn:disabled { color: #b6b6b3; cursor: default; }
.gsc-chip-btn.active {
  border-color: var(--mint-green);
  background: var(--mint-green-soft);
  color: var(--mint-green-soft-text);
  font-weight: 600;
}

.gsc-select {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  font-size: 0.8rem;
  color: var(--mint-text-muted);
}
.gsc-select select {
  border: 1px solid var(--mint-border);
  border-radius: var(--mint-radius);
  background: #fff;
  padding: 4px 6px;
  font-size: 0.82rem;
  color: var(--mint-text);
  max-width: 190px;
  /* Vuetify setzt Auswahlfelder zurück — das native Aussehen wiederherstellen. */
  appearance: auto;
}

.gsc-body { transition: opacity 0.15s; }
.gsc-body--busy { opacity: 0.5; pointer-events: none; }

.gsc-meta {
  font-size: 0.8rem;
  color: var(--mint-text-muted);
  margin: 0 0 10px;
}

.gsc-tiles {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(170px, 1fr));
  gap: 10px;
  margin-bottom: 14px;
}
.gsc-tile {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 2px;
  border: 1px solid var(--mint-border);
  border-radius: var(--mint-radius);
  background: #fff;
  padding: 10px 14px;
  text-align: left;
  color: var(--mint-text);
  cursor: pointer;
}
.gsc-tile:hover { background: var(--mint-row-hover); }
.gsc-tile.active { border-color: var(--mint-green); box-shadow: inset 0 -3px 0 var(--mint-green); }
.gsc-tile-label { font-size: 0.78rem; color: var(--mint-text-muted); }
.gsc-tile-value { font-size: 1.5rem; font-weight: 600; line-height: 1.2; font-variant-numeric: tabular-nums; }
.gsc-tile-delta {
  display: inline-flex;
  align-items: center;
  gap: 3px;
  font-size: 0.78rem;
  color: var(--mint-text-muted);
}
.gsc-tile-word { opacity: 0.85; }

.gsc-card {
  border: 1px solid var(--mint-border);
  border-radius: var(--mint-radius);
  background: #fff;
  padding: 14px 16px;
  margin-bottom: 14px;
}
.gsc-card-head { display: flex; align-items: center; gap: 8px; margin-bottom: 8px; }
.gsc-card-title { font-weight: 600; font-size: 0.92rem; }

.gsc-days { max-height: 260px; overflow-y: auto; }
.gsc-days table { width: 100%; border-collapse: collapse; font-size: 0.82rem; }
.gsc-days th, .gsc-days td {
  padding: 4px 8px;
  border-bottom: 1px solid var(--mint-border);
  text-align: right;
  white-space: nowrap;
  font-variant-numeric: tabular-nums;
}
.gsc-days th {
  position: sticky;
  top: 0;
  background: #fff;
  font-size: 0.78rem;
  color: var(--mint-text-muted);
}
.gsc-days .gsc-days-date { text-align: left; }

.gsc-subtabs {
  display: flex;
  gap: 4px;
  border-bottom: 1px solid var(--mint-border);
  margin-bottom: 12px;
}
.gsc-subtab {
  display: inline-flex;
  align-items: center;
  border: none;
  border-bottom: 2px solid transparent;
  background: none;
  padding: 6px 12px;
  font-size: 0.85rem;
  color: var(--mint-text-muted);
  cursor: pointer;
  margin-bottom: -1px;
}
.gsc-subtab:hover { color: var(--mint-text); }
.gsc-subtab.active { color: var(--mint-text); border-bottom-color: var(--mint-green); font-weight: 600; }

.gsc-detail-title { display: flex; align-items: center; font-size: 1rem; }
.gsc-detail-url { word-break: break-all; white-space: normal; }
.gsc-detail-loading { display: flex; justify-content: center; padding: 24px 0; }
.gsc-detail-gaps { padding: 8px 24px 16px; font-size: 0.85rem; color: var(--mint-text-muted); }
</style>
