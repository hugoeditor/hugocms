<script setup>
// Chancenlisten der Search Console: vier kurze Listen, die aus den
// Leistungsdaten ableiten, wo sich mit wenig Aufwand etwas gewinnen lässt.
// Die Auswahl trifft der Server (gscopportunities); hier wird nur angezeigt.
// Jede Liste nennt ihre Regel, damit nachvollziehbar bleibt, warum ein
// Eintrag erscheint — es sind Hinweise, keine Urteile.
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useSearchConsoleStore } from '../stores/searchConsole'
import { useAssistantStore } from '../../stores/assistant'
import { useAuthStore } from '../../stores/auth'
import { errorText } from '../../i18n/apiMessage'

defineProps({
  formatters: { type: Object, required: true }, // { clicks, impressions, ctr, position }
})
const emit = defineEmits(['open-file', 'show-queries', 'inspect'])

const { t, locale } = useI18n()
const gsc = useSearchConsoleStore()
const error = ref(null)

const data = computed(() => gsc.opportunities.data)
const intFmt = computed(() => new Intl.NumberFormat(locale.value))

async function load() {
  error.value = null
  try {
    await gsc.fetchOpportunities()
  } catch (e) {
    error.value = errorText(t, e)
  }
}
// Laden beim Öffnen und erneut, sobald ein Filterwechsel die Listen verwirft.
// Nach einem Fehler nicht von selbst wiederholen — sonst entstünde eine Schleife.
// Der Zähler `_perfRun` wechselt mit jedem Filterwechsel — auch dann, wenn die
// Listen gerade ohnehin leer waren (Abruf lief noch) und `data` sich nicht ändert.
watch(
  [data, () => gsc._perfRun],
  ([value], old) => {
    if (old && old[1] !== gsc._perfRun) error.value = null
    if (!value && !gsc.opportunities.loading && !error.value) load()
  },
  { immediate: true },
)

// --- Vormerken für den Hintergrundlauf ---------------------------------
// Statt den Assistenten sofort zu starten, wird der Auftrag in die Arbeitsliste
// der Content-Verbesserung gelegt; der Cron-Lauf erledigt ihn und legt das
// Ergebnis als Entwurf zur Freigabe ab. Nur schreibende Arten — der
// Abgrenzungsvorschlag (competing) hätte im Hintergrund keinen Leser.
const QUEUE_KIND = { lowCtr: 'ctr', striking: 'striking', declining: 'declining' }
const queuedKeys = ref(new Set()) // 'kind|Ziel' — in dieser Sitzung vorgemerkt
const queueing = ref(false)
const notice = ref(null)
function fileOf(kind, row) {
  return kind === 'striking' ? row.page?.fileId : row.fileId
}
function isQueued(kind, row) {
  return queuedKeys.value.has(kind + '|' + row.key)
}
async function queue(kind, rows) {
  const list = rows.filter((r) => fileOf(kind, r) && !isQueued(kind, r))
  if (!list.length || queueing.value) return
  error.value = null
  notice.value = null
  queueing.value = true
  try {
    const res = await gsc.queueTasks(
      list.map((r) => (kind === 'striking' ? { kind, query: r.key } : { kind, url: r.key })),
      gsc.filters,
    )
    const failed = new Set((res.failed ?? []).map((f) => f.target))
    const next = new Set(queuedKeys.value)
    for (const r of list) if (!failed.has(r.key)) next.add(kind + '|' + r.key)
    queuedKeys.value = next
    notice.value = failed.size
      ? t('searchConsole.queue.resultFailed', [res.queued, failed.size])
      : t('searchConsole.queue.result', [res.queued])
  } catch (e) {
    error.value = errorText(t, e)
  } finally {
    queueing.value = false
  }
}

// Die vier Listen in fester Reihenfolge; `declining` fehlt ohne Vorzeitraum.
const SECTIONS = [
  { id: 'lowCtr', icon: 'mdi-cursor-default-click-outline' },
  { id: 'striking', icon: 'mdi-podium' },
  { id: 'declining', icon: 'mdi-trending-down' },
  { id: 'competing', icon: 'mdi-call-split' },
]
const open = ref({ lowCtr: true, striking: true, declining: true, competing: true })

