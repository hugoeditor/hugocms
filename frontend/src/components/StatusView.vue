<script setup>
// Systemstatus: Zustand DIESER Installation — Lizenz, hinterlegte Zugänge,
// laufende Cron-Aufgaben und was diese demnächst abarbeiten. Bewusst getrennt
// vom Gesundheitscheck der WEBSEITE (cron-healthcheck.php, SEO-Audit): Der hier
// prüft die Anwendung, jener die veröffentlichten Seiten.
//
// Als Overlay-Ansicht wie ReviewQueueView/AuditView (nicht als v-dialog).
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useStatusStore } from '../stores/status'
import { useAuthStore } from '../stores/auth'
import { useHelpStore } from '../stores/help'
import { errorText } from '../i18n/apiMessage'
import { useConfirm } from '../util/confirm'
import { buildNumber } from '../util/version'
import { modelLabel } from '../util/aiModels'

// Version/Copyright — früher ein eigener Dialog (Klick auf die Marke), jetzt
// hier ganz oben im Systemstatus. URLs sprachunabhängig.
const HUGOCMS_URL = 'https://hugocms.com/'
const COMPANY_URL = 'https://inter-data.de/'

const { t, te, locale } = useI18n()
const store = useStatusStore()
const auth = useAuthStore()
const help = useHelpStore()
const confirm = useConfirm()

// Die Lizenzaktivierung lebt weiterhin im LicenseDialog (App.vue) — von hier
// wird sie nur angestoßen, seit der eigene Werkzeugschienen-Eintrag entfallen ist.
// 'open-project-settings' trägt den Namen der Sektion, zu der der Dialog
// scrollen soll (hier 'cron') — Pausieren gehört in die Projekteinstellungen.
const emit = defineEmits(['activate-license', 'open-project-settings'])

// Feste Reihenfolge der Zugänge; `verifiable: false` bedeutet, dass sich der
// Zugang nicht folgenlos prüfen lässt (PageSpeed: jeder Test kostet Kontingent).
//
// `pro` markiert Zugänge, die ausschließlich Pro-Funktionen bedienen (der
// Server verlangt dort requirePro): Live-Analyse und Spracheingabe, PageSpeed,
// und der SMTP-Versand, den nur der Gesundheitscheck nutzt. Der KI-Schlüssel
// bleibt unmarkiert — der Assistent selbst läuft auch ohne Lizenz.
const KEY_ROWS = [
  { id: 'ai', icon: 'mdi-creation', pro: false },
  { id: 'service', icon: 'mdi-chart-line', pro: true },
  { id: 'pagespeed', icon: 'mdi-speedometer', pro: true },
  { id: 'gsc', icon: 'mdi-google', pro: true },
  { id: 'mail', icon: 'mdi-email-outline', pro: true },
]

// Cron-Aufgaben, die eine gültige Pro-Lizenz voraussetzen. Der Bau der Webseite
// läuft bewusst auch ohne — sonst stünde eine Community-Installation ohne
// Veröffentlichungsweg da.
const PRO_JOBS = ['improve', 'healthcheck']

const keys = computed(() => store.data?.keys ?? {})
const license = computed(() => store.data?.license ?? null)
// Webseitenprojekt: { hugoBin, baseDir, configFile, sections } — null für Redakteure.
const project = computed(() => store.data?.project ?? null)

// Version des Hugo-Binärprogramms neben der Buildnummer. Ohne hinterlegtes
// Binärprogramm entfällt die Angabe ganz; ist es hinterlegt, lässt sich aber
// nicht aufrufen (Datei fehlt, `exec` gesperrt), steht dort der Hinweis, dass
// die Version unbekannt ist — das ist selbst eine nützliche Auskunft.
const hugoVersionText = computed(() => {
  const h = store.data?.hugo
  if (!h?.configured) return null
  if (!h.version) return t('version.hugoUnknown')
  return h.extended ? `${h.version} (extended)` : h.version
})

const CRON_ICON = {
  build: 'mdi-hammer',
  improve: 'mdi-creation',
  healthcheck: 'mdi-stethoscope',
}

function formatDate(iso) {
  if (!iso) return ''
  const d = new Date(iso)
  return Number.isNaN(d.getTime()) ? iso : d.toLocaleString(locale.value)
}

// Abstand zu jetzt in Worten („vor 2 Stunden“). Nutzt die Formatierung des
// Browsers, damit die Ausgabe zur eingestellten Sprache passt.
function relativeTime(iso) {
  if (!iso) return ''
  const ms = new Date(iso).getTime()
  if (Number.isNaN(ms)) return ''
  const diff = Math.round((ms - Date.now()) / 1000)
  const rtf = new Intl.RelativeTimeFormat(locale.value, { numeric: 'auto' })
  const units = [
    ['day', 86400],
    ['hour', 3600],
    ['minute', 60],
  ]
  for (const [unit, secs] of units) {
    if (Math.abs(diff) >= secs) return rtf.format(Math.round(diff / secs), unit)
  }
  return rtf.format(diff, 'second')
}

// Geschätzter Takt in Worten. Die häufigen Fälle (stündlich, täglich) bekommen
// eine eigene Formulierung, alles andere wird als „alle N …“ ausgegeben.
function intervalText(seconds) {
  if (!seconds) return ''
  if (Math.abs(seconds - 3600) < 300) return t('status.cron.hourly')
  if (Math.abs(seconds - 86400) < 3600) return t('status.cron.daily')
  if (Math.abs(seconds - 604800) < 43200) return t('status.cron.weekly')
  if (seconds < 5400) return t('status.cron.everyMinutes', [Math.round(seconds / 60)])
  if (seconds < 172800) return t('status.cron.everyHours', [Math.round(seconds / 3600)])
  return t('status.cron.everyDays', [Math.round(seconds / 86400)])
}

// Ampel einer Cron-Aufgabe. Pausiert steht vor allem anderen (dann ist ein
// ausgesetzter Lauf kein Fehler, sondern gewollt); sonst: nie gelaufen (grau),
// überfällig oder zuletzt gescheitert (rot/orange), sonst in Ordnung.
function cronState(c) {
  if (c.paused) return { color: 'grey', icon: 'mdi-pause-circle-outline', label: t('status.cron.paused') }
  if (!c.seen) return { color: 'grey', icon: 'mdi-minus-circle-outline', label: t('status.cron.never') }
  if (!c.success) return { color: 'error', icon: 'mdi-alert-circle-outline', label: t('status.cron.failed') }
  if (c.overdue) return { color: 'warning', icon: 'mdi-clock-alert-outline', label: t('status.cron.overdue') }
  return { color: 'success', icon: 'mdi-check-circle-outline', label: t('status.cron.ok') }
}

// Prüfergebnis eines Zugangs (nach „Zugänge prüfen“). Ohne Lauf: null.
function checkState(id) {
  const c = store.checks?.[id]
  if (!c) return null
  if (c.status === 'ok') return { color: 'success', icon: 'mdi-check-circle-outline', text: t('status.keys.verified') }
  if (c.status === 'skipped') return null
  return {
    color: 'error',
    icon: 'mdi-alert-circle-outline',
    text: c.key ? t(`error.${c.key}`, [c.message]) : c.message || t('status.keys.failed'),
  }
}

