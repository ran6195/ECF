<script setup>
import { ref, computed, watch, onMounted } from 'vue'
import { useRoute } from 'vue-router'
import { api } from '../api/client'
import { useAuth } from '../api/auth'
import { useToast } from '../composables/useToast'
import { useSubmissionsLive } from '../composables/useSubmissionsLive'
import SubmissionImportModal from '../components/SubmissionImportModal.vue'
import SubmissionFiles from '../components/SubmissionFiles.vue'

const route = useRoute()
const { can } = useAuth()
const toast = useToast()
const live = useSubmissionsLive()
const formId = route.params.id

const items = ref([])
const fields = ref([])
const formName = ref('')
const pagination = ref({ page: 1, per_page: 20, total: 0, last_page: 1 })
const counts = ref({ all: 0, live: 0, imported: 0, trashed: 0 })
const originFilter = ref('') // '' | 'live' | 'imported'
const trashView = ref(false)
const selectedIds = ref([])
const busyAction = ref(false)
const loading = ref(true)
const detail = ref(null)
const importModalOpen = ref(false)
const brevoEnabled = ref(false)
const notifyEnabled = ref(false)
const autoresponderEnabled = ref(false)

const canDelete = computed(() => can('delete_submissions'))
const allPageSelected = computed(() =>
  items.value.length > 0 && items.value.every((s) => selectedIds.value.includes(s.id))
)

async function load(page = 1, { silent = false } = {}) {
  if (!silent) loading.value = true
  try {
    const qs = new URLSearchParams({ page: String(page), per_page: '20' })
    if (trashView.value && canDelete.value) {
      qs.set('trashed', 'only')
    } else if (originFilter.value) {
      qs.set('origin', originFilter.value)
    }
    const res = await api.get(`/api/forms/${formId}/submissions?${qs.toString()}`)
    items.value = res.data.items
    fields.value = res.data.fields
    formName.value = res.data.form_name || ''
    pagination.value = res.data.pagination
    if (res.data.counts) {
      counts.value = { all: 0, live: 0, imported: 0, trashed: 0, ...res.data.counts }
    }
    brevoEnabled.value = !!res.data.brevo_enabled
    notifyEnabled.value = !!res.data.notify_enabled
    autoresponderEnabled.value = !!res.data.autoresponder_enabled
    if (!silent) selectedIds.value = []
  } catch (e) {
    if (!silent) toast.error(e.message || 'Errore nel caricamento delle submission.')
  } finally {
    if (!silent) loading.value = false
  }
}

function setOriginFilter(val) {
  if (!trashView.value && originFilter.value === val) return
  trashView.value = false
  originFilter.value = val
  selectedIds.value = []
  load(1)
}

function openTrashView() {
  if (trashView.value) return
  trashView.value = true
  originFilter.value = ''
  selectedIds.value = []
  load(1)
}

function toggleSelectAll() {
  if (allPageSelected.value) {
    selectedIds.value = []
  } else {
    selectedIds.value = items.value.map((s) => s.id)
  }
}

function toggleSelectOne(id) {
  const idx = selectedIds.value.indexOf(id)
  if (idx >= 0) selectedIds.value.splice(idx, 1)
  else selectedIds.value.push(id)
}

async function archiveOne(s) {
  if (!confirm(`Archiviare la submission #${s.id} nel cestino? Non verrà eliminata definitivamente e potrà essere consultata o ripristinata in qualsiasi momento.`)) {
    return
  }
  busyAction.value = true
  try {
    await api.del(`/api/submissions/${s.id}`)
    toast.success(`Submission #${s.id} archiviata nel cestino.`)
    if (detail.value?.id === s.id) detail.value = null
    await load(pagination.value.page)
  } catch (e) {
    toast.error(e.message || 'Impossibile archiviare la submission.')
  } finally {
    busyAction.value = false
  }
}

async function restoreOne(s) {
  busyAction.value = true
  try {
    await api.post(`/api/submissions/${s.id}/restore`)
    toast.success(`Submission #${s.id} ripristinata.`)
    if (detail.value?.id === s.id) detail.value = null
    await load(pagination.value.page)
  } catch (e) {
    toast.error(e.message || 'Impossibile ripristinare la submission.')
  } finally {
    busyAction.value = false
  }
}

