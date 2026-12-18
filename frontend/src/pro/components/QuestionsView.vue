<script setup>
// Rubrik „Fragen & Antworten“ (Pro): Eingang der Beiträge, die Besucher über
// das Formular der Webseite geschickt haben. Je Beitrag: Text richten, Antwort
// schreiben, freigeben — oder verwerfen. Erst die Freigabe legt die Seite im
// Content-Ordner an; sichtbar wird sie mit der nächsten Veröffentlichung.
//
// Solange die Rubrik für diese Webseite nicht eingerichtet ist, bietet die
// Ansicht die Einrichtung an (Hugo-Vorlagen kopieren, Annahme einschalten).
//
// Als Overlay-Ansicht wie die Freigabe-Warteschlange (nicht als v-dialog).
import { computed, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useQuestionsStore } from '../stores/questions'
import { useAuthStore } from '../../stores/auth'
import { errorText } from '../../i18n/apiMessage'
import { useConfirm } from '../../util/confirm'
import ProGate from '../../components/ProGate.vue'
import WysiwygEditor from '../../components/WysiwygEditor.vue'

// publish: Die App soll die Webseite jetzt veröffentlichen (Hugo-Lauf) — nach
// einer Freigabe, damit die Seite ohne weiteren Handgriff online steht.
const emit = defineEmits(['activate-license', 'notice', 'publish'])

const { t, locale } = useI18n()
const store = useQuestionsStore()
const auth = useAuthStore()
const confirm = useConfirm()

const locked = computed(() => auth.blockers('questions').length > 0)

// Einrichtung: Abschnitt und Sprache der Vorlagen. Vorbelegt nach der Sprache
// der Oberfläche — wer Deutsch arbeitet, hat meist eine deutsche Webseite.
const setupSection = ref('')
const setupLang = ref('')
watch(
  () => store.open,
  (open) => {
    if (!open) return
    setupLang.value = locale.value === 'de' ? 'de' : 'en'
    setupSection.value = locale.value === 'de' ? 'fragen' : 'questions'
    drafts.clear()
    openId.value = null
  },
)
const sectionValid = computed(() =>
  /^[a-z0-9][a-z0-9_-]{0,40}(\/[a-z0-9][a-z0-9_-]{0,40}){0,2}$/.test(setupSection.value.trim()),
)
const langItems = computed(() => [
  { value: 'de', title: t('questions.setup.langDe') },
  { value: 'en', title: t('questions.setup.langEn') },
])

async function runSetup() {
  if (await store.setup(setupSection.value.trim(), setupLang.value)) {
    emit('notice', t('questions.setup.done'))
  }
}

async function toggleEnabled(value) {
  await store.setEnabled(!!value)
}

// Bearbeitungsstand je Beitrag. Bleibt beim Zuklappen erhalten, damit eine
// angefangene Antwort nicht verloren geht, wenn man kurz einen anderen
// Beitrag ansieht.
const drafts = reactive(new Map())
const openId = ref(null)

function draftOf(entry) {
  if (!drafts.has(entry.id)) {
    drafts.set(entry.id, {
      title: entry.title ?? '',
      text: entry.text ?? '',
      name: entry.name ?? '',
      topic: entry.topic ?? '',
      answer: '',
    })
  }
  return drafts.get(entry.id)
}

function toggle(entry) {
  openId.value = openId.value === entry.id ? null : entry.id
}

function isReply(entry) {
  return entry.kind === 'reply'
}

// Eine Frage braucht Titel, Text und Antwort; ein Beitrag nur den Text —
// manche Ergänzung steht für sich.
function canApprove(entry) {
  const d = draftOf(entry)
  if (!d.text.trim()) return false
  return isReply(entry) || (!!d.title.trim() && !!d.answer.trim())
}