// Kontingent des seo-success-Dienstes, sobald eine Prüfung gelaufen ist.
// quotaLimit === null heißt beim Dienst „unbegrenzt“ — dann gibt es keinen
// Balken, nur den Hinweis.
const serviceQuota = computed(() => {
  const info = store.checks?.service?.info
  if (!info || store.checks.service.status !== 'ok') return null
  const limit = info.quotaLimit
  const used = info.quotaUsed
  return {
    unlimited: limit === null || limit === undefined,
    limit,
    used: used ?? null,
    remaining: info.quotaRemaining ?? null,
    exceeded: !!info.quotaExceeded,
    // Anteil in Prozent für den Balken; bei unbegrenzt bedeutungslos.
    percent: limit ? Math.min(100, Math.round(((used ?? 0) / limit) * 100)) : 0,
    name: info.name || '',
  }
})

// Vom Dienst je Schlüssel freigeschaltete Funktionen (transcribe, crux …),
// sobald eine Prüfung gelaufen ist. Nur die aktiven Namen, sonst leeres Array.
const serviceFeatures = computed(() => {
  const info = store.checks?.service?.info
  if (!info || store.checks.service.status !== 'ok') return null
  const feats = info.features
  if (!feats || typeof feats !== 'object') return null
  return Object.keys(feats).filter((k) => feats[k])
})

// Anzeigename einer Dienst-Funktion; unbekannte Namen roh durchreichen, damit
// eine neu hinzukommende Funktion auch ohne Übersetzung sichtbar bleibt.
function featureLabel(key) {
  const k = 'status.features.' + key
  return te(k) ? t(k) : key
}

// Ab 90 % rot, ab 75 % orange — der Balken soll vor dem Anschlag warnen.
const quotaColor = computed(() => {
  const q = serviceQuota.value
  if (!q || q.unlimited) return 'success'
  if (q.exceeded || q.percent >= 90) return 'error'
  return q.percent >= 75 ? 'warning' : 'success'
})

// --- Shop-Anbindung (OpensourceERP) -----------------------------------------
// HugoCMS wird von OpensourceERP nur aufgerufen; der Server vermerkt jeden
// gültigen Aufruf. Die Karte erscheint, sobald ein Schlüssel hinterlegt ist
// oder schon einmal etwas ankam.
const SHOP_TASK_ICON = {
  sync: 'mdi-file-sync-outline',
  // Nur noch für einen alten Eintrag „Zuletzt“: Vorschaubilder erzeugt
  // HugoCMS seit 2026-11-18 nicht mehr, sie kommen fertig aus OpensourceERP
  thumbnails: 'mdi-image-multiple-outline',
  build: 'mdi-hammer',
}

const shop = computed(() => store.shop)
const shopVisible = computed(() => !!(shop.value && (shop.value.configured || shop.value.contact || shop.value.last)))
// Ausgeschaltet weist HugoCMS jeden Aufruf ab — dann zählt ein früherer Kontakt nicht.
const shopConnected = computed(() => shop.value?.enabled !== false && !!shop.value?.contact && !!shop.value?.configured)

// Fortschritt der laufenden Aufgabe; der Bau meldet keinen Zwischenstand.
function shopProgressText(r) {
  const d = r.detail ?? {}
  if (r.task === 'sync' && d.needed != null) return t('status.shop.syncProgress', [d.stored ?? 0, d.needed, d.total ?? d.needed])
  return ''
}

// Ergebnis der letzten Aufgabe in einer Zeile.
function shopResultText(l) {
  const d = l.detail ?? {}
  if (l.task === 'sync' && l.success) return t('status.shop.syncResult', [d.written ?? 0, d.deleted ?? 0, d.unchanged ?? 0])
  if (l.task === 'build' && d.paused) return t('status.shop.buildPaused')
  if (l.task === 'build' && d.seconds != null) return t('status.shop.buildResult', [d.seconds])
  return ''
}

// Läuft eine Aufgabe, wird die Ansicht alle 10 Sekunden neu geladen, bis sie
// endet — der Server meldet sich nicht von selbst.
let shopPoll = null
watch(
  () => store.open && !!shop.value?.running,
  (active) => {
    clearInterval(shopPoll)
    shopPoll = active ? setInterval(() => store.loading || store.fetch(), 10000) : null
  },
)
onBeforeUnmount(() => clearInterval(shopPoll))

// --- Protokoll --------------------------------------------------------------
// Erst auf Wunsch geladen: Es ist der umfangreichste Teil und für den
// Überblick über Lizenz, Zugänge und Cron nicht nötig.
const logOpen = ref(false)
// Nur Warnungen und Fehler zeigen — im Normalbetrieb die interessante Teilmenge.
const logProblemsOnly = ref(false)

function toggleLog() {
  logOpen.value = !logOpen.value
  if (logOpen.value && !store.log) store.fetchLog()
}

// Auswahlfeld über die vorhandenen Logstände: die aktuelle Datei (Index 0)
// und die rotierten Stände. Jeder Eintrag trägt Größe und — bei rotierten
// Ständen — den Zeitpunkt der Rotation, damit sich der richtige finden lässt.
const archiveItems = computed(() =>
  (store.log?.archives ?? []).map((a) => {
    const label = a.index === 0 ? t('status.log.current') : t('status.log.archive', [a.index])
    const meta = [formatBytes(a.size)]
    if (a.index !== 0 && a.mtime) meta.push(formatDate(a.mtime * 1000))
    return { value: a.index, title: `${label} · ${meta.join(' · ')}` }
  }),
)

function selectArchive(index) {
  if (index !== store.logIndex) store.fetchLog(null, index)
}

// Sofortige Rotation — der laufende Stand wandert ins Archiv, der älteste
// fällt weg. Klein, aber unumkehrbar, daher mit kurzer Rückfrage.
async function rotateLog() {
  const ok = await confirm({
    title: t('status.log.rotateConfirmTitle'),
    message: t('status.log.rotateConfirmMessage'),
    confirmText: t('status.log.rotateAction'),
    cancelText: t('common.cancel'),
  })
  if (ok) await store.rotateLog()
}

// Neueste zuerst: In einer Statusansicht interessiert das zuletzt Passierte.
const logLines = computed(() => {
  const lines = store.log?.lines ?? []
  const filtered = logProblemsOnly.value
    ? lines.filter((l) => l.level === 'error' || l.level === 'warning')
    : lines
  return [...filtered].reverse()
})

const LOG_LEVEL_COLOR = {
  error: 'text-error',
  warning: 'text-warning',
  info: 'text-medium-emphasis',
  debug: 'text-disabled',
}

// Dateigröße lesbar machen (die Rotation greift standardmäßig bei 1 MiB).
function formatBytes(n) {
  if (!n) return '0 B'
  if (n < 1024) return `${n} B`
  if (n < 1024 * 1024) return `${(n / 1024).toFixed(1)} KiB`
  return `${(n / 1024 / 1024).toFixed(1)} MiB`
}

function scoreColor(score) {
  if (score == null) return 'grey'
  if (score >= 70) return 'success'
  if (score >= 40) return 'warning'
  return 'error'
}

// --- Software-Update (nur Administratoren) ---------------------------------
// Der Server nennt die Voraussetzungen (`store.update`), die Prüfung nach
// außen und der Lauf selbst laufen nur auf Knopfdruck. Was der Lauf ausgibt,
// steht danach wörtlich in einem Feld — bei einem Fehlschlag ist genau das die
// Auskunft, die ein Administrator braucht.
const updateCaps = computed(() => store.update)
const updateCheck = computed(() => store.updateCheck)
const updateResult = computed(() => store.updateResult)

// Gründe, warum das Update hier nicht (vollständig) geht — als Schlüssel vom
// Server, hier übersetzt.
const updateReasons = computed(() =>
  (updateCaps.value?.reasons ?? []).map((r) => (te(`status.update.reason.${r}`) ? t(`status.update.reason.${r}`) : r)),
)

