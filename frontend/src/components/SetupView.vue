<script setup>
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useAuthStore } from '../stores/auth'
import { errorText } from '../i18n/apiMessage'
import { AI_MODELS, DEFAULT_AI_MODEL, modelItems } from '../util/aiModels'
import LanguageSwitcher from './LanguageSwitcher.vue'

const { t } = useI18n()
const auth = useAuthStore()
const defaults = auth.setupDefaults ?? {}

const MIN_PASSWORD_LENGTH = 8

const username = ref(defaults.username ?? 'admin')
const password = ref('')
const passwordConfirm = ref('')
// Passwörter im Klartext zeigen (Augen-Symbol) — ein Schalter für beide Felder.
const revealPasswords = ref(false)
const sessionPath = ref(defaults.sessionPath ?? 'var/sessions')
const logFile = ref(defaults.logFile ?? 'log/hugocms.log')
const logLevel = ref(defaults.logLevel ?? 'warning')
const logLevels = defaults.logLevels ?? ['debug', 'info', 'warning', 'error']
const hugoBin = ref(defaults.hugoBin ?? '../bin/hugo/hugo')

// KI-Assistent (optional). Ohne API-Schlüssel bleibt er deaktiviert.
const aiApiKey = ref('')
const aiModel = ref(defaults.aiModel ?? DEFAULT_AI_MODEL)
// Cron-Verbesserer und Content-Qualität: leerer Wert = „wie Assistenten-Modell“.
const aiModelCron = ref(defaults.aiModelCron ?? '')
const aiModelAudit = ref(defaults.aiModelAudit ?? '')
const aiWriteMode = ref(defaults.aiWriteMode ?? 'confirm')
// Auswahlfelder zeigen den Anzeigenamen, der Wert bleibt die Kennung.
const aiModels = modelItems(AI_MODELS)
// Auswahl für Cron/Audit: zusätzlich die Option „wie Assistenten-Modell“ (leer).
const aiSubModels = [{ value: '', title: t('aiConfig.modelSame') }, ...aiModels]
const writeModeItems = ['readonly', 'confirm', 'auto'].map((v) => ({ value: v, title: t(`assistant.mode.${v}`) }))

// Der Verzeichnis-/Logging-Abschnitt ist standardmäßig eingeklappt; die
// Vorgabewerte reichen für den Normalfall. Die Felder bleiben im DOM (v-show),
// damit ihre Werte auch ohne Aufklappen gesendet werden.
const dirsExpanded = ref(false)

const loading = ref(false)
const error = ref(null)

async function submit() {
  error.value = null
  if (password.value.length < MIN_PASSWORD_LENGTH) {
    error.value = t('setup.passwordTooShort', [MIN_PASSWORD_LENGTH])
    return
  }
  if (password.value !== passwordConfirm.value) {
    error.value = t('setup.passwordMismatch')
    return
  }

  loading.value = true
  try {
    // Bei Erfolg meldet der Server direkt an (authenticated=true); App.vue
    // wechselt daraufhin reaktiv in den Dateimanager.
    await auth.setup({
      username: username.value,
      password: password.value,
      sessionPath: sessionPath.value,
      logFile: logFile.value,
      logLevel: logLevel.value,
      hugoBin: hugoBin.value,
      aiApiKey: aiApiKey.value,
      aiModel: aiModel.value,
      aiModelCron: aiModelCron.value, // leer = wie Assistenten-Modell
      aiModelAudit: aiModelAudit.value,
      aiWriteMode: aiWriteMode.value,
    })
  } catch (e) {
    error.value = errorText(t, e)
  } finally {
    loading.value = false
  }
}
</script>

