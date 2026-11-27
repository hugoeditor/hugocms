<script setup>
// Search Console (Pro-Funktion, eigener Reiter im SEO-Check). Dieses Panel
// regelt die Einrichtung — welche Property der Google Search Console gehört zu
// dieser Webseite? — und zeigt darunter die Leistungsdaten der zugeordneten
// Property (SearchConsolePerformance). Das Dienstkonto selbst wird global in
// den Einstellungen hinterlegt; die Zuordnung trifft ein Administrator, weil
// die Auswahl alle Properties des Dienstkontos zeigt.
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useAuthStore } from '../../stores/auth'
import { useSearchConsoleStore } from '../stores/searchConsole'
import { useHelpStore } from '../../stores/help'
import { errorText } from '../../i18n/apiMessage'
import SearchConsolePerformance from './SearchConsolePerformance.vue'

const { t, te, locale } = useI18n()
const help = useHelpStore()
const auth = useAuthStore()
const gsc = useSearchConsoleStore()

// Fehler bleibt stehen, bis die nächste Aktion ihn ersetzt (wie im PageSpeed-Panel).
const error = ref(null)
// Auswahl im Formular; erst „Zuordnen" schreibt sie.
const selected = ref('')
// Auswahl trotz bestehender Zuordnung zeigen („Ändern").
const editing = ref(false)
const copied = ref(false)

const property = computed(() => auth.searchConsoleProperty)
const canManage = computed(() => auth.manageConfig)
// Die Auswahl erscheint ohne Zuordnung sofort, sonst erst nach „Ändern".
const choosing = computed(() => canManage.value && (!property.value || editing.value))
const usableSites = computed(() => gsc.sites.filter((s) => s.usable))
const unusableSites = computed(() => gsc.sites.filter((s) => !s.usable))

// Berechtigungsstufe der zugeordneten Property — nur bekannt, wenn die Liste
// geladen wurde (Administratoren).
const currentSite = computed(() => gsc.sites.find((s) => s.siteUrl === property.value) ?? null)
// Die Zuordnung zeigt auf eine Property, die das Dienstkonto nicht (mehr) lesen darf.
const propertyLost = computed(() => gsc.loaded && !!property.value && !currentSite.value?.usable)

async function load() {
  error.value = null
  try {
    await gsc.fetchSites()
    selected.value = property.value || gsc.suggested || ''
  } catch (e) {
    error.value = errorText(t, e)
  }
}

// Nur Administratoren dürfen die Liste abrufen; Redakteure sehen die Zuordnung
// aus der Sitzungsantwort.
onMounted(() => {
  if (canManage.value) load()
})

async function save(value) {
  error.value = null
  try {
    await gsc.saveProperty(value)
    editing.value = false
    selected.value = value || gsc.suggested || ''
  } catch (e) {
    error.value = errorText(t, e)
  }
}

function startEditing() {
  selected.value = property.value || gsc.suggested || ''
  editing.value = true
}

// Domain-Property („sc-domain:example.com") oder URL-Präfix-Property.
function kind(siteUrl) {
  return siteUrl.startsWith('sc-domain:') ? t('searchConsole.kindDomain') : t('searchConsole.kindPrefix')
}
// Anzeigename ohne das technische Präfix.
function label(siteUrl) {
  return siteUrl.startsWith('sc-domain:') ? siteUrl.slice(10) : siteUrl
}
// Unbekannte Stufen roh durchreichen, damit eine neue auch ohne Übersetzung sichtbar bleibt.
function level(permissionLevel) {
  const k = `searchConsole.level.${permissionLevel}`
  return te(k) ? t(k) : permissionLevel
}

async function copyEmail() {
  try {
    await navigator.clipboard.writeText(gsc.clientEmail)
    copied.value = true
    setTimeout(() => { copied.value = false }, 2000)
  } catch {
    // Zwischenablage gesperrt: Die Adresse steht markierbar daneben.
  }
}
</script>

