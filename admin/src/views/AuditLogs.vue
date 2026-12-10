<script setup>
import { ref, reactive, computed, watch, onMounted, onUnmounted } from 'vue'
import { useRoute } from 'vue-router'
import { api } from '../api/client'
import { useAuth } from '../api/auth'
import { useToast } from '../composables/useToast'

const route = useRoute()
const { can } = useAuth()
const toast = useToast()

const items = ref([])
const forms = ref([])
const projects = ref([])
const categories = ref({
  access: 'Accesso',
  view: 'Visualizzazione',
  action: 'Azione',
  change: 'Modifica dati',
  publish: 'Pubblicazione',
  system: 'Sistema',
  security: 'Sicurezza / Anti-spam',
})
const outcomes = ref({
  ok: 'Riuscito',
  invalid: 'Non valido',
  denied: 'Negato',
  error: 'Errore',
})
const channels = ref({
  web: 'Web',
  api: 'API',
  console: 'Console',
})
const retentionMonths = ref(24)

const pagination = ref({ page: 1, per_page: 30, total: 0, last_page: 1 })
const loading = ref(true)
const pruning = ref(false)
const detail = ref(null)

// Aggiornamento live opzionale ogni 10 secondi (solo pagina 1, si ferma se tab nascosta).
const liveEnabled = ref(false)
const recentIds = reactive(new Set())
let latestId = 0
let liveTimer = null

const filters = reactive({
  user: typeof route.query.user === 'string' ? route.query.user : '',
  project_id: typeof route.query.project_id === 'string' ? route.query.project_id : '',
  form_id: typeof route.query.form_id === 'string' ? route.query.form_id : '',
  category: typeof route.query.category === 'string' ? route.query.category : '',
  outcome: typeof route.query.outcome === 'string' ? route.query.outcome : '',
  channel: typeof route.query.channel === 'string' ? route.query.channel : '',
  date_from: typeof route.query.date_from === 'string' ? route.query.date_from : '',
  date_to: typeof route.query.date_to === 'string' ? route.query.date_to : '',
  ip: typeof route.query.ip === 'string' ? route.query.ip : '',
  request_id: typeof route.query.request_id === 'string' ? route.query.request_id : '',
  per_page: 30,
})

const hasActiveFilters = computed(() => !!(
  filters.user.trim() ||
  filters.project_id ||
  filters.form_id ||
  filters.category ||
  filters.outcome ||
  filters.channel ||
  filters.date_from ||
  filters.date_to ||
  filters.ip.trim() ||
  filters.request_id.trim()
))

function buildQueryParams(page = 1, includePaging = true) {
  const params = new URLSearchParams()
  if (includePaging) {
    params.set('page', String(page))
    params.set('per_page', String(filters.per_page))
  }
  if (filters.user.trim()) params.set('user', filters.user.trim())
  if (filters.project_id) params.set('project_id', String(filters.project_id))
  if (filters.form_id) params.set('form_id', String(filters.form_id))
  if (filters.category) params.set('category', filters.category)
  if (filters.outcome) params.set('outcome', filters.outcome)
  if (filters.channel) params.set('channel', filters.channel)
  if (filters.date_from) params.set('date_from', filters.date_from)
  if (filters.date_to) params.set('date_to', filters.date_to)
  if (filters.ip.trim()) params.set('ip', filters.ip.trim())
  if (filters.request_id.trim()) params.set('request_id', filters.request_id.trim())
  return params.toString()
}

async function load(page = 1, { silent = false } = {}) {
  if (!silent) loading.value = true
  try {
    const qs = buildQueryParams(page, true)
    const res = await api.get(`/api/audit-logs?${qs}`)
    items.value = res.data.items || []
    pagination.value = res.data.pagination || { page: 1, per_page: filters.per_page, total: 0, last_page: 1 }

    const f = res.data.filters || {}
    if (Array.isArray(f.forms)) forms.value = f.forms
    if (Array.isArray(f.projects)) projects.value = f.projects
    if (f.categories) categories.value = f.categories
    if (f.outcomes) outcomes.value = f.outcomes
    if (f.channels) channels.value = f.channels
    if (f.retention_months) retentionMonths.value = f.retention_months

    if (page === 1 && items.value.length > 0) {
      const maxRowId = items.value.reduce((acc, row) => Math.max(acc, row.id || 0), 0)
      if (maxRowId > latestId) latestId = maxRowId
    }
  } catch (e) {
    if (!silent) toast.error(e.message || 'Errore nel caricamento del registro attività.')
  } finally {
    if (!silent) loading.value = false
  }
}

