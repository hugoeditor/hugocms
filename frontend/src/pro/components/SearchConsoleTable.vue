<script setup>
// Tabelle der Search-Console-Zeilen (Suchanfragen oder Seiten) mit Suche,
// Sortierung und schrittweisem Nachladen der Anzeige. Die Daten liegen
// vollständig im Speicher (höchstens 1000 Zeilen); gerendert werden aber nur
// so viele, wie angefordert — sonst würde jeder Tastendruck im Suchfeld
// tausend Zeilen neu aufbauen.
import { computed, ref, watch } from 'vue'

const props = defineProps({
  rows: { type: Array, required: true }, // [{ key, clicks, impressions, ctr, position, path?, fileId? }]
  kind: { type: String, required: true }, // 'query' | 'page'
  truncated: { type: Boolean, default: false },
  formatters: { type: Object, required: true }, // { clicks, impressions, ctr, position }
  // Detailansicht (Suchanfragen einer Seite): ohne Aktionsspalte.
  plain: { type: Boolean, default: false },
})
const emit = defineEmits(['open-file', 'show-queries', 'inspect'])

const STEP = 50
const search = ref('')
const sortBy = ref('clicks')
const sortDesc = ref(true)
const limit = ref(STEP)

const COLUMNS = ['clicks', 'impressions', 'ctr', 'position']

// Bei Seiten zählt der Pfad innerhalb der Webseite — die Domain ist in jeder
// Zeile dieselbe und nähme nur Platz.
function text(row) {
  return props.kind === 'page' ? row.path || row.key : row.key
}

const filtered = computed(() => {
  const q = search.value.trim().toLowerCase()
  const list = q ? props.rows.filter((r) => text(r).toLowerCase().includes(q)) : props.rows.slice()
  const by = sortBy.value
  const dir = sortDesc.value ? -1 : 1
  return list.sort((a, b) => {
    if (by === 'key') return dir * text(a).localeCompare(text(b))
    return dir * ((a[by] ?? 0) - (b[by] ?? 0))
  })
})
const visible = computed(() => filtered.value.slice(0, limit.value))

// Neue Daten, Suche oder Sortierung: Anzeige wieder am Anfang.
watch([() => props.rows, search, sortBy, sortDesc], () => { limit.value = STEP })

function sort(column) {
  if (sortBy.value === column) {
    sortDesc.value = !sortDesc.value
    return
  }
  sortBy.value = column
  // Mengen absteigend; Text und Position (kleiner ist besser) aufsteigend.
  sortDesc.value = column !== 'key' && column !== 'position'
}
function sortIcon(column) {
  if (sortBy.value !== column) return null
  return sortDesc.value ? 'mdi-arrow-down' : 'mdi-arrow-up'
}
</script>

