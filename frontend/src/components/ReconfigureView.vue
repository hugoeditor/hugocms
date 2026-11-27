<script setup>
// Konfiguration ändern: die globalen Einstellungen der hugocms.ini im
// laufenden Betrieb. Als Overlay-Ansicht wie die Benutzerverwaltung
// (OverlayView), nicht als v-dialog.
import { computed, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useAuthStore } from '../stores/auth'
import { errorText } from '../i18n/apiMessage'
import { AI_MODELS } from '../util/aiModels'
import OverlayView from './OverlayView.vue'

const { t } = useI18n()
const auth = useAuthStore()

// Sichtbarkeit als v-model (Vue 3.4+). Der Knopf in der Werkzeugschiene öffnet.
const model = defineModel({ type: Boolean, default: false })
const emit = defineEmits(['saved'])

// Anmeldeverfahren: singleuser (ein Konto in der hugocms.ini) oder multiuser
// (mehrere Konten unter users/, Pro). `authUserCount` sagt, ob beim Wechsel
// noch ein Konto aus dem Einzelbenutzer entsteht oder ob schon welche liegen.
const authDriver = ref('singleuser')
const authDriverSaved = ref('singleuser')
const authDrivers = ref(['singleuser', 'multiuser'])
const authUserCount = ref(0)
const sessionPath = ref('')
const logFile = ref('')
const logLevel = ref('warning')
const logLevels = ref(['debug', 'info', 'warning', 'error'])
const hugoBin = ref('')
// --cleanDestinationDir: leert vor dem Build das Zielverzeichnis (siehe Hinweis).
const hugoClean = ref(false)
// Texteditor: zusätzlich freigegebene Endungen ([editor] extra_editable) als
// Kommaliste; die eingebauten nennt der Hinweis.
const editorExtraEditable = ref('')
const editorDefaultEditable = ref([])
// Einstiegspunkte der Verzeichnisauswahl ([system] browse_roots), einer je Zeile.
const systemBrowseRoots = ref('')

// Geheimnisse (KI-Schlüssel, Dienst-Schlüssel, PageSpeed-Schlüssel, SMTP-
// Passwort): Für Administratoren liefert der Server sie beim Öffnen mit, die
// Felder sind dann vorbefüllt und per Augen-Symbol lesbar (erneut kopieren,
// Fehlersuche). Redakteure sehen leere, gesperrte Felder. Ein leeres Feld
// lässt den gespeicherten Wert beim Speichern unverändert.
const reveal = reactive({ ai: false, speech: false, pagespeed: false, mail: false })

// KI-Assistent. aiConfigured zeigt an, ob bereits ein Schlüssel gesetzt ist.
const aiApiKey = ref('')
const aiModel = ref('claude-opus-5')
// Cron-Verbesserer und Content-Qualität: leerer Wert = „wie Assistenten-Modell“.
const aiModelCron = ref('')
const aiModelAudit = ref('')
const aiWriteMode = ref('confirm')
// Erzwingt adaptives Thinking auch für Modelle außerhalb der Positivliste des
// Servers (für neu eingetragene, noch unbekannte Modelle, die es können) —
// getrennt für Assistent (model) und Cron-Verbesserer (model_cron).
const aiForceThinking = ref(false)
const aiForceThinkingCron = ref(false)
const aiConfigured = ref(false)
// Auswahlliste: aus der hugocms.ini ([ai] models), sonst die mitgelieferte
// Liste. Der Aktualisieren-Knopf neben der Abschnitts-Überschrift ersetzt sie
// durch den Live-Stand der API und schreibt ihn in die INI.
const aiModels = ref(AI_MODELS)
const modelsLoading = ref(false)
// Ein bereits konfiguriertes Modell, das nicht in der Liste steht, würde beim
// Öffnen still aus dem Feld fallen — deshalb vorn anhängen.
const aiModelItems = computed(() => {
  const list = [...aiModels.value]
  if (aiModel.value && !list.includes(aiModel.value)) list.unshift(aiModel.value)
  return list
})
// Auswahl für Cron/Audit: zusätzlich die Option „wie Assistenten-Modell“ (leer).
const aiSubModels = computed(() => [
  { value: '', title: t('aiConfig.modelSame') },
  ...aiModelItems.value.map((m) => ({ value: m, title: m })),
])

