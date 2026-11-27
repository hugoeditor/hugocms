<script setup>
// Indexierungs-Übersicht der Search Console: Welche Seiten der Webseite stehen
// in Googles Index, welche nicht — und aus welchem Grund?
//
// Googles Bericht „Seitenindexierung" gibt es über die API nicht. Er wird
// nachgebildet: Der Server prüft die Adressen der lokalen Sitemap einzeln über
// die URL-Prüfung und gruppiert sie nach Grund. Geprüft wird in Paketen — ein
// Request je Paket, hier in einer Schleife angestoßen. Welche Adressen an der
// Reihe sind, bestimmt der Server; der Fortschritt liegt in seiner Ablage, die
// Schleife lässt sich also jederzeit anhalten und später fortsetzen.
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useSearchConsoleStore } from '../stores/searchConsole'
import { useAssistantStore } from '../../stores/assistant'
import { useAuthStore } from '../../stores/auth'
import { errorText } from '../../i18n/apiMessage'

const emit = defineEmits(['open-file', 'inspect'])

const { t, locale } = useI18n()
const gsc = useSearchConsoleStore()
const error = ref(null)

const data = computed(() => gsc.index.data)
const entries = computed(() => data.value?.entries ?? [])

async function load() {
  error.value = null
  try {
    await gsc.fetchIndex()
  } catch (e) {
    error.value = errorText(t, e)
  }
}
onMounted(() => {
  if (!data.value) load()
})

// --- Gruppen -----------------------------------------------------------
// Feste Reihenfolge: erst die Gründe, an denen sich etwas ändern lässt, dann
// Ungeprüftes, zuletzt das Indexierte. `open` = anfangs aufgeklappt.
const GROUPS = [
  { id: 'noindex', icon: 'mdi-eye-off-outline', open: true },
  { id: 'robots', icon: 'mdi-robot-off-outline', open: true },
  { id: 'notFound', icon: 'mdi-file-question-outline', open: true },
  { id: 'soft404', icon: 'mdi-file-alert-outline', open: true },
  { id: 'serverError', icon: 'mdi-server-off', open: true },
  { id: 'redirect', icon: 'mdi-arrow-u-right-top', open: true },
  { id: 'forbidden', icon: 'mdi-lock-outline', open: true },
  { id: 'duplicate', icon: 'mdi-content-duplicate', open: true },
  { id: 'other', icon: 'mdi-minus-circle-outline', open: true },
  { id: 'notCrawled', icon: 'mdi-timer-sand', open: true },
  { id: 'failed', icon: 'mdi-alert-outline', open: true },
  { id: 'unchecked', icon: 'mdi-help-circle-outline', open: false },
  { id: 'indexed', icon: 'mdi-check-circle-outline', open: false },
  { id: 'assumed', icon: 'mdi-check-circle-outline', open: false },
]
const open = ref(Object.fromEntries(GROUPS.map((g) => [g.id, g.open])))
// Lange Gruppen gekürzt zeigen — tausend Zeilen bremsen die Ansicht.
const GROUP_LIMIT = 200

const groups = computed(() => {
  const by = {}
  for (const e of entries.value) (by[e.status] ??= []).push(e)
  return GROUPS.filter((g) => by[g.id]?.length).map((g) => ({ ...g, rows: by[g.id] }))
})

const NOT_CHECKED = ['unchecked']
const IN_INDEX = ['indexed', 'assumed']
const counts = computed(() => {
  const c = { total: entries.value.length, indexed: 0, unchecked: 0, excluded: 0 }
  for (const e of entries.value) {
    if (IN_INDEX.includes(e.status)) c.indexed++
    else if (NOT_CHECKED.includes(e.status)) c.unchecked++
    else c.excluded++
  }
  return c
})

// --- Prüfschleife ------------------------------------------------------
const all = ref(false) // auch Adressen prüfen, die laut Leistungsdaten indexiert sind
const running = ref(false)
const quota = ref(false)
const done = ref(0)
const total = ref(0)

const pending = computed(() => (all.value ? data.value?.pendingAll : data.value?.pending) ?? 0)

