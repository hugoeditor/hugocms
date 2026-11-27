<script setup>
// URL-Prüfung der Search Console: Wie steht EINE Adresse in Googles Index?
// Gezeigt wird der Stand im Index (nicht die Live-Seite): Urteil, Abruf,
// Indexierbarkeit, Canonical, Sitemaps und erkannte strukturierte Daten.
// Ein abgelegtes Ergebnis kommt ohne neuen Abruf zurück; „Erneut prüfen" fragt
// Google neu — jede Prüfung zählt gegen das Tageskontingent der Property.
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useAuthStore } from '../../stores/auth'
import { useSearchConsoleStore } from '../stores/searchConsole'
import { errorText } from '../../i18n/apiMessage'

const emit = defineEmits(['open-file'])

const { t, te, locale } = useI18n()
const auth = useAuthStore()
const gsc = useSearchConsoleStore()

const error = ref(null)
// Startseite der zugeordneten Property. Bewusst NICHT die Hugo-baseURL: Die
// zeigt in einer Entwicklungsumgebung auf einen lokalen Rechnernamen, den
// Google nicht kennt. Eine Domain-Property nennt nur die Domain — dann gilt
// https:// als Annahme, die sich im Feld ändern lässt.
function propertyHome() {
  const property = auth.searchConsoleProperty
  if (!property) return ''
  return property.startsWith('sc-domain:') ? `https://${property.slice(10)}/` : property
}
// Eingabefeld; vorbelegt mit der zuletzt geprüften Adresse, sonst der Startseite.
const url = ref(gsc.inspect.url || propertyHome())

const result = computed(() => gsc.inspect.result)
const index = computed(() => result.value?.index ?? null)
const canRun = computed(() => /^https?:\/\/.+/i.test(url.value.trim()))

async function run(target, fresh = false) {
  if (typeof target === 'string') url.value = target
  if (!canRun.value) return
  error.value = null
  try {
    await gsc.inspectUrl(url.value.trim(), { fresh, locale: locale.value })
  } catch (e) {
    error.value = errorText(t, e)
  }
}
// Die Seitentabelle stößt die Prüfung einer Zeile von außen an.
defineExpose({ run })

// Urteil → Farbe, Symbol und Wortlaut. Farbe nie allein: Symbol und Text stehen daneben.
const VERDICTS = {
  PASS: { color: 'success', icon: 'mdi-check-circle-outline' },
  FAIL: { color: 'error', icon: 'mdi-alert-circle-outline' },
  NEUTRAL: { color: 'warning', icon: 'mdi-minus-circle-outline' },
}
function verdict(value) {
  return VERDICTS[value] ?? { color: 'grey', icon: 'mdi-help-circle-outline' }
}
// Aufzählungswert übersetzen; unbekannte Werte roh zeigen, damit ein neuer
// Wert von Google auch ohne Übersetzung sichtbar bleibt.
function label(group, value) {
  if (!value) return '–'
  const k = `searchConsole.inspect.${group}.${value}`
  return te(k) ? t(k) : value
}
// Zustände, die der Indexierung im Weg stehen — sie werden hervorgehoben.
function bad(group, value) {
  if (!value || value.endsWith('_UNSPECIFIED')) return false
  return { robots: value !== 'ALLOWED', indexing: value !== 'INDEXING_ALLOWED', fetch: value !== 'SUCCESSFUL' }[group]
}

const lastCrawl = computed(() =>
  index.value?.lastCrawlTime ? new Date(index.value.lastCrawlTime).toLocaleString(locale.value) : null,
)
const inspectedAt = computed(() =>
  result.value?.inspectedAt ? new Date(result.value.inspectedAt).toLocaleString(locale.value) : '',
)
// Google hat eine ANDERE Adresse als maßgeblich gewählt als die Seite angibt
// bzw. als die geprüfte — der häufigste Grund für „nicht indexiert".
const canonicalDiffers = computed(() => {
  const g = index.value?.googleCanonical
  if (!g) return false
  return g !== (index.value.userCanonical || result.value.url)
})
</script>