// Modell-Liste bei der API abfragen und in die INI schreiben. Nutzt den
// GESPEICHERTEN Schlüssel — ein gerade eingetippter, noch nicht gespeicherter
// ist dem Backend nicht bekannt (daher der deaktivierte Knopf ohne aiConfigured).
async function refreshModels() {
  modelsLoading.value = true
  error.value = null
  try {
    aiModels.value = await auth.refreshAiModels()
  } catch (e) {
    error.value = errorText(t, e)
  } finally {
    modelsLoading.value = false
  }
}
const writeModeItems = computed(() =>
  ['readonly', 'confirm', 'auto'].map((v) => ({ value: v, title: t(`assistant.mode.${v}`) })),
)

// Spracheingabe (Pro-Dienst). Die URL ist die Basis-Adresse des Dienstes; fehlt
// ein Eintrag in der hugocms.ini, wird der Standard vorbefüllt.
const DEFAULT_SPEECH_URL = 'https://api.hugocms.com/'
const speechUrl = ref(DEFAULT_SPEECH_URL)
const speechKey = ref('')
const speechConfigured = ref(false)

// PageSpeed-Check (Pro-Dienst). Nur der (globale) Google-Schlüssel — optional.
// Die zu messende Live-Adresse steht pro Webseite in der Orte-Konfiguration und
// wird im PageSpeed-Panel gesetzt.
const pagespeedKey = ref('')
const pagespeedConfigured = ref(false)

// Search Console (Pro-Dienst): Google-Dienstkonto. Eingefügt wird der Inhalt
// der JSON-Schlüsseldatei; der Server übernimmt daraus Adresse und privaten
// Schlüssel. Der Schlüssel kommt — anders als die übrigen — NIE zurück, das
// Feld ist deshalb beim Öffnen leer (leer = unverändert). `gscRemove` entfernt
// den Zugang beim Speichern.
const gscKeyFile = ref('')
const gscConfigured = ref(false)
const gscClientEmail = ref('')
const gscRemove = ref(false)

// E-Mail-Versand (Gesundheitscheck). mailPassConfigured zeigt an, ob bereits
// ein SMTP-Passwort gesetzt ist.
const mailHost = ref('')
const mailPort = ref('')
const mailSecurity = ref('tls')
const mailUser = ref('')
const mailPass = ref('')
const mailFrom = ref('')
const mailTo = ref('')
const mailPassConfigured = ref(false)
const mailSecurities = ref(['tls', 'ssl', 'none'])

// SEO-Bericht (Pro-Funktion): zusätzliche Ausschluss-Präfixe, eine je Zeile.
// Die fest verdrahteten Ausschlüsse (edit/, cms-api/, cms-admin/ und die
// Papierkörbe der Mounts) stehen NICHT hier und lassen sich nicht entfernen.
const seoExcludePrefixes = ref('')
// Einzelne ausgeschlossene Dateien (exakter Pfad, eine je Zeile).
const seoExcludeFiles = ref('')
const mailSecurityItems = computed(() =>
  mailSecurities.value.map((v) => ({ value: v, title: t(`mailConfig.security.${v}`) })),
)

const loading = ref(false) // Laden der aktuellen Werte beim Öffnen
const saving = ref(false)
const error = ref(null)

// Sprungnavigation zu den Formularabschnitten (analog zu den Kategorie-Filtern
// im SEO-Bericht). Reihenfolge wie im Formular; jeder Knopf scrollt zur zugehörigen
// Überschrift. Die Elemente werden per Funktions-Ref registriert.
const sections = [
  { key: 'auth', label: 'authConfig.section' },
  { key: 'ai', label: 'aiConfig.section' },
  { key: 'speech', label: 'speechConfig.section' },
  { key: 'mail', label: 'mailConfig.section' },
  { key: 'seo', label: 'seoConfig.section' },
  { key: 'pagespeed', label: 'pagespeedConfig.section' },
  { key: 'gsc', label: 'gscConfig.section' },
]
// Zweite Schicht neben der Serverprüfung: Ein Redakteur bekommt die Ansicht
// zwar gar nicht erst angeboten (auth.reconfigurable ist dann falsch), aber
// falls sie doch einmal geöffnet wird, bleiben die Felder gesperrt und der
// Speichern-Knopf unbenutzbar. Die harte Grenze zieht weiterhin der Server.
const canEdit = computed(() => auth.manageConfig)