// Ergebniszeile der Prüfung für das Release-Repo.
const releaseState = computed(() => {
  const r = updateCheck.value?.release
  if (!r) return null
  if (r.error) {
    const key = `status.update.releaseError.${r.error}`
    return { color: 'warning', icon: 'mdi-alert-circle-outline', text: te(key) ? t(key) : t('status.update.releaseErrorText', [r.error]) }
  }
  if (r.behind > 0) return { color: 'primary', icon: 'mdi-arrow-down-circle-outline', text: t('status.update.releaseBehind', [r.behind, r.remote]) }
  return { color: 'success', icon: 'mdi-check-circle-outline', text: t('status.update.releaseCurrent') }
})

// Ergebniszeile der Prüfung für das Hugo-Programm.
const hugoState = computed(() => {
  const h = updateCheck.value?.hugo
  if (!h) return null
  if (h.error) {
    const key = `status.update.hugoError.${h.error}`
    return { color: 'warning', icon: 'mdi-alert-circle-outline', text: te(key) ? t(key) : t('status.update.hugoErrorText', [h.error]) }
  }
  if (!h.installed) return { color: 'primary', icon: 'mdi-arrow-down-circle-outline', text: t('status.update.hugoMissing', [h.newest]) }
  if (h.updateAvailable) return { color: 'primary', icon: 'mdi-arrow-down-circle-outline', text: t('status.update.hugoAvailable', [h.installed, h.newest]) }
  return { color: 'success', icon: 'mdi-check-circle-outline', text: t('status.update.hugoCurrent', [h.installed]) }
})

// Nach einem Code-Austausch: Seite neu laden, damit Client und Server
// denselben Stand nutzen. Der Status wird bis dahin nicht mehr abgefragt.
function reloadPage() {
  window.location.reload()
}

// Der Lauf greift in die Installation ein (Pull, Kopieren, Austausch des
// Hugo-Programms) — deshalb mit Rückfrage, die den Umfang nennt.
async function runUpdate(scope) {
  const ok = await confirm({
    title: t('status.update.confirmTitle'),
    message: t(`status.update.confirm.${scope}`),
    confirmText: t('status.update.confirmAction'),
    cancelText: t('common.cancel'),
  })
  if (ok) await store.runUpdate(scope)
}
</script>

<template>
  <div v-if="store.open" class="st-overlay">
    <header class="st-head nemo-noselect">
      <button class="st-back" :title="$t('common.close')" @click="store.close()">
        <v-icon icon="mdi-arrow-left" size="20" />
      </button>
      <v-icon icon="mdi-heart-pulse" size="18" class="st-head-icon" />
      <span class="st-head-title text-truncate">{{ $t('status.title') }}</span>
      <v-spacer />
      <v-btn
        size="small"
        variant="text"
        prepend-icon="mdi-refresh"
        :loading="store.loading"
        @click="store.fetch()"
      >
        {{ $t('common.refresh') }}
      </v-btn>
    </header>

    <div class="st-content nemo-scroll">
      <div class="st-inner">
        <!-- Version und Copyright — früher der eigene Versionsdialog (Klick auf
             die Marke), jetzt hier ganz oben. Steht unabhängig von den Statusdaten
             und bleibt auch während des Ladens sichtbar. -->
        <div class="st-about">
          <v-icon icon="mdi-folder-multiple-outline" color="primary" size="22" />
          <div class="st-about-text">
            <div class="st-about-line">
              <span class="st-about-name">{{ $t('app.title') }}</span>
              <span class="st-about-build">{{ $t('version.build') }} {{ buildNumber }}</span>
              <span v-if="hugoVersionText" class="st-about-build">
                {{ $t('version.hugo') }} {{ hugoVersionText }}
              </span>
            </div>
            <div class="st-about-credit">
              <a :href="HUGOCMS_URL" target="_blank" rel="noopener noreferrer">{{ $t('app.title') }}</a>
              {{ $t('version.copyright') }}
              <a :href="COMPANY_URL" target="_blank" rel="noopener noreferrer">{{ $t('version.company') }}</a>
            </div>
          </div>
        </div>

        <v-alert v-if="store.error" type="error" density="comfortable" class="mb-4">
          {{ errorText(t, store.error) }}
        </v-alert>

        <div v-if="store.loading && !store.data" class="d-flex justify-center py-8">
          <v-progress-circular indeterminate color="primary" />
        </div>

        <template v-else-if="store.data">
          <!-- Lizenz — ersetzt den früheren eigenen Eintrag in der Werkzeugschiene -->
          <section class="st-card">
            <h2 class="st-card-title">
              <v-icon :icon="license?.edition === 'pro' ? 'mdi-license' : 'mdi-key-outline'" size="18" />
              {{ $t('status.license.heading') }}
            </h2>
            <div class="st-row">
              <div class="st-row-main">
                <div class="st-row-title">
                  {{ license?.edition === 'pro' ? $t('license.editionPro') : $t('license.editionCommunity') }}
                </div>
                <div class="st-row-sub">
                  <template v-if="license?.edition === 'pro'">
                    {{ $t('status.license.licensedTo', [license.licensee, license.domain]) }}
                  </template>
                  <template v-else-if="license?.configured">
                    {{ $t('status.license.invalidForDomain', [license.domain]) }}
                  </template>
                  <template v-else>{{ $t('status.license.none') }}</template>
                </div>
              </div>
              <v-btn
                v-if="auth.licensable"
                size="small"
                variant="tonal"
                @click="emit('activate-license')"
              >
                {{ license?.edition === 'pro' ? $t('status.license.change') : $t('license.activate') }}
              </v-btn>
            </div>
          </section>

          <!-- Software-Update: Release-Stand und Hugo-Programm aus der
               Oberfläche erneuern (bin/update.sh). Nur Administratoren
               bekommen die Angaben; die Knöpfe hängen an den Voraussetzungen,
               die der Server rein lokal ermittelt. -->
          <section v-if="updateCaps" class="st-card">
            <h2 class="st-card-title">
              <v-icon icon="mdi-update" size="18" />
              {{ $t('status.update.heading') }}
              <v-btn
                icon="mdi-help-circle-outline"
                variant="text"
                size="small"
                density="comfortable"
                :title="$t('status.update.help')"
                @click="help.open('system', 'update', locale)"
              />
              <v-spacer />
              <v-btn
                size="small"
                variant="tonal"
                prepend-icon="mdi-cloud-search-outline"
                :loading="store.updateChecking"
                :disabled="store.updating || store.updateStale || !updateCaps.ready"
                @click="store.checkUpdate()"
              >
                {{ $t('status.update.check') }}
              </v-btn>
            </h2>
            <p class="st-hint">{{ $t('status.update.hint') }}</p>

            <!-- Voraussetzungen fehlen: Gründe nennen statt stumm zu deaktivieren -->
            <v-alert
              v-if="updateReasons.length"
              :type="updateCaps.ready ? 'info' : 'warning'"
              density="compact"
              variant="tonal"
              class="mb-2"
            >
              <div>{{ updateCaps.ready ? $t('status.update.partlyAvailable') : $t('status.update.notAvailable') }}</div>
              <ul class="st-update-reasons">
                <li v-for="r in updateReasons" :key="r">{{ r }}</li>
              </ul>
            </v-alert>

            <!-- Release-Repo -->
            <div class="st-row">
              <v-icon icon="mdi-source-repository" size="18" class="st-row-icon" />
              <div class="st-row-main">
                <div class="st-row-title">{{ $t('status.update.release') }}</div>
                <div class="st-row-sub">
                  <template v-if="updateCheck?.release?.commit">
                    {{ $t('status.update.releaseAt', [updateCheck.release.commit, updateCheck.release.subject, formatDate(updateCheck.release.date)]) }}
                  </template>
                  <template v-else>{{ $t('status.update.releaseUnknown') }}</template>
                </div>
                <div v-if="releaseState" class="st-row-check" :class="`text-${releaseState.color}`">
                  <v-icon :icon="releaseState.icon" size="14" />
                  {{ releaseState.text }}
                </div>
              </div>
            </div>

            <!-- Hugo-Programm -->
            <div class="st-row">
              <v-icon icon="mdi-hammer-wrench" size="18" class="st-row-icon" />
              <div class="st-row-main">
                <div class="st-row-title">{{ $t('status.update.hugo') }}</div>
                <div class="st-row-sub">
                  <template v-if="hugoVersionText">{{ $t('version.hugo') }} {{ hugoVersionText }}</template>
                  <template v-else>{{ $t('status.update.hugoNotConfigured') }}</template>
                </div>
                <div v-if="hugoState" class="st-row-check" :class="`text-${hugoState.color}`">
                  <v-icon :icon="hugoState.icon" size="14" />
                  {{ hugoState.text }}
                </div>
              </div>
            </div>

            <!-- Aktionen: der volle Lauf braucht git, die Hugo-Erneuerung nicht -->
            <div class="st-update-actions">
              <v-btn
                size="small"
                color="primary"
                variant="flat"
                prepend-icon="mdi-download"
                :loading="store.updating"
                :disabled="store.updateChecking || store.updateStale || !updateCaps.gitReady"
                @click="runUpdate('all')"
              >
                {{ $t('status.update.runAll') }}
              </v-btn>
              <v-btn
                size="small"
                variant="tonal"
                prepend-icon="mdi-hammer-wrench"
                :loading="store.updating"
                :disabled="store.updateChecking || store.updateStale || !updateCaps.ready"
                @click="runUpdate('hugo')"
              >
                {{ $t('status.update.runHugo') }}
              </v-btn>
              <span v-if="store.updating" class="st-hint st-update-running">{{ $t('status.update.running') }}</span>
            </div>

            <!-- Ergebnis des letzten Laufs mit der Skriptausgabe -->
            <template v-if="updateResult">
              <div class="st-row-check mt-2" :class="updateResult.success ? 'text-success' : 'text-error'">
                <v-icon :icon="updateResult.success ? 'mdi-check-circle-outline' : 'mdi-alert-circle-outline'" size="14" />
                {{ updateResult.success
                  ? $t('status.update.resultOk', [updateResult.seconds])
                  : $t('status.update.resultFailed', [updateResult.exit, updateResult.seconds]) }}
              </div>
              <!-- Das Backend wurde ausgetauscht: Diese Oberfläche ist alt.
                   Kein weiterer Aufruf mehr — nur noch neu laden. -->
              <v-alert
                v-if="store.updateStale"
                type="info"
                density="compact"
                variant="tonal"
                class="mt-2 mb-2"
              >
                <div class="st-update-stale">
                  <span>{{ $t('status.update.reloadHint') }}</span>
                  <v-btn size="small" color="primary" variant="flat" prepend-icon="mdi-reload" @click="reloadPage">
                    {{ $t('status.update.reload') }}
                  </v-btn>
                </div>
              </v-alert>
              <pre class="st-log st-update-output"><template v-if="updateResult.truncated">{{ $t('status.update.outputTruncated') }}
