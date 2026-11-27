<script setup>
// Sitemap-Status der Search Console: welche Sitemaps sind für die Property
// eingereicht, wie steht ihre Verarbeitung — und ist die Sitemap DIESER
// Webseite darunter? Nur lesend: Eingereicht wird in der Search Console, das
// Dienstkonto hat bewusst keinen Schreibzugriff.
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useSearchConsoleStore } from '../stores/searchConsole'
import { errorText } from '../../i18n/apiMessage'

const { t, te, locale } = useI18n()
const gsc = useSearchConsoleStore()
const error = ref(null)

const data = computed(() => gsc.sitemaps.data)
const local = computed(() => data.value?.local ?? null)

async function load() {
  error.value = null
  try {
    await gsc.fetchSitemaps()
  } catch (e) {
    error.value = errorText(t, e)
  }
}
onMounted(() => {
  if (!data.value) load()
})

const intFmt = computed(() => new Intl.NumberFormat(locale.value))
function when(iso) {
  return iso ? new Date(iso).toLocaleString(locale.value) : t('searchConsole.sitemaps.never')
}
const fetchedAt = computed(() => (data.value?.fetchedAt ? when(data.value.fetchedAt) : ''))

// Zustand einer Sitemap. Fehler wiegen schwerer als Warnungen; Symbol und
// Wortlaut stehen immer neben der Farbe.
function status(s) {
  if (s.errors > 0) {
    return { color: 'error', icon: 'mdi-alert-circle-outline', text: t('searchConsole.sitemaps.status.errors', [intFmt.value.format(s.errors)]) }
  }
  if (s.isPending) {
    return { color: 'grey', icon: 'mdi-timer-sand', text: t('searchConsole.sitemaps.status.pending') }
  }
  if (s.warnings > 0) {
    return { color: 'warning', icon: 'mdi-alert-outline', text: t('searchConsole.sitemaps.status.warnings', [intFmt.value.format(s.warnings)]) }
  }
  return { color: 'success', icon: 'mdi-check-circle-outline', text: t('searchConsole.sitemaps.status.ok') }
}
// Inhaltsart übersetzen; unbekannte Arten roh zeigen.
function contentLabel(type) {
  const k = `searchConsole.sitemaps.content.${type}`
  return te(k) ? t(k) : type
}

// Abgleich mit der lokalen Sitemap — genau EINE Aussage.
const localState = computed(() => {
  const l = local.value
  if (!l) return null
  if (!l.present) return { color: 'grey', icon: 'mdi-help-circle-outline', text: t('searchConsole.sitemaps.localAbsent') }
  if (l.submitted) return { color: 'success', icon: 'mdi-check-circle-outline', text: t('searchConsole.sitemaps.localSubmitted') }
  return {
    color: 'warning',
    icon: 'mdi-alert-outline',
    text: t('searchConsole.sitemaps.localMissing'),
    hint: t('searchConsole.sitemaps.localMissingHint'),
  }
})

const consoleLink = computed(() =>
  data.value
    ? `https://search.google.com/search-console/sitemaps?resource_id=${encodeURIComponent(data.value.property)}`
    : '',
)
</script>