async function bulkArchive() {
  if (!selectedIds.value.length) return
  const n = selectedIds.value.length
  if (!confirm(`Archiviare ${n} submission selezionate nel cestino? Resteranno sempre consultabili e ripristinabili.`)) {
    return
  }
  busyAction.value = true
  try {
    const res = await api.post('/api/submissions/bulk-delete', { ids: [...selectedIds.value] })
    toast.success(res.message || 'Submission archiviate.')
    selectedIds.value = []
    await load(1)
  } catch (e) {
    toast.error(e.message || 'Impossibile archiviare le submission selezionate.')
  } finally {
    busyAction.value = false
  }
}

async function bulkRestore() {
  if (!selectedIds.value.length) return
  busyAction.value = true
  try {
    const res = await api.post('/api/submissions/bulk-restore', { ids: [...selectedIds.value] })
    toast.success(res.message || 'Submission ripristinate.')
    selectedIds.value = []
    await load(1)
  } catch (e) {
    toast.error(e.message || 'Impossibile ripristinare le submission selezionate.')
  } finally {
    busyAction.value = false
  }
}

// Click sulla riga = apri dettaglio, tranne su checkbox, pulsanti e link.
function openRow(event, s) {
  if (event.target.closest('button, input, a, label')) return
  detail.value = s
}

function cell(payload, key, type) {
  const v = payload?.[key]
  // Campo file: in lista basta il conteggio, i file si vedono nel dettaglio.
  if (type === 'file') {
    const n = Array.isArray(v) ? v.length : 0
    return n ? `📎 ${n} file` : ''
  }
  if (Array.isArray(v)) return v.join(', ')
  return v ?? ''
}

const fileLabels = computed(() => Object.fromEntries(fields.value.filter((f) => f.type === 'file').map((f) => [f.key, f.label])))

async function exportCsv() {
  try {
    const params = new URLSearchParams()
    if (trashView.value && canDelete.value) {
      params.set('trashed', 'only')
    } else if (originFilter.value) {
      params.set('origin', originFilter.value)
    }
    const qs = params.toString() ? `?${params.toString()}` : ''
    const res = await api.get(`/api/forms/${formId}/submissions/export${qs}`, { raw: true })
    const blob = await res.blob()
    const url = URL.createObjectURL(blob)
    const a = document.createElement('a')
    a.href = url
    a.download = trashView.value ? `submissions-${formId}-archiviate.csv` : `submissions-${formId}.csv`
    a.click()
    URL.revokeObjectURL(url)
    toast.success('Esportazione CSV avviata.')
  } catch (e) {
    toast.error(e.message || 'Errore durante l\'esportazione CSV.')
  }
}

watch(() => live.liveTick.value, () => {
  if (
    !trashView.value &&
    can('view_all_submissions') &&
    pagination.value.page === 1 &&
    live.lastEventFormIds.value.includes(Number(formId))
  ) {
    load(1, { silent: true })
  }
})

onMounted(() => load(1))
</script>