</template>{{ updateResult.output.join('\n') }}</pre>
            </template>
          </section>

          <!-- Webseitenprojekt: Hugo-Programm, Basisverzeichnis und die Konfigurationsdatei
               dieser Webseite, rein zur Anzeige. Wie das Update nur für
               Administratoren — die Angaben nennen Serverpfade. -->
          <section v-if="project" class="st-card">
            <h2 class="st-card-title">
              <v-icon icon="mdi-folder-cog-outline" size="18" />
              {{ $t('status.project.heading') }}
            </h2>

            <div class="st-row">
              <v-icon icon="mdi-console" size="18" class="st-row-icon" />
              <div class="st-row-main">
                <div class="st-row-title">{{ $t('status.project.hugoBin') }}</div>
                <div class="st-row-sub" :class="{ 'st-path': project.hugoBin }">
                  {{ project.hugoBin || $t('status.project.hugoBinMissing') }}
                </div>
              </div>
            </div>

            <div class="st-row">
              <v-icon icon="mdi-folder-outline" size="18" class="st-row-icon" />
              <div class="st-row-main">
                <div class="st-row-title">{{ $t('status.project.baseDir') }}</div>
                <div class="st-row-sub" :class="{ 'st-path': project.baseDir }">
                  {{ project.baseDir || $t('status.project.baseDirMissing') }}
                </div>
              </div>
            </div>

            <v-expansion-panels v-if="project.configFile" class="st-project-panels" flat>
              <v-expansion-panel>
                <v-expansion-panel-title>
                  <v-icon icon="mdi-file-cog-outline" size="18" class="st-row-icon mr-2" />
                  <div class="st-row-main">
                    <div class="st-row-title">{{ $t('status.project.configFile') }}</div>
                    <div class="st-row-sub st-path">{{ project.configFile }}</div>
                  </div>
                </v-expansion-panel-title>
                <v-expansion-panel-text>
                  <p class="st-hint">{{ $t('status.project.readonlyHint') }}</p>
                  <div v-if="!project.sections.length" class="text-medium-emphasis py-2">
                    {{ $t('status.project.empty') }}
                  </div>
                  <div v-for="s in project.sections" :key="s.name" class="st-ini-section">
                    <div class="st-ini-name">[{{ s.name }}]</div>
                    <div v-for="e in s.entries" :key="e.key" class="st-ini-entry">
                      <span class="st-ini-key">{{ e.key }}</span>
                      <span v-if="e.secret" class="st-ini-secret">{{ $t('status.project.secret') }}</span>
                      <span v-else class="st-ini-value">{{ e.value }}</span>
                    </div>
                  </div>
                </v-expansion-panel-text>
              </v-expansion-panel>
            </v-expansion-panels>
            <div v-else class="st-row">
              <v-icon icon="mdi-file-cog-outline" size="18" class="st-row-icon" />
              <div class="st-row-main">
                <div class="st-row-title">{{ $t('status.project.configFile') }}</div>
                <div class="st-row-sub">{{ $t('status.project.configFileMissing') }}</div>
              </div>
            </div>
          </section>

          <!-- Zugänge: hinterlegt ja/nein, Prüfung gegen die Dienste auf Knopfdruck -->
          <section class="st-card">
            <h2 class="st-card-title">
              <v-icon icon="mdi-key-chain-variant" size="18" />
              {{ $t('status.keys.heading') }}
              <v-spacer />
              <v-btn
                size="small"
                variant="tonal"
                prepend-icon="mdi-lan-connect"
                :loading="store.checking"
                @click="store.check()"
              >
                {{ $t('status.keys.verify') }}
              </v-btn>
            </h2>
            <p class="st-hint">{{ $t('status.keys.hint') }}</p>

            <div v-for="row in KEY_ROWS" :key="row.id" class="st-row">
              <v-icon :icon="row.icon" size="18" class="st-row-icon" />
              <div class="st-row-main">
                <div class="st-row-title">
                  {{ $t(`status.keys.${row.id}`) }}
                  <span
                    v-if="row.pro"
                    class="st-pro"
                    :class="{ 'st-pro--inactive': !auth.isPro }"
                    :title="auth.isPro ? '' : $t('status.proRequired')"
                  >{{ $t('status.pro') }}</span>
                </div>
                <div class="st-row-sub">
                  <template v-if="!keys[row.id]?.configured">{{ $t('status.keys.missing') }}</template>
                  <template v-else-if="row.id === 'ai'">
                    {{ $t('status.keys.models', [modelLabel(keys.ai.model), modelLabel(keys.ai.modelCron)]) }}
                  </template>
                  <template v-else-if="row.id === 'mail'">
                    {{ $t('status.keys.mailTarget', [keys.mail.host, keys.mail.to]) }}
                  </template>
                  <template v-else-if="row.id === 'service'">{{ keys.service.url }}</template>
                  <template v-else-if="row.id === 'gsc'">
                    {{ keys.gsc.property
                      ? $t('status.keys.gscProperty', [keys.gsc.account, keys.gsc.property])
                      : $t('status.keys.gscNoProperty', [keys.gsc.account]) }}
                  </template>
                  <template v-else>{{ $t('status.keys.present') }}</template>
                </div>
                <!-- Ergebnis der Netzprüfung, sobald eine gelaufen ist -->
                <div v-if="checkState(row.id)" class="st-row-check" :class="`text-${checkState(row.id).color}`">
                  <v-icon :icon="checkState(row.id).icon" size="14" />
                  {{ checkState(row.id).text }}
                </div>
                <!-- Search Console: Zahl der Properties, die das Dienstkonto erreicht -->
                <div
                  v-if="row.id === 'gsc' && store.checks?.gsc?.status === 'ok'"
                  class="st-row-check text-medium-emphasis"
                >
                  {{ $t('status.keys.gscProperties', [store.checks.gsc.info?.properties ?? 0]) }}
                </div>
                <!-- Kontingent des Dienstes — erst nach einer Prüfung bekannt,
                     denn nur die Antwort auf /v1/verify trägt die Zahlen. -->
                <div v-if="row.id === 'service' && serviceQuota" class="st-quota">
                  <template v-if="serviceQuota.unlimited">
                    {{ $t('status.keys.quotaUnlimited') }}
                  </template>
                  <template v-else>
                    <div class="st-quota-line">
                      <span>{{ $t('status.keys.quotaUsage', [serviceQuota.used, serviceQuota.limit]) }}</span>
                      <span class="st-quota-rest">
                        {{ $t('status.keys.quotaRemaining', [serviceQuota.remaining]) }}
                      </span>
                    </div>
                    <v-progress-linear
                      :model-value="serviceQuota.percent"
                      :color="quotaColor"
                      height="6"
                      rounded
                    />
                    <div v-if="serviceQuota.exceeded" class="text-error mt-1">
                      {{ $t('status.keys.quotaExceeded') }}
                    </div>
                  </template>
                </div>
                <!-- Vom Dienst je Schlüssel freigeschaltete Funktionen -->
                <div v-if="row.id === 'service' && serviceFeatures" class="st-features">
                  <span class="st-features-label">{{ $t('status.keys.featuresLabel') }}</span>
                  <template v-if="serviceFeatures.length">
                    <span v-for="f in serviceFeatures" :key="f" class="st-feature-chip">{{ featureLabel(f) }}</span>
                  </template>
                  <span v-else class="st-features-none">{{ $t('status.keys.featuresNone') }}</span>
                </div>
                <div v-else-if="keys[row.id]?.configured && keys[row.id]?.verifiable === false" class="st-row-check text-medium-emphasis">
                  <v-icon icon="mdi-information-outline" size="14" />
                  {{ $t('status.keys.notVerifiable') }}
                </div>
              </div>
              <v-icon
                :icon="keys[row.id]?.configured ? 'mdi-check-circle-outline' : 'mdi-minus-circle-outline'"
                :color="keys[row.id]?.configured ? 'success' : 'grey'"
                size="18"
              />
            </div>
          </section>

          <!-- Cron-Aufgaben: was auf diesem Hosting tatsächlich läuft -->
          <section class="st-card">
            <h2 class="st-card-title">
              <v-icon icon="mdi-clock-outline" size="18" />
              {{ $t('status.cron.heading') }}
              <v-spacer />
              <!-- Hilfe zur Crontab-Einrichtung (wie die README). Öffnet die
                   Wissensdatenbank als Überlagerung; Schließen kehrt hierher
                   zurück. -->
              <v-btn
                icon="mdi-help-circle-outline"
                variant="text"
                size="small"
                density="comfortable"
                :title="$t('status.cron.help')"
                @click="help.open('system', 'cron', locale)"
              />
            </h2>
            <p class="st-hint">{{ $t('status.cron.hint') }}</p>

            <div v-if="!store.cron.length" class="text-medium-emphasis py-2">
              {{ $t('status.cron.noProject') }}
            </div>
            <div v-for="c in store.cron" :key="c.job" class="st-row">
              <v-icon :icon="CRON_ICON[c.job]" size="18" class="st-row-icon" />
              <div class="st-row-main">
                <div class="st-row-title">
                  {{ $t(`status.cron.job.${c.job}`) }}
                  <span
                    v-if="PRO_JOBS.includes(c.job)"
                    class="st-pro"
                    :class="{ 'st-pro--inactive': !auth.isPro }"
                    :title="auth.isPro ? '' : $t('status.proRequired')"
                  >{{ $t('status.pro') }}</span>
                  <v-chip
                    v-if="c.seen && c.intervalSeconds"
                    size="x-small"
                    variant="tonal"
                    label
                    class="ml-2"
                  >
                    {{ intervalText(c.intervalSeconds) }}
                  </v-chip>
                </div>
                <div class="st-row-sub">
                  <template v-if="!c.seen">{{ $t('status.cron.neverHint') }}</template>
                  <template v-else>
                    {{ $t('status.cron.lastRun', [relativeTime(c.lastRun), formatDate(c.lastRun)]) }}
                    <template v-if="c.summary"> · {{ c.summary }}</template>
                  </template>
                </div>
                <div v-if="c.paused" class="st-row-check text-medium-emphasis">
                  <v-icon icon="mdi-pause-circle-outline" size="14" />
                  {{ $t('status.cron.pausedNote') }}
                </div>
                <div v-else-if="c.error" class="st-row-check text-error">
                  <v-icon icon="mdi-alert-circle-outline" size="14" />
                  {{ c.error }}
                </div>
                <div v-else-if="c.seen && !c.success && c.lastSuccessAt" class="st-row-check text-medium-emphasis">
                  {{ $t('status.cron.lastSuccess', [formatDate(c.lastSuccessAt)]) }}
                </div>
                <!-- Überfällig als Textzeile — nicht nur im Tooltip der Ampel,
                     damit die Warnung auch auf dem Smartphone (ohne Hover)
                     sichtbar ist. Nur wenn der letzte Lauf erfolgreich war;
                     ein Fehlschlag wird oben bereits gemeldet. -->
                <div v-else-if="c.overdue" class="st-row-check text-warning">
                  <v-icon icon="mdi-clock-alert-outline" size="14" />
                  {{ $t('status.cron.overdue') }}
                </div>
              </div>
              <!-- Pausenzustand — immer sichtbar, ob pausiert oder nicht.
                   Geändert wird er nicht hier, sondern in den Projekteinstellungen
                   (siehe Knopf unter der Aufgabenliste). -->
              <v-chip
                :color="c.paused ? 'warning' : undefined"
                size="x-small"
                variant="tonal"
                label
                class="mr-2"
              >
                {{ c.paused ? $t('status.cron.paused') : $t('status.cron.active') }}
              </v-chip>
              <v-tooltip :text="cronState(c).label" location="left">
                <template #activator="{ props }">
                  <v-icon v-bind="props" :icon="cronState(c).icon" :color="cronState(c).color" size="18" />
                </template>
              </v-tooltip>
            </div>

            <!-- Pausieren gehört zu den Projekteinstellungen; von hier führt nur
                 ein Weg dorthin, statt die Einstellung an zwei Stellen zu pflegen. -->
            <div v-if="store.cron.length" class="st-cron-manage">
              <span class="st-hint">{{ $t('status.cron.pauseHint') }}</span>
              <v-btn
                size="small"
                variant="tonal"
                prepend-icon="mdi-folder-cog-outline"
                @click="emit('open-project-settings', 'cron')"
              >
                {{ $t('status.cron.manage') }}
              </v-btn>
            </div>
          </section>

          <!-- OpensourceERP-Anbindung (Kundenportal und Shop): Verbindung, Umfang,
               letzter Kontakt, laufende und letzte Aufgabe -->
          <section v-if="shopVisible" class="st-card">
            <h2 class="st-card-title">
              <v-icon icon="mdi-web-sync" size="18" />
              {{ $t('status.shop.heading') }}
            </h2>
            <p class="st-hint">{{ $t('status.shop.hint') }}</p>

            <div class="st-row">
              <v-icon icon="mdi-lan-connect" size="18" class="st-row-icon" />
              <div class="st-row-main">
                <div class="st-row-title">{{ $t('status.shop.connection') }}</div>
                <div class="st-row-sub">
                  <template v-if="shop.contact">
                    {{ $t('status.shop.lastContact', [relativeTime(shop.contact.at), formatDate(shop.contact.at)]) }}
                  </template>
                  <template v-else>{{ $t('status.shop.noContact') }}</template>
                </div>
                <div v-if="shop.enabled === false" class="st-row-check text-warning">
                  <v-icon icon="mdi-power-plug-off-outline" size="14" />
                  {{ $t('status.shop.disabled') }}
                </div>
                <div v-else-if="!shop.configured" class="st-row-check text-warning">
                  <v-icon icon="mdi-key-remove" size="14" />
                  {{ $t('status.shop.noKey') }}
                </div>
              </div>
              <v-icon
                :icon="shopConnected ? 'mdi-check-circle-outline' : 'mdi-minus-circle-outline'"
                :color="shopConnected ? 'success' : 'grey'"
                size="18"
              />
            </div>

            <!-- Umfang: Kundenportal allein oder mit Online-Shop; signierte PHP-Einstiege -->
            <div v-if="shop.enabled !== false" class="st-row">
              <v-icon :icon="shop.onlineShop ? 'mdi-storefront-outline' : 'mdi-account-circle-outline'" size="18" class="st-row-icon" />
              <div class="st-row-main">
                <div class="st-row-title">{{ $t('status.shop.scope') }}</div>
                <div class="st-row-sub">
                  {{ $t(shop.onlineShop ? 'status.shop.scopeShop' : 'status.shop.scopePortal') }}
                </div>
                <div v-if="shop.signedPhp === false" class="st-row-check text-warning">
                  <v-icon icon="mdi-shield-key-outline" size="14" />
                  {{ $t('status.shop.noSigning') }}
                </div>
              </div>
              <v-icon
                :icon="shop.signedPhp === false ? 'mdi-alert-circle-outline' : 'mdi-check-circle-outline'"
                :color="shop.signedPhp === false ? 'warning' : 'success'"
                size="18"
              />
            </div>

            <div v-if="shop.running" class="st-row">
              <v-icon :icon="SHOP_TASK_ICON[shop.running.task]" size="18" class="st-row-icon" />
              <div class="st-row-main">
                <div class="st-row-title">
                  {{ $t('status.shop.running', [$t(`status.shop.task.${shop.running.task}`)]) }}
                </div>
                <div class="st-row-sub">
                  {{ $t('status.shop.runningSince', [relativeTime(shop.running.startedAt)]) }}
                  <template v-if="shopProgressText(shop.running)"> · {{ shopProgressText(shop.running) }}</template>
                </div>
              </div>
              <v-progress-circular indeterminate color="primary" size="18" width="2" />
            </div>

            <div class="st-row">
              <v-icon :icon="SHOP_TASK_ICON[shop.last?.task] ?? 'mdi-history'" size="18" class="st-row-icon" />
              <div class="st-row-main">
                <template v-if="shop.last">
                  <div class="st-row-title">
                    {{ $t('status.shop.last', [$t(`status.shop.task.${shop.last.task}`)]) }}
                  </div>
                  <div class="st-row-sub">
                    {{ relativeTime(shop.last.finishedAt) }} ({{ formatDate(shop.last.finishedAt) }})
                    <template v-if="shopResultText(shop.last)"> · {{ shopResultText(shop.last) }}</template>
                  </div>
                  <div v-if="shop.last.error" class="st-row-check text-error">
                    <v-icon icon="mdi-alert-circle-outline" size="14" />
                    {{ errorText(t, shop.last.error) }}
                  </div>
                </template>
                <div v-else class="st-row-sub">{{ $t('status.shop.noTask') }}</div>
              </div>
              <v-icon
                v-if="shop.last"
                :icon="shop.last.success ? 'mdi-check-circle-outline' : 'mdi-alert-circle-outline'"
                :color="shop.last.success ? 'success' : 'error'"
                size="18"
              />
            </div>
          </section>

          <!-- Warteschlange der Cron-Aufgaben -->
          <section class="st-card">
            <h2 class="st-card-title">
              <v-icon icon="mdi-format-list-checks" size="18" />
              {{ $t('status.tasks.heading') }}
            </h2>

            <!-- Terminierte Freigaben: der nächste Build tauscht sie ein -->
            <h3 class="st-sub-title">
              {{ $t('status.tasks.scheduled') }}
              <v-chip size="x-small" variant="tonal" label class="ml-2">{{ store.scheduled.length }}</v-chip>
            </h3>
            <p class="st-hint">{{ $t('status.tasks.scheduledHint') }}</p>
            <div v-if="!store.scheduled.length" class="text-medium-emphasis py-2">
              {{ $t('status.tasks.noneScheduled') }}
            </div>
            <div v-for="s in store.scheduled" :key="s.key" class="st-row">
              <v-icon icon="mdi-calendar-clock" size="18" class="st-row-icon" />
              <div class="st-row-main">
                <div class="st-row-title">{{ s.rel }}</div>
                <div class="st-row-sub">
                  {{ formatDate(s.publishAt) }} · {{ relativeTime(s.publishAt) }}
                </div>
              </div>
              <v-chip v-if="s.due" size="x-small" color="warning" variant="tonal" label>
                {{ $t('status.tasks.dueNow') }}
              </v-chip>
            </div>

            <!-- Arbeitsvorrat des KI-Verbesserers, in Bearbeitungsreihenfolge -->
            <h3 class="st-sub-title mt-4">
              {{ $t('status.tasks.improve') }}
              <span
                class="st-pro"
                :class="{ 'st-pro--inactive': !auth.isPro }"
                :title="auth.isPro ? '' : $t('status.proRequired')"
              >{{ $t('status.pro') }}</span>
              <v-chip size="x-small" variant="tonal" label class="ml-2">{{ store.improve.length }}</v-chip>
            </h3>
            <p class="st-hint">{{ $t('status.tasks.improveHint') }}</p>
            <div v-if="!store.improve.length" class="text-medium-emphasis py-2">
              {{ $t('status.tasks.noneImprove') }}
            </div>
            <div v-for="(i, n) in store.improve" :key="`${i.mount}/${i.rel}`" class="st-row">
              <span class="st-rank">{{ n + 1 }}</span>
              <div class="st-row-main">
                <div class="st-row-title">{{ i.rel }}</div>
                <div class="st-row-sub">{{ $t('status.tasks.checkedAt', [formatDate(i.checkedAt)]) }}</div>
              </div>
              <v-chip :color="scoreColor(i.score)" size="x-small" variant="tonal" label>{{ i.score }}</v-chip>
            </div>
          </section>

          <!-- Protokoll: die letzten Zeilen der Logdatei. Eingeklappt, bis
               jemand sie sehen will — geladen wird erst dann. -->
          <section class="st-card">
            <h2 class="st-card-title">
              <v-icon icon="mdi-text-box-outline" size="18" />
              {{ $t('status.log.heading') }}
              <v-spacer />
              <v-btn
                size="small"
                variant="tonal"
                :prepend-icon="logOpen ? 'mdi-chevron-up' : 'mdi-chevron-down'"
                @click="toggleLog"
              >
                {{ logOpen ? $t('status.log.hide') : $t('status.log.show') }}
              </v-btn>
            </h2>

            <template v-if="logOpen">
              <div class="st-log-bar">
                <v-checkbox-btn
                  v-model="logProblemsOnly"
                  :label="$t('status.log.problemsOnly')"
                  density="compact"
                  hide-details
                  class="st-log-check"
                />
                <v-spacer />
                <!-- Auswahl des Stands: erst sinnvoll, sobald es neben der
                     aktuellen Datei auch rotierte Stände gibt. Rechts vor den
                     Aktionsknöpfen. -->
                <v-select
                  v-if="archiveItems.length > 1"
                  :model-value="store.logIndex"
                  :items="archiveItems"
                  :label="$t('status.log.fileLabel')"
                  density="compact"
                  variant="outlined"
                  hide-details
                  class="st-log-select"
                  :menu-props="{ class: 'st-log-menu' }"
                  @update:model-value="selectArchive"
                />
                <v-btn
                  size="small"
                  variant="text"
                  prepend-icon="mdi-file-rotate-left-outline"
                  :loading="store.logRotating"
                  @click="rotateLog"
                >
                  {{ $t('status.log.rotate') }}
                </v-btn>
                <v-btn
                  size="small"
                  variant="text"
                  prepend-icon="mdi-refresh"
                  :loading="store.logLoading"
                  @click="store.fetchLog()"
                >
                  {{ $t('common.refresh') }}
                </v-btn>
              </div>

              <div v-if="store.logLoading && !store.log" class="d-flex justify-center py-6">
                <v-progress-circular indeterminate color="primary" size="28" />
              </div>

              <template v-else-if="store.log">
                <p class="st-hint">
                  <template v-if="store.log.exists">
                    {{ store.log.file }} · {{ formatBytes(store.log.size) }}
                    <template v-if="store.log.truncated"> · {{ $t('status.log.truncated', [store.logLines]) }}</template>
                  </template>
                  <template v-else>{{ $t('status.log.noFile') }}</template>
                </p>

                <div v-if="store.log.exists && !logLines.length" class="text-medium-emphasis py-2">
                  {{ logProblemsOnly ? $t('status.log.noProblems') : $t('status.log.empty') }}
                </div>
                <div v-else-if="logLines.length" class="st-log">
                  <div v-for="(l, n) in logLines" :key="n" class="st-log-line">
                    <span v-if="l.time" class="st-log-time">{{ l.time }}</span>
                    <span v-if="l.level" class="st-log-level" :class="LOG_LEVEL_COLOR[l.level]">
                      {{ l.level.toUpperCase() }}
                    </span>
                    <span class="st-log-text">{{ l.text }}</span>
                  </div>
                </div>

                <!-- Nur anbieten, solange der Server nicht schon alles geliefert
                     hat (er deckelt bei 2000 Zeilen). -->
                <div v-if="store.log.truncated && store.logLines < 2000" class="mt-2">
                  <v-btn
                    size="small"
                    variant="text"
                    :loading="store.logLoading"
                    @click="store.fetchLog(Math.min(2000, store.logLines * 5))"
                  >
                    {{ $t('status.log.more') }}
                  </v-btn>
                </div>
              </template>
            </template>
          </section>
        </template>
      </div>
    </div>
  </div>