<template>
  <div class="gsc-inspect">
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

    <div class="gsc-inspect-form">
      <v-text-field
        v-model="url"
        :label="$t('searchConsole.inspect.urlLabel')"
        placeholder="https://example.com/seite/"
        prepend-inner-icon="mdi-web"
        density="compact"
        variant="outlined"
        hide-details
        :disabled="gsc.inspect.loading"
        @keyup.enter="run()"
      />
      <button class="gsc-ibtn primary" :disabled="!canRun || gsc.inspect.loading" @click="run()">
        <v-icon icon="mdi-database-search-outline" size="16" class="mr-1" />{{ $t('searchConsole.inspect.run') }}
      </button>
    </div>
    <p class="gsc-inspect-hint">{{ $t('searchConsole.inspect.hint') }}</p>

    <div v-if="gsc.inspect.loading && !result" class="gsc-inspect-loading">
      <v-progress-circular indeterminate size="28" width="3" color="primary" />
      <span>{{ $t('searchConsole.inspect.running') }}</span>
    </div>

    <div v-else-if="result" class="gsc-inspect-result" :class="{ 'gsc-inspect-result--busy': gsc.inspect.loading }">
      <!-- Urteil -->
      <div class="gsc-verdict">
        <v-icon :icon="verdict(index.verdict).icon" :color="verdict(index.verdict).color" size="28" />
        <div class="gsc-verdict-main">
          <div class="gsc-verdict-title">{{ label('verdict', index.verdict) }}</div>
          <div v-if="index.coverageState" class="gsc-verdict-sub">{{ index.coverageState }}</div>
        </div>
      </div>
      <p class="gsc-inspect-url">{{ result.url }}</p>

      <div class="gsc-inspect-actions nemo-noselect">
        <button class="gsc-ibtn" :disabled="gsc.inspect.loading" @click="run(result.url, true)">
          <v-icon icon="mdi-refresh" size="16" class="mr-1" />{{ $t('searchConsole.inspect.again') }}
        </button>
        <button v-if="result.fileId" class="gsc-ibtn" @click="emit('open-file', result)">
          <v-icon icon="mdi-file-document-edit-outline" size="16" class="mr-1" />{{ $t('searchConsole.perf.openFile') }}
        </button>
        <a v-if="result.link" class="gsc-ibtn" :href="result.link" target="_blank" rel="noopener noreferrer">
          <v-icon icon="mdi-open-in-new" size="16" class="mr-1" />{{ $t('searchConsole.inspect.openInConsole') }}
        </a>
        <span class="gsc-inspect-when">{{ $t('searchConsole.inspect.inspectedAt', [inspectedAt]) }}</span>
      </div>

      <dl class="gsc-facts">
        <dt>{{ $t('searchConsole.inspect.lastCrawl') }}</dt>
        <dd>
          {{ lastCrawl ?? $t('searchConsole.inspect.neverCrawled') }}
          <span v-if="lastCrawl && index.crawledAs" class="gsc-fact-note">· {{ label('crawledAs', index.crawledAs) }}</span>
        </dd>

        <dt>{{ $t('searchConsole.inspect.fetchLabel') }}</dt>
        <dd :class="{ 'gsc-fact-bad': bad('fetch', index.pageFetchState) }">{{ label('fetch', index.pageFetchState) }}</dd>

        <dt>{{ $t('searchConsole.inspect.robotsLabel') }}</dt>
        <dd :class="{ 'gsc-fact-bad': bad('robots', index.robotsTxtState) }">{{ label('robots', index.robotsTxtState) }}</dd>

        <dt>{{ $t('searchConsole.inspect.indexingLabel') }}</dt>
        <dd :class="{ 'gsc-fact-bad': bad('indexing', index.indexingState) }">{{ label('indexing', index.indexingState) }}</dd>

        <dt>{{ $t('searchConsole.inspect.userCanonical') }}</dt>
        <dd class="gsc-fact-url">{{ index.userCanonical ?? $t('searchConsole.inspect.none') }}</dd>

        <dt>{{ $t('searchConsole.inspect.googleCanonical') }}</dt>
        <dd class="gsc-fact-url" :class="{ 'gsc-fact-bad': canonicalDiffers }">
          {{ index.googleCanonical ?? $t('searchConsole.inspect.none') }}
          <div v-if="canonicalDiffers" class="gsc-fact-note">{{ $t('searchConsole.inspect.canonicalDiffers') }}</div>
        </dd>

        <dt>{{ $t('searchConsole.inspect.sitemaps') }}</dt>
        <dd class="gsc-fact-url">
          <template v-if="index.sitemaps.length">
            <div v-for="s in index.sitemaps" :key="s">{{ s }}</div>
          </template>
          <template v-else>{{ $t('searchConsole.inspect.noSitemap') }}</template>
        </dd>

        <template v-if="index.referringUrls.length">
          <dt>{{ $t('searchConsole.inspect.referring') }}</dt>
          <dd class="gsc-fact-url">
            <div v-for="r in index.referringUrls" :key="r">{{ r }}</div>
          </dd>
        </template>
      </dl>

      <!-- Strukturierte Daten (Rich-Suchergebnisse), falls Google welche erkannt hat -->
      <template v-if="result.rich">
        <div class="gsc-rich-head">
          <v-icon :icon="verdict(result.rich.verdict).icon" :color="verdict(result.rich.verdict).color" size="18" />
          <span>{{ $t('searchConsole.inspect.richTitle') }}</span>
          <span class="gsc-fact-note">{{ label('richVerdict', result.rich.verdict) }}</span>
        </div>
        <div v-for="(item, n) in result.rich.items" :key="n" class="gsc-rich-item">
          <div class="gsc-rich-name">
            {{ item.type }}<template v-if="item.name"> · {{ item.name }}</template>
          </div>
          <div v-if="!item.issues.length" class="gsc-fact-note">{{ $t('searchConsole.inspect.richNoIssues') }}</div>
          <div v-for="(issue, m) in item.issues" :key="m" class="gsc-rich-issue">
            <v-icon
              :icon="issue.severity === 'ERROR' ? 'mdi-alert-circle-outline' : 'mdi-alert-outline'"
              :color="issue.severity === 'ERROR' ? 'error' : 'warning'"
              size="14"
            />
            <span>{{ label('severity', issue.severity) }}: {{ issue.message }}</span>
          </div>
        </div>
      </template>
    </div>
  </div>
