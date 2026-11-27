import { markRaw } from 'vue'
import { defineStore } from 'pinia'
import { api } from '../../api/client'
import { useAuthStore } from '../../stores/auth'

// Search Console (Pro). Das Google-Dienstkonto ist global hinterlegt
// (Einstellungen); dieser Store verwaltet die Zuordnung der Property zu DIESER
// Webseite und die Leistungsdaten der zugeordneten Property.
//
// Die Property-Liste zeigt alle Properties des Dienstkontos und ist deshalb
// Administratoren vorbehalten — der Server lehnt sie sonst ab. Die
// Leistungsdaten darf jedes angemeldete Konto lesen.
export const useSearchConsoleStore = defineStore('searchConsole', {
  state: () => ({
    // --- Einrichtung ---
    sites: [], // [{ siteUrl, permissionLevel, usable }]
    clientEmail: '', // Adresse des Dienstkontos (zum Eintragen in der Search Console)
    suggested: '', // zur Hugo-baseURL passende Property (Vorauswahl) oder ''
    loaded: false, // Liste mindestens einmal geladen?
    loading: false,
    saving: false,

    // --- Leistungsdaten ---
    // Filter gelten für ALLES darunter (Kennzahlen, Verlauf, Tabellen), damit
    // die Zahlen zueinander passen.
    filters: { days: 28, type: 'web', device: '', country: '' },
    overview: null, // { range, totals, series, previous, fetchedAt }
    queries: null, // { rows, truncated }
    pages: null, // { rows, truncated } — Zeilen mit path und fileId
    countries: [], // [{ key, clicks }] für das Länderfeld
    perfLoading: false,
    // Suchanfragen EINER Seite (Detailansicht).
    // gaps: Zahl der Suchanfragen, die im Text der Seite fehlen (null = nicht
    // ermittelbar, etwa ohne Quelldatei); fileId: Quelldatei der Seite.
    detail: { page: '', rows: [], truncated: false, loading: false, gaps: null, fileId: null },
    // URL-Prüfung: zuletzt geprüfte Adresse samt Ergebnis.
    inspect: { url: '', result: null, loading: false },
    // Chancenlisten zu den aktuellen Filtern (null = noch nicht geladen).
    opportunities: { data: null, loading: false },
    // Eingereichte Sitemaps samt Abgleich mit der lokalen Sitemap.
    sitemaps: { data: null, loading: false },
    // Indexierungs-Übersicht: Adressen der lokalen Sitemap mit Prüfstand.
    index: { data: null, loading: false },
    _perfRun: 0, // Zähler: verwirft Antworten überholter Abrufe
    _countriesFor: '', // für welchen Zeitraum/Typ die Länderliste gilt
  }),

  actions: {
    // Lädt die Properties des Dienstkontos (ein Aufruf bei Google).
    async fetchSites() {
      this.loading = true
      try {
        const data = await api.get('gscsites')
        this.sites = data.sites ?? []
        this.clientEmail = data.clientEmail ?? ''
        this.suggested = data.suggested ?? ''
        this.loaded = true
        useAuthStore().searchConsoleProperty = data.property ?? ''
      } finally {
        this.loading = false
      }
    },

    // Ordnet der Webseite eine Property zu; '' hebt die Zuordnung auf. Die
    // Leistungsdaten der bisherigen Property gelten danach nicht mehr.
    async saveProperty(property) {
      this.saving = true
      try {
        const data = await api.post('gscproperty', { property })
        useAuthStore().searchConsoleProperty = data.property ?? ''
        this.resetPerformance()
      } finally {
        this.saving = false
      }
    },

    resetPerformance() {
      this._perfRun++
      this.overview = this.queries = this.pages = null
      this.countries = []
      this._countriesFor = ''
      this.filters.country = ''
      this.detail = { page: '', rows: [], truncated: false, loading: false, gaps: null, fileId: null }
      this.index = { data: null, loading: false }
      this.inspect = { url: '', result: null, loading: false }
      this.sitemaps = { data: null, loading: false }
      this.opportunities = { data: null, loading: false }
    },

    // Lädt Kennzahlen, Verlauf und beide Tabellen für die aktuellen Filter.
    // Die bisherige Anzeige bleibt bis zur Antwort stehen (kein Leerlauf).
    // `refresh` umgeht den Zwischenspeicher des Servers.
    async fetchPerformance({ refresh = false } = {}) {
      const run = ++this._perfRun
      const params = { ...this.filters, ...(refresh ? { refresh: 1 } : {}) }
      this.perfLoading = true
      // Die Chancenlisten hängen an denselben Filtern — sie gelten nicht mehr
      // und werden beim nächsten Öffnen ihres Reiters neu geholt.
      this.opportunities = { data: null, loading: false }
      try {
        const [overview, queries, pages] = await Promise.all([
          api.get('gscperformance', { ...params, view: 'overview' }),
          api.get('gscperformance', { ...params, view: 'queries' }),
          api.get('gscperformance', { ...params, view: 'pages' }),
        ])
        if (run !== this._perfRun) return // inzwischen wurde neu gefiltert
        // markRaw: reine Anzeige, bis zu 1000 Zeilen je Tabelle.
        this.overview = markRaw(overview)
        this.queries = markRaw(queries)
        this.pages = markRaw(pages)
      } finally {
        if (run === this._perfRun) this.perfLoading = false
      }
      // Die Länderliste hängt nur an Zeitraum und Suchtyp; ihr Ausfall soll
      // die Ansicht nicht stören — dann fehlt lediglich der Länderfilter.
      const scope = `${this.filters.days}/${this.filters.type}`
      if (refresh || scope !== this._countriesFor) {
        try {
          const data = await api.get('gscperformance', { ...params, view: 'countries' })
          if (run !== this._perfRun) return
          this.countries = data.rows ?? []
          this._countriesFor = scope
        } catch {
          // unkritisch, siehe oben
        }
      }
    },

    // URL-Prüfung einer Adresse. Ohne `fresh` liefert der Server ein bereits
    // abgelegtes Ergebnis — jede neue Prüfung zählt gegen Googles Tageskontingent.
    async inspectUrl(url, { fresh = false, locale = 'en' } = {}) {
      this.inspect = { url, result: fresh ? this.inspect.result : null, loading: true }
      try {
        const result = await api.post('gscinspect', { url, locale, ...(fresh ? { fresh: 1 } : {}) })
        if (this.inspect.url !== url) return
        this.inspect = { url, result: markRaw(result), loading: false }
      } catch (e) {
        if (this.inspect.url === url) this.inspect.loading = false
        throw e
      }
    },

    // Chancenlisten für die aktuellen Filter. Überholte Antworten (inzwischen
    // neu gefiltert) werden verworfen.
    async fetchOpportunities() {
      const run = this._perfRun
      this.opportunities.loading = true
      try {
        const data = await api.get('gscopportunities', { ...this.filters })
        if (run === this._perfRun) this.opportunities.data = markRaw(data)
      } finally {
        this.opportunities.loading = false
      }
    },

    // Eingereichte Sitemaps der Property (ein Abruf bei Google, nicht
    // zwischengespeichert — nach einer Einreichung soll der Stand sofort stimmen).
    async fetchSitemaps() {
      this.sitemaps.loading = true
      try {
        this.sitemaps.data = markRaw(await api.get('gscsitemaps'))
      } finally {
        this.sitemaps.loading = false
      }
    },

    // Indexierungs-Übersicht aus der Ablage des Servers (kein Abruf bei Google).
    async fetchIndex() {
      this.index.loading = true
      try {
        this.index.data = await api.get('gscindex')
      } finally {
        this.index.loading = false
      }
    },

    // Prüft das nächste Paket von Adressen (der Server wählt sie) und trägt die
    // Ergebnisse in die Übersicht ein. Jede Prüfung zählt gegen Googles
    // Tageskontingent. Antwort: { checked, pending, quota }.
    async checkIndex({ all = false, locale = 'en' } = {}) {
      const res = await api.post('gscindexcheck', { locale, ...(all ? { all: 1 } : {}) })
      const data = this.index.data
      if (data && res.checked?.length) {
        const fresh = new Map(res.checked.map((e) => [e.url, e]))
        data.entries = data.entries.map((e) => fresh.get(e.url) ?? e)
      }
      return res
    },

    // Merkt Aufträge für den Hintergrundlauf der Content-Verbesserung vor.
    // tasks: [{ kind, url }] bzw. [{ kind, query }]; filters: die der Ansicht.
    // Antwort: { queued, failed: [{ kind, target, error }] }.
    async queueTasks(tasks, filters = {}) {
      return api.post('gsctaskqueue', { ...filters, tasks })
    },

    // Suchanfragen einer einzelnen Seite, mit denselben Filtern.
    async fetchPageQueries(page) {
      this.detail = { page, rows: [], truncated: false, loading: true, gaps: null, fileId: null }
      try {
        const data = await api.get('gscperformance', { ...this.filters, view: 'pagequeries', page })
        if (this.detail.page !== page) return
        this.detail = {
          page,
          rows: markRaw(data.rows ?? []),
          truncated: !!data.truncated,
          loading: false,
          gaps: data.gaps ?? null,
          fileId: data.fileId ?? null,
        }
      } catch (e) {
        if (this.detail.page === page) this.detail.loading = false
        throw e
      }
    },
  },
})