async function start() {
  if (running.value || !pending.value) return
  error.value = null
  quota.value = false
  running.value = true
  done.value = 0
  total.value = pending.value
  try {
    while (running.value) {
      const res = await gsc.checkIndex({ all: all.value, locale: locale.value })
      done.value += res.checked.length
      if (res.quota) {
        quota.value = true
        break
      }
      // Leeres Paket = nichts mehr offen (oder nichts prüfbar) — nie endlos drehen.
      if (!res.pending || !res.checked.length) break
    }
  } catch (e) {
    error.value = errorText(t, e)
  } finally {
    running.value = false
    // Zahlen der Warteschlange neu vom Server holen (sie hängen an der Ablage).
    load()
  }
}
function stop() {
  running.value = false
}
// Beim Verlassen der Ansicht endet die Schleife; das laufende Paket wird noch
// abgelegt, die nächste Prüfung setzt dort fort.
onBeforeUnmount(stop)

// --- KI-Auftrag je Zeile -----------------------------------------------
// Grundlage ist das abgelegte Prüfergebnis; der Server entscheidet nach dem
// Grund, ob der Assistent beheben darf oder nur erklärt. Die Ansicht zeigt das
// vorab am Symbol: Zauberstab = beheben, Stethoskop = nur erklären.
const assistant = useAssistantStore()
const auth = useAuthStore()
const NO_TASK = ['indexed', 'assumed', 'unchecked', 'failed']
function canAsk(row) {
  return auth.ai.enabled && !NO_TASK.includes(row.status)
}
function fixes(row) {
  return !!row.fileId && (data.value?.fixable ?? []).includes(row.status)
}
function askAssistant(row) {
  assistant.searchTask('index', { url: row.url }, {}, locale.value)
}
// Behebbare Gründe lassen sich stattdessen für den Hintergrundlauf der
// Content-Verbesserung vormerken (Entwurf, Freigabe — wie dort).
const queuedUrls = ref(new Set())
async function queue(row) {
  error.value = null
  try {
    const res = await gsc.queueTasks([{ kind: 'index', url: row.url }])
    if (res.queued) queuedUrls.value = new Set([...queuedUrls.value, row.url])
    else error.value = t('errors.' + (res.failed?.[0]?.error ?? 'GSC-TASK-NO-SOURCE'), [row.url])
  } catch (e) {
    error.value = errorText(t, e)
  }
}

const intFmt = computed(() => new Intl.NumberFormat(locale.value))
function day(iso) {
  return iso ? new Date(iso).toLocaleDateString(locale.value) : '–'
}
function pathOf(row) {
  return row.path || row.url
}
</script>