</template>

<style scoped>
.gsc-inspect-form { display: flex; align-items: center; gap: 8px; }
.gsc-inspect-hint { font-size: 0.8rem; color: var(--mint-text-muted); margin: 6px 0 14px; }
.gsc-inspect-loading { display: flex; align-items: center; gap: 12px; font-size: 0.88rem; padding: 12px 0; }
.gsc-inspect-result { transition: opacity 0.15s; }
.gsc-inspect-result--busy { opacity: 0.5; pointer-events: none; }

.gsc-ibtn {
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
.gsc-ibtn:hover:not(:disabled) { background: var(--mint-panel-hover); }
.gsc-ibtn:disabled { color: #b6b6b3; cursor: default; }
.gsc-ibtn.primary { border-color: var(--mint-green); color: var(--mint-green); }
.gsc-ibtn.primary:hover:not(:disabled) { background: var(--mint-green); color: #fff; }

.gsc-verdict { display: flex; align-items: center; gap: 10px; }
.gsc-verdict-title { font-size: 1.05rem; font-weight: 600; }
.gsc-verdict-sub { font-size: 0.85rem; color: var(--mint-text-muted); }
.gsc-inspect-url { font-size: 0.82rem; color: var(--mint-text-muted); word-break: break-all; margin: 6px 0 10px; }

.gsc-inspect-actions { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin-bottom: 14px; }
.gsc-inspect-when { font-size: 0.78rem; color: var(--mint-text-muted); }

.gsc-facts {
  display: grid;
  grid-template-columns: minmax(150px, 230px) 1fr;
  font-size: 0.85rem;
  margin: 0;
}
.gsc-facts dt, .gsc-facts dd {
  padding: 6px 8px;
  border-top: 1px solid var(--mint-border);
  margin: 0;
}
.gsc-facts dt { color: var(--mint-text-muted); }
.gsc-fact-url { word-break: break-all; }
.gsc-fact-bad { color: rgb(var(--v-theme-error)); font-weight: 600; }
.gsc-fact-note { font-size: 0.8rem; font-weight: 400; color: var(--mint-text-muted); }

.gsc-rich-head {
  display: flex;
  align-items: center;
  gap: 8px;
  font-weight: 600;
  font-size: 0.9rem;
  margin: 18px 0 8px;
}
.gsc-rich-item { padding: 6px 8px; border-top: 1px solid var(--mint-border); font-size: 0.85rem; }
.gsc-rich-name { font-weight: 600; }
.gsc-rich-issue { display: flex; align-items: flex-start; gap: 6px; padding-top: 2px; }
</style>