async function approve(entry) {
  const d = draftOf(entry)
  const ok = await store.approve({
    id: entry.id,
    title: d.title,
    text: d.text,
    name: d.name,
    topic: d.topic ?? '',
    answer: d.answer,
  })
  if (ok) {
    drafts.delete(entry.id)
    openId.value = null
    // Kann diese Installation bauen, geht die Seite sofort online; sonst bleibt
    // es beim Hinweis auf die nächste Veröffentlichung.
    if (auth.buildable) emit('publish')
    else emit('notice', t('questions.approved'))
  }
}

async function discard(entry) {
  if (!(await confirm({
    title: t('questions.discardTitle'),
    message: t('questions.discardConfirm'),
    confirmText: t('questions.discard'),
    color: 'error',
  }))) return
  if (await store.discard(entry.id)) {
    drafts.delete(entry.id)
    if (openId.value === entry.id) openId.value = null
  }
}

function formatDate(iso) {
  const date = new Date(iso)
  if (Number.isNaN(date.getTime())) return iso
  return new Intl.DateTimeFormat(locale.value, { dateStyle: 'medium', timeStyle: 'short' }).format(date)
}
</script>

<template>
  <div v-if="store.open" class="qst-overlay">
    <header class="qst-head nemo-noselect">
      <button class="qst-back" :title="$t('common.close')" @click="store.close()">
        <v-icon icon="mdi-arrow-left" size="20" />
      </button>
      <v-icon icon="mdi-forum-outline" size="18" class="qst-head-icon" />
      <span class="qst-head-title text-truncate">{{ $t('questions.title') }}</span>
      <v-spacer />
      <v-chip v-if="!locked && store.installed" size="small" variant="tonal" label>{{ store.count }}</v-chip>
    </header>

    <div class="qst-content nemo-scroll">
      <div class="qst-inner">
        <!-- Ohne Lizenz oder Hugo-Projekt: zeigen, was die Funktion kann. -->
        <ProGate v-if="locked" feature="questions" @activate="emit('activate-license')" />

        <template v-else>
          <v-alert v-if="store.error" type="error" density="comfortable" class="mb-4">
            {{ errorText(t, store.error) }}
          </v-alert>

          <div v-if="store.loading && !store.loaded" class="d-flex justify-center py-8">
            <v-progress-circular indeterminate color="primary" />
          </div>

          <!-- Noch nicht eingerichtet -->
          <section v-else-if="store.loaded && !store.installed" class="qst-card">
            <h2 class="qst-card-title">{{ $t('questions.setup.title') }}</h2>
            <p>{{ $t('questions.setup.intro') }}</p>
            <ul class="qst-steps">
              <li>{{ $t('questions.setup.step1') }}</li>
              <li>{{ $t('questions.setup.step2') }}</li>
              <li>{{ $t('questions.setup.step3') }}</li>
            </ul>
            <template v-if="store.canSetup">
              <div class="qst-setup-row">
                <v-text-field
                  v-model="setupSection"
                  :label="$t('questions.setup.section')"
                  :hint="$t('questions.setup.sectionHint')"
                  :error="!sectionValid"
                  persistent-hint
                  variant="outlined"
                  density="comfortable"
                />
                <v-select
                  v-model="setupLang"
                  :items="langItems"
                  :label="$t('questions.setup.lang')"
                  variant="outlined"
                  density="comfortable"
                />
              </div>
              <v-btn
                color="primary"
                size="large"
                prepend-icon="mdi-forum-plus-outline"
                :loading="store.busy"
                :disabled="!sectionValid"
                @click="runSetup"
              >
                {{ $t('questions.setup.action') }}
              </v-btn>
            </template>
            <v-alert v-else type="info" variant="tonal" density="comfortable">
              {{ $t('questions.setup.adminOnly') }}
            </v-alert>
          </section>

          <template v-else-if="store.loaded">
            <!-- Ergebnis der Einrichtung und die nächsten Schritte -->
            <v-alert
              v-if="store.setupResult"
              type="success"
              variant="tonal"
              density="comfortable"
              class="mb-4"
              closable
              @click:close="store.setupResult = null"
            >
              <div class="font-weight-medium mb-1">{{ $t('questions.setup.done') }}</div>
              <div>{{ $t('questions.setup.next', [`/${store.section}/`]) }}</div>
              <div v-if="store.setupResult.created?.length" class="qst-files">
                {{ $t('questions.setup.created') }} {{ store.setupResult.created.join(', ') }}
              </div>
              <div v-if="store.setupResult.skipped?.length" class="qst-files">
                {{ $t('questions.setup.skipped') }} {{ store.setupResult.skipped.join(', ') }}
              </div>
            </v-alert>

            <!-- Schalter der Annahme und Hinweis zur Benachrichtigung -->
            <div class="qst-bar">
              <v-switch
                v-if="store.canSetup"
                :model-value="store.enabled"
                :label="$t('questions.enabled')"
                :disabled="store.busy"
                color="primary"
                density="comfortable"
                hide-details
                inset
                @update:model-value="toggleEnabled"
              />
              <span v-else class="qst-state">
                {{ store.enabled ? $t('questions.stateOn') : $t('questions.stateOff') }}
              </span>
              <v-spacer />
              <span class="qst-section">{{ $t('questions.sectionLabel', [`/${store.section}/`]) }}</span>
            </div>
            <v-alert v-if="!store.enabled" type="warning" variant="tonal" density="comfortable" class="mb-4">
              {{ $t('questions.offHint') }}
            </v-alert>
            <v-alert v-else-if="!store.mailConfigured" type="info" variant="tonal" density="comfortable" class="mb-4">
              {{ $t('questions.noMail') }}
            </v-alert>

            <div v-if="!store.entries.length" class="qst-empty">
              <v-icon icon="mdi-forum-outline" size="40" />
              <div>{{ $t('questions.empty') }}</div>
            </div>

            <!-- Eingang -->
            <article
              v-for="entry in store.entries"
              :key="entry.id"
              class="qst-entry"
              :class="{ 'qst-entry--open': openId === entry.id }"
            >
              <button type="button" class="qst-entry-head" @click="toggle(entry)">
                <v-chip :color="isReply(entry) ? 'info' : 'primary'" size="small" variant="flat" label>
                  {{ isReply(entry) ? $t('questions.kindReply') : $t('questions.kindQuestion') }}
                </v-chip>
                <span class="qst-entry-title">
                  {{ isReply(entry) ? $t('questions.replyTo', [entry.pageTitle || entry.page]) : entry.title }}
                </span>
                <v-chip v-if="entry.topic" size="small" variant="tonal" color="primary" label>{{ entry.topic }}</v-chip>
                <span class="qst-entry-meta">
                  {{ entry.name || $t('questions.anonymous') }} · {{ formatDate(entry.createdAt) }}
                </span>
                <v-icon :icon="openId === entry.id ? 'mdi-chevron-up' : 'mdi-chevron-down'" size="22" />
              </button>

              <template v-if="openId !== entry.id">
                <p class="qst-entry-preview">{{ entry.text }}</p>
                <!-- Beide Wege schon am zugeklappten Beitrag sichtbar: Verwerfen
                     soll niemand erst suchen müssen. -->
                <div class="qst-actions qst-actions--closed">
                  <v-btn
                    variant="tonal"
                    color="error"
                    prepend-icon="mdi-delete-outline"
                    :disabled="store.busy"
                    @click="discard(entry)"
                  >
                    {{ $t('questions.discard') }}
                  </v-btn>
                  <v-spacer />
                  <v-btn color="primary" prepend-icon="mdi-reply" @click="toggle(entry)">
                    {{ isReply(entry) ? $t('questions.review') : $t('questions.answer') }}
                  </v-btn>
                </div>
              </template>

              <div v-else class="qst-entry-body">
                <v-text-field
                  v-if="!isReply(entry)"
                  v-model="draftOf(entry).title"
                  :label="$t('questions.fieldTitle')"
                  :hint="$t('questions.fieldTitleHint')"
                  persistent-hint
                  maxlength="120"
                  variant="outlined"
                  density="comfortable"
                  class="mb-3"
                />
                <v-select
                  v-if="!isReply(entry) && store.topics.length"
                  v-model="draftOf(entry).topic"
                  :items="store.topics"
                  :label="$t('questions.fieldTopic')"
                  :hint="$t('questions.fieldTopicHint')"
                  persistent-hint
                  clearable
                  variant="outlined"
                  density="comfortable"
                  class="mb-3"
                />
                <v-textarea
                  v-model="draftOf(entry).text"
                  :label="isReply(entry) ? $t('questions.fieldReply') : $t('questions.fieldText')"
                  :hint="$t('questions.fieldTextHint')"
                  persistent-hint
                  maxlength="3000"
                  rows="4"
                  auto-grow
                  variant="outlined"
                  density="comfortable"
                  class="mb-3"
                />
                <div class="qst-two">
                  <v-text-field
                    v-model="draftOf(entry).name"
                    :label="$t('questions.fieldName')"
                    :hint="$t('questions.fieldNameHint')"
                    persistent-hint
                    maxlength="60"
                    variant="outlined"
                    density="comfortable"
                  />
                  <div class="qst-email">
                    <div class="qst-email-label">{{ $t('questions.fieldEmail') }}</div>
                    <a v-if="entry.email" :href="`mailto:${entry.email}`">{{ entry.email }}</a>
                    <span v-else class="text-medium-emphasis">{{ $t('questions.noEmail') }}</span>
                    <div class="qst-email-hint">{{ $t('questions.fieldEmailHint') }}</div>
                  </div>
                </div>
                <!-- Antwort im visuellen Editor von HugoCMS (liefert Markdown). -->
                <div class="qst-answer">
                  <div class="qst-answer-label">
                    {{ isReply(entry) ? $t('questions.fieldAnswerOptional') : $t('questions.fieldAnswer') }}
                  </div>
                  <WysiwygEditor
                    embedded
                    :model-value="draftOf(entry).answer"
                    @update:model-value="draftOf(entry).answer = $event"
                    @clipboard-denied="emit('notice', $t('questions.clipboardHint'))"
                  />
                  <div class="qst-answer-hint">{{ $t('questions.fieldAnswerHint') }}</div>
                </div>
                <div class="qst-actions">
                  <v-btn
                    variant="tonal"
                    color="error"
                    size="large"
                    prepend-icon="mdi-delete-outline"
                    :disabled="store.busy"
                    @click="discard(entry)"
                  >
                    {{ $t('questions.discard') }}
                  </v-btn>
                  <v-spacer />
                  <v-btn
                    color="primary"
                    size="large"
                    prepend-icon="mdi-check"
                    :loading="store.busy"
                    :disabled="!canApprove(entry)"
                    @click="approve(entry)"
                  >
                    {{ auth.buildable ? $t('questions.approvePublish') : $t('questions.approve') }}
                  </v-btn>
                </div>
                <p class="qst-note">
                  {{ auth.buildable ? $t('questions.approvePublishHint') : $t('questions.approveHint') }}
                </p>
              </div>
            </article>
          </template>
        </template>
      </div>
    </div>
  </div>