// Auswahl und Hinweise zum Anmeldeverfahren.
const driverOptions = computed(() =>
  authDrivers.value.map((d) => ({
    title: t(d === 'multiuser' ? 'authConfig.driverMulti' : 'authConfig.driverSingle'),
    value: d,
  })),
)
const driverChanged = computed(() => authDriver.value !== authDriverSaved.value)
const driverChangeHint = computed(() => {
  if (authDriver.value === 'multiuser') {
    // Liegen bereits Konten, greifen die — dann entsteht kein neues.
    return authUserCount.value > 0
      ? t('authConfig.toMultiExisting', [authUserCount.value])
      : t('authConfig.toMultiFirst')
  }
  return t('authConfig.toSingle')
})

const sectionEls = {}
function registerSection(key) {
  return (el) => {
    if (el) sectionEls[key] = el
  }
}
function scrollToSection(key) {
  sectionEls[key]?.scrollIntoView({ behavior: 'smooth', block: 'start' })
}

// Beim Öffnen die aktuellen (rohen) Werte aus der hugocms.ini vorbefüllen.
watch(model, async (open) => {
  if (!open) return
  error.value = null
  loading.value = true
  reveal.ai = reveal.speech = reveal.pagespeed = reveal.mail = false
  try {
    const cfg = await auth.loadConfig()
    authDriver.value = cfg.authDriver ?? 'singleuser'
    authDriverSaved.value = authDriver.value
    authDrivers.value = cfg.authDrivers ?? ['singleuser', 'multiuser']
    authUserCount.value = cfg.authUserCount ?? 0
    sessionPath.value = cfg.sessionPath ?? ''
    logFile.value = cfg.logFile ?? ''
    logLevel.value = cfg.logLevel ?? 'warning'
    logLevels.value = cfg.logLevels ?? ['debug', 'info', 'warning', 'error']
    hugoBin.value = cfg.hugoBin ?? ''
    hugoClean.value = !!cfg.hugoClean
    editorExtraEditable.value = cfg.editorExtraEditable ?? ''
    editorDefaultEditable.value = cfg.editorDefaultEditable ?? []
    systemBrowseRoots.value = cfg.systemBrowseRoots ?? ''
    aiApiKey.value = cfg.aiApiKey ?? '' // nur für Administratoren gefüllt
    aiModel.value = cfg.aiModel || 'claude-opus-5'
    aiModelCron.value = cfg.aiModelCron || ''
    aiModelAudit.value = cfg.aiModelAudit || ''
    aiWriteMode.value = cfg.aiWriteMode || 'confirm'
    aiForceThinking.value = cfg.aiForceThinking === true
    aiForceThinkingCron.value = cfg.aiForceThinkingCron === true
    aiConfigured.value = !!cfg.aiConfigured
    // Hinterlegte Liste bevorzugen; ohne Eintrag bleibt die mitgelieferte.
    aiModels.value = cfg.aiModels?.length ? cfg.aiModels : AI_MODELS
    speechUrl.value = cfg.speechUrl || DEFAULT_SPEECH_URL
    speechKey.value = cfg.speechKey ?? ''
    speechConfigured.value = !!cfg.speechConfigured
    pagespeedKey.value = cfg.pagespeedKey ?? ''
    pagespeedConfigured.value = !!cfg.pagespeedConfigured
    gscKeyFile.value = ''
    gscRemove.value = false
    gscConfigured.value = !!cfg.gscConfigured
    gscClientEmail.value = cfg.gscClientEmail ?? ''
    mailHost.value = cfg.mailHost ?? ''
    mailPort.value = cfg.mailPort ?? ''
    mailSecurity.value = cfg.mailSecurity || 'tls'
    mailSecurities.value = cfg.mailSecurities ?? ['tls', 'ssl', 'none']
    mailUser.value = cfg.mailUser ?? ''
    mailPass.value = cfg.mailPass ?? ''
    mailFrom.value = cfg.mailFrom ?? ''
    mailTo.value = cfg.mailTo ?? ''
    mailPassConfigured.value = !!cfg.mailPassConfigured
    seoExcludePrefixes.value = cfg.seoExcludePrefixes ?? ''
    seoExcludeFiles.value = cfg.seoExcludeFiles ?? ''
  } catch (e) {
    error.value = errorText(t, e)
  } finally {
    loading.value = false
  }
})