<template>
  <div class="gsc-panel">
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

    <!-- Zugeordnete Property: eine schmale Zeile, darunter die Leistungsdaten -->
    <template v-if="property && !editing">
      <div class="gsc-bar">
        <v-icon icon="mdi-google" size="18" />
        <span class="gsc-property-name" :title="gsc.clientEmail ? $t('searchConsole.account', [gsc.clientEmail]) : ''">
          {{ label(property) }}
        </span>
        <span class="gsc-chip">{{ kind(property) }}</span>
        <span v-if="currentSite" class="gsc-chip">{{ level(currentSite.permissionLevel) }}</span>
        <v-spacer />
        <template v-if="canManage">
          <button class="gsc-btn" :disabled="gsc.loading || gsc.saving" @click="startEditing">
            <v-icon icon="mdi-pencil-outline" size="16" class="mr-1" />{{ $t('searchConsole.change') }}
          </button>
          <button class="gsc-btn" :disabled="gsc.loading || gsc.saving" @click="save('')">
            <v-icon icon="mdi-link-off" size="16" class="mr-1" />{{ $t('searchConsole.detach') }}
          </button>
        </template>
      </div>
      <p v-if="propertyLost" class="gsc-warn">
        <v-icon icon="mdi-alert-outline" size="16" />
        {{ $t('searchConsole.propertyLost') }}
      </p>
      <!-- :key — eine andere Property ist eine andere Ansicht (frisch laden). -->
      <SearchConsolePerformance v-else :key="property" />
    </template>

    <!-- Redakteur ohne Zuordnung: Die Auswahl trifft ein Administrator. -->
    <div v-if="!property && !canManage" class="nemo-empty">
      <v-icon icon="mdi-google" size="56" class="nemo-empty-icon" />
      <p>{{ $t('searchConsole.needsAdmin') }}</p>
    </div>

    <!-- Auswahl der Property (Administratoren) -->
    <section v-if="choosing" class="gsc-card">
      <div class="gsc-card-head">
        <v-icon icon="mdi-format-list-checks" size="18" />
        <span class="gsc-card-title">{{ $t('searchConsole.chooseTitle') }}</span>
        <v-spacer />
        <button class="gsc-btn" @click="help.open('system', 'search-console', locale)">
          <v-icon icon="mdi-help-circle-outline" size="16" class="mr-1" />{{ $t('searchConsole.help') }}
        </button>
        <button class="gsc-btn" :disabled="gsc.loading" :title="$t('searchConsole.reload')" @click="load">
          <v-icon icon="mdi-refresh" size="16" />
        </button>
      </div>

      <div v-if="gsc.loading" class="gsc-loading">
        <v-progress-circular indeterminate size="28" width="3" color="primary" />
        <span>{{ $t('searchConsole.loading') }}</span>
      </div>

      <template v-else-if="gsc.loaded">
        <p class="gsc-sub">{{ $t('searchConsole.chooseIntro') }}</p>

        <label
          v-for="site in usableSites"
          :key="site.siteUrl"
          class="gsc-site"
          :class="{ active: selected === site.siteUrl }"
        >
          <input v-model="selected" type="radio" name="gsc-property" :value="site.siteUrl" />
          <span class="gsc-site-name">{{ label(site.siteUrl) }}</span>
          <span class="gsc-chip">{{ kind(site.siteUrl) }}</span>
          <span class="gsc-chip">{{ level(site.permissionLevel) }}</span>
          <span v-if="site.siteUrl === gsc.suggested" class="gsc-chip gsc-chip--match">
            {{ $t('searchConsole.suggested') }}
          </span>
        </label>

        <!-- Eingetragen, aber nicht bestätigt: nicht wählbar, aber erklärt. -->
        <div v-for="site in unusableSites" :key="site.siteUrl" class="gsc-site gsc-site--off">
          <v-icon icon="mdi-lock-outline" size="14" />
          <span class="gsc-site-name">{{ label(site.siteUrl) }}</span>
          <span class="gsc-chip">{{ level(site.permissionLevel) }}</span>
        </div>

        <!-- Nichts Lesbares: Das Dienstkonto ist noch nirgends als Nutzer eingetragen. -->
        <div v-if="!usableSites.length" class="gsc-howto">
          <p>{{ $t('searchConsole.noSites') }}</p>
          <ol>
            <li>{{ $t('searchConsole.howto1') }}</li>
            <li>{{ $t('searchConsole.howto2') }}</li>
            <li>{{ $t('searchConsole.howto3') }}</li>
          </ol>
          <div v-if="gsc.clientEmail" class="gsc-email">
            <code>{{ gsc.clientEmail }}</code>
            <button class="gsc-btn" @click="copyEmail">
              <v-icon :icon="copied ? 'mdi-check' : 'mdi-content-copy'" size="16" class="mr-1" />
              {{ copied ? $t('searchConsole.copied') : $t('searchConsole.copy') }}
            </button>
          </div>
        </div>

        <div v-if="usableSites.length" class="gsc-actions nemo-noselect">
          <button
            class="gsc-btn primary"
            :disabled="!selected || selected === property || gsc.saving"
            @click="save(selected)"
          >
            <v-icon icon="mdi-link-variant" size="16" class="mr-1" />{{ $t('searchConsole.assign') }}
          </button>
          <button v-if="editing" class="gsc-btn" :disabled="gsc.saving" @click="editing = false">
            {{ $t('searchConsole.cancel') }}
          </button>
        </div>
      </template>
    </section>
  </div>