<template>
  <div class="gsc-sm">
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

    <div v-if="gsc.sitemaps.loading && !data" class="gsc-sm-loading">
      <v-progress-circular indeterminate size="28" width="3" color="primary" />
      <span>{{ $t('searchConsole.sitemaps.loading') }}</span>
    </div>

    <div v-else-if="data" :class="{ 'gsc-sm--busy': gsc.sitemaps.loading }">
      <div class="gsc-sm-bar nemo-noselect">
        <button class="gsc-sm-btn" :disabled="gsc.sitemaps.loading" @click="load">
          <v-icon icon="mdi-refresh" size="16" class="mr-1" />{{ $t('searchConsole.sitemaps.reload') }}
        </button>
        <a class="gsc-sm-btn" :href="consoleLink" target="_blank" rel="noopener noreferrer">
          <v-icon icon="mdi-open-in-new" size="16" class="mr-1" />{{ $t('searchConsole.sitemaps.openInConsole') }}
        </a>
        <span class="gsc-sm-when">{{ $t('searchConsole.sitemaps.fetchedAt', [fetchedAt]) }}</span>
      </div>

      <!-- Ist die Sitemap dieser Webseite eingereicht? -->
      <div v-if="localState" class="gsc-sm-local">
        <v-icon :icon="localState.icon" :color="localState.color" size="20" />
        <div>
          <div class="gsc-sm-local-text">{{ localState.text }}</div>
          <div v-if="local.url" class="gsc-sm-local-url">{{ local.url }}</div>
          <div v-if="localState.hint" class="gsc-sm-local-hint">{{ localState.hint }}</div>
        </div>
      </div>

      <div v-if="!data.sitemaps.length" class="gsc-sm-empty">{{ $t('searchConsole.sitemaps.empty') }}</div>

      <table v-else>
        <thead>
          <tr>
            <th>{{ $t('searchConsole.sitemaps.column.path') }}</th>
            <th>{{ $t('searchConsole.sitemaps.column.status') }}</th>
            <th>{{ $t('searchConsole.sitemaps.column.urls') }}</th>
            <th>{{ $t('searchConsole.sitemaps.column.submitted') }}</th>
            <th>{{ $t('searchConsole.sitemaps.column.downloaded') }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="s in data.sitemaps" :key="s.path">
            <td class="gsc-sm-path">
              <a :href="s.path" target="_blank" rel="noopener noreferrer">{{ s.path }}</a>
              <span v-if="s.isIndex" class="gsc-sm-chip">{{ $t('searchConsole.sitemaps.index') }}</span>
            </td>
            <td class="gsc-sm-status">
              <v-icon :icon="status(s).icon" :color="status(s).color" size="16" />
              {{ status(s).text }}
              <!-- Warnungen zusätzlich nennen, wenn Fehler oder Verarbeitung sie überdecken. -->
              <div v-if="s.warnings > 0 && (s.errors > 0 || s.isPending)" class="gsc-sm-note">
                {{ $t('searchConsole.sitemaps.status.warnings', [intFmt.format(s.warnings)]) }}
              </div>
            </td>
            <td>
              <div v-for="c in s.contents" :key="c.type" class="gsc-sm-content">
                <span class="gsc-sm-num">{{ intFmt.format(c.submitted) }}</span> {{ contentLabel(c.type) }}
              </div>
              <template v-if="!s.contents.length">–</template>
            </td>
            <td class="gsc-sm-date">{{ when(s.lastSubmitted) }}</td>
            <td class="gsc-sm-date">{{ when(s.lastDownloaded) }}</td>
          </tr>
        </tbody>
      </table>
    </div>
  </div>
</template>

<style scoped>
.gsc-sm-loading { display: flex; align-items: center; gap: 12px; font-size: 0.88rem; padding: 12px 0; }
.gsc-sm--busy { opacity: 0.5; pointer-events: none; transition: opacity 0.15s; }

.gsc-sm-bar { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin-bottom: 12px; }
.gsc-sm-btn {
  display: inline-flex;
  align-items: center;
  border: 1px solid var(--mint-border);
  border-radius: var(--mint-radius);
  background: #fff;
  padding: 4px 10px;
  font-size: 0.82rem;
  color: var(--mint-text);
  text-decoration: none;
  cursor: pointer;
  white-space: nowrap;
}
.gsc-sm-btn:hover:not(:disabled) { background: var(--mint-panel-hover); }
.gsc-sm-btn:disabled { color: #b6b6b3; cursor: default; }
.gsc-sm-when { font-size: 0.78rem; color: var(--mint-text-muted); }

.gsc-sm-local {
  display: flex;
  align-items: flex-start;
  gap: 10px;
  border: 1px solid var(--mint-border);
  border-radius: var(--mint-radius);
  background: var(--mint-panel);
  padding: 10px 12px;
  margin-bottom: 14px;
}
.gsc-sm-local-text { font-size: 0.9rem; font-weight: 600; }
.gsc-sm-local-url { font-size: 0.82rem; color: var(--mint-text-muted); word-break: break-all; }
.gsc-sm-local-hint { font-size: 0.82rem; margin-top: 4px; }

.gsc-sm-empty { padding: 20px 0; text-align: center; font-size: 0.88rem; color: var(--mint-text-muted); }

table { width: 100%; border-collapse: collapse; font-size: 0.85rem; }
th, td {
  padding: 6px 8px;
  border-bottom: 1px solid var(--mint-border);
  text-align: left;
  vertical-align: top;
}
th { font-weight: 600; font-size: 0.78rem; color: var(--mint-text-muted); }
.gsc-sm-path { word-break: break-all; }
.gsc-sm-path a { color: inherit; text-decoration: none; }
.gsc-sm-path a:hover { text-decoration: underline; }
.gsc-sm-chip {
  margin-left: 6px;
  padding: 1px 7px;
  border: 1px solid var(--mint-border);
  border-radius: 10px;
  font-size: 0.72rem;
  white-space: nowrap;
}
.gsc-sm-status { white-space: nowrap; }
.gsc-sm-note { font-size: 0.78rem; color: var(--mint-text-muted); }
.gsc-sm-content { white-space: nowrap; }
.gsc-sm-num { font-variant-numeric: tabular-nums; }
.gsc-sm-date { white-space: nowrap; color: var(--mint-text-muted); }
</style>