</template>

<style scoped>
/* Overlay über dem Arbeitsbereich — z-index wie die Freigabe-Warteschlange. */
.st-overlay {
  position: absolute;
  inset: 0;
  z-index: 12;
  display: flex;
  flex-direction: column;
  background: var(--mint-content);
}

.st-head {
  display: flex;
  align-items: center;
  gap: 8px;
  height: 46px;
  padding: 0 10px;
  background: var(--mint-panel);
  border-bottom: 1px solid var(--mint-border);
  color: var(--mint-text);
}
.st-back {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  border: 1px solid var(--mint-border);
  border-radius: var(--mint-radius);
  background: #fff;
  padding: 3px 6px;
  color: var(--mint-text);
  cursor: pointer;
}
.st-back:hover { background: var(--mint-panel-hover); }
.st-head-icon { color: var(--mint-green); }
.st-head-title { font-weight: 600; font-size: 0.95rem; min-width: 0; }

.st-content { flex: 1 1 auto; overflow: auto; }
/* Volle Breite wie die übrigen Overlay-Ansichten (Freigabe, SEO-Audit) — keine
   zentrierte Spalte, die links und rechts breite Ränder stehen ließe. */
.st-inner { max-width: none; margin: 0; padding: 12px 12px 24px; }

/* Version/Copyright ganz oben (ersetzt den früheren Versionsdialog). */
.st-about {
  display: flex;
  align-items: center;
  gap: 12px;
  margin-bottom: 16px;
  padding-bottom: 14px;
  border-bottom: 1px solid var(--mint-border);
}
.st-about-text { min-width: 0; }
.st-about-line {
  display: flex;
  align-items: baseline;
  flex-wrap: wrap;
  gap: 4px 10px;
}
.st-about-name { font-weight: 600; font-size: 0.95rem; }
.st-about-build { font-size: 0.8rem; color: var(--mint-text-muted); }
.st-about-credit {
  font-size: 0.78rem;
  color: var(--mint-text-muted);
  margin-top: 2px;
}
.st-about-credit a { color: var(--mint-green); text-decoration: none; }
.st-about-credit a:hover { text-decoration: underline; }