</template>

<style scoped>
.gsc-panel {
  padding: 16px;
  max-width: 1100px;
  margin: 0 auto;
}
.gsc-bar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
  padding-bottom: 12px;
  margin-bottom: 14px;
  border-bottom: 1px solid var(--mint-border);
}
.gsc-card {
  border: 1px solid var(--mint-border);
  border-radius: var(--mint-radius);
  background: var(--mint-panel);
  padding: 16px 18px;
  margin-bottom: 16px;
}
.gsc-card-head {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-bottom: 10px;
}
.gsc-card-title { font-weight: 600; font-size: 0.95rem; }

.gsc-property-name {
  font-size: 1.05rem;
  font-weight: 600;
  word-break: break-all;
}
.gsc-sub {
  font-size: 0.82rem;
  opacity: 0.75;
  margin: 0 0 10px;
  word-break: break-all;
}
.gsc-warn {
  display: flex;
  align-items: center;
  gap: 6px;
  font-size: 0.85rem;
  color: rgb(var(--v-theme-warning));
  margin: 0 0 8px;
}

.gsc-chip {
  padding: 1px 7px;
  border: 1px solid var(--mint-border);
  border-radius: 10px;
  font-size: 0.72rem;
  white-space: nowrap;
  opacity: 0.85;
}
.gsc-chip--match {
  border-color: var(--mint-green);
  color: var(--mint-green);
  opacity: 1;
}

.gsc-site {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
  padding: 8px 10px;
  border: 1px solid var(--mint-border);
  border-radius: var(--mint-radius);
  margin-bottom: 6px;
  cursor: pointer;
  font-size: 0.88rem;
}
.gsc-site:hover { background: var(--mint-panel-hover); }
.gsc-site.active { border-color: var(--mint-green); }
.gsc-site input { accent-color: var(--mint-green); }
.gsc-site-name { flex: 1 1 200px; word-break: break-all; }
.gsc-site--off { cursor: default; opacity: 0.55; }
.gsc-site--off:hover { background: transparent; }

.gsc-loading {
  display: flex;
  align-items: center;
  gap: 12px;
  font-size: 0.88rem;
  padding: 8px 0;
}

.gsc-howto { font-size: 0.86rem; }
.gsc-howto ol { margin: 6px 0 12px 20px; }
.gsc-howto li { padding: 2px 0; }
.gsc-email {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 10px;
}
.gsc-email code {
  padding: 4px 8px;
  border: 1px solid var(--mint-border);
  border-radius: 4px;
  font-size: 0.82rem;
  word-break: break-all;
  user-select: all;
}

.gsc-actions {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  margin-top: 12px;
}
.gsc-btn {
  display: inline-flex;
  align-items: center;
  padding: 4px 10px;
  border: 1px solid var(--mint-border);
  border-radius: var(--mint-radius);
  background: #fff;
  color: var(--mint-text);
  font-size: 0.85rem;
  cursor: pointer;
  white-space: nowrap;
}
.gsc-btn:hover:not(:disabled) { background: var(--mint-panel-hover); }
.gsc-btn:disabled { color: #b6b6b3; cursor: default; }
.gsc-btn.primary { border-color: var(--mint-green); color: var(--mint-green); }
.gsc-btn.primary:hover:not(:disabled) { background: var(--mint-green); color: #fff; }
</style>