</template>

<style scoped>
/* Overlay über dem Arbeitsbereich, unter dem Editor — wie die
   Freigabe-Warteschlange. */
.qst-overlay {
  position: absolute;
  inset: 0;
  z-index: 9;
  display: flex;
  flex-direction: column;
  background: var(--mint-content);
}
.qst-head {
  display: flex;
  align-items: center;
  gap: 8px;
  height: 46px;
  padding: 0 10px;
  background: var(--mint-panel);
  border-bottom: 1px solid var(--mint-border);
  color: var(--mint-text);
}
.qst-back {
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
.qst-back:hover { background: var(--mint-panel-hover); }
.qst-head-icon { color: var(--mint-green); }
.qst-head-title { font-weight: 600; font-size: 0.95rem; min-width: 0; }

.qst-content { flex: 1 1 auto; overflow: auto; }
.qst-inner { max-width: 980px; margin: 0 auto; padding: 20px 20px 40px; }

.qst-card {
  padding: 24px;
  border: 1px solid var(--mint-border);
  border-radius: 8px;
  background: #fff;
}
.qst-card-title { margin: 0 0 8px; font-size: 1.25rem; font-weight: 600; }
.qst-steps { margin: 12px 0 20px; padding-left: 20px; line-height: 1.7; }
.qst-setup-row { display: grid; grid-template-columns: 2fr 1fr; gap: 16px; margin-bottom: 8px; }
.qst-files { margin-top: 6px; font-size: 0.85rem; word-break: break-word; }

.qst-bar { display: flex; align-items: center; gap: 16px; margin-bottom: 12px; }
.qst-state { font-weight: 600; }
.qst-section { font-size: 0.9rem; color: rgba(0, 0, 0, 0.6); }

.qst-empty {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 12px;
  padding: 48px 0;
  color: rgba(0, 0, 0, 0.6);
}

.qst-entry {
  margin-bottom: 14px;
  border: 1px solid var(--mint-border);
  border-left: 5px solid rgb(var(--v-theme-primary));
  border-radius: 8px;
  background: #fff;
}
.qst-entry--open { box-shadow: 0 4px 16px rgba(0, 0, 0, 0.1); }
.qst-entry-head {
  display: flex;
  align-items: center;
  gap: 12px;
  width: 100%;
  min-height: 52px;
  padding: 10px 16px;
  border: 0;
  background: transparent;
  color: inherit;
  font: inherit;
  text-align: left;
  cursor: pointer;
}
.qst-entry-title { flex: 1 1 auto; min-width: 0; font-weight: 600; font-size: 1.02rem; overflow-wrap: anywhere; }
.qst-entry-meta { flex: none; font-size: 0.85rem; color: rgba(0, 0, 0, 0.6); }
.qst-entry-preview {
  margin: 0;
  padding: 0 16px 14px;
  color: rgba(0, 0, 0, 0.75);
  white-space: pre-line;
  overflow-wrap: anywhere;
  display: -webkit-box;
  -webkit-line-clamp: 3;
  -webkit-box-orient: vertical;
  overflow: hidden;
}
.qst-entry-body { padding: 18px 16px 16px; border-top: 1px solid var(--mint-border); }
.qst-two { display: grid; grid-template-columns: 1fr 1fr; gap: 16px; }
.qst-email-label { font-size: 0.8rem; color: rgba(0, 0, 0, 0.6); }
.qst-email-hint { margin-top: 2px; font-size: 0.78rem; color: rgba(0, 0, 0, 0.6); }
.qst-answer { margin-top: 18px; }
.qst-answer-label { margin-bottom: 6px; font-weight: 600; }
.qst-answer-hint { margin-top: 4px; font-size: 0.78rem; color: rgba(0, 0, 0, 0.6); }
.qst-actions { display: flex; align-items: center; gap: 12px; margin-top: 16px; }
.qst-actions--closed { margin-top: 0; padding: 0 16px 14px; }
.qst-note { margin: 10px 0 0; font-size: 0.85rem; color: rgba(0, 0, 0, 0.6); text-align: right; }

@media (max-width: 700px) {
  .qst-setup-row,
  .qst-two { grid-template-columns: 1fr; }
  .qst-entry-head { flex-wrap: wrap; }
  .qst-entry-meta { flex-basis: 100%; }
}
</style>