async function pollLatest() {
  if (!liveEnabled.value || document.visibilityState !== 'visible' || pagination.value.page !== 1) return
  if (latestId <= 0) return

  try {
    const qs = buildQueryParams(1, false)
    const sep = qs ? `${qs}&` : ''
    const res = await api.get(`/api/audit-logs/latest?${sep}since_id=${latestId}`)
    const incoming = res.data?.items || []
    if (res.data?.latest_id && res.data.latest_id > latestId) {
      latestId = res.data.latest_id
    }
    if (incoming.length > 0) {
      const existingIds = new Set(items.value.map((r) => r.id))
      const fresh = incoming.filter((r) => !existingIds.has(r.id))
      if (fresh.length > 0) {
        items.value = [...fresh, ...items.value].slice(0, filters.per_page)
        pagination.value.total += fresh.length
        for (const r of fresh) {
          recentIds.add(r.id)
          setTimeout(() => recentIds.delete(r.id), 6000)
        }
      }
    }
  } catch {
    // Polling silenzioso: ignora errori transitori.
  }
}

function toggleLive() {
  liveEnabled.value = !liveEnabled.value
  if (liveEnabled.value) {
    startLiveTimer()
    pollLatest()
  } else {
    stopLiveTimer()
  }
}

function startLiveTimer() {
  stopLiveTimer()
  liveTimer = setInterval(pollLatest, 10000)
}

function stopLiveTimer() {
  if (liveTimer) {
    clearInterval(liveTimer)
    liveTimer = null
  }
}

function onVisibilityChange() {
  if (document.visibilityState === 'visible' && liveEnabled.value) {
    pollLatest()
  }
}

let resettingFilters = false
function resetFilters() {
  clearTimeout(textTimer)
  resettingFilters = true
  filters.user = ''
  filters.project_id = ''
  filters.form_id = ''
  filters.category = ''
  filters.outcome = ''
  filters.channel = ''
  filters.date_from = ''
  filters.date_to = ''
  filters.ip = ''
  filters.request_id = ''
  Promise.resolve().then(() => { resettingFilters = false })
  load(1)
}

function filterByRequestId(reqId) {
  if (!reqId) return
  filters.request_id = reqId
  detail.value = null
}

function filterByIp(ip) {
  if (!ip) return
  filters.ip = ip
  detail.value = null
}

function filterByUser(term) {
  if (!term) return
  filters.user = term
  detail.value = null
}

function filterByForm(formId) {
  if (!formId) return
  filters.form_id = String(formId)
  detail.value = null
}

async function exportCsv() {
  try {
    const qs = buildQueryParams(1, false)
    const urlPath = qs ? `/api/audit-logs/export?${qs}` : '/api/audit-logs/export'
    const res = await api.get(urlPath, { raw: true })
    const blob = await res.blob()
    const url = URL.createObjectURL(blob)
    const a = document.createElement('a')
    a.href = url
    a.download = `registro-attivita-${new Date().toISOString().slice(0, 10)}.csv`
    a.click()
    URL.revokeObjectURL(url)
    toast.success('Esportazione CSV avviata.')
  } catch (e) {
    toast.error(e.message || 'Errore durante l\'esportazione CSV.')
  }
}

async function pruneOld() {
  const ok = window.confirm(
    `Eliminare definitivamente tutte le voci del registro più vecchie di ${retentionMonths.value} mesi?`
  )
  if (!ok) return

  pruning.value = true
  try {
    const res = await api.post('/api/audit-logs/prune')
    toast.success(res.message || 'Pulizia completata.')
    await load(1)
  } catch (e) {
    toast.error(e.message || 'Errore durante la pulizia del registro.')
  } finally {
    pruning.value = false
  }
}

async function copyText(text, label = 'Valore') {
  if (!text) return
  try {
    await navigator.clipboard.writeText(text)
    toast.success(`${label} copiato negli appunti.`)
  } catch {
    toast.error('Impossibile copiare negli appunti.')
  }
}

function formatDateParts(ts) {
  if (!ts) return { main: '—', ms: '' }
  const str = String(ts)
  const dot = str.indexOf('.')
  if (dot === -1) return { main: str, ms: '' }
  return { main: str.slice(0, dot), ms: str.slice(dot) }
}

function shortRequestId(id) {
  if (!id) return '—'
  return id.length > 10 ? id.slice(0, 10) + '…' : id
}

