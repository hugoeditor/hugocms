import { defineStore } from 'pinia'
import { api } from '../../api/client'

// Rubrik „Fragen & Antworten“ (Pro): Besucher der Webseite stellen über ein
// Formular Fragen und schreiben Beiträge zu veröffentlichten Fragen. Hier
// liegt der Eingang — die Beiträge, die noch niemand geprüft hat. Der Benutzer
// beantwortet sie und gibt sie frei (dann entsteht die Seite im Content-Ordner)
// oder verwirft sie. Serverseitig liegt der Eingang unter var/questions/, also
// außerhalb der Webseite.
export const useQuestionsStore = defineStore('questions', {
  state: () => ({
    open: false, // Ansicht sichtbar
    loaded: false, // Zustand wurde mindestens einmal geladen
    loading: false, // Zustand wird geladen
    busy: false, // Freigabe, Verwerfen, Einrichten oder Schalten läuft
    error: null, // roher Fehler des letzten Aufrufs (Ansicht übersetzt ihn)
    enabled: false, // das Formular der Webseite nimmt Beiträge an
    installed: false, // der Abschnitt der Rubrik existiert im Content-Ordner
    section: '', // Abschnitt unter dem Content-Ordner
    canSetup: false, // dieses Konto darf einrichten und schalten
    mailConfigured: false, // neue Beiträge werden per E-Mail gemeldet
    topics: [], // Kategorien der Rubrik (aus der Abschnittsseite)
    entries: [], // wartende Beiträge, älteste zuerst
    setupResult: null, // Ergebnis der letzten Einrichtung ({created, skipped})
  }),

  getters: {
    count: (state) => state.entries.length,
  },

  actions: {
    async show() {
      this.open = true
      this.error = null
      this.loading = true
      try {
        await this.fetch()
      } catch (e) {
        this.error = e
      } finally {
        this.loading = false
      }
    },

    close() {
      this.open = false
      this.error = null
      this.setupResult = null
    },

    // Lädt Zustand und Eingang.
    async fetch() {
      const data = await api.get('questionlist')
      this.enabled = data.enabled ?? false
      this.installed = data.installed ?? false
      this.section = data.section ?? ''
      this.canSetup = data.canSetup ?? false
      this.mailConfigured = data.mailConfigured ?? false
      this.topics = data.topics ?? []
      this.entries = data.entries ?? []
      this.loaded = true
    },

    // Gemeinsamer Rahmen der Schreibbefehle: Fehler roh ablegen, Erfolg melden.
    async run(action) {
      this.busy = true
      this.error = null
      try {
        await action()
        return true
      } catch (e) {
        this.error = e
        return false
      } finally {
        this.busy = false
      }
    },

    // Gibt einen Beitrag frei: schreibt die Seite (draft: false). Sichtbar wird
    // sie mit der nächsten Veröffentlichung.
    approve(entry) {
      return this.run(async () => {
        await api.post('questionapprove', entry)
        await this.fetch()
      })
    },

    // Verwirft einen Beitrag samt der E-Mail-Adresse des Besuchers.
    discard(id) {
      return this.run(async () => {
        await api.post('questiondiscard', { id })
        await this.fetch()
      })
    },

    // Kopiert die Hugo-Vorlagen in die Webseite und schaltet die Annahme ein.
    setup(section, lang) {
      return this.run(async () => {
        this.setupResult = await api.post('questionsetup', { section, lang })
        await this.fetch()
      })
    },

    // Schaltet die Annahme neuer Beiträge ein oder aus.
    setEnabled(enabled) {
      return this.run(async () => {
        await api.post('questionsettings', { enabled })
        this.enabled = enabled
      })
    },
  },
})