<template>
  <div class="gsc-idx">
    <v-alert v-if="error" type="error" density="compact" class="mb-3 nemo-alert" tile closable @click:close="error = null">
      {{ error }}
    </v-alert>

    <div v-if="gsc.index.loading && !data" class="gsc-idx-loading">
      <v-progress-circular indeterminate size="28" width="3" color="primary" />
      <span>{{ $t('searchConsole.index.loading') }}</span>
    </div>

    <template v-else-if="data">
      <p class="gsc-idx-intro">{{ $t('searchConsole.index.intro') }}</p>

      <!-- Ohne gebaute Sitemap gibt es keine Adressliste. -->
      <v-alert v-if="!data.sitemap" type="info" density="compact" class="nemo-alert" tile>
        {{ $t('searchConsole.index.noSitemap') }}
      </v-alert>

      <template v-else>
        <div class="gsc-idx-stats">
          <div class="gsc-idx-stat">
            <strong>{{ intFmt.format(counts.total) }}</strong>
            <span>{{ $t('searchConsole.index.stat.total') }}</span>
          </div>
          <div class="gsc-idx-stat">
            <strong>{{ intFmt.format(counts.indexed) }}</strong>
            <span>{{ $t('searchConsole.index.stat.indexed') }}</span>
          </div>
          <div class="gsc-idx-stat">
            <strong>{{ intFmt.format(counts.excluded) }}</strong>
            <span>{{ $t('searchConsole.index.stat.excluded') }}</span>
          </div>
          <div class="gsc-idx-stat">
            <strong>{{ intFmt.format(counts.unchecked) }}</strong>
            <span>{{ $t('searchConsole.index.stat.unchecked') }}</span>
          </div>
        </div>

        <div class="gsc-idx-run">
          <v-btn v-if="!running" color="primary" variant="tonal" size="small" prepend-icon="mdi-play" :disabled="!pending" @click="start">
            {{ $t('searchConsole.index.start', [intFmt.format(pending)]) }}
          </v-btn>
          <v-btn v-else color="primary" variant="tonal" size="small" prepend-icon="mdi-stop" @click="stop">
            {{ $t('searchConsole.index.stop') }}
          </v-btn>
          <label class="gsc-idx-all">
            <input v-model="all" type="checkbox" :disabled="running" />
            {{ $t('searchConsole.index.all') }}
          </label>
          <span v-if="running" class="gsc-idx-progress-text">
            {{ $t('searchConsole.index.progress', [intFmt.format(done), intFmt.format(total)]) }}
          </span>
        </div>
        <v-progress-linear
          v-if="running"
          :model-value="total ? (done / total) * 100 : 0"
          height="4"
          color="primary"
          class="mb-2"
        />
        <p class="gsc-idx-hint">{{ $t('searchConsole.index.hint', [data.recheckDays]) }}</p>
        <v-alert v-if="quota" type="warning" density="compact" class="mb-3 nemo-alert" tile closable @click:close="quota = false">
          {{ $t('searchConsole.index.quota') }}
        </v-alert>

        <section v-for="g in groups" :key="g.id" class="gsc-idx-section">
          <button class="gsc-idx-head nemo-noselect" :aria-expanded="open[g.id]" @click="open[g.id] = !open[g.id]">
            <v-icon :icon="open[g.id] ? 'mdi-chevron-down' : 'mdi-chevron-right'" size="18" />
            <v-icon :icon="g.icon" size="18" />
            <span class="gsc-idx-title">{{ $t(`searchConsole.index.group.${g.id}.title`) }}</span>
            <span class="gsc-idx-count">{{ intFmt.format(g.rows.length) }}</span>
          </button>

          <div v-if="open[g.id]" class="gsc-idx-body">
            <p class="gsc-idx-rule">{{ $t(`searchConsole.index.group.${g.id}.hint`) }}</p>
            <table>
              <thead>
                <tr>
                  <th>{{ $t('searchConsole.perf.column.page') }}</th>
                  <th>{{ $t('searchConsole.index.column.state') }}</th>
                  <th class="num">{{ $t('searchConsole.index.column.crawled') }}</th>
                  <th class="num">{{ $t('searchConsole.index.column.checked') }}</th>
                  <th class="act" />
                </tr>
              </thead>
              <tbody>
                <tr v-for="row in g.rows.slice(0, GROUP_LIMIT)" :key="row.url">
                  <td class="key">
                    <a :href="row.url" target="_blank" rel="noopener noreferrer" :title="row.url">{{ pathOf(row) }}</a>
                    <div v-if="g.id === 'duplicate' && row.googleCanonical" class="gsc-idx-sub">
                      {{ $t('searchConsole.index.canonical', [row.googleCanonical]) }}
                    </div>
                  </td>
                  <td>
                    <template v-if="row.coverageState">{{ row.coverageState }}</template>
                    <template v-else-if="g.id === 'assumed'">
                      {{ $t('searchConsole.index.assumedState', [intFmt.format(row.impressions)]) }}
                    </template>
                    <template v-else>–</template>
                  </td>
                  <td class="num">{{ day(row.lastCrawlTime) }}</td>
                  <td class="num">{{ day(row.inspectedAt) }}</td>
                  <td class="act">
                    <button
                      v-if="canAsk(row)"
                      class="gsc-idx-btn gsc-idx-ai"
                      :disabled="assistant.busy || running"
                      :title="$t(fixes(row) ? 'searchConsole.index.aiFix' : 'searchConsole.index.aiExplain')"
                      @click="askAssistant(row)"
                    >
                      <v-icon :icon="fixes(row) ? 'mdi-auto-fix' : 'mdi-stethoscope'" size="16" />
                    </button>
                    <button
                      v-if="canAsk(row) && fixes(row)"
                      class="gsc-idx-btn"
                      :disabled="queuedUrls.has(row.url)"
                      :title="$t(queuedUrls.has(row.url) ? 'searchConsole.queue.done' : 'searchConsole.queue.one')"
                      @click="queue(row)"
                    >
                      <v-icon :icon="queuedUrls.has(row.url) ? 'mdi-clock-check-outline' : 'mdi-clock-plus-outline'" size="16" />
                    </button>
                    <button
                      class="gsc-idx-btn"
                      :disabled="!row.inspectedAt || row.status === 'failed'"
                      :title="$t('searchConsole.index.details')"
                      @click="emit('inspect', { key: row.url })"
                    >
                      <v-icon icon="mdi-database-search-outline" size="16" />
                    </button>
                    <button
                      class="gsc-idx-btn"
                      :disabled="!row.fileId"
                      :title="row.fileId ? $t('searchConsole.perf.openFile') : $t('searchConsole.perf.noFile')"
                      @click="emit('open-file', row)"
                    >
                      <v-icon icon="mdi-file-document-edit-outline" size="16" />
                    </button>
                  </td>
                </tr>
              </tbody>
            </table>
            <p v-if="g.rows.length > GROUP_LIMIT" class="gsc-idx-rule mt-2">
              {{ $t('searchConsole.index.more', [intFmt.format(g.rows.length - GROUP_LIMIT)]) }}
            </p>
          </div>
        </section>
      </template>
    </template>
  </div>