function categoryClass(cat) {
  switch (cat) {
    case 'access': return 'cat-access'
    case 'view': return 'cat-view'
    case 'action': return 'cat-action'
    case 'change': return 'cat-change'
    case 'publish': return 'cat-publish'
    case 'system': return 'cat-system'
    case 'security': return 'cat-security'
    default: return 'cat-view'
  }
}

function outcomeClass(out) {
  switch (out) {
    case 'ok': return 'active'
    case 'invalid':
    case 'expired':
    case 'throttled': return 'draft'
    case 'not_found': return 'disabled'
    case 'denied':
    case 'error': return 'error'
    default: return 'disabled'
  }
}

// Costruisce le righe del diff Prima/Dopo quando properties contiene old e/o new.
const detailDiffRows = computed(() => {
  const props = detail.value?.properties
  if (!props || typeof props !== 'object') return []
  const oldObj = props.old && typeof props.old === 'object' ? props.old : null
  const newObj = props.new && typeof props.new === 'object' ? props.new : null
  if (!oldObj && !newObj) return []

  const keys = Array.from(new Set([
    ...(oldObj ? Object.keys(oldObj) : []),
    ...(newObj ? Object.keys(newObj) : []),
  ]))

  return keys.map((key) => ({
    key,
    hasOld: oldObj !== null && Object.prototype.hasOwnProperty.call(oldObj, key),
    oldVal: oldObj ? oldObj[key] : undefined,
    hasNew: newObj !== null && Object.prototype.hasOwnProperty.call(newObj, key),
    newVal: newObj ? newObj[key] : undefined,
  }))
})

const detailExtraProps = computed(() => {
  const props = detail.value?.properties
  if (!props || typeof props !== 'object') return null
  const copy = {}
  for (const [k, v] of Object.entries(props)) {
    if (k === 'old' || k === 'new' || k === 'input' || k === 'errors') continue
    copy[k] = v
  }
  return Object.keys(copy).length > 0 ? copy : null
})

function formatValue(val) {
  if (val === undefined) return '—'
  if (val === null) return 'null'
  if (typeof val === 'boolean') return val ? 'Sì' : 'No'
  if (typeof val === 'object') return JSON.stringify(val, null, 2)
  if (val === '') return '(vuoto)'
  return String(val)
}

// Debounce sui campi testuali, caricamento immediato sui selettori/date.
let textTimer = null
watch(
  () => [filters.user, filters.ip, filters.request_id],
  () => {
    if (resettingFilters) return
    clearTimeout(textTimer)
    textTimer = setTimeout(() => load(1), 550)
  }
)