/* Weg zu den Projekteinstellungen unter der Cron-Liste: Hinweis links, Knopf
   rechts. */
.st-cron-manage {
  display: flex;
  align-items: center;
  gap: 12px;
  margin-top: 10px;
  padding-top: 10px;
  border-top: 1px solid var(--mint-border);
}
.st-cron-manage .st-hint { flex: 1 1 auto; margin: 0; }

.st-card {
  border: 1px solid var(--mint-border);
  border-radius: var(--mint-radius);
  background: var(--mint-panel);
  padding: 14px 16px;
  margin-bottom: 16px;
}
.st-card-title {
  display: flex;
  align-items: center;
  gap: 8px;
  font-size: 0.95rem;
  font-weight: 600;
  margin-bottom: 4px;
}
.st-sub-title {
  display: flex;
  align-items: center;
  font-size: 0.85rem;
  font-weight: 600;
  margin-top: 8px;
}
.st-hint {
  font-size: 0.78rem;
  opacity: 0.7;
  margin: 2px 0 8px;
}

.st-row {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 8px 0;
  border-top: 1px solid var(--mint-border);
}
.st-row:first-of-type { border-top: none; }
.st-row-icon { flex: 0 0 auto; opacity: 0.75; }
.st-row-main { flex: 1 1 auto; min-width: 0; }
.st-row-title {
  display: flex;
  align-items: center;
  font-size: 0.88rem;
  font-weight: 500;
  overflow-wrap: anywhere;
}
.st-row-sub {
  font-size: 0.78rem;
  opacity: 0.7;
  overflow-wrap: anywhere;
}
.st-row-check {
  display: flex;
  align-items: center;
  gap: 4px;
  font-size: 0.78rem;
  margin-top: 2px;
  overflow-wrap: anywhere;
}

