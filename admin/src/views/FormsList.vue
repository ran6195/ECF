<script setup>
import { ref, computed, onMounted, onUnmounted } from 'vue'
import { useRouter } from 'vue-router'
import { api } from '../api/client'
import { useAuth } from '../api/auth'
import { useToast } from '../composables/useToast'
import SnippetBox from '../components/SnippetBox.vue'

const router = useRouter()
const { can } = useAuth()
const toast = useToast()

const forms = ref([])
const loading = ref(true)
const expanded = ref(null)
const statusFilter = ref('all')
const query = ref('')

const filteredForms = computed(() => {
  const q = query.value.trim().toLowerCase()
  return forms.value.filter((f) => {
    if (statusFilter.value !== 'all' && f.status !== statusFilter.value) return false
    // Ricerca anche per ID numerico ("15" o "#15"), utile come riferimento rapido.
    if (q && !f.name.toLowerCase().includes(q) && !f.uuid.toLowerCase().includes(q) && String(f.id) !== q.replace(/^#/, '')) return false
    return true
  })
})

function statusLabel(status) {
  return { active: 'Attivo', draft: 'Bozza', disabled: 'Disabilitato' }[status] || status
}

async function load() {
  loading.value = true
  try {
    const res = await api.get('/api/forms')
    forms.value = res.data
  } catch (e) {
    toast.error(e.message || 'Errore nel caricamento dei form.')
  } finally {
    loading.value = false
  }
}

const deleteTarget = ref(null)
const deleteStep = ref(1) // 1 = scelta + avviso pericolo, 2 = seconda conferma esplicita
const deleteAck = ref(false)
const deleteConfirmWord = ref('')
const deleteBusy = ref(false)

const canConfirmFinalDelete = computed(() =>
  deleteAck.value && deleteConfirmWord.value.trim().toUpperCase() === 'ELIMINA'
)

function openDeleteModal(form) {
  deleteTarget.value = form
  deleteStep.value = 1
  deleteAck.value = false
  deleteConfirmWord.value = ''
}

function closeDeleteModal() {
  if (deleteBusy.value) return
  deleteTarget.value = null
  deleteStep.value = 1
  deleteAck.value = false
  deleteConfirmWord.value = ''
}

function goToFinalDeleteStep() {
  deleteStep.value = 2
  deleteAck.value = false
  deleteConfirmWord.value = ''
}

async function disableInsteadOfDelete() {
  const form = deleteTarget.value
  if (!form || deleteBusy.value) return
  deleteBusy.value = true
  try {
    await api.patch(`/api/forms/${form.id}/status`, { status: 'disabled' })
    toast.success(`Form "${form.name}" disabilitato: non è più visibile sul sito, ma dati e submission sono al sicuro.`)
    deleteTarget.value = null
    await load()
  } catch (e) {
    toast.error(e.message || 'Impossibile disabilitare il form.')
  } finally {
    deleteBusy.value = false
  }
}

async function confirmPermanentDelete() {
  const form = deleteTarget.value
  if (!form || !canConfirmFinalDelete.value || deleteBusy.value) return
  deleteBusy.value = true
  try {
    await api.del(`/api/forms/${form.id}`)
    toast.success(`Form "${form.name}" eliminato definitivamente.`)
    deleteTarget.value = null
    await load()
  } catch (e) {
    toast.error(e.message || 'Impossibile eliminare il form.')
  } finally {
    deleteBusy.value = false
  }
}

function onModalKeydown(e) {
  if (e.key === 'Escape' && deleteTarget.value) {
    closeDeleteModal()
  }
}

async function duplicate(form) {
  try {
    const res = await api.post(`/api/forms/${form.id}/duplicate`)
    toast.success(`Form "${form.name}" duplicato in bozza.`)
    router.push({ name: 'form-edit', params: { id: res.data.id } })
  } catch (e) {
    toast.error(e.message || 'Impossibile duplicare il form.')
  }
}

function toggleSnippet(id) {
  expanded.value = expanded.value === id ? null : id
}

onMounted(() => {
  load()
  window.addEventListener('keydown', onModalKeydown)
})

onUnmounted(() => {
  window.removeEventListener('keydown', onModalKeydown)
})
</script>

<template>
  <div class="container">
    <div class="page-head">
      <div>
        <h1>Form</h1>
        <p>Gestisci i moduli centralizzati, lo stile, le integrazioni e gli snippet di embed.</p>
      </div>
      <router-link v-if="can('create_forms')" class="btn" :to="{ name: 'form-new' }">+ Nuovo form</router-link>
    </div>

    <div v-if="!loading && forms.length" class="toolbar">
      <div class="search-box">
        <input v-model="query" type="search" placeholder="Cerca per nome, ID o UUID..." aria-label="Cerca form" />
      </div>
      <div class="ed-tabs" role="tablist">
        <button type="button" role="tab" :aria-selected="statusFilter === 'all'" @click="statusFilter = 'all'">
          Tutti <span class="tab-count">{{ forms.length }}</span>
        </button>
        <button type="button" role="tab" :aria-selected="statusFilter === 'active'" @click="statusFilter = 'active'">
          Attivi
        </button>
        <button type="button" role="tab" :aria-selected="statusFilter === 'draft'" @click="statusFilter = 'draft'">
          Bozze
        </button>
        <button type="button" role="tab" :aria-selected="statusFilter === 'disabled'" @click="statusFilter = 'disabled'">
          Disabilitati
        </button>
      </div>
      <span class="muted small toolbar-count">{{ filteredForms.length }} risultati</span>
    </div>

    <div v-if="loading" class="card muted">Caricamento...</div>

    <div v-else-if="!forms.length" class="card empty-state">
      <strong>Nessun form configurato</strong>
      <p class="muted small" style="margin:4px 0 14px">Crea il tuo primo modulo per generare lo snippet di embed.</p>
      <router-link class="btn small" :to="{ name: 'form-new' }">+ Nuovo form</router-link>
    </div>

    <div v-else-if="!filteredForms.length" class="card empty-state">
      <strong>Nessun risultato</strong>
      <p class="muted small" style="margin:4px 0 0">Prova a cambiare filtro o testo di ricerca.</p>
    </div>

    <div v-for="form in filteredForms" :key="form.id" class="card form-item">
      <div class="form-row">
        <div class="form-info">
          <div class="form-title-row">
            <router-link
              class="form-title"
              :to="{ name: 'form-edit', params: { id: form.id } }"
              :title="form.name"
            >
              {{ form.name }}
            </router-link>
          </div>
          <div class="form-meta muted small">
            <span class="badge" :class="form.status">{{ statusLabel(form.status) }}</span>
            <router-link
              v-if="form.status === 'active' && Array.isArray(form.warnings) && form.warnings.length && can('edit_forms')"
              class="badge draft badge-link"
              :to="{ name: 'form-edit', params: { id: form.id }, query: { tab: 'integrations' } }"
              :title="form.warnings.join(' ') + ' Clicca per configurare.'"
            >Senza notifiche</router-link>
            <span
              v-else-if="form.status === 'active' && Array.isArray(form.warnings) && form.warnings.length"
              class="badge draft"
              :title="form.warnings.join(' ')"
            >Senza notifiche</span>
            <span class="meta-sep" aria-hidden="true">·</span>
            <span>ID <code>{{ form.id }}</code></span>
            <span class="meta-sep" aria-hidden="true">·</span>
            <span class="meta-uuid" :title="form.uuid">UUID <code>{{ form.uuid }}</code></span>
            <span class="meta-sep" aria-hidden="true">·</span>
            <span><strong>{{ form.submissions_count }}</strong> submission</span>
          </div>
        </div>
        <div class="form-actions">
          <button class="btn small secondary" type="button" @click="toggleSnippet(form.id)">
            {{ expanded === form.id ? 'Chiudi snippet' : 'Snippet' }}
          </button>
          <router-link class="btn small secondary" :to="{ name: 'submissions', params: { id: form.id } }">
            Submission
          </router-link>
          <router-link class="btn small" :to="{ name: 'form-edit', params: { id: form.id } }">
            {{ can('edit_forms') ? 'Modifica' : 'Dettaglio' }}
          </router-link>
          <button v-if="can('create_forms')" class="btn small secondary" type="button" @click="duplicate(form)">Duplica</button>
          <button v-if="can('delete_forms')" class="btn small danger" type="button" @click="openDeleteModal(form)">Elimina</button>
        </div>
      </div>

      <div v-if="expanded === form.id" class="snippet-wrap">
        <SnippetBox :uuid="form.uuid" />
      </div>
    </div>

    <!-- Modale a doppio passaggio per eliminazione definitiva o disabilitazione sicura -->
    <div
      v-if="deleteTarget"
      class="modal-backdrop"
      role="dialog"
      aria-modal="true"
      aria-labelledby="delete-form-modal-title"
      @click.self="closeDeleteModal"
    >
      <div class="modal card delete-modal">
        <div class="delete-modal-head">
          <div class="delete-modal-title-wrap">
            <span class="danger-icon" aria-hidden="true">
              <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round">
                <path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z" />
                <line x1="12" y1="9" x2="12" y2="13" />
                <line x1="12" y1="17" x2="12.01" y2="17" />
              </svg>
            </span>
            <div>
              <div class="delete-step-pill">Passaggio {{ deleteStep }} di 2</div>
              <h3 id="delete-form-modal-title" style="margin:2px 0 0">
                {{ deleteStep === 1 ? 'Eliminare questo form?' : 'Conferma eliminazione definitiva' }}
              </h3>
            </div>
          </div>
          <button class="btn small ghost" type="button" :disabled="deleteBusy" aria-label="Chiudi" @click="closeDeleteModal">✕</button>
        </div>

        <div class="delete-target-box">
          <div class="delete-target-name">{{ deleteTarget.name }}</div>
          <div class="delete-target-meta small muted">
            <span class="badge" :class="deleteTarget.status">{{ statusLabel(deleteTarget.status) }}</span>
            <span>ID <code>{{ deleteTarget.id }}</code></span>
            <span aria-hidden="true">·</span>
            <span :class="{ 'danger-count': deleteTarget.submissions_count > 0 }">
              <strong>{{ deleteTarget.submissions_count }}</strong> submission raccolte
            </span>
          </div>
        </div>

        <!-- PASSAGGIO 1: avviso pericolo + scelta tra Disabilita (sicuro) o Elimina (pericoloso) -->
        <template v-if="deleteStep === 1">
          <div class="alert error small" style="margin-bottom:14px">
            <strong>Pericolo: l'eliminazione è definitiva e irreversibile.</strong>
            <ul class="danger-list">
              <li>Il form <strong>non viene archiviato nel cestino</strong> e non potrà essere recuperato.</li>
              <li>
                Verranno cancellati per sempre i campi, tutte le
                <strong>{{ deleteTarget.submissions_count }} submission</strong> (anche quelle archiviate nel cestino) e tutti i <strong>file allegati</strong>.
              </li>
              <li>Eventuali siti che includono ancora questo snippet smetteranno di mostrare il modulo.</li>
            </ul>
          </div>

          <div
            v-if="deleteTarget.status !== 'disabled' && can('publish_forms')"
            class="safe-alt-box"
          >
            <div>
              <strong>Alternativa sicura consigliata: disabilita il form</strong>
              <p class="muted small" style="margin:4px 0 0">
                Il modulo viene subito rimosso dai siti che lo incorporano, ma configurazione, submission storiche e allegati restano intatti e consultabili.
              </p>
            </div>
            <button
              type="button"
              class="btn secondary small"
              :disabled="deleteBusy"
              @click="disableInsteadOfDelete"
            >
              {{ deleteBusy ? 'Disabilitazione…' : 'Disabilita invece di eliminare' }}
            </button>
          </div>

          <div class="delete-modal-actions">
            <button type="button" class="btn secondary" :disabled="deleteBusy" @click="closeDeleteModal">
              Annulla
            </button>
            <button type="button" class="btn danger" :disabled="deleteBusy" @click="goToFinalDeleteStep">
              Prosegui con eliminazione definitiva →
            </button>
          </div>
        </template>

        <!-- PASSAGGIO 2: doppia verifica esplicita (checkbox + parola ELIMINA) -->
        <template v-else>
          <div class="alert error small" style="margin-bottom:14px">
            <strong>Ultima verifica prima della cancellazione permanente.</strong>
            <p style="margin:6px 0 0">
              Confermando qui sotto, il form <strong>{{ deleteTarget.name }}</strong>
              <template v-if="deleteTarget.submissions_count > 0">
                e tutte le sue <strong>{{ deleteTarget.submissions_count }} submission</strong>
              </template>
              verranno rimossi definitivamente dal database e dal disco. Non è previsto alcun ripristino.
            </p>
          </div>

          <label class="delete-ack-check">
            <input v-model="deleteAck" type="checkbox" :disabled="deleteBusy" />
            <span>
              Ho capito che <strong>form, campi, submission e file allegati</strong> verranno eliminati per sempre e non potranno essere recuperati.
            </span>
          </label>

          <div class="delete-word-box">
            <label class="field-label" for="delete-confirm-word">
              Digita <code>ELIMINA</code> per confermare definitivamente
            </label>
            <input
              id="delete-confirm-word"
              v-model="deleteConfirmWord"
              type="text"
              autocomplete="off"
              spellcheck="false"
              placeholder="ELIMINA"
              :disabled="deleteBusy"
              @keyup.enter="confirmPermanentDelete"
            />
          </div>

          <div class="delete-modal-actions">
            <button type="button" class="btn secondary" :disabled="deleteBusy" @click="deleteStep = 1">
              ← Torna indietro
            </button>
            <div class="flex" style="gap:8px">
              <button type="button" class="btn secondary" :disabled="deleteBusy" @click="closeDeleteModal">
                Annulla
              </button>
              <button
                type="button"
                class="btn danger-solid"
                :disabled="!canConfirmFinalDelete || deleteBusy"
                @click="confirmPermanentDelete"
              >
                {{ deleteBusy ? 'Eliminazione…' : 'Elimina definitivamente' }}
              </button>
            </div>
          </div>
        </template>
      </div>
    </div>
  </div>
</template>

<style scoped>
.toolbar {
  display: flex;
  align-items: center;
  gap: 12px;
  flex-wrap: wrap;
  margin-bottom: 16px;
}
.search-box {
  width: 260px;
}
.toolbar-count {
  margin-left: auto;
}
.form-item {
  padding: 15px 18px;
  margin-bottom: 12px;
}
.form-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 18px;
}
.form-info {
  flex: 1 1 auto;
  min-width: 0;
}
.form-title-row {
  min-width: 0;
}
.form-title {
  display: inline-block;
  max-width: 100%;
  font-size: 15.5px;
  font-weight: 700;
  line-height: 1.35;
  color: var(--ed-ink);
  text-decoration: none;
  word-break: break-word;
}
.form-title:hover {
  color: var(--ed-brand);
}
.form-meta {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 6px;
  margin-top: 6px;
}
.meta-sep {
  color: var(--ed-faint);
}
.badge-link {
  text-decoration: none;
  transition: opacity 0.15s ease;
}
.badge-link:hover {
  opacity: 0.85;
  text-decoration: underline;
}
.form-actions {
  flex: none;
  display: flex;
  align-items: center;
  gap: 6px;
}
.snippet-wrap {
  margin-top: 14px;
  padding-top: 14px;
  border-top: 1px solid var(--ed-line-soft);
}
.empty-state {
  text-align: center;
  padding: 36px 20px;
}
.modal-backdrop {
  position: fixed;
  inset: 0;
  background: rgba(10, 16, 22, 0.58);
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 20px;
  z-index: 90;
}
.delete-modal {
  width: 100%;
  max-width: 560px;
  max-height: 90vh;
  overflow: auto;
  margin: 0;
  padding: 20px 22px;
  box-shadow: var(--ed-shadow-pop);
  border-top: 4px solid var(--ed-high);
}
.delete-modal-head {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 12px;
  margin-bottom: 14px;
}
.delete-modal-title-wrap {
  display: flex;
  align-items: flex-start;
  gap: 11px;
}
.danger-icon {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 36px;
  height: 36px;
  border-radius: 50%;
  background: var(--ed-high-bg);
  color: var(--ed-high);
  flex: none;
}
.delete-step-pill {
  font-size: 11px;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.04em;
  color: var(--ed-high);
}
.delete-target-box {
  padding: 11px 13px;
  border: 1px solid var(--ed-line);
  border-radius: var(--ed-r-sm);
  background: var(--ed-bg);
  margin-bottom: 14px;
}
.delete-target-name {
  font-weight: 700;
  color: var(--ed-ink);
  word-break: break-word;
}
.delete-target-meta {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 6px;
  margin-top: 6px;
}
.danger-count {
  color: var(--ed-high);
}
.danger-list {
  margin: 6px 0 0;
  padding-left: 18px;
}
.danger-list li + li {
  margin-top: 4px;
}
.safe-alt-box {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 14px;
  padding: 12px 14px;
  border: 1px solid var(--ed-brand);
  border-radius: var(--ed-r-sm);
  background: var(--ed-brand-soft);
  margin-bottom: 16px;
}
.safe-alt-box .btn {
  flex: none;
}
.delete-ack-check {
  display: flex;
  align-items: flex-start;
  gap: 9px;
  font-size: 13.5px;
  line-height: 1.4;
  color: var(--ed-ink);
  margin-bottom: 14px;
  cursor: pointer;
}
.delete-ack-check input {
  width: auto;
  margin-top: 3px;
  flex: none;
}
.delete-word-box {
  margin-bottom: 16px;
}
.delete-word-box .field-label {
  display: block;
  margin-bottom: 6px;
  font-size: 13px;
  font-weight: 600;
}
.delete-modal-actions {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  flex-wrap: wrap;
  padding-top: 12px;
  border-top: 1px solid var(--ed-line-soft);
}
@media (max-width: 960px) {
  .form-row {
    flex-direction: column;
    align-items: stretch;
    gap: 12px;
  }
  .form-actions {
    flex-wrap: wrap;
  }
}
@media (max-width: 640px) {
  .search-box { width: 100%; }
  .toolbar-count { margin-left: 0; }
  .safe-alt-box {
    flex-direction: column;
    align-items: stretch;
  }
}
</style>