watch(
  () => [filters.project_id, filters.form_id, filters.category, filters.outcome, filters.channel, filters.date_from, filters.date_to, filters.per_page],
  () => {
    if (resettingFilters) return
    load(1)
  }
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

onMounted(() => {
  load(1)
  document.addEventListener('visibilitychange', onVisibilityChange)
})

onUnmounted(() => {
  clearTimeout(textTimer)
  stopLiveTimer()
  document.removeEventListener('visibilitychange', onVisibilityChange)
})
</script>

<template>
  <div class="container wide">
    <div class="page-head">
      <div>
        <h1>Registro attività</h1>
        <p>
          Tracciamento di accessi, visualizzazioni, azioni e modifiche dati nell'applicazione.
          Visibile solo ai Super Admin · conservazione {{ retentionMonths }} mesi.
        </p>
      </div>
      <div class="flex wrap">
        <button
          type="button"
          class="btn secondary live-btn"
          :class="{ 'is-live': liveEnabled }"
          :title="liveEnabled ? 'Aggiornamento automatico ogni 10 secondi attivo' : 'Attiva aggiornamento automatico ogni 10 secondi'"
          @click="toggleLive"
        >
          <span class="live-dot" :class="{ active: liveEnabled }"></span>
          {{ liveEnabled ? 'Live (10s)' : 'Live off' }}
        </button>
        <button type="button" class="btn secondary" :disabled="loading" @click="load(pagination.page)">
          Aggiorna
        </button>
        <button v-if="can('prune_audit_logs')" type="button" class="btn secondary" :disabled="pruning" @click="pruneOld">
          {{ pruning ? 'Pulizia...' : `Pulisci > ${retentionMonths} mesi` }}
        </button>
        <button type="button" class="btn" @click="exportCsv">
          Esporta CSV
        </button>
      </div>
    </div>

    <!-- Barra filtri -->
    <div class="card filters-card">
      <div class="filters-grid">
        <div class="filter-field">
          <label class="field-label" for="au-user">Utente</label>
          <input
            id="au-user"
            v-model="filters.user"
            type="search"
            placeholder="Nome o email..."
            @keyup.enter="load(1)"
          />
        </div>

        <div v-if="projects.length" class="filter-field">
          <label class="field-label" for="au-project">Progetto</label>
          <select id="au-project" v-model="filters.project_id">
            <option value="">Tutti i progetti</option>
            <option v-for="p in projects" :key="p.id" :value="String(p.id)">{{ p.name }}</option>
            <option value="none">Senza progetto</option>
          </select>
        </div>

        <div class="filter-field">
          <label class="field-label" for="au-form">Form</label>
          <select id="au-form" v-model="filters.form_id">
            <option value="">Tutti i form</option>
            <option v-for="f in forms" :key="f.id" :value="String(f.id)">{{ f.name }}</option>
          </select>
        </div>

        <div class="filter-field">
          <label class="field-label" for="au-cat">Categoria</label>
          <select id="au-cat" v-model="filters.category">
            <option value="">Tutte</option>
            <option v-for="(label, key) in categories" :key="key" :value="key">{{ label }}</option>
          </select>
        </div>

        <div class="filter-field">
          <label class="field-label" for="au-out">Esito</label>
          <select id="au-out" v-model="filters.outcome">
            <option value="">Tutti</option>
            <option v-for="(label, key) in outcomes" :key="key" :value="key">{{ label }}</option>
          </select>
        </div>

        <div class="filter-field">
          <label class="field-label" for="au-chan">Canale</label>
          <select id="au-chan" v-model="filters.channel">
            <option value="">Tutti</option>
            <option v-for="(label, key) in channels" :key="key" :value="key">{{ label }}</option>
          </select>
        </div>

        <div class="filter-field">
          <label class="field-label" for="au-from">Dal</label>
          <input id="au-from" v-model="filters.date_from" type="date" />
        </div>

        <div class="filter-field">
          <label class="field-label" for="au-to">Al</label>
          <input id="au-to" v-model="filters.date_to" type="date" />
        </div>

        <div class="filter-field">
          <label class="field-label" for="au-ip">IP</label>
          <input
            id="au-ip"
            v-model="filters.ip"
            type="search"
            placeholder="es. 192.168.1.1"
            @keyup.enter="load(1)"
          />
        </div>

        <div class="filter-field">
          <label class="field-label" for="au-req">Request ID</label>
          <input
            id="au-req"
            v-model="filters.request_id"
            type="search"
            placeholder="ULID richiesta..."
            @keyup.enter="load(1)"
          />
        </div>

        <div class="filter-field">
          <label class="field-label" for="au-pp">Righe</label>
          <select id="au-pp" v-model.number="filters.per_page">
            <option :value="20">20</option>
            <option :value="30">30</option>
            <option :value="50">50</option>
            <option :value="100">100</option>
          </select>
        </div>
      </div>

      <div class="filters-meta">
        <div class="flex wrap" style="gap:8px;align-items:center">
          <span class="muted small">
            <strong>{{ pagination.total }}</strong> eventi registrati
            <span v-if="hasActiveFilters">(filtri attivi)</span>
          </span>
          <span v-if="filters.request_id.trim()" class="active-chip">
            Richiesta: <code>{{ shortRequestId(filters.request_id.trim()) }}</code>
            <button type="button" aria-label="Rimuovi filtro richiesta" @click="filters.request_id = ''">✕</button>
          </span>
          <span v-if="filters.ip.trim()" class="active-chip">
            IP: <code>{{ filters.ip.trim() }}</code>
            <button type="button" aria-label="Rimuovi filtro IP" @click="filters.ip = ''">✕</button>
          </span>
        </div>
        <button v-if="hasActiveFilters" type="button" class="btn small ghost" @click="resetFilters">
          Azzera filtri
        </button>
      </div>
    </div>

    <!-- Tabella eventi -->
    <div class="card" style="padding:0;overflow:hidden">
      <div v-if="loading" style="padding:28px 20px" class="muted">Caricamento...</div>

      <div v-else-if="!items.length" style="padding:36px 20px;text-align:center" class="muted">
        <strong>Nessun evento trovato</strong>
        <p class="small" style="margin:4px 0 0">
          {{ hasActiveFilters ? 'Prova ad allargare o azzerare i filtri.' : 'Non ci sono ancora eventi nel registro.' }}
        </p>
      </div>

      <div v-else class="table-wrap">
        <table class="audit-table">
          <thead>
            <tr>
              <th>Data/ora</th>
              <th>Categoria</th>
              <th>Azione</th>
              <th>Utente</th>
              <th>Contesto / Oggetto</th>
              <th>Esito</th>
              <th>Durata</th>
              <th>IP</th>
              <th>Richiesta</th>
              <th></th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="row in items" :key="row.id" :class="{ 'is-new': recentIds.has(row.id) }">
              <td class="ts-cell">
                <span>{{ formatDateParts(row.created_at).main }}</span><span class="ts-ms">{{ formatDateParts(row.created_at).ms }}</span>
              </td>
              <td>
                <span class="cat-pill" :class="categoryClass(row.category)">
                  <span class="cat-dot"></span>
                  {{ row.category_label }}
                </span>
              </td>
              <td>
                <div class="action-title">{{ row.action_label }}</div>
                <div class="action-sub">
                  <span v-if="row.method" class="http-tag">{{ row.method }}</span>
                  <span v-if="row.status" class="http-status" :class="{ 'is-err': row.status >= 400 }">{{ row.status }}</span>
                  <code>{{ row.action }}</code>
                </div>
              </td>
              <td>
                <template v-if="row.user_name || row.user_email">
                  <button
                    type="button"
                    class="link-filter"
                    :title="`Filtra per ${row.user_email || row.user_name}`"
                    @click="filterByUser(row.user_email || row.user_name)"
                  >
                    {{ row.user_name || row.user_email }}
                  </button>
                  <div class="user-sub">
                    <span v-if="row.user_email && row.user_name !== row.user_email" class="muted">{{ row.user_email }}</span>
                    <span v-if="row.user_role_label" class="role-chip">{{ row.user_role_label }}</span>
                  </div>
                </template>
                <span v-else class="muted small">
                  {{ row.channel === 'console' ? 'Sistema (CLI)' : 'Anonimo' }}
                </span>
              </td>
              <td>
                <div class="context-cell">
                  <button
                    v-if="row.form_id"
                    type="button"
                    class="link-filter"
                    style="font-size:12.5px"
                    :title="`Filtra per form ${row.form_name}`"
                    @click="filterByForm(row.form_id)"
                  >
                    {{ row.form_name }}
                  </button>
                  <div v-if="row.subject_type_label || row.subject_label" class="small muted">
                    <span v-if="row.subject_type_label">{{ row.subject_type_label }}</span>
                    <span v-if="row.subject_label"> · <strong style="color:var(--ed-fg)">{{ row.subject_label }}</strong></span>
                    <span v-else-if="row.subject_id"> #{{ row.subject_id }}</span>
                  </div>
                  <span v-if="!row.form_id && !row.subject_type_label && !row.subject_label" class="muted small">—</span>
                </div>
              </td>
              <td>
                <span class="badge" :class="outcomeClass(row.outcome)">
                  {{ row.outcome_label }}
                </span>
              </td>
              <td class="small muted mono" style="white-space:nowrap">
                {{ row.duration_ms !== null && row.duration_ms !== undefined ? `${row.duration_ms} ms` : '—' }}
              </td>
              <td>
                <button
                  v-if="row.ip"
                  type="button"
                  class="mono-filter"
                  :title="`Filtra per IP ${row.ip}`"
                  @click="filterByIp(row.ip)"
                >
                  {{ row.ip }}
                </button>
                <span v-else class="muted small">—</span>
              </td>
              <td>
                <button
                  v-if="row.request_id"
                  type="button"
                  class="mono-filter"
                  :title="`Filtra tutta la richiesta ${row.request_id}`"
                  @click="filterByRequestId(row.request_id)"
                >
                  {{ shortRequestId(row.request_id) }}
                </button>
                <span v-else class="muted small">—</span>
              </td>
              <td>
                <button
                  class="btn small ghost icon-btn"
                  type="button"
                  title="Dettaglio evento"
                  aria-label="Dettaglio evento"
                  @click="detail = row"
                >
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

    <!-- Modale dettaglio evento -->
    <div v-if="detail" class="modal-backdrop" @click.self="detail = null">
      <div class="modal card detail-modal">
        <div class="flex between" style="gap:12px;margin-bottom:14px;align-items:flex-start">
          <div>
            <div class="flex wrap" style="gap:6px;margin-bottom:6px">
              <span class="cat-pill" :class="categoryClass(detail.category)">
                <span class="cat-dot"></span>
                {{ detail.category_label }}
              </span>
              <span class="badge" :class="outcomeClass(detail.outcome)">{{ detail.outcome_label }}</span>
              <span class="role-chip">{{ detail.channel_label }}</span>
            </div>
            <h3 style="margin:0">{{ detail.action_label }}</h3>
            <div class="muted small mono" style="margin-top:2px">
              #{{ detail.id }} · {{ detail.action }} · {{ detail.created_at }} (Europe/Rome)
            </div>
          </div>
          <button class="btn small ghost" type="button" aria-label="Chiudi" @click="detail = null">✕</button>
        </div>

        <!-- Azioni rapide di correlazione -->
        <div class="quick-actions">
          <button
            v-if="detail.request_id"
            type="button"
            class="btn small secondary"
            @click="filterByRequestId(detail.request_id)"
          >
            Filtra richiesta
          </button>
          <button
            v-if="detail.request_id"
            type="button"
            class="btn small secondary"
            @click="copyText(detail.request_id, 'Request ID')"
          >
            Copia Request ID
          </button>
          <button
            v-if="detail.ip"
            type="button"
            class="btn small secondary"
            @click="filterByIp(detail.ip)"
          >
            Filtra IP
          </button>
          <button
            v-if="detail.user_email || detail.user_name"
            type="button"
            class="btn small secondary"
            @click="filterByUser(detail.user_email || detail.user_name)"
          >
            Filtra utente
          </button>
        </div>

        <!-- Metadati -->
        <div class="detail-grid">
          <div class="detail-kv">
            <span class="detail-k">Request ID</span>
            <code class="detail-v">{{ detail.request_id }}</code>
          </div>
          <div class="detail-kv">
            <span class="detail-k">Utente</span>
            <span class="detail-v">
              <template v-if="detail.user_name || detail.user_email">
                <strong>{{ detail.user_name || '—' }}</strong>
                <span v-if="detail.user_email" class="muted"> ({{ detail.user_email }})</span>
                <span v-if="detail.user_role_label" class="role-chip" style="margin-left:6px">{{ detail.user_role_label }}</span>
              </template>
              <span v-else class="muted">{{ detail.channel === 'console' ? 'Sistema (CLI)' : 'Anonimo' }}</span>
            </span>
          </div>
          <div v-if="detail.form_id" class="detail-kv">
            <span class="detail-k">Form</span>
            <span class="detail-v">
              <router-link :to="{ name: 'form-edit', params: { id: detail.form_id } }" @click="detail = null">
                {{ detail.form_name }} (#{{ detail.form_id }})
              </router-link>
            </span>
          </div>
          <div v-if="detail.subject_type || detail.subject_label" class="detail-kv">
            <span class="detail-k">Oggetto</span>
            <span class="detail-v">
              {{ detail.subject_type_label || detail.subject_type }}
              <span v-if="detail.subject_id" class="muted"> #{{ detail.subject_id }}</span>
              <span v-if="detail.subject_label"> — <strong>{{ detail.subject_label }}</strong></span>
            </span>
          </div>
          <div v-if="detail.method || detail.url" class="detail-kv detail-kv-full">
            <span class="detail-k">Richiesta HTTP</span>
            <span class="detail-v mono" style="word-break:break-all">
              <span v-if="detail.method" class="http-tag">{{ detail.method }}</span>
              <span v-if="detail.status" class="http-status" :class="{ 'is-err': detail.status >= 400 }">{{ detail.status }}</span>
              {{ detail.url || '—' }}
              <span v-if="detail.duration_ms !== null && detail.duration_ms !== undefined" class="muted">
                · {{ detail.duration_ms }} ms
              </span>
            </span>
          </div>
          <div class="detail-kv">
            <span class="detail-k">Indirizzo IP</span>
            <code class="detail-v">{{ detail.ip || '—' }}</code>
          </div>
          <div class="detail-kv">
            <span class="detail-k">User Agent</span>
            <span class="detail-v small muted" style="word-break:break-word">{{ detail.user_agent || '—' }}</span>
          </div>
        </div>

        <!-- Diff Prima / Dopo -->
        <div v-if="detailDiffRows.length" class="detail-section">
          <div class="detail-section-title">Modifiche ai campi (Prima / Dopo)</div>
          <div class="table-wrap">
            <table class="diff-table">
              <thead>
                <tr>
                  <th style="width:24%">Campo</th>
                  <th style="width:38%">Prima</th>
                  <th style="width:38%">Dopo</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="diff in detailDiffRows" :key="diff.key">
                  <td><code>{{ diff.key }}</code></td>
                  <td class="diff-old">
                    <pre v-if="diff.hasOld">{{ formatValue(diff.oldVal) }}</pre>
                    <span v-else class="muted">—</span>
                  </td>
                  <td class="diff-new">
                    <pre v-if="diff.hasNew">{{ formatValue(diff.newVal) }}</pre>
                    <span v-else class="muted">—</span>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>

        <!-- Errori di validazione -->
        <div v-if="detail.properties?.errors?.length" class="detail-section">
          <div class="detail-section-title">Campi con errore di validazione</div>
          <div class="flex wrap" style="gap:6px">
            <span v-for="field in detail.properties.errors" :key="field" class="badge error">
              {{ field }}
            </span>
          </div>
        </div>

        <!-- Input sanitizzato -->
        <div v-if="detail.properties?.input && Object.keys(detail.properties.input).length" class="detail-section">
          <div class="detail-section-title">Input richiesta (sanitizzato)</div>
          <div class="table-wrap">
            <table class="diff-table">
              <tbody>
                <tr v-for="(val, key) in detail.properties.input" :key="key">
                  <th style="width:28%"><code>{{ key }}</code></th>
                  <td><pre>{{ formatValue(val) }}</pre></td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>

        <!-- Altri dettagli JSON -->
        <div v-if="detailExtraProps" class="detail-section">
          <div class="detail-section-title">Dettagli aggiuntivi</div>
          <pre class="json-box">{{ JSON.stringify(detailExtraProps, null, 2) }}</pre>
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
  grid-template-columns: repeat(5, minmax(0, 1fr));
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
  flex-wrap: wrap;
  gap: 8px;
  margin-top: 10px;
  padding-top: 8px;
  border-top: 1px solid var(--ed-line-soft);
}
.active-chip {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  padding: 2px 8px;
  border-radius: var(--ed-r-pill);
  background: var(--ed-brand-soft);
  color: var(--ed-brand);
  font-size: 12px;
  font-weight: 600;
}
.active-chip button {
  border: 0;
  background: transparent;
  color: inherit;
  cursor: pointer;
  padding: 0 2px;
  font-size: 11px;
  line-height: 1;
}

.table-wrap { overflow-x: auto; }
.audit-table td { vertical-align: top; }

.ts-cell {
  white-space: nowrap;
  font-family: var(--ed-mono);
  font-size: 12px;
  color: var(--ed-fg);
}
.ts-ms {
  color: var(--ed-faint);
  font-size: 11px;
}

.cat-pill {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 2px 9px;
  border-radius: var(--ed-r-pill);
  font-size: 11.5px;
  font-weight: 700;
  white-space: nowrap;
  border: 1px solid var(--ed-line);
  background: var(--ed-surface-alt);
  color: var(--ed-fg);
}
.cat-dot {
  width: 6px;
  height: 6px;
  border-radius: 50%;
  background: var(--ed-muted);
}
.cat-access { background: var(--ed-info-bg); color: var(--ed-info); border-color: transparent; }
.cat-access .cat-dot { background: var(--ed-info); }
.cat-view { background: var(--ed-surface-alt); color: var(--ed-muted); border-color: var(--ed-line); }
.cat-view .cat-dot { background: var(--ed-muted); }
.cat-action { background: var(--ed-brand-soft); color: var(--ed-brand); border-color: transparent; }
.cat-action .cat-dot { background: var(--ed-brand); }
.cat-change { background: var(--ed-mid-bg); color: var(--ed-mid); border-color: transparent; }
.cat-change .cat-dot { background: var(--ed-mid); }
.cat-publish { background: var(--ed-ok-bg); color: var(--ed-ok); border-color: transparent; }
.cat-publish .cat-dot { background: var(--ed-ok); }
.cat-system { background: var(--ed-surface-alt); color: var(--ed-fg); border-color: var(--ed-line); }
.cat-system .cat-dot { background: var(--ed-fg); }
.cat-security { background: var(--ed-high-bg); color: var(--ed-high); border-color: transparent; }
.cat-security .cat-dot { background: var(--ed-high); }

.action-title {
  font-weight: 600;
  color: var(--ed-fg);
  line-height: 1.3;
}
.action-sub {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 5px;
  margin-top: 3px;
  font-size: 11.5px;
  color: var(--ed-muted);
}
.action-sub code {
  font-size: 11px;
  color: var(--ed-muted);
  background: transparent;
  padding: 0;
}
.http-tag {
  display: inline-block;
  padding: 0 5px;
  border-radius: 4px;
  background: var(--ed-surface-alt);
  border: 1px solid var(--ed-line);
  font-family: var(--ed-mono);
  font-size: 10.5px;
  font-weight: 700;
  color: var(--ed-fg);
}
.http-status {
  font-family: var(--ed-mono);
  font-size: 11px;
  font-weight: 700;
  color: var(--ed-ok);
}
.http-status.is-err {
  color: var(--ed-high);
}

.link-filter {
  border: 0;
  background: transparent;
  padding: 0;
  margin: 0;
  text-align: left;
  font: inherit;
  font-weight: 600;
  color: var(--ed-brand);
  cursor: pointer;
}
.link-filter:hover {
  text-decoration: underline;
}
.user-sub {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 5px;
  margin-top: 2px;
  font-size: 11.5px;
}
.role-chip {
  display: inline-block;
  padding: 1px 6px;
  border-radius: var(--ed-r-sm);
  background: var(--ed-surface-alt);
  border: 1px solid var(--ed-line);
  font-size: 10.5px;
  font-weight: 700;
  color: var(--ed-muted);
}
.context-cell {
  max-width: 240px;
}

.mono { font-family: var(--ed-mono); }
.mono-filter {
  border: 1px solid var(--ed-line);
  background: var(--ed-surface-alt);
  color: var(--ed-fg);
  border-radius: var(--ed-r-sm);
  padding: 2px 6px;
  font-family: var(--ed-mono);
  font-size: 11.5px;
  cursor: pointer;
  white-space: nowrap;
  transition: border-color .12s, color .12s;
}
.mono-filter:hover {
  border-color: var(--ed-brand);
  color: var(--ed-brand);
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

.modal-backdrop {
  position: fixed;
  inset: 0;
  background: rgba(10, 16, 22, .55);
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 20px;
  z-index: 80;
}
.detail-modal {
  width: 100%;
  max-width: 780px;
  max-height: 88vh;
  overflow: auto;
  margin: 0;
  box-shadow: var(--ed-shadow-pop);
}
.quick-actions {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
  margin-bottom: 14px;
  padding-bottom: 12px;
  border-bottom: 1px solid var(--ed-line-soft);
}
.detail-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 10px 16px;
  margin-bottom: 14px;
}
.detail-kv {
  display: flex;
  flex-direction: column;
  gap: 2px;
  min-width: 0;
}
.detail-kv-full {
  grid-column: 1 / -1;
}
.detail-k {
  font-size: 11px;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: .04em;
  color: var(--ed-muted);
}
.detail-v {
  font-size: 13px;
  color: var(--ed-fg);
}
.detail-section {
  margin-top: 14px;
  padding-top: 12px;
  border-top: 1px solid var(--ed-line);
}
.detail-section-title {
  font-size: 12px;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: .04em;
  color: var(--ed-muted);
  margin-bottom: 8px;
}

.diff-table {
  width: 100%;
  border-collapse: collapse;
  font-size: 12.5px;
}
.diff-table th,
.diff-table td {
  padding: 7px 9px;
  border-bottom: 1px solid var(--ed-line-soft);
  vertical-align: top;
  text-align: left;
}
.diff-table pre {
  margin: 0;
  white-space: pre-wrap;
  word-break: break-word;
  font-family: var(--ed-mono);
  font-size: 12px;
}
.diff-old {
  background: var(--ed-high-bg);
}
.diff-new {
  background: var(--ed-ok-bg);
}
.json-box {
  margin: 0;
  padding: 10px 12px;
  border-radius: var(--ed-r-md);
  background: var(--ed-surface-alt);
  border: 1px solid var(--ed-line);
  font-family: var(--ed-mono);
  font-size: 12px;
  white-space: pre-wrap;
  word-break: break-word;
  max-height: 260px;
  overflow: auto;
}

.icon-btn { padding: 4px 6px; }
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

@media (max-width: 1180px) {
  .filters-grid {
    grid-template-columns: repeat(3, minmax(0, 1fr));
  }
}
@media (max-width: 720px) {
  .filters-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
  .detail-grid {
    grid-template-columns: 1fr;
  }
}
</style>
