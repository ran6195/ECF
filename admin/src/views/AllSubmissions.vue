<script setup>
import { ref, reactive, computed, watch, onMounted } from 'vue'
import { api } from '../api/client'
import { useToast } from '../composables/useToast'
import { useSubmissionsLive } from '../composables/useSubmissionsLive'

const toast = useToast()
const live = useSubmissionsLive()

const items = ref([])
const forms = ref([])
const pagination = ref({ page: 1, per_page: 25, total: 0, last_page: 1 })
const loading = ref(true)
const detail = ref(null)

const filters = reactive({
  q: '',
  form_id: '',
  origin: '',
  integration_status: '',
  date_from: '',
  date_to: '',
  per_page: 25,
})

const hasActiveFilters = computed(() => !!(
  filters.q.trim() ||
  filters.form_id ||
  filters.origin ||
  filters.integration_status ||
  filters.date_from ||
  filters.date_to
))

function buildQueryParams(page = 1, includePaging = true) {
  const params = new URLSearchParams()
  if (includePaging) {
    params.set('page', String(page))
    params.set('per_page', String(filters.per_page))
  }
  if (filters.q.trim()) params.set('q', filters.q.trim())
  if (filters.form_id) params.set('form_id', String(filters.form_id))
  if (filters.origin) params.set('origin', filters.origin)
  if (filters.integration_status) params.set('integration_status', filters.integration_status)
  if (filters.date_from) params.set('date_from', filters.date_from)
  if (filters.date_to) params.set('date_to', filters.date_to)
  return params.toString()
}

async function load(page = 1, { silent = false } = {}) {
  if (!silent) loading.value = true
  try {
    const qs = buildQueryParams(page, true)
    const res = await api.get(`/api/submissions?${qs}`)
    items.value = res.data.items || []
    pagination.value = res.data.pagination || { page: 1, per_page: filters.per_page, total: 0, last_page: 1 }
    if (Array.isArray(res.data.forms)) {
      forms.value = res.data.forms
    }
    if (page === 1 && !hasActiveFilters.value && items.value[0]?.id) {
      live.syncLatestId(items.value[0].id)
    }
  } catch (e) {
    if (!silent) toast.error(e.message || 'Errore nel caricamento delle submission.')
  } finally {
    if (!silent) loading.value = false
  }
}

function resetFilters() {
  filters.q = ''
  filters.form_id = ''
  filters.origin = ''
  filters.integration_status = ''
  filters.date_from = ''
  filters.date_to = ''
  load(1)
}

async function exportCsv() {
  try {
    const qs = buildQueryParams(1, false)
    const urlPath = qs ? `/api/submissions/export?${qs}` : '/api/submissions/export'
    const res = await api.get(urlPath, { raw: true })
    const blob = await res.blob()
    const url = URL.createObjectURL(blob)
    const a = document.createElement('a')
    a.href = url
    a.download = `submissions-tutte-${new Date().toISOString().slice(0, 10)}.csv`
    a.click()
    URL.revokeObjectURL(url)
    toast.success('Esportazione CSV avviata.')
  } catch (e) {
    toast.error(e.message || 'Errore durante l\'esportazione CSV.')
  }
}

// Restituisce fino a 3 coppie chiave/valore leggibili per la colonna Anteprima dati.
function previewEntries(payload) {
  if (!payload || typeof payload !== 'object') return []
  return Object.entries(payload)
    .filter(([, val]) => val !== null && val !== '' && (!Array.isArray(val) || val.length > 0))
    .slice(0, 3)
    .map(([key, val]) => {
      const text = Array.isArray(val) ? val.join(', ') : String(val)
      return {
        key,
        val: text.length > 48 ? text.slice(0, 48) + '…' : text,
      }
    })
}

function shortOrigin(url) {
  if (!url) return '—'
  try {
    const u = new URL(url)
    return u.hostname + (u.pathname && u.pathname !== '/' ? u.pathname : '')
  } catch {
    return url
  }
}

// Debounce sulla ricerca testuale, ricaricamento immediato sui selettori/date.
let searchTimer = null
watch(() => filters.q, () => {
  clearTimeout(searchTimer)
  searchTimer = setTimeout(() => load(1), 320)
})

watch(
  () => [filters.form_id, filters.origin, filters.integration_status, filters.date_from, filters.date_to, filters.per_page],
  () => load(1)
)

const pageNumbers = computed(() => {
  const cur = pagination.value.page
  const last = pagination.value.last_page
  const start = Math.max(1, cur - 2)
  const end = Math.min(last, cur + 2)
  const out = []
  for (let p = start; p <= end; p++) out.push(p)
  return out
})