function pathOf(row) {
  return row.path || row.key
}

// KI-Auftrag zu einer Zeile. Der Server sucht die Zeile selbst wieder heraus
// (gleiche Regel, gleiche Filter); Fehler zeigt das Assistenten-Fenster.
const assistant = useAssistantStore()
const auth = useAuthStore()
function askAssistant(kind, row) {
  // Die Zeilen der Seitenlisten tragen eine Adresse, die übrigen eine Suchanfrage.
  const target = kind === 'striking' || kind === 'competing' ? { query: row.key } : { url: row.key }
  assistant.searchTask(kind, target, gsc.filters, locale.value)
}
</script>

<template>
  <div class="gsc-opp">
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

    <v-alert v-if="notice" type="success" density="compact" class="mb-3 nemo-alert" tile closable @click:close="notice = null">
      {{ notice }}
    </v-alert>

    <div v-if="gsc.opportunities.loading && !data" class="gsc-opp-loading">
      <v-progress-circular indeterminate size="28" width="3" color="primary" />
      <span>{{ $t('searchConsole.opp.loading') }}</span>
    </div>

    <template v-else-if="data">
      <p class="gsc-opp-intro">{{ $t('searchConsole.opp.intro', [intFmt.format(data.thresholds.minImpressions)]) }}</p>

      <section v-for="sec in SECTIONS" :key="sec.id" class="gsc-opp-section">
        <button class="gsc-opp-head nemo-noselect" :aria-expanded="open[sec.id]" @click="open[sec.id] = !open[sec.id]">
          <v-icon :icon="open[sec.id] ? 'mdi-chevron-down' : 'mdi-chevron-right'" size="18" />
          <v-icon :icon="sec.icon" size="18" />
          <span class="gsc-opp-title">{{ $t(`searchConsole.opp.${sec.id}.title`) }}</span>
          <span class="gsc-opp-count">{{ data[sec.id] ? data[sec.id].length : '–' }}</span>
        </button>

        <div v-if="open[sec.id]" class="gsc-opp-body">
          <p class="gsc-opp-rule">{{ $t(`searchConsole.opp.${sec.id}.rule`) }}</p>
          <button
            v-if="auth.ai.enabled && QUEUE_KIND[sec.id] && data[sec.id]?.length"
            class="gsc-opp-queueall"
            :disabled="queueing || !data[sec.id].some((r) => fileOf(QUEUE_KIND[sec.id], r) && !isQueued(QUEUE_KIND[sec.id], r))"
            @click="queue(QUEUE_KIND[sec.id], data[sec.id])"
          >
            <v-icon icon="mdi-clock-plus-outline" size="16" />
            {{ $t('searchConsole.queue.all') }}
          </button>

          <!-- Ohne Vorzeitraum (12 Monate) gibt es keinen Vergleich. -->
          <p v-if="data[sec.id] === null" class="gsc-opp-empty">{{ $t('searchConsole.opp.noComparison') }}</p>
          <p v-else-if="!data[sec.id].length" class="gsc-opp-empty">{{ $t('searchConsole.opp.none') }}</p>

          <!-- Seiten mit schwacher Klickrate -->
          <table v-else-if="sec.id === 'lowCtr'">
            <thead>
              <tr>
                <th>{{ $t('searchConsole.perf.column.page') }}</th>
                <th class="num">{{ $t('searchConsole.perf.metric.impressions') }}</th>
                <th class="num">{{ $t('searchConsole.perf.metric.position') }}</th>
                <th class="num">{{ $t('searchConsole.perf.metric.ctr') }}</th>
                <th class="num">{{ $t('searchConsole.opp.expectedCtr') }}</th>
                <th class="num">{{ $t('searchConsole.opp.potential') }}</th>
                <th class="act" />
              </tr>
            </thead>
            <tbody>
              <tr v-for="row in data.lowCtr" :key="row.key">
                <td class="key"><a :href="row.key" target="_blank" rel="noopener noreferrer">{{ pathOf(row) }}</a></td>
                <td class="num">{{ formatters.impressions(row.impressions) }}</td>
                <td class="num">{{ formatters.position(row.position) }}</td>
                <td class="num">{{ formatters.ctr(row.ctr) }}</td>
                <td class="num">{{ formatters.ctr(row.expectedCtr) }}</td>
                <td class="num">+{{ formatters.clicks(row.potential) }}</td>
                <td class="act">
                  <button
                    v-if="auth.ai.enabled"
                    class="gsc-opp-btn gsc-opp-ai"
                    :disabled="!row.fileId || assistant.busy"
                    :title="row.fileId ? $t('searchConsole.opp.ai.ctr') : $t('searchConsole.perf.noFile')"
                    @click="askAssistant('ctr', row)"
                  >
                    <v-icon icon="mdi-auto-fix" size="16" />
                  </button>
                  <button
                    v-if="auth.ai.enabled"
                    class="gsc-opp-btn"
                    :disabled="!fileOf('ctr', row) || isQueued('ctr', row) || queueing"
                    :title="$t(isQueued('ctr', row) ? 'searchConsole.queue.done' : 'searchConsole.queue.one')"
                    @click="queue('ctr', [row])"
                  >
                    <v-icon :icon="isQueued('ctr', row) ? 'mdi-clock-check-outline' : 'mdi-clock-plus-outline'" size="16" />
                  </button>
                  <button class="gsc-opp-btn" :title="$t('searchConsole.perf.showQueries')" @click="emit('show-queries', row)">
                    <v-icon icon="mdi-text-search" size="16" />
                  </button>
                  <button
                    class="gsc-opp-btn"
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

          <!-- Suchanfragen knapp hinter den vorderen Plätzen -->
          <table v-else-if="sec.id === 'striking'">
            <thead>
              <tr>
                <th>{{ $t('searchConsole.perf.column.query') }}</th>
                <th>{{ $t('searchConsole.opp.strongestPage') }}</th>
                <th class="num">{{ $t('searchConsole.perf.metric.position') }}</th>
                <th class="num">{{ $t('searchConsole.perf.metric.impressions') }}</th>
                <th class="num">{{ $t('searchConsole.perf.metric.clicks') }}</th>
                <th class="num">{{ $t('searchConsole.perf.metric.ctr') }}</th>
                <th class="act" />
              </tr>
            </thead>
            <tbody>
              <tr v-for="row in data.striking" :key="row.key">
                <td class="key">{{ row.key }}</td>
                <td class="key">
                  <a v-if="row.page" :href="row.page.key" target="_blank" rel="noopener noreferrer">{{ pathOf(row.page) }}</a>
                  <span v-else class="gsc-opp-nopage">{{ $t('searchConsole.opp.noPage') }}</span>
                </td>
                <td class="num">{{ formatters.position(row.position) }}</td>
                <td class="num">{{ formatters.impressions(row.impressions) }}</td>
                <td class="num">{{ formatters.clicks(row.clicks) }}</td>
                <td class="num">{{ formatters.ctr(row.ctr) }}</td>
                <td class="act">
                  <button
                    v-if="auth.ai.enabled"
                    class="gsc-opp-btn gsc-opp-ai"
                    :disabled="!row.page?.fileId || assistant.busy"
                    :title="row.page?.fileId ? $t('searchConsole.opp.ai.striking') : $t('searchConsole.perf.noFile')"
                    @click="askAssistant('striking', row)"
                  >
                    <v-icon icon="mdi-auto-fix" size="16" />
                  </button>
                  <button
                    v-if="auth.ai.enabled"
                    class="gsc-opp-btn"
                    :disabled="!fileOf('striking', row) || isQueued('striking', row) || queueing"
                    :title="$t(isQueued('striking', row) ? 'searchConsole.queue.done' : 'searchConsole.queue.one')"
                    @click="queue('striking', [row])"
                  >
                    <v-icon :icon="isQueued('striking', row) ? 'mdi-clock-check-outline' : 'mdi-clock-plus-outline'" size="16" />
                  </button>
                  <button
                    class="gsc-opp-btn"
                    :disabled="!row.page?.fileId"
                    :title="row.page?.fileId ? $t('searchConsole.perf.openFile') : $t('searchConsole.perf.noFile')"
                    @click="emit('open-file', row.page)"
                  >
                    <v-icon icon="mdi-file-document-edit-outline" size="16" />
                  </button>
                </td>
              </tr>
            </tbody>
          </table>

          <!-- Seiten mit sinkenden Klicks -->
          <table v-else-if="sec.id === 'declining'">
            <thead>
              <tr>
                <th>{{ $t('searchConsole.perf.column.page') }}</th>
                <th class="num">{{ $t('searchConsole.opp.clicksBefore') }}</th>
                <th class="num">{{ $t('searchConsole.opp.clicksNow') }}</th>
                <th class="num">{{ $t('searchConsole.opp.loss') }}</th>
                <th class="num">{{ $t('searchConsole.perf.metric.position') }}</th>
                <th class="act" />
              </tr>
            </thead>
            <tbody>
              <tr v-for="row in data.declining" :key="row.key">
                <td class="key"><a :href="row.key" target="_blank" rel="noopener noreferrer">{{ pathOf(row) }}</a></td>
                <td class="num">{{ formatters.clicks(row.previousClicks) }}</td>
                <td class="num">{{ formatters.clicks(row.clicks) }}</td>
                <td class="num">−{{ formatters.clicks(row.loss) }}</td>
                <td class="num">{{ formatters.position(row.position) }}</td>
                <td class="act">
                  <button
                    v-if="auth.ai.enabled"
                    class="gsc-opp-btn gsc-opp-ai"
                    :disabled="!row.fileId || assistant.busy"
                    :title="row.fileId ? $t('searchConsole.opp.ai.declining') : $t('searchConsole.perf.noFile')"
                    @click="askAssistant('declining', row)"
                  >
                    <v-icon icon="mdi-auto-fix" size="16" />
                  </button>
                  <button
                    v-if="auth.ai.enabled"
                    class="gsc-opp-btn"
                    :disabled="!fileOf('declining', row) || isQueued('declining', row) || queueing"
                    :title="$t(isQueued('declining', row) ? 'searchConsole.queue.done' : 'searchConsole.queue.one')"
                    @click="queue('declining', [row])"
                  >
                    <v-icon :icon="isQueued('declining', row) ? 'mdi-clock-check-outline' : 'mdi-clock-plus-outline'" size="16" />
                  </button>
                  <button class="gsc-opp-btn" :title="$t('searchConsole.perf.inspect')" @click="emit('inspect', row)">
                    <v-icon icon="mdi-database-search-outline" size="16" />
                  </button>
                  <button class="gsc-opp-btn" :title="$t('searchConsole.perf.showQueries')" @click="emit('show-queries', row)">
                    <v-icon icon="mdi-text-search" size="16" />
                  </button>
                  <button
                    class="gsc-opp-btn"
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

          <!-- Mehrere eigene Seiten für dieselbe Suchanfrage -->
          <div v-else class="gsc-opp-groups">
            <div v-for="entry in data.competing" :key="entry.key" class="gsc-opp-group">
              <div class="gsc-opp-group-head">
                <span class="gsc-opp-query">{{ entry.key }}</span>
                <span class="gsc-opp-meta">
                  {{ $t('searchConsole.opp.groupMeta', [formatters.impressions(entry.impressions), formatters.clicks(entry.clicks)]) }}
                </span>
                <!-- Vorschlag zur Abgrenzung: Der Assistent liest die Seiten und
                     schreibt nichts (Stethoskop wie bei der Diagnose im SEO-Bericht). -->
                <button
                  v-if="auth.ai.enabled"
                  class="gsc-opp-btn gsc-opp-ai"
                  :disabled="!entry.pages.some((p) => p.fileId) || assistant.busy"
                  :title="entry.pages.some((p) => p.fileId) ? $t('searchConsole.opp.ai.competing') : $t('searchConsole.perf.noFile')"
                  @click="askAssistant('competing', entry)"
                >
                  <v-icon icon="mdi-stethoscope" size="16" />
                </button>
              </div>
              <table>
                <tbody>
                  <tr v-for="page in entry.pages" :key="page.key">
                    <td class="key"><a :href="page.key" target="_blank" rel="noopener noreferrer">{{ pathOf(page) }}</a></td>
                    <td class="num" :title="$t('searchConsole.perf.metric.impressions')">{{ formatters.impressions(page.impressions) }}</td>
                    <td class="num" :title="$t('searchConsole.perf.metric.clicks')">{{ formatters.clicks(page.clicks) }}</td>
                    <td class="num" :title="$t('searchConsole.perf.metric.position')">{{ formatters.position(page.position) }}</td>
                    <td class="act">
                      <button
                        class="gsc-opp-btn"
                        :disabled="!page.fileId"
                        :title="page.fileId ? $t('searchConsole.perf.openFile') : $t('searchConsole.perf.noFile')"
                        @click="emit('open-file', page)"
                      >
                        <v-icon icon="mdi-file-document-edit-outline" size="16" />
                      </button>
                    </td>
                  </tr>
                </tbody>
              </table>
            </div>
            <p class="gsc-opp-legend">{{ $t('searchConsole.opp.groupLegend') }}</p>
          </div>
        </div>
      </section>
    </template>
  </div>