/* Protokollansicht: fester Zeichensatz, eigener Scrollbereich, damit die
   Statusansicht darüber nicht endlos wächst. */
.st-log-bar {
  display: flex;
  align-items: center;
  gap: 12px;
  margin-bottom: 4px;
  flex-wrap: wrap;
}
/* Auswahl des Logstands: schmal halten, damit sie die Leiste nicht sprengt. */
.st-log-select {
  flex: 0 0 auto;
  width: 170px;
}
/* Schrift im Feld verkleinern: das schwebende Label (.v-label) und der
   angezeigte gewählte Eintrag (.v-select__selection-text). Beide rendert
   Vuetify in der Kindkomponente — daher :deep(). Die Einträge im aufgeklappten
   Menü sind NICHT erfasst; sie werden per Teleport an den App-Rand gehängt und
   liegen außerhalb dieser Komponente. */
.st-log-select :deep(.v-label),
.st-log-select :deep(.v-select__selection-text) {
  font-size: 0.87rem;
}
/* Checkbox nicht schrumpfen lassen: In der flex-Leiste würde sie sonst auf
   schmalen Smartphones von Auswahlfeld und Knöpfen zusammengedrückt, bis das
   Label Zeichen für Zeichen senkrecht umbricht. flex-shrink: 0 hält sie auf
   Inhaltsbreite; ist kein Platz, wandert sie dank flex-wrap als Ganzes in eine
   eigene Zeile. */