<template>
  <div class="container wide">
    <div class="page-head">
      <div>
        <h1>Submission</h1>
        <p>{{ pagination.total }} invii registrati per {{ formName ? `"${formName}"` : `il form #${formId}` }}.</p>
      </div>
      <div class="flex wrap">
        <button
          v-if="can('view_all_submissions')"
          type="button"
          class="btn secondary live-btn"
          :title="live.liveEnabled.value ? 'Aggiornamento automatico ogni 10s attivo' : 'Aggiornamento automatico in pausa'"
          @click="live.toggleLive()"
        >
          <span class="live-dot" :class="{ active: live.liveEnabled.value }"></span>
          {{ live.liveEnabled.value ? 'Live (10s)' : 'Live in pausa' }}
        </button>
        <button
          v-if="can('publish_forms')"
          class="btn"
          type="button"
          @click="importModalOpen = true"
        >
          Importa CSV / JSON
        </button>
        <button class="btn secondary" type="button" @click="exportCsv">Esporta CSV</button>
        <router-link class="btn secondary" :to="{ name: 'form-edit', params: { id: formId } }">
          {{ can('edit_forms') ? 'Modifica form' : 'Dettaglio form' }}
        </router-link>
        <router-link class="btn secondary" :to="{ name: 'forms' }">← Form</router-link>
      </div>
    </div>

    <!-- Filtro rapido: tutte / nuove / importate / archiviate (solo Super Admin) -->
    <div
      v-if="!loading && (counts.imported > 0 || originFilter || trashView || (canDelete && (counts.all > 0 || counts.trashed > 0)))"
      class="origin-bar"
    >
      <div class="ed-tabs" role="tablist" aria-label="Filtro vista submission">
        <button type="button" role="tab" :aria-selected="!trashView && originFilter === ''" @click="setOriginFilter('')">
          Tutte <span class="tab-count">{{ counts.all }}</span>
        </button>
        <template v-if="counts.imported > 0 || originFilter">
          <button type="button" role="tab" :aria-selected="!trashView && originFilter === 'live'" @click="setOriginFilter('live')">
            Nuove (ECF) <span class="tab-count">{{ counts.live }}</span>
          </button>
          <button type="button" role="tab" :aria-selected="!trashView && originFilter === 'imported'" @click="setOriginFilter('imported')">
            Importate (storico) <span class="tab-count">{{ counts.imported }}</span>
          </button>
        </template>
        <button
          v-if="canDelete"
          type="button"
          role="tab"
          :aria-selected="trashView"
          @click="openTrashView"
        >
          Archiviate / Test <span class="tab-count">{{ counts.trashed || 0 }}</span>
        </button>
      </div>
    </div>

    <!-- Banner informativo cestino -->
    <div v-if="trashView && canDelete" class="card trash-banner">
      <div class="small">
        <strong>Archivio / Cestino (solo Super Admin):</strong>
        queste submission sono nascoste dalla vista principale, dai conteggi e dagli export standard, ma restano conservate nel database (es. per condividere con il cliente le prove di test effettuate). Puoi esportarle in CSV o ripristinarle in qualsiasi momento.
      </div>
    </div>

    <!-- Barra azioni multiple (solo Super Admin) -->
    <div v-if="canDelete && selectedIds.length > 0" class="card bulk-bar">
      <span class="small"><strong>{{ selectedIds.length }}</strong> selezionate</span>
      <div class="flex" style="gap:8px">
        <button
          v-if="!trashView"
          type="button"
          class="btn small danger"
          :disabled="busyAction"
          @click="bulkArchive"
        >
          Archivia selezionate ({{ selectedIds.length }})
        </button>
        <button
          v-else
          type="button"
          class="btn small"
          :disabled="busyAction"
          @click="bulkRestore"
        >
          Ripristina selezionate ({{ selectedIds.length }})
        </button>
        <button type="button" class="btn small ghost" @click="selectedIds = []">Deseleziona</button>
      </div>
    </div>

    <div v-if="loading" class="card muted">Caricamento...</div>

    <div v-else class="card" style="padding:0;overflow:hidden">
      <div v-if="!items.length" style="padding:32px 20px;text-align:center" class="muted">
        <div>
          {{
            trashView
              ? 'Nessuna submission archiviata nel cestino per questo form.'
              : (originFilter === 'live'
                ? 'Nessuna nuova submission ricevuta da ECF per questo form.'
                : (originFilter === 'imported'
                  ? 'Nessuna submission storica importata per questo form.'
                  : 'Nessuna submission ancora registrata per questo form.'))
          }}
        </div>
        <button
          v-if="!trashView && !originFilter && can('publish_forms')"
          class="btn small secondary"
          type="button"
          style="margin-top:12px"
          @click="importModalOpen = true"
        >
          Importa storico da CSV / JSON
        </button>
      </div>

      <div v-else class="table-wrap">
        <table>
          <thead>
            <tr>
              <th v-if="canDelete" style="width:34px">
                <input
                  type="checkbox"
                  :checked="allPageSelected"
                  aria-label="Seleziona tutte"
                  @change="toggleSelectAll"
                />
              </th>
              <th>#</th>
              <th v-for="f in fields" :key="f.key">{{ f.label }}</th>
              <th v-if="brevoEnabled">Brevo</th>
              <th v-if="notifyEnabled">Notifica</th>
              <th v-if="autoresponderEnabled">Conferma</th>
              <th>Data</th>
              <th v-if="trashView">Archiviata</th>
              <th class="sticky-actions"></th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="s in items"
              :key="s.id"
              class="row-link"
              :class="{ 'is-new': !trashView && live.recentIds.has(s.id) }"
              @click="openRow($event, s)"
            >
              <td v-if="canDelete">
                <input
                  type="checkbox"
                  :checked="selectedIds.includes(s.id)"
                  :aria-label="`Seleziona submission #${s.id}`"
                  @change="toggleSelectOne(s.id)"
                />
              </td>
              <td style="white-space:nowrap">
                <code>{{ s.id }}</code>
                <span v-if="s.is_imported" class="badge disabled" style="margin-left:6px" title="Record storico importato da CSV/JSON">Importato</span>
              </td>
              <td v-for="f in fields" :key="f.key" class="cell-clip" :title="cell(s.payload, f.key, f.type)">{{ cell(s.payload, f.key, f.type) }}</td>
              <td v-if="brevoEnabled">
                <span v-if="s.brevo_synced_at" class="badge active" title="Sincronizzato">Sincronizzato</span>
                <span v-else-if="s.brevo_sync_error" class="badge error" :title="s.brevo_sync_error">Errore</span>
                <span v-else class="muted small">—</span>
              </td>
              <td v-if="notifyEnabled">
                <span v-if="s.notify_sent_at" class="badge active" :title="`Inviata: ${s.notify_sent_at}`">Inviata</span>
                <span v-else-if="s.notify_error" class="badge error" :title="s.notify_error">Errore</span>
                <span v-else class="muted small">—</span>
              </td>
              <td v-if="autoresponderEnabled">
                <span v-if="s.autoresponder_sent_at" class="badge active" :title="`Inviata: ${s.autoresponder_sent_at}`">Inviata</span>
                <span v-else-if="s.autoresponder_error" class="badge error" :title="s.autoresponder_error">Errore</span>
                <span v-else class="muted small">—</span>
              </td>
              <td class="small muted" style="white-space:nowrap">{{ s.created_at }}</td>
              <td v-if="trashView" class="small muted" style="white-space:nowrap">
                <div>{{ s.deleted_at }}</div>
                <div v-if="s.deleted_by_label" style="font-size:11px">da {{ s.deleted_by_label }}</div>
              </td>
              <td class="sticky-actions" style="white-space:nowrap; text-align:right">
                <div class="flex" style="justify-content:flex-end; gap:4px">
                  <button class="btn small ghost icon-btn" type="button" title="Dettaglio" aria-label="Dettaglio" @click="detail = s">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                      <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8Z" />
                      <circle cx="12" cy="12" r="3" />
                    </svg>
                  </button>
                  <button
                    v-if="canDelete && !trashView"
                    class="btn small ghost icon-btn trash-icon-btn"
                    type="button"
                    :disabled="busyAction"
                    title="Archivia nel cestino (non elimina definitivamente)"
                    aria-label="Archivia nel cestino"
                    @click="archiveOne(s)"
                  >
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                      <polyline points="3 6 5 6 21 6" />
                      <path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6" />
                      <path d="M10 11v6M14 11v6" />
                      <path d="M9 6V4a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2" />
                    </svg>
                  </button>
                  <button
                    v-if="canDelete && trashView"
                    class="btn small secondary"
                    type="button"
                    :disabled="busyAction"
                    @click="restoreOne(s)"
                  >
                    Ripristina
                  </button>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <div v-if="pagination.last_page > 1" class="pager">
        <span class="muted small">Pagina {{ pagination.page }} di {{ pagination.last_page }} ({{ pagination.total }} totali)</span>
        <div class="flex" style="gap:6px">
          <button class="btn small secondary" type="button" :disabled="pagination.page <= 1" @click="load(pagination.page - 1)">← Prec</button>
          <button class="btn small secondary" type="button" :disabled="pagination.page >= pagination.last_page" @click="load(pagination.page + 1)">Succ →</button>
        </div>
      </div>
    </div>

    <!-- Modale dettaglio payload -->
    <div v-if="detail" class="modal-backdrop" @click.self="detail = null">
      <div class="modal card">
        <div class="flex between" style="margin-bottom:12px">
          <div class="flex" style="gap:8px;flex-wrap:wrap">
            <h3 style="margin:0">Submission #{{ detail.id }}</h3>
            <span v-if="detail.is_imported" class="badge disabled">Importato (storico)</span>
            <span v-else class="badge active">Nuovo (ECF)</span>
            <span v-if="detail.deleted_at" class="badge draft">Archiviata / Test</span>
          </div>
          <button class="btn small ghost" type="button" @click="detail = null">✕</button>
        </div>
        <table>
          <tr v-for="(value, key) in detail.payload" :key="key">
            <th style="width:32%">{{ key }}</th>
            <td>{{ Array.isArray(value) ? value.join(', ') : value }}</td>
          </tr>
        </table>
        <SubmissionFiles
          v-if="detail.files && detail.files.length"
          :form-id="formId"
          :submission-id="detail.id"
          :files="detail.files"
          :labels="fileLabels"
        />
        <div class="muted small" style="margin-top:12px">
          <div><strong>Origine:</strong> {{ detail.source_url || '—' }}</div>
          <div><strong>IP:</strong> {{ detail.ip || '—' }}</div>
          <div><strong>User agent:</strong> {{ detail.user_agent || '—' }}</div>
          <div><strong>Data:</strong> {{ detail.created_at }}</div>
          <div v-if="detail.deleted_at">
            <strong>Archiviata il:</strong> {{ detail.deleted_at }}
            <span v-if="detail.deleted_by_label"> (da {{ detail.deleted_by_label }})</span>
          </div>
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
        <div v-if="canDelete" class="flex" style="justify-content:flex-end; margin-top:14px; padding-top:10px; border-top:1px solid var(--ed-line)">
          <button
            v-if="!detail.deleted_at"
            type="button"
            class="btn small danger"
            :disabled="busyAction"
            @click="archiveOne(detail)"
          >
            Archivia nel cestino
          </button>
          <button
            v-else
            type="button"
            class="btn small"
            :disabled="busyAction"
            @click="restoreOne(detail)"
          >
            Ripristina submission
          </button>
        </div>
      </div>
    </div>

    <SubmissionImportModal
      :open="importModalOpen"
      :form-id="formId"
      :form-name="formName"
      :fields="fields"
      @close="importModalOpen = false"
      @imported="load(1)"
    />
  </div>