<template>
  <div class="gsc-table">
    <div class="gsc-table-bar">
      <v-text-field
        v-model="search"
        :placeholder="$t(`searchConsole.perf.search.${kind}`)"
        prepend-inner-icon="mdi-magnify"
        density="compact"
        variant="outlined"
        hide-details
        clearable
        class="gsc-table-search"
      />
      <span class="gsc-table-count">{{ $t('searchConsole.perf.rowCount', [filtered.length]) }}</span>
    </div>

    <p v-if="truncated" class="gsc-table-note">
      <v-icon icon="mdi-information-outline" size="14" />
      {{ $t('searchConsole.perf.truncated', [rows.length]) }}
    </p>

    <div v-if="!rows.length" class="gsc-table-empty">{{ $t('searchConsole.perf.noRows') }}</div>

    <table v-else>
      <thead>
        <tr>
          <th class="gsc-col-key">
            <button @click="sort('key')">
              {{ $t(`searchConsole.perf.column.${kind}`) }}
              <v-icon v-if="sortIcon('key')" :icon="sortIcon('key')" size="14" />
            </button>
          </th>
          <th v-for="c in COLUMNS" :key="c" class="gsc-col-num">
            <button @click="sort(c)">
              <v-icon v-if="sortIcon(c)" :icon="sortIcon(c)" size="14" />
              {{ $t(`searchConsole.perf.metric.${c}`) }}
            </button>
          </th>
          <th v-if="kind === 'page' && !plain" class="gsc-col-act" />
        </tr>
      </thead>
      <tbody>
        <tr v-for="row in visible" :key="row.key">
          <td class="gsc-col-key">
            <a v-if="kind === 'page'" :href="row.key" target="_blank" rel="noopener noreferrer" :title="row.key">
              {{ text(row) }}
            </a>
            <template v-else>
              {{ row.key }}
              <span v-if="row.missing" class="gsc-missing" :title="$t('searchConsole.gaps.missingHint')">
                {{ $t('searchConsole.gaps.missing') }}
              </span>
            </template>
          </td>
          <td v-for="c in COLUMNS" :key="c" class="gsc-col-num">{{ formatters[c](row[c]) }}</td>
          <td v-if="kind === 'page' && !plain" class="gsc-col-act">
            <button class="gsc-icon-btn" :title="$t('searchConsole.perf.showQueries')" @click="emit('show-queries', row)">
              <v-icon icon="mdi-text-search" size="16" />
            </button>
            <button class="gsc-icon-btn" :title="$t('searchConsole.perf.inspect')" @click="emit('inspect', row)">
              <v-icon icon="mdi-database-search-outline" size="16" />
            </button>
            <button
              class="gsc-icon-btn"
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

    <div v-if="filtered.length > limit" class="gsc-table-more">
      <button class="gsc-more-btn" @click="limit += STEP">
        {{ $t('searchConsole.perf.showMore', [Math.min(STEP, filtered.length - limit)]) }}
      </button>
    </div>
  </div>
</template>

<style scoped>
.gsc-table-bar {
  display: flex;
  align-items: center;
  gap: 12px;
  margin-bottom: 8px;
}
.gsc-table-search { max-width: 340px; }
.gsc-table-count { font-size: 0.8rem; color: var(--mint-text-muted); }
.gsc-table-note {
  display: flex;
  align-items: center;
  gap: 6px;
  font-size: 0.8rem;
  color: var(--mint-text-muted);
  margin: 0 0 8px;
}
.gsc-table-empty {
  padding: 24px 0;
  text-align: center;
  font-size: 0.88rem;
  color: var(--mint-text-muted);
}

table {
  width: 100%;
  border-collapse: collapse;
  font-size: 0.85rem;
}
th, td {
  padding: 5px 8px;
  border-bottom: 1px solid var(--mint-border);
}
th { font-weight: 600; font-size: 0.78rem; color: var(--mint-text-muted); }
th button {
  display: inline-flex;
  align-items: center;
  gap: 2px;
  background: none;
  border: none;
  padding: 0;
  font: inherit;
  color: inherit;
  cursor: pointer;
}
th button:hover { color: var(--mint-text); }
tbody tr:hover { background: var(--mint-row-hover); }

.gsc-col-key { text-align: left; word-break: break-word; }
.gsc-missing {
  display: inline-block;
  margin-left: 6px;
  padding: 0 6px;
  border: 1px solid var(--mint-border);
  border-radius: 10px;
  font-size: 0.72rem;
  color: var(--mint-text-muted);
  white-space: nowrap;
  cursor: help;
}
.gsc-col-key a { color: inherit; text-decoration: none; }
.gsc-col-key a:hover { text-decoration: underline; }
/* Zahlen rechtsbündig und mit gleich breiten Ziffern — so stehen die Stellen untereinander. */
.gsc-col-num {
  text-align: right;
  white-space: nowrap;
  font-variant-numeric: tabular-nums;
  width: 1%;
}
.gsc-col-act { text-align: right; white-space: nowrap; width: 1%; }

.gsc-icon-btn {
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
.gsc-icon-btn:hover:not(:disabled) { background: var(--mint-panel-hover); border-color: var(--mint-border); }
.gsc-icon-btn:disabled { color: #b6b6b3; cursor: default; }

.gsc-table-more { text-align: center; padding: 10px 0 2px; }
.gsc-more-btn {
  border: 1px solid var(--mint-border);
  border-radius: var(--mint-radius);
  background: #fff;
  padding: 4px 12px;
  font-size: 0.85rem;
  color: var(--mint-text);
  cursor: pointer;
}
.gsc-more-btn:hover { background: var(--mint-panel-hover); }
</style>