.st-log-check {
  flex: 0 0 auto;
}
/* Label der „Nur Warnungen und Fehler“-Checkbox verkleinern. Das Label rendert
   Vuetify als .v-label in der Kindkomponente — ohne :deep() käme die scoped
   Regel dort nicht an. nowrap verhindert zusätzlich den senkrechten Umbruch. */
.st-log-check :deep(.v-label) {
  font-size: 0.87rem;
  white-space: nowrap;
}
.st-log {
  max-height: 420px;
  overflow: auto;
  border: 1px solid var(--mint-border);
  border-radius: var(--mint-radius);
  background: var(--mint-content);
  font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
  font-size: 0.75rem;
  line-height: 1.5;
}
.st-log-line {
  display: flex;
  gap: 8px;
  padding: 1px 8px;
  border-bottom: 1px solid var(--mint-border);
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}
.st-log-line:last-child { border-bottom: none; }
.st-log-time { flex: 0 0 auto; opacity: 0.55; }
.st-log-level { flex: 0 0 auto; min-width: 62px; font-weight: 700; }
.st-log-text { flex: 1 1 auto; min-width: 0; }

/* Kontingentanzeige des Dienstes (nur nach einer Prüfung sichtbar). */
.st-quota {
  margin-top: 6px;
  font-size: 0.78rem;
  max-width: 420px;
}
.st-quota-line {
  display: flex;
  justify-content: space-between;
  gap: 12px;
  margin-bottom: 3px;
  opacity: 0.8;
}
.st-quota-rest { white-space: nowrap; }

/* Vom Dienst freigeschaltete Funktionen (transcribe, crux …). */
.st-features {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px;
  margin-top: 6px;
  font-size: 0.78rem;
  max-width: 420px;
}
.st-features-label { opacity: 0.7; }
.st-feature-chip {
  padding: 1px 8px;
  border-radius: 999px;
  background: rgba(var(--v-theme-primary), 0.12);
  color: rgb(var(--v-theme-primary));
  font-weight: 600;
}
.st-features-none { opacity: 0.55; font-style: italic; }

/* Software-Update: Knopfleiste und Skriptausgabe. Die Ausgabe nutzt die
   Protokoll-Optik (.st-log), als <pre> mit Umbruch langer Zeilen. */
.st-update-actions {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 10px;
  margin-top: 10px;
  padding-top: 10px;
  border-top: 1px solid var(--mint-border);
}
.st-update-running { margin: 0; }
.st-update-stale {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 10px;
}
.st-update-stale > span { flex: 1 1 auto; }
.st-update-reasons {
  margin: 4px 0 0 18px;
  padding: 0;
}
.st-update-output {
  margin-top: 6px;
  padding: 6px 8px;
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}

/* Webseitenprojekt: Pfade im festen Zeichensatz; das Panel der
   Konfigurationsdatei fügt sich als weitere Zeile in die Karte ein. */
.st-path {
  font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
  font-size: 0.75rem;
}
.st-project-panels {
  border-top: 1px solid var(--mint-border);
}
.st-project-panels :deep(.v-expansion-panel) {
  background: transparent;
}
.st-project-panels :deep(.v-expansion-panel-title) {
  min-height: 0;
  padding: 8px 0;
}
.st-project-panels :deep(.v-expansion-panel-text__wrapper) {
  padding: 0 0 4px;
}
.st-ini-section {
  margin-bottom: 8px;
  padding: 6px 8px;
  border: 1px solid var(--mint-border);
  border-radius: var(--mint-radius);
  background: var(--mint-content);
  font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
  font-size: 0.75rem;
  line-height: 1.5;
}
.st-ini-name { font-weight: 700; }
.st-ini-entry {
  display: flex;
  gap: 10px;
  overflow-wrap: anywhere;
}
.st-ini-key { flex: 0 0 180px; opacity: 0.7; }
.st-ini-value { flex: 1 1 auto; min-width: 0; }
.st-ini-secret { flex: 1 1 auto; opacity: 0.55; font-style: italic; }
@media (max-width: 600px) {
  .st-ini-entry { flex-direction: column; gap: 0; margin-bottom: 4px; }
  .st-ini-key { flex: 0 0 auto; }
}

/* Kennzeichnung einer Pro-Funktion. Ohne gültige Lizenz gedämpft und
   durchgestrichen — die Funktion ist dann vorhanden, aber nicht nutzbar. */
.st-pro {
  flex: 0 0 auto;
  margin-left: 6px;
  padding: 0 5px;
  border-radius: 4px;
  background: var(--mint-green);
  color: #fff;
  font-size: 0.65rem;
  font-weight: 700;
  line-height: 15px;
  letter-spacing: 0.03em;
  text-transform: uppercase;
}
.st-pro--inactive {
  background: transparent;
  border: 1px solid var(--mint-border);
  color: var(--mint-text-muted, #777);
  text-decoration: line-through;
}

/* Platz in der Abarbeitungsreihenfolge des Verbesserers. */
.st-rank {
  flex: 0 0 auto;
  width: 22px;
  text-align: center;
  font-size: 0.78rem;
  opacity: 0.6;
  font-variant-numeric: tabular-nums;
}
</style>

<!-- Zweiter, NICHT scoped Style-Block: nur für das aufgeklappte Menü des
     Auswahlfelds. Das Menü hängt Vuetify per Teleport an den App-Rand, außerhalb
     dieser Komponente — scoped Regeln (auch mit :deep()) greifen dort nicht.
     Die eigene Klasse st-log-menu (über :menu-props gesetzt) grenzt die Regel
     wieder auf genau dieses Menü ein, sodass sie trotz globaler Reichweite
     nichts anderes trifft. -->
<style>
.st-log-menu .v-list-item-title {
  font-size: 0.87rem;
}
</style>