// Quando il polling rileva nuove submission, aggiorna silenziosamente la tabella se siamo a pagina 1.
watch(() => live.liveTick.value, () => {
  if (pagination.value.page === 1) {
    load(1, { silent: true })
  }
})

onMounted(() => {
  live.clearUnread()
  load(1)
})
</script>

<template>
  <div class="container wide">
    <div class="page-head">
      <div>
        <h1>Tutte le submission</h1>
        <p>Vista aggregata di tutti gli invii ricevuti dai form, con filtri per form, periodo, testo ed esito integrazioni.</p>
      </div>
      <div class="flex wrap">
        <button
          type="button"
          class="btn secondary live-btn"
          :class="{ 'is-live': live.liveEnabled.value }"
          :title="live.liveEnabled.value ? 'Aggiornamento automatico ogni 10 secondi attivo (clicca per mettere in pausa)' : 'Aggiornamento automatico in pausa (clicca per riattivare)'"
          @click="live.toggleLive()"
        >
          <span class="live-dot" :class="{ active: live.liveEnabled.value }"></span>
          {{ live.liveEnabled.value ? 'Live (10s)' : 'Live in pausa' }}
        </button>
        <button type="button" class="btn secondary" @click="load(pagination.page)" :disabled="loading">Aggiorna</button>
        <button type="button" class="btn" @click="exportCsv">Esporta CSV</button>
      </div>
    </div>

    <!-- Barra filtri -->
    <div class="card filters-card">
      <div class="filters-grid">
        <div class="filter-field filter-search">
          <label class="field-label" for="sub-q">Ricerca</label>
          <input
            id="sub-q"
            v-model="filters.q"
            type="search"
            placeholder="Email, nome, testo payload, URL o IP..."
            @keyup.enter="load(1)"
          />
        </div>

        <div class="filter-field">
          <label class="field-label" for="sub-form">Form</label>
          <select id="sub-form" v-model="filters.form_id">
            <option value="">Tutti i form</option>
            <option v-for="f in forms" :key="f.id" :value="f.id">{{ f.name }}</option>
          </select>
        </div>

        <div class="filter-field">
          <label class="field-label" for="sub-origin">Origine dati</label>
          <select id="sub-origin" v-model="filters.origin">
            <option value="">Tutte</option>
            <option value="live">Solo nuove (ECF)</option>
            <option value="imported">Solo importate (storico)</option>
          </select>
        </div>

        <div class="filter-field">
          <label class="field-label" for="sub-int">Esito integrazioni</label>
          <select id="sub-int" v-model="filters.integration_status">
            <option value="">Tutti</option>
            <option value="errors">Solo con errori</option>
            <option value="ok">Senza errori</option>
          </select>
        </div>

        <div class="filter-field">
          <label class="field-label" for="sub-from">Dal</label>
          <input id="sub-from" v-model="filters.date_from" type="date" />
        </div>

        <div class="filter-field">
          <label class="field-label" for="sub-to">Al</label>
          <input id="sub-to" v-model="filters.date_to" type="date" />
        </div>

        <div class="filter-field filter-perpage">
          <label class="field-label" for="sub-pp">Righe</label>
          <select id="sub-pp" v-model.number="filters.per_page">
            <option :value="20">20</option>
            <option :value="25">25</option>
            <option :value="50">50</option>
            <option :value="100">100</option>
          </select>
        </div>
      </div>

      <div class="filters-meta">
        <span class="muted small">
          <strong>{{ pagination.total }}</strong> submission trovate
          <span v-if="hasActiveFilters">(filtri attivi)</span>
        </span>
        <button v-if="hasActiveFilters" type="button" class="btn small ghost" @click="resetFilters">
          Azzera filtri
        </button>
      </div>
    </div>

    <!-- Tabella risultati -->
    <div class="card" style="padding:0;overflow:hidden">
      <div v-if="loading" style="padding:28px 20px" class="muted">Caricamento...</div>

      <div v-else-if="!items.length" style="padding:36px 20px;text-align:center" class="muted">
        <strong>Nessuna submission trovata</strong>
        <p class="small" style="margin:4px 0 0">
          {{ hasActiveFilters ? 'Prova ad allargare o azzerare i filtri.' : 'Non sono ancora arrivati invii dai form.' }}
        </p>
      </div>

      <div v-else class="table-wrap">
        <table>
          <thead>
            <tr>
              <th>#</th>
              <th>Form</th>
              <th>Dati inviati</th>
              <th>Integrazioni</th>
              <th>Origine</th>
              <th>Data</th>
              <th></th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="s in items" :key="s.id" :class="{ 'is-new': live.recentIds.has(s.id) }">
              <td style="white-space:nowrap">
                <code>{{ s.id }}</code>
                <span v-if="s.is_imported" class="badge disabled" style="margin-left:6px" title="Record storico importato da CSV/JSON">Importato</span>
              </td>
              <td style="white-space:nowrap">
                <router-link
                  v-if="s.form"
                  :to="{ name: 'submissions', params: { id: s.form.id } }"
                  style="font-weight:700"
                >
                  {{ s.form.name }}
                </router-link>
                <span v-else class="muted">—</span>
              </td>
              <td>
                <div class="payload-preview">
                  <span v-for="entry in previewEntries(s.payload)" :key="entry.key" class="payload-chip">
                    <span class="payload-k">{{ entry.key }}:</span> {{ entry.val }}
                  </span>
                  <span v-if="!previewEntries(s.payload).length" class="muted small">—</span>
                </div>
              </td>
              <td>
                <div class="status-pills">
                  <span v-if="s.notify_sent_at" class="badge active" :title="`Notifica inviata: ${s.notify_sent_at}`">Notifica</span>
                  <span v-else-if="s.notify_error" class="badge error" :title="`Errore notifica: ${s.notify_error}`">Notifica</span>

                  <span v-if="s.autoresponder_sent_at" class="badge active" :title="`Conferma inviata: ${s.autoresponder_sent_at}`">Conferma</span>
                  <span v-else-if="s.autoresponder_error" class="badge error" :title="`Errore conferma: ${s.autoresponder_error}`">Conferma</span>

                  <span v-if="s.brevo_synced_at" class="badge active" :title="`Brevo sincronizzato: ${s.brevo_synced_at}`">Brevo</span>
                  <span v-else-if="s.brevo_sync_error" class="badge error" :title="`Errore Brevo: ${s.brevo_sync_error}`">Brevo</span>

                  <span
                    v-if="!s.notify_sent_at && !s.notify_error && !s.autoresponder_sent_at && !s.autoresponder_error && !s.brevo_synced_at && !s.brevo_sync_error"
                    class="muted small"
                  >—</span>
                </div>
              </td>
              <td class="small muted origin-cell" :title="s.source_url || ''">{{ shortOrigin(s.source_url) }}</td>
              <td class="small muted" style="white-space:nowrap">{{ s.created_at }}</td>
              <td>
                <button class="btn small ghost icon-btn" type="button" title="Dettaglio" aria-label="Dettaglio" @click="detail = s">
                  <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8Z" />
                    <circle cx="12" cy="12" r="3" />
                  </svg>
                </button>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <div v-if="pagination.last_page > 1" class="pager">
        <span class="muted small">
          Pagina {{ pagination.page }} di {{ pagination.last_page }} · {{ pagination.total }} totali
        </span>
        <div class="flex" style="gap:4px">
          <button class="btn small secondary" type="button" :disabled="pagination.page <= 1" @click="load(pagination.page - 1)">
            ← Prec
          </button>
          <button
            v-for="p in pageNumbers"
            :key="p"
            type="button"
            class="btn small"
            :class="p === pagination.page ? '' : 'secondary'"
            @click="load(p)"
          >
            {{ p }}
          </button>
          <button class="btn small secondary" type="button" :disabled="pagination.page >= pagination.last_page" @click="load(pagination.page + 1)">
            Succ →
          </button>
        </div>
      </div>
    </div>

    <!-- Modale dettaglio submission -->
    <div v-if="detail" class="modal-backdrop" @click.self="detail = null">
      <div class="modal card">
        <div class="flex between" style="margin-bottom:12px">
          <div>
            <div class="flex" style="gap:8px">
              <h3 style="margin:0">Submission #{{ detail.id }}</h3>
              <span v-if="detail.is_imported" class="badge disabled">Importato (storico)</span>
              <span v-else class="badge active">Nuovo (ECF)</span>
            </div>
            <div v-if="detail.form" class="muted small" style="margin-top:2px">
              Form:
              <router-link :to="{ name: 'form-edit', params: { id: detail.form.id } }">{{ detail.form.name }}</router-link>
              ·
              <router-link :to="{ name: 'submissions', params: { id: detail.form.id } }">Apri vista form</router-link>
            </div>
          </div>
          <button class="btn small ghost" type="button" @click="detail = null">✕</button>
        </div>
        <table>
          <tr v-for="(value, key) in detail.payload" :key="key">
            <th style="width:32%">{{ key }}</th>
            <td>{{ Array.isArray(value) ? value.join(', ') : value }}</td>
          </tr>
        </table>
        <div class="muted small" style="margin-top:12px">
          <div><strong>Origine:</strong> {{ detail.source_url || '—' }}</div>
          <div><strong>IP:</strong> {{ detail.ip || '—' }}</div>
          <div><strong>User agent:</strong> {{ detail.user_agent || '—' }}</div>
          <div><strong>Data:</strong> {{ detail.created_at }}</div>
        </div>
        <div
          v-if="detail.notify_sent_at || detail.notify_error || detail.autoresponder_sent_at || detail.autoresponder_error || detail.brevo_synced_at || detail.brevo_sync_error"
          class="status-box small"
        >
          <div v-if="detail.notify_sent_at"><strong>Notifica email:</strong> inviata il {{ detail.notify_sent_at }}</div>
          <div v-else-if="detail.notify_error" class="err-text"><strong>Notifica email (errore):</strong> {{ detail.notify_error }}</div>
          <div v-if="detail.autoresponder_sent_at"><strong>Conferma utente:</strong> inviata il {{ detail.autoresponder_sent_at }}</div>
          <div v-else-if="detail.autoresponder_error" class="err-text"><strong>Conferma utente (errore):</strong> {{ detail.autoresponder_error }}</div>
          <div v-if="detail.brevo_synced_at"><strong>Brevo:</strong> sincronizzato il {{ detail.brevo_synced_at }}</div>
          <div v-else-if="detail.brevo_sync_error" class="err-text"><strong>Brevo (errore):</strong> {{ detail.brevo_sync_error }}</div>
        </div>
      </div>
    </div>
  </div>