async function submit() {
  if (!canEdit.value) return // gesperrt — der Server würde ohnehin ablehnen

  saving.value = true
  error.value = null
  try {
    // Ist ein Dienst-Schlüssel eingetragen, vor dem Speichern gegen den
    // Dienst prüfen; bei ungültigem Schlüssel oder nicht erreichbarem Dienst
    // nicht speichern (der Fehler landet im gemeinsamen catch).
    if (speechKey.value.trim()) {
      await auth.verifyService({ speechKey: speechKey.value, speechUrl: speechUrl.value })
    }
    await auth.reconfigure({
      authDriver: authDriver.value,
      sessionPath: sessionPath.value,
      logFile: logFile.value,
      logLevel: logLevel.value,
      hugoBin: hugoBin.value,
      hugoClean: hugoClean.value,
      editorExtraEditable: editorExtraEditable.value,
      systemBrowseRoots: systemBrowseRoots.value,
      aiApiKey: aiApiKey.value, // leer = unverändert
      aiModel: aiModel.value,
      aiModelCron: aiModelCron.value, // leer = wie Assistenten-Modell
      aiModelAudit: aiModelAudit.value,
      aiWriteMode: aiWriteMode.value,
      aiForceThinking: aiForceThinking.value,
      aiForceThinkingCron: aiForceThinkingCron.value,
      speechKey: speechKey.value, // leer = unverändert
      speechUrl: speechUrl.value,
      pagespeedKey: pagespeedKey.value, // leer = unverändert
      gscKeyFile: gscKeyFile.value, // leer = unverändert
      gscRemove: gscRemove.value,
      mailHost: mailHost.value,
      mailPort: mailPort.value,
      mailSecurity: mailSecurity.value,
      mailUser: mailUser.value,
      mailPass: mailPass.value, // leer = unverändert
      mailFrom: mailFrom.value,
      mailTo: mailTo.value,
      seoExcludePrefixes: seoExcludePrefixes.value,
      seoExcludeFiles: seoExcludeFiles.value,
    })
    emit('saved')
    model.value = false
  } catch (e) {
    error.value = errorText(t, e)
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <OverlayView
    v-if="model"
    icon="mdi-cog-outline"
    :title="$t('reconfigure.title')"
    :busy="saving"
    @close="model = false"
  >
    <template #actions>
      <v-btn
        icon="mdi-content-save"
        variant="text"
        density="comfortable"
        color="primary"
        :loading="saving"
        :disabled="saving || loading || !canEdit"
        :aria-label="$t('reconfigure.submit')"
        @click="submit"
      />
    </template>

    <!-- Fest über dem scrollenden Formular: Meldung, Einleitung und die
         Sprungnavigation zu den Abschnitten (analog zu den Kategorie-Filtern
         im SEO-Bericht). Die Navigation erscheint erst, wenn das Formular
         geladen ist. -->
    <template #subheader>
      <v-alert v-if="error" type="error" density="compact" class="mb-2">{{ error }}</v-alert>
      <p class="text-body-2 text-medium-emphasis mb-2">{{ $t('reconfigure.intro') }}</p>
      <div v-if="!loading" class="rc-nav">
        <button
          v-for="s in sections"
          :key="s.key"
          type="button"
          class="rc-chip"
          @click="scrollToSection(s.key)"
        >
          {{ $t(s.label) }}
        </button>
      </div>
    </template>

    <v-skeleton-loader v-if="loading" type="article" />
    <v-alert v-else-if="!canEdit" type="info" density="comfortable" class="mb-3">
      {{ $t('reconfigure.readOnly') }}
    </v-alert>
    <v-form v-if="!loading" :disabled="!canEdit" @submit.prevent="submit">
      <div :ref="registerSection('auth')" class="text-subtitle-2 mb-2">{{ $t('authConfig.section') }}</div>
      <div class="text-caption text-medium-emphasis mb-2">{{ $t('authConfig.driverHint') }}</div>
      <v-select
        v-model="authDriver"
        :items="driverOptions"
        :label="$t('authConfig.driver')"
        prepend-inner-icon="mdi-account-key"
        variant="outlined"
        density="comfortable"
        class="mb-2"
      />
      <!-- Was der Wechsel bewirkt, VOR dem Speichern sagen: Er greift beim
           nächsten Aufruf und verändert, wer sich womit anmeldet. -->
      <v-alert v-if="driverChanged" type="info" density="compact" class="mb-3">
        {{ driverChangeHint }}
      </v-alert>
      <v-alert
        v-else-if="authDriver === 'multiuser' && !auth.isPro"
        type="info"
        density="compact"
        class="mb-3"
      >
        {{ $t('authConfig.proHint') }}
      </v-alert>

      <v-divider class="my-3" />
      <div class="text-caption text-medium-emphasis mb-2">{{ $t('setup.sessionPathHint') }}</div>
      <v-text-field
        v-model="sessionPath"
        :label="$t('setup.sessionPath')"
        prepend-inner-icon="mdi-folder-account"
        variant="outlined"
        density="comfortable"
        class="mb-2"
      />
      <div class="text-caption text-medium-emphasis mb-2">{{ $t('setup.logFileHint') }}</div>
      <v-text-field
        v-model="logFile"
        :label="$t('setup.logFile')"
        prepend-inner-icon="mdi-file-document-outline"
        variant="outlined"
        density="comfortable"
        class="mb-2"
      />
      <div class="text-caption text-medium-emphasis mb-2">{{ $t('setup.logLevelHint') }}</div>
      <v-select
        v-model="logLevel"
        :items="logLevels"
        :label="$t('setup.logLevel')"
        prepend-inner-icon="mdi-tune"
        variant="outlined"
        density="comfortable"
        class="mb-2"
      />
      <div class="text-caption text-medium-emphasis mb-2">{{ $t('setup.hugoBinHint') }}</div>
      <v-text-field
        v-model="hugoBin"
        :label="$t('setup.hugoBin')"
        prepend-inner-icon="mdi-language-go"
        variant="outlined"
        density="comfortable"
        class="mb-2"
      />
      <div class="text-caption text-medium-emphasis">{{ $t('reconfigure.hugoCleanHint') }}</div>
      <v-checkbox
        v-model="hugoClean"
        :label="$t('reconfigure.hugoClean')"
        density="compact"
        hide-details
        class="mb-4"
      />

      <v-divider class="my-3" />
      <div class="text-subtitle-2 mb-2">{{ $t('editorConfig.section') }}</div>
      <div class="text-caption text-medium-emphasis mb-2">
        {{ $t('editorConfig.extraEditableHint', [editorDefaultEditable.join(', ')]) }}
      </div>
      <v-text-field
        v-model="editorExtraEditable"
        :label="$t('editorConfig.extraEditable')"
        :placeholder="$t('editorConfig.extraEditablePlaceholder')"
        prepend-inner-icon="mdi-file-code-outline"
        variant="outlined"
        density="comfortable"
        class="mb-2"
      />
      <!-- Skripte, die der Server ausführt, sind ein Einfallstor: Wer sie
           bearbeiten darf, kann Befehle auf dem Server ausführen lassen. -->
      <v-alert type="warning" variant="tonal" density="compact" class="mb-4">
        {{ $t('editorConfig.scriptWarning') }}
      </v-alert>

      <v-divider class="my-3" />
      <div class="text-subtitle-2 mb-2">{{ $t('browseConfig.section') }}</div>
      <div class="text-caption text-medium-emphasis mb-2">{{ $t('browseConfig.rootsHint') }}</div>
      <v-textarea
        v-model="systemBrowseRoots"
        :label="$t('browseConfig.roots')"
        :placeholder="$t('browseConfig.rootsPlaceholder')"
        prepend-inner-icon="mdi-folder-search-outline"
        variant="outlined"
        density="comfortable"
        rows="2"
        auto-grow
        class="mb-4"
      />

      <v-divider class="my-3" />
      <!-- Überschrift mit Aktualisieren-Knopf: holt die Modell-Liste von der
           API und hinterlegt sie in der hugocms.ini. Ohne gespeicherten
           Schlüssel gibt es nichts abzufragen — dann ist er aus. -->
      <div :ref="registerSection('ai')" class="d-flex align-center mb-2">
        <span class="text-subtitle-2">{{ $t('aiConfig.section') }}</span>
        <v-btn
          icon="mdi-refresh"
          variant="text"
          density="compact"
          size="small"
          class="ml-1"
          :loading="modelsLoading"
          :disabled="!aiConfigured || modelsLoading || saving || !canEdit"
          :title="aiConfigured ? $t('aiConfig.refreshModels') : $t('aiConfig.refreshModelsUnavailable')"
          :aria-label="$t('aiConfig.refreshModels')"
          @click="refreshModels"
        />
      </div>
      <div class="text-caption text-medium-emphasis mb-2">
        {{ aiConfigured ? $t('aiConfig.apiKeyHintSet') : $t('aiConfig.apiKeyHintUnset') }}
      </div>
      <v-text-field
        v-model="aiApiKey"
        :label="$t('aiConfig.apiKey')"
        :type="reveal.ai ? 'text' : 'password'"
        :append-inner-icon="reveal.ai ? 'mdi-eye-off' : 'mdi-eye'"
        prepend-inner-icon="mdi-key-variant"
        autocomplete="off"
        variant="outlined"
        density="comfortable"
        class="mb-2"
        @click:append-inner="reveal.ai = !reveal.ai"
      />
      <div class="text-caption text-medium-emphasis mb-2">{{ $t('aiConfig.modelHint') }}</div>
      <v-select
        v-model="aiModel"
        :items="aiModelItems"
        :label="$t('aiConfig.model')"
        prepend-inner-icon="mdi-brain"
        variant="outlined"
        density="comfortable"
        class="mb-2"
      />
      <div class="text-caption text-medium-emphasis mb-2">{{ $t('aiConfig.modelCronHint') }}</div>
      <v-select
        v-model="aiModelCron"
        :items="aiSubModels"
        :label="$t('aiConfig.modelCron')"
        prepend-inner-icon="mdi-robot-outline"
        variant="outlined"
        density="comfortable"
        class="mb-2"
      />
      <div class="text-caption text-medium-emphasis mb-2">{{ $t('aiConfig.modelAuditHint') }}</div>
      <v-select
        v-model="aiModelAudit"
        :items="aiSubModels"
        :label="$t('aiConfig.modelAudit')"
        prepend-inner-icon="mdi-text-search"
        variant="outlined"
        density="comfortable"
        class="mb-2"
      />
      <div class="text-caption text-medium-emphasis mb-2">{{ $t('aiConfig.writeModeHint') }}</div>
      <v-select
        v-model="aiWriteMode"
        :items="writeModeItems"
        :label="$t('aiConfig.writeMode')"
        prepend-inner-icon="mdi-shield-edit-outline"
        variant="outlined"
        density="comfortable"
      />
      <v-switch
        v-model="aiForceThinking"
        :label="$t('aiConfig.forceThinking')"
        color="primary"
        density="compact"
        hide-details
        class="mt-2"
      />
      <v-switch
        v-model="aiForceThinkingCron"
        :label="$t('aiConfig.forceThinkingCron')"
        color="primary"
        density="compact"
        hide-details
        class="mb-1"
      />
      <div class="text-caption text-medium-emphasis mb-2">{{ $t('aiConfig.forceThinkingHint') }}</div>

      <v-divider class="my-3" />
      <div :ref="registerSection('speech')" class="text-subtitle-2 mb-2">{{ $t('speechConfig.section') }}</div>
      <div class="text-caption text-medium-emphasis mb-2">{{ $t('speechConfig.urlHint') }}</div>
      <v-text-field
        v-model="speechUrl"
        :label="$t('speechConfig.url')"
        prepend-inner-icon="mdi-web"
        variant="outlined"
        density="comfortable"
        class="mb-2"
      />
      <div class="text-caption text-medium-emphasis mb-2">
        {{ speechConfigured ? $t('speechConfig.keyHintSet') : $t('speechConfig.keyHintUnset') }}
      </div>
      <v-text-field
        v-model="speechKey"
        :label="$t('speechConfig.key')"
        :type="reveal.speech ? 'text' : 'password'"
        :append-inner-icon="reveal.speech ? 'mdi-eye-off' : 'mdi-eye'"
        prepend-inner-icon="mdi-key-variant"
        autocomplete="off"
        variant="outlined"
        density="comfortable"
        @click:append-inner="reveal.speech = !reveal.speech"
      />

      <v-divider class="my-3" />
      <div :ref="registerSection('mail')" class="text-subtitle-2 mb-2">{{ $t('mailConfig.section') }}</div>
      <div class="text-caption text-medium-emphasis mb-2">{{ $t('mailConfig.intro') }}</div>
      <v-text-field
        v-model="mailHost"
        :label="$t('mailConfig.host')"
        prepend-inner-icon="mdi-server-network"
        variant="outlined"
        density="comfortable"
        class="mb-2"
      />
      <div class="d-flex ga-2">
        <v-text-field
          v-model="mailPort"
          :label="$t('mailConfig.port')"
          :placeholder="$t('mailConfig.portHint')"
          type="number"
          prepend-inner-icon="mdi-numeric"
          variant="outlined"
          density="comfortable"
          class="mb-2"
          style="max-width: 140px"
        />
        <v-select
          v-model="mailSecurity"
          :items="mailSecurityItems"
          :label="$t('mailConfig.securityLabel')"
          prepend-inner-icon="mdi-lock-outline"
          variant="outlined"
          density="comfortable"
          class="mb-2"
        />
      </div>
      <v-text-field
        v-model="mailUser"
        :label="$t('mailConfig.user')"
        :hint="$t('mailConfig.userHint')"
        prepend-inner-icon="mdi-account-outline"
        autocomplete="off"
        variant="outlined"
        density="comfortable"
        class="mb-2"
      />
      <div class="text-caption text-medium-emphasis mb-2">
        {{ mailPassConfigured ? $t('mailConfig.passHintSet') : $t('mailConfig.passHintUnset') }}
      </div>
      <v-text-field
        v-model="mailPass"
        :label="$t('mailConfig.pass')"
        :type="reveal.mail ? 'text' : 'password'"
        :append-inner-icon="reveal.mail ? 'mdi-eye-off' : 'mdi-eye'"
        prepend-inner-icon="mdi-key-variant"
        autocomplete="off"
        variant="outlined"
        density="comfortable"
        class="mb-2"
        @click:append-inner="reveal.mail = !reveal.mail"
      />
      <v-text-field
        v-model="mailFrom"
        :label="$t('mailConfig.from')"
        :placeholder="$t('mailConfig.fromHint')"
        prepend-inner-icon="mdi-email-arrow-right-outline"
        variant="outlined"
        density="comfortable"
        class="mb-2"
      />
      <v-text-field
        v-model="mailTo"
        :label="$t('mailConfig.to')"
        :hint="$t('mailConfig.toHint')"
        prepend-inner-icon="mdi-email-outline"
        variant="outlined"
        density="comfortable"
      />

      <v-divider class="my-3" />
      <div :ref="registerSection('seo')" class="text-subtitle-2 mb-2">{{ $t('seoConfig.section') }}</div>
      <div class="text-caption text-medium-emphasis mb-2">{{ $t('seoConfig.excludePrefixesHint') }}</div>
      <v-textarea
        v-model="seoExcludePrefixes"
        :label="$t('seoConfig.excludePrefixes')"
        :placeholder="$t('seoConfig.excludePrefixesPlaceholder')"
        prepend-inner-icon="mdi-folder-remove-outline"
        variant="outlined"
        density="comfortable"
        rows="3"
        auto-grow
        class="mb-2"
      />
      <div class="text-caption text-medium-emphasis mb-2">{{ $t('seoConfig.excludeFilesHint') }}</div>
      <v-textarea
        v-model="seoExcludeFiles"
        :label="$t('seoConfig.excludeFiles')"
        :placeholder="$t('seoConfig.excludeFilesPlaceholder')"
        prepend-inner-icon="mdi-file-remove-outline"
        variant="outlined"
        density="comfortable"
        rows="3"
        auto-grow
      />

      <v-divider class="my-3" />
      <div :ref="registerSection('pagespeed')" class="text-subtitle-2 mb-2">{{ $t('pagespeedConfig.section') }}</div>
      <div class="text-caption text-medium-emphasis mb-2">{{ $t('pagespeedConfig.intro') }}</div>
      <div class="text-caption text-medium-emphasis mb-2">
        {{ pagespeedConfigured ? $t('pagespeedConfig.keyHintSet') : $t('pagespeedConfig.keyHintUnset') }}
      </div>
      <v-text-field
        v-model="pagespeedKey"
        :label="$t('pagespeedConfig.key')"
        :type="reveal.pagespeed ? 'text' : 'password'"
        :append-inner-icon="reveal.pagespeed ? 'mdi-eye-off' : 'mdi-eye'"
        prepend-inner-icon="mdi-key-variant"
        autocomplete="off"
        variant="outlined"
        density="comfortable"
        @click:append-inner="reveal.pagespeed = !reveal.pagespeed"
      />

      <v-divider class="my-3" />
      <div :ref="registerSection('gsc')" class="text-subtitle-2 mb-2">{{ $t('gscConfig.section') }}</div>
      <div class="text-caption text-medium-emphasis mb-2">{{ $t('gscConfig.intro') }}</div>
      <div class="text-caption text-medium-emphasis mb-2">
        {{ gscConfigured ? $t('gscConfig.keyHintSet', [gscClientEmail]) : $t('gscConfig.keyHintUnset') }}
      </div>
      <v-textarea
        v-model="gscKeyFile"
        :label="$t('gscConfig.keyFile')"
        :placeholder="$t('gscConfig.keyFilePlaceholder')"
        :disabled="gscRemove"
        prepend-inner-icon="mdi-key-variant"
        autocomplete="off"
        spellcheck="false"
        variant="outlined"
        density="comfortable"
        rows="3"
        class="rc-keyfile"
      />
      <v-checkbox
        v-if="gscConfigured"
        v-model="gscRemove"
        :label="$t('gscConfig.remove')"
        density="compact"
        hide-details
      />

      <div class="text-caption text-medium-emphasis mt-3">{{ $t('reconfigure.note') }}</div>
    </v-form>

    <template v-if="!loading" #footer>
      <v-btn variant="text" :disabled="saving" @click="model = false">{{ $t('reconfigure.cancel') }}</v-btn>
      <v-btn color="primary" variant="flat" :loading="saving" :disabled="!canEdit" @click="submit">
        {{ $t('reconfigure.submit') }}
      </v-btn>
    </template>
  </OverlayView>
</template>

<style scoped>
/* Sprungnavigation zu den Abschnitten — Stil analog zu den Kategorie-Chips
   des SEO-Berichts (AuditView). */
.rc-nav {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}
.rc-chip {
  border: 1px solid var(--mint-border);
  border-radius: 999px;
  background: #fff;
  padding: 2px 12px;
  font-size: 0.8rem;
  color: var(--mint-text);
  cursor: pointer;
}
.rc-chip:hover { background: var(--mint-panel-hover); }
</style>