</template>

<style scoped>
.table-wrap { overflow-x: auto; }
/* Form con molti campi: testi lunghi accorciati (valore intero nel tooltip e nel
   dettaglio) e colonna azioni sempre visibile a destra durante lo scroll. */
.cell-clip { max-width: 220px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.sticky-actions { position: sticky; right: 0; z-index: 1; background: var(--ed-surface, #fff); box-shadow: -8px 0 8px -8px rgba(0, 0, 0, .18); }
thead .sticky-actions { z-index: 2; background: var(--ed-line-soft); }
tr.row-link { cursor: pointer; }
tbody tr:hover td.sticky-actions { background: var(--ed-bg); }
tr.is-new td.sticky-actions { background: var(--ed-brand-soft); }
.origin-bar { margin-bottom: 12px; display: flex; align-items: center; }
.pager {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 10px 14px;
  border-top: 1px solid var(--ed-line);
}
.modal-backdrop { position: fixed; inset: 0; background: rgba(10,16,22,.55); display: flex; align-items: center; justify-content: center; padding: 20px; z-index: 80; }
.modal { width: 100%; max-width: 580px; max-height: 85vh; overflow: auto; margin: 0; box-shadow: var(--ed-shadow-pop); }
.icon-btn { padding: 4px 6px; }
.trash-icon-btn:hover { color: var(--ed-high); }
.trash-banner { padding: 11px 14px; background: var(--ed-line-soft); border-color: var(--ed-line); }
.bulk-bar { padding: 10px 14px; display: flex; align-items: center; justify-content: space-between; gap: 10px; background: var(--ed-brand-soft); border-color: var(--ed-brand); }
.status-box { margin-top: 12px; padding-top: 10px; border-top: 1px solid var(--ed-line); display: flex; flex-direction: column; gap: 4px; }
.err-text { color: var(--ed-high); }
tr.is-new td { background: var(--ed-brand-soft); transition: background 1.2s ease; }
.live-btn { gap: 7px; }
.live-dot { width: 8px; height: 8px; border-radius: 50%; background: var(--ed-faint); display: inline-block; }
.live-dot.active { background: var(--ed-ok); box-shadow: 0 0 0 3px var(--ed-ok-bg); animation: ed-pulse 2s ease-in-out infinite; }
@keyframes ed-pulse { 0%, 100% { opacity: 1; } 50% { opacity: .45; } }
</style>