</template>

<style scoped>
.gsc-idx-loading { display: flex; align-items: center; gap: 12px; font-size: 0.88rem; padding: 12px 0; }
.gsc-idx-intro, .gsc-idx-hint { font-size: 0.82rem; color: var(--mint-text-muted); margin: 0 0 12px; }

.gsc-idx-stats { display: flex; flex-wrap: wrap; gap: 8px 28px; margin-bottom: 12px; }
.gsc-idx-stat { display: flex; flex-direction: column; }
.gsc-idx-stat strong { font-size: 1.25rem; font-variant-numeric: tabular-nums; line-height: 1.2; }
.gsc-idx-stat span { font-size: 0.78rem; color: var(--mint-text-muted); }

.gsc-idx-run { display: flex; flex-wrap: wrap; align-items: center; gap: 8px 16px; margin-bottom: 8px; }
.gsc-idx-all { display: inline-flex; align-items: center; gap: 6px; font-size: 0.82rem; cursor: pointer; }
.gsc-idx-all input { accent-color: var(--mint-green); }
.gsc-idx-progress-text { font-size: 0.82rem; font-variant-numeric: tabular-nums; }

.gsc-idx-section { border-top: 1px solid var(--mint-border); }
.gsc-idx-head {
  display: flex;
  align-items: center;
  gap: 8px;
  width: 100%;
  border: none;
  background: none;
  padding: 10px 0;
  text-align: left;
  color: var(--mint-text);
  cursor: pointer;
}
.gsc-idx-title { font-weight: 600; font-size: 0.92rem; }
.gsc-idx-count {
  padding: 0 8px;
  border: 1px solid var(--mint-border);
  border-radius: 10px;
  font-size: 0.75rem;
  color: var(--mint-text-muted);
}
.gsc-idx-body { padding: 0 0 14px 26px; }
.gsc-idx-rule { font-size: 0.82rem; color: var(--mint-text-muted); margin: 0 0 8px; }
.gsc-idx-sub { font-size: 0.76rem; color: var(--mint-text-muted); word-break: break-all; }

table { width: 100%; border-collapse: collapse; font-size: 0.85rem; }
th, td { padding: 5px 8px; border-bottom: 1px solid var(--mint-border); text-align: left; vertical-align: top; }
th { font-weight: 600; font-size: 0.78rem; color: var(--mint-text-muted); }
tbody tr:hover { background: var(--mint-row-hover); }
.key { word-break: break-word; }
.key a { color: inherit; text-decoration: none; }
.key a:hover { text-decoration: underline; }
.num { text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; width: 1%; }
.act { text-align: right; white-space: nowrap; width: 1%; }

.gsc-idx-btn {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 26px;
  height: 26px;
  border: 1px solid transparent;
  border-radius: var(--mint-radius);
  background: none;
  color: var(--mint-text);
  cursor: pointer;
}
.gsc-idx-btn:hover:not(:disabled) { background: var(--mint-panel-hover); border-color: var(--mint-border); }
.gsc-idx-btn:disabled { color: #b6b6b3; cursor: default; }
.gsc-idx-ai:not(:disabled) { color: var(--mint-green); }
</style>