</template>

<style scoped>
.gsc-opp-loading { display: flex; align-items: center; gap: 12px; font-size: 0.88rem; padding: 12px 0; }
.gsc-opp-intro { font-size: 0.82rem; color: var(--mint-text-muted); margin: 0 0 12px; }

.gsc-opp-section { border-top: 1px solid var(--mint-border); }
.gsc-opp-section:first-of-type { border-top: none; }
.gsc-opp-head {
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
.gsc-opp-title { font-weight: 600; font-size: 0.92rem; }
.gsc-opp-count {
  padding: 0 8px;
  border: 1px solid var(--mint-border);
  border-radius: 10px;
  font-size: 0.75rem;
  color: var(--mint-text-muted);
}
.gsc-opp-body { padding: 0 0 14px 26px; }
.gsc-opp-rule { font-size: 0.82rem; color: var(--mint-text-muted); margin: 0 0 8px; }
.gsc-opp-empty { font-size: 0.85rem; margin: 0; }
.gsc-opp-queueall {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  margin: 0 0 8px;
  padding: 2px 8px;
  border: 1px solid var(--mint-border);
  border-radius: var(--mint-radius);
  background: none;
  font-size: 0.8rem;
  color: var(--mint-text);
  cursor: pointer;
}
.gsc-opp-queueall:hover:not(:disabled) { background: var(--mint-panel-hover); }
.gsc-opp-queueall:disabled { color: #b6b6b3; cursor: default; }

table { width: 100%; border-collapse: collapse; font-size: 0.85rem; }
th, td { padding: 5px 8px; border-bottom: 1px solid var(--mint-border); text-align: left; }
th { font-weight: 600; font-size: 0.78rem; color: var(--mint-text-muted); }
tbody tr:hover { background: var(--mint-row-hover); }
.key { word-break: break-word; }
.key a { color: inherit; text-decoration: none; }
.key a:hover { text-decoration: underline; }
.num { text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; width: 1%; }
.act { text-align: right; white-space: nowrap; width: 1%; }

.gsc-opp-btn {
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
.gsc-opp-btn:hover:not(:disabled) { background: var(--mint-panel-hover); border-color: var(--mint-border); }
.gsc-opp-btn:disabled { color: #b6b6b3; cursor: default; }
.gsc-opp-ai:not(:disabled) { color: var(--mint-green); }

.gsc-opp-group { margin-bottom: 10px; }
.gsc-opp-group-head { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; padding: 4px 0; }
.gsc-opp-nopage { color: var(--mint-text-muted); }
.gsc-opp-query { font-weight: 600; font-size: 0.88rem; }
.gsc-opp-meta, .gsc-opp-legend { font-size: 0.78rem; color: var(--mint-text-muted); }
.gsc-opp-legend { margin: 4px 0 0; }
</style>