<template>
  <v-main class="d-flex flex-column align-center justify-center bg-grey-lighten-3">
    <div class="d-flex justify-end setup-card mb-2">
      <LanguageSwitcher />
    </div>
    <v-card width="460" class="pa-4 setup-card" elevation="4">
      <v-card-title class="text-h6">{{ $t('setup.title') }}</v-card-title>
      <v-card-subtitle class="text-wrap">{{ $t('setup.intro') }}</v-card-subtitle>
      <v-card-text>
        <v-form @submit.prevent="submit">
          <div class="text-subtitle-2 mb-2">{{ $t('setup.sectionLogin') }}</div>
          <v-text-field
            v-model="username"
            :label="$t('setup.username')"
            prepend-inner-icon="mdi-account"
            autofocus
            variant="outlined"
            density="comfortable"
          />
          <div class="text-caption text-medium-emphasis mb-1">{{ $t('setup.passwordHint', [MIN_PASSWORD_LENGTH]) }}</div>
          <v-text-field
            v-model="password"
            :label="$t('setup.password')"
            :type="revealPasswords ? 'text' : 'password'"
            :append-inner-icon="revealPasswords ? 'mdi-eye-off' : 'mdi-eye'"
            prepend-inner-icon="mdi-lock"
            variant="outlined"
            density="comfortable"
            class="mb-2"
            @click:append-inner="revealPasswords = !revealPasswords"
          />
          <v-text-field
            v-model="passwordConfirm"
            :label="$t('setup.passwordConfirm')"
            :type="revealPasswords ? 'text' : 'password'"
            :append-inner-icon="revealPasswords ? 'mdi-eye-off' : 'mdi-eye'"
            prepend-inner-icon="mdi-lock-check"
            variant="outlined"
            density="comfortable"
            @click:append-inner="revealPasswords = !revealPasswords"
          />

          <v-divider class="my-3" />
          <div
            class="text-subtitle-2 mb-2 d-flex align-center"
            style="cursor: pointer; user-select: none"
            role="button"
            :aria-expanded="dirsExpanded"
            @click="dirsExpanded = !dirsExpanded"
          >
            <v-icon
              :icon="dirsExpanded ? 'mdi-chevron-down' : 'mdi-chevron-right'"
              size="small"
              class="mr-1"
            />
            {{ $t('setup.sectionDirs') }}
          </div>
          <v-expand-transition>
            <div v-show="dirsExpanded">
              <div class="text-caption text-medium-emphasis mt-5 mb-3">{{ $t('setup.sessionPathHint') }}</div>
              <v-text-field
                v-model="sessionPath"
                :label="$t('setup.sessionPath')"
                prepend-inner-icon="mdi-folder-account"
                variant="outlined"
                density="comfortable"
                class="mb-2"
              />
              <div class="text-caption text-medium-emphasis mb-3">{{ $t('setup.logFileHint') }}</div>
              <v-text-field
                v-model="logFile"
                :label="$t('setup.logFile')"
                prepend-inner-icon="mdi-file-document-outline"
                variant="outlined"
                density="comfortable"
                class="mb-2"
              />
              <div class="text-caption text-medium-emphasis mb-3">{{ $t('setup.logLevelHint') }}</div>
              <v-select
                v-model="logLevel"
                :items="logLevels"
                :label="$t('setup.logLevel')"
                prepend-inner-icon="mdi-tune"
                variant="outlined"
                density="comfortable"
                class="mb-2"
              />
              <div class="text-caption text-medium-emphasis mb-3">{{ $t('setup.hugoBinHint') }}</div>
              <v-text-field
                v-model="hugoBin"
                :label="$t('setup.hugoBin')"
                prepend-inner-icon="mdi-language-go"
                variant="outlined"
                density="comfortable"
                class="mb-2"
              />

              <div class="text-subtitle-2 mt-2 mb-1">{{ $t('aiConfig.section') }}</div>
              <div class="text-caption text-medium-emphasis mb-3">{{ $t('aiConfig.setupHint') }}</div>
              <v-text-field
                v-model="aiApiKey"
                :label="$t('aiConfig.apiKey')"
                type="password"
                prepend-inner-icon="mdi-key-variant"
                autocomplete="off"
                variant="outlined"
                density="comfortable"
                class="mb-2"
              />
              <div class="text-caption text-medium-emphasis mb-1">{{ $t('aiConfig.modelHint') }}</div>
              <v-select
                v-model="aiModel"
                :items="aiModels"
                :label="$t('aiConfig.model')"
                prepend-inner-icon="mdi-brain"
                variant="outlined"
                density="comfortable"
                class="mb-2"
              />
              <div class="text-caption text-medium-emphasis mb-1">{{ $t('aiConfig.modelCronHint') }}</div>
              <v-select
                v-model="aiModelCron"
                :items="aiSubModels"
                :label="$t('aiConfig.modelCron')"
                prepend-inner-icon="mdi-robot-outline"
                variant="outlined"
                density="comfortable"
                class="mb-2"
              />
              <div class="text-caption text-medium-emphasis mb-1">{{ $t('aiConfig.modelAuditHint') }}</div>
              <v-select
                v-model="aiModelAudit"
                :items="aiSubModels"
                :label="$t('aiConfig.modelAudit')"
                prepend-inner-icon="mdi-text-search"
                variant="outlined"
                density="comfortable"
                class="mb-2"
              />
              <v-select
                v-model="aiWriteMode"
                :items="writeModeItems"
                :label="$t('aiConfig.writeMode')"
                prepend-inner-icon="mdi-shield-edit-outline"
                variant="outlined"
                density="comfortable"
              />
            </div>
          </v-expand-transition>
          <v-divider class="mt-3 mb-5" />


          <v-alert v-if="error" type="error" density="compact" class="mb-3 mt-3">{{ error }}</v-alert>
          <v-btn type="submit" color="primary" block :loading="loading">
            {{ $t('setup.submit') }}
          </v-btn>
        </v-form>
      </v-card-text>
    </v-card>
  </v-main>
</template>

<style scoped>
.setup-card {
  width: 460px;
}
</style>
