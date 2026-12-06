<script setup>
import { ref, watch, onMounted } from 'vue'
import { useRoute } from 'vue-router'
import { api } from '../api/client'
import { useAuth } from '../api/auth'
import { useToast } from '../composables/useToast'
import { useSubmissionsLive } from '../composables/useSubmissionsLive'
import SubmissionImportModal from '../components/SubmissionImportModal.vue'

const route = useRoute()
const { can } = useAuth()
const toast = useToast()
const live = useSubmissionsLive()
const formId = route.params.id

const items = ref([])
const fields = ref([])
const formName = ref('')
const pagination = ref({ page: 1, per_page: 20, total: 0, last_page: 1 })
const counts = ref({ all: 0, live: 0, imported: 0 })
const originFilter = ref('') // '' | 'live' | 'imported'
const loading = ref(true)
const detail = ref(null)
const importModalOpen = ref(false)
const brevoEnabled = ref(false)
const notifyEnabled = ref(false)
const autoresponderEnabled = ref(false)

async function load(page = 1, { silent = false } = {}) {
  if (!silent) loading.value = true
  try {
    const qs = new URLSearchParams({ page: String(page), per_page: '20' })
    if (originFilter.value) qs.set('origin', originFilter.value)
    const res = await api.get(`/api/forms/${formId}/submissions?${qs.toString()}`)
    items.value = res.data.items
    fields.value = res.data.fields
    formName.value = res.data.form_name || ''
    pagination.value = res.data.pagination
    if (res.data.counts) counts.value = res.data.counts
    brevoEnabled.value = !!res.data.brevo_enabled
    notifyEnabled.value = !!res.data.notify_enabled
    autoresponderEnabled.value = !!res.data.autoresponder_enabled
  } catch (e) {
    if (!silent) toast.error(e.message || 'Errore nel caricamento delle submission.')
  } finally {
    if (!silent) loading.value = false
  }
}

function setOriginFilter(val) {
  if (originFilter.value === val) return
  originFilter.value = val
  load(1)
}

function cell(payload, key) {
  const v = payload?.[key]
  if (Array.isArray(v)) return v.join(', ')
  return v ?? ''
}

async function exportCsv() {
  try {
    const qs = originFilter.value ? `?origin=${encodeURIComponent(originFilter.value)}` : ''
    const res = await api.get(`/api/forms/${formId}/submissions/export${qs}`, { raw: true })
    const blob = await res.blob()
    const url = URL.createObjectURL(blob)
    const a = document.createElement('a')
    a.href = url
    a.download = `submissions-${formId}.csv`
    a.click()
    URL.revokeObjectURL(url)
    toast.success('Esportazione CSV avviata.')
  } catch (e) {
    toast.error(e.message || 'Errore durante l\'esportazione CSV.')
  }
}

watch(() => live.liveTick.value, () => {
  if (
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

    <!-- Filtro rapido: tutte / solo nuove (ECF) / solo importate (storico) -->
    <div v-if="!loading && (counts.imported > 0 || originFilter)" class="origin-bar">
      <div class="ed-tabs" role="tablist" aria-label="Filtro origine dati">
        <button type="button" role="tab" :aria-selected="originFilter === ''" @click="setOriginFilter('')">
          Tutte <span class="tab-count">{{ counts.all }}</span>
        </button>
        <button type="button" role="tab" :aria-selected="originFilter === 'live'" @click="setOriginFilter('live')">
          Nuove (ECF) <span class="tab-count">{{ counts.live }}</span>
        </button>
        <button type="button" role="tab" :aria-selected="originFilter === 'imported'" @click="setOriginFilter('imported')">
          Importate (storico) <span class="tab-count">{{ counts.imported }}</span>
        </button>
      </div>
    </div>

    <div v-if="loading" class="card muted">Caricamento...</div>

    <div v-else class="card" style="padding:0;overflow:hidden">
      <div v-if="!items.length" style="padding:32px 20px;text-align:center" class="muted">
        <div>
          {{ originFilter === 'live' ? 'Nessuna nuova submission ricevuta da ECF per questo form.' : (originFilter === 'imported' ? 'Nessuna submission storica importata per questo form.' : 'Nessuna submission ancora registrata per questo form.') }}
        </div>
        <button
          v-if="!originFilter && can('publish_forms')"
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
              <th>#</th>
              <th v-for="f in fields" :key="f.key">{{ f.label }}</th>
              <th v-if="brevoEnabled">Brevo</th>
              <th v-if="notifyEnabled">Notifica</th>
              <th v-if="autoresponderEnabled">Conferma</th>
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
              <td v-for="f in fields" :key="f.key">{{ cell(s.payload, f.key) }}</td>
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
          <div class="flex" style="gap:8px">
            <h3 style="margin:0">Submission #{{ detail.id }}</h3>
            <span v-if="detail.is_imported" class="badge disabled">Importato (storico)</span>
            <span v-else class="badge active">Nuovo (ECF)</span>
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
.status-box { margin-top: 12px; padding-top: 10px; border-top: 1px solid var(--ed-line); display: flex; flex-direction: column; gap: 4px; }
.err-text { color: var(--ed-high); }
tr.is-new td { background: var(--ed-brand-soft); transition: background 1.2s ease; }
.live-btn { gap: 7px; }
.live-dot { width: 8px; height: 8px; border-radius: 50%; background: var(--ed-faint); display: inline-block; }
.live-dot.active { background: var(--ed-ok); box-shadow: 0 0 0 3px var(--ed-ok-bg); animation: ed-pulse 2s ease-in-out infinite; }
@keyframes ed-pulse { 0%, 100% { opacity: 1; } 50% { opacity: .45; } }
</style>