</template>

<style scoped>
.filters-card {
  padding: 14px 16px 12px;
}
.filters-grid {
  display: grid;
  grid-template-columns: minmax(190px, 1.5fr) minmax(140px, 1fr) minmax(145px, 0.9fr) minmax(135px, 0.85fr) 132px 132px 76px;
  gap: 10px;
  align-items: end;
}
.filter-field {
  min-width: 0;
}
.filters-meta {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-top: 10px;
  padding-top: 8px;
  border-top: 1px solid var(--ed-line-soft);
}
.table-wrap { overflow-x: auto; }
.payload-preview {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}
.payload-chip {
  display: inline-block;
  padding: 2px 7px;
  border-radius: var(--ed-r-sm);
  background: var(--ed-surface-alt);
  border: 1px solid var(--ed-line-soft);
  font-size: 12.5px;
  max-width: 280px;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.payload-k {
  font-weight: 700;
  color: var(--ed-muted);
}
.status-pills {
  display: flex;
  flex-wrap: wrap;
  gap: 4px;
}
.origin-cell {
  max-width: 190px;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.pager {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 10px;
  padding: 10px 14px;
  border-top: 1px solid var(--ed-line);
}
.modal-backdrop { position: fixed; inset: 0; background: rgba(10,16,22,.55); display: flex; align-items: center; justify-content: center; padding: 20px; z-index: 80; }
.modal { width: 100%; max-width: 600px; max-height: 85vh; overflow: auto; margin: 0; box-shadow: var(--ed-shadow-pop); }
.icon-btn { padding: 4px 6px; }
.status-box { margin-top: 12px; padding-top: 10px; border-top: 1px solid var(--ed-line); display: flex; flex-direction: column; gap: 4px; }
.err-text { color: var(--ed-high); }
tr.is-new td { background: var(--ed-brand-soft); transition: background 1.2s ease; }
.live-btn { gap: 7px; }
.live-dot {
  width: 8px;
  height: 8px;
  border-radius: 50%;
  background: var(--ed-faint);
  display: inline-block;
}
.live-dot.active {
  background: var(--ed-ok);
  box-shadow: 0 0 0 3px var(--ed-ok-bg);
  animation: ed-pulse 2s ease-in-out infinite;
}
@keyframes ed-pulse {
  0%, 100% { opacity: 1; }
  50% { opacity: .45; }
}

@media (max-width: 1100px) {
  .filters-grid {
    grid-template-columns: repeat(3, 1fr);
  }
}
@media (max-width: 680px) {
  .filters-grid {
    grid-template-columns: 1fr 1fr;
  }
  .filter-search {
    grid-column: 1 / -1;
  }
}
</style>
