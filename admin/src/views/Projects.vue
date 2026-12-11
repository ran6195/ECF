<script setup>
import { ref, reactive, onMounted, onUnmounted } from 'vue'
import { api, ApiError } from '../api/client'
import { useToast } from '../composables/useToast'

const toast = useToast()

const projects = ref([])
const loading = ref(true)

const modalOpen = ref(false)
const editingId = ref(null)
const saving = ref(false)
const fieldErrors = ref({})

const draft = reactive({
  name: '',
  description: '',
  originsText: '',
  recipientsText: '',
  ccText: '',
  bccText: '',
  notifyFromName: '',
  notifyFromEmail: '',
  autoresponderFromName: '',
  autoresponderFromEmail: '',
  autoresponderReplyTo: '',
})

const deleteTarget = ref(null)
const deleting = ref(false)

async function load() {
  loading.value = true
  try {
    const res = await api.get('/api/projects')
    projects.value = Array.isArray(res.data) ? res.data : []
  } catch (e) {
    toast.error(e.message || 'Errore nel caricamento dei progetti.')
  } finally {
    loading.value = false
  }
}

function openCreate() {
  editingId.value = null
  fieldErrors.value = {}
  draft.name = ''
  draft.description = ''
  draft.originsText = ''
  draft.recipientsText = ''
  draft.ccText = ''
  draft.bccText = ''
  draft.notifyFromName = ''
  draft.notifyFromEmail = ''
  draft.autoresponderFromName = ''
  draft.autoresponderFromEmail = ''
  draft.autoresponderReplyTo = ''
  modalOpen.value = true
}

function openEdit(project) {
  editingId.value = project.id
  fieldErrors.value = {}
  draft.name = project.name || ''
  draft.description = project.description || ''
  draft.originsText = Array.isArray(project.default_allowed_origins)
    ? project.default_allowed_origins.join('\n')
    : ''
  draft.recipientsText = Array.isArray(project.default_notify_recipients)
    ? project.default_notify_recipients.join('\n')
    : ''
  draft.ccText = Array.isArray(project.default_notify_cc)
    ? project.default_notify_cc.join('\n')
    : ''
  draft.bccText = Array.isArray(project.default_notify_bcc)
    ? project.default_notify_bcc.join('\n')
    : ''
  draft.notifyFromName = project.default_notify_from_name || ''
  draft.notifyFromEmail = project.default_notify_from_email || ''
  draft.autoresponderFromName = project.default_autoresponder_from_name || ''
  draft.autoresponderFromEmail = project.default_autoresponder_from_email || ''
  draft.autoresponderReplyTo = project.default_autoresponder_reply_to || ''
  modalOpen.value = true
}

function closeModal() {
  if (saving.value) return
  modalOpen.value = false
}

function parseLines(text) {
  const list = String(text || '')
    .split('\n')
    .map((s) => s.trim())
    .filter(Boolean)
  return list.length ? list : null
}

async function save() {
  fieldErrors.value = {}
  saving.value = true
  try {
    const payload = {
      name: draft.name.trim(),
      description: draft.description.trim() || null,
      default_allowed_origins: parseLines(draft.originsText),
      default_notify_recipients: parseLines(draft.recipientsText),
      default_notify_cc: parseLines(draft.ccText),
      default_notify_bcc: parseLines(draft.bccText),
      default_notify_from_name: draft.notifyFromName.trim() || null,
      default_notify_from_email: draft.notifyFromEmail.trim() || null,
      default_autoresponder_from_name: draft.autoresponderFromName.trim() || null,
      default_autoresponder_from_email: draft.autoresponderFromEmail.trim() || null,
      default_autoresponder_reply_to: draft.autoresponderReplyTo.trim() || null,
    }

    if (editingId.value) {
      await api.put(`/api/projects/${editingId.value}`, payload)
      toast.success('Progetto aggiornato.')
    } else {
      await api.post('/api/projects', payload)
      toast.success('Progetto creato.')
    }

    modalOpen.value = false
    await load()
  } catch (e) {
    if (e instanceof ApiError && e.errors) {
      fieldErrors.value = e.errors
    }
    toast.error(e.message || 'Impossibile salvare il progetto.')
  } finally {
    saving.value = false
  }
}

function firstError(prefix) {
  const keys = Object.keys(fieldErrors.value || {})
  const key = keys.find((k) => k === prefix || k.startsWith(prefix + '.'))
  return key && Array.isArray(fieldErrors.value[key]) ? fieldErrors.value[key][0] : ''
}

function openDelete(project) {
  deleteTarget.value = project
}

function closeDelete() {
  if (deleting.value) return
  deleteTarget.value = null
}

async function confirmDelete() {
  const project = deleteTarget.value
  if (!project || deleting.value) return
  deleting.value = true
  try {
    const res = await api.del(`/api/projects/${project.id}`)
    toast.success(res.message || 'Progetto eliminato.')
    deleteTarget.value = null
    await load()
  } catch (e) {
    toast.error(e.message || 'Impossibile eliminare il progetto.')
  } finally {
    deleting.value = false
  }
}

function onKeydown(e) {
  if (e.key === 'Escape') {
    if (deleteTarget.value) closeDelete()
    else if (modalOpen.value) closeModal()
  }
}

onMounted(() => {
  load()
  window.addEventListener('keydown', onKeydown)
})

onUnmounted(() => {
  window.removeEventListener('keydown', onKeydown)
})
</script>

<template>
  <div class="container">
    <div class="page-head">
      <div>
        <h1>Progetti</h1>
        <p>Raggruppa i form per cliente o sito, imposta i default riutilizzabili (domini CORS e destinatari email) e assegna progetti interi a Viewer ed Editor.</p>
      </div>
      <button type="button" class="btn" @click="openCreate">+ Nuovo progetto</button>
    </div>

    <div v-if="loading" class="card muted">Caricamento progetti...</div>

    <div v-else-if="!projects.length" class="card empty-state">
      <strong>Nessun progetto creato</strong>
      <p class="muted small" style="margin:4px 0 14px">
        Crea il primo progetto per organizzare i form per cliente e precompilare domini CORS e destinatari delle notifiche.
      </p>
      <button type="button" class="btn small" @click="openCreate">+ Nuovo progetto</button>
    </div>

    <div v-else class="projects-grid">
      <div v-for="p in projects" :key="p.id" class="card project-card">
        <div class="project-row">
          <div class="project-main">
            <div class="project-title-row">
              <strong class="project-name">{{ p.name }}</strong>
              <span class="badge info">{{ p.forms_count }} form</span>
              <span v-if="p.active_forms_count" class="badge active">{{ p.active_forms_count }} attivi</span>
              <span class="muted small">· <strong>{{ p.submissions_count }}</strong> submission</span>
            </div>

            <p v-if="p.description" class="project-desc muted small">{{ p.description }}</p>

            <div class="project-defaults small">
              <div class="default-item">
                <span class="default-label">CORS default:</span>
                <span v-if="p.default_allowed_origins?.length" class="default-values">
                  <code v-for="o in p.default_allowed_origins" :key="o">{{ o }}</code>
                </span>
                <span v-else class="muted">Nessuno</span>
              </div>
              <div class="default-item">
                <span class="default-label">Notifiche default:</span>
                <span v-if="p.default_notify_recipients?.length" class="default-values">
                  <code v-for="r in p.default_notify_recipients" :key="r">{{ r }}</code>
                </span>
                <span v-else class="muted">Nessuno</span>
              </div>
              <div v-if="p.default_notify_cc?.length" class="default-item">
                <span class="default-label">CC:</span>
                <span class="default-values">
                  <code v-for="r in p.default_notify_cc" :key="r">{{ r }}</code>
                </span>
              </div>
              <div v-if="p.default_notify_bcc?.length" class="default-item">
                <span class="default-label">BCC:</span>
                <span class="default-values">
                  <code v-for="r in p.default_notify_bcc" :key="r">{{ r }}</code>
                </span>
              </div>
              <div v-if="p.default_notify_from_name || p.default_notify_from_email" class="default-item">
                <span class="default-label">From notifica:</span>
                <span class="default-values">
                  <code>{{ [p.default_notify_from_name, p.default_notify_from_email ? `<${p.default_notify_from_email}>` : ''].filter(Boolean).join(' ') }}</code>
                </span>
              </div>
              <div v-if="p.default_autoresponder_from_name || p.default_autoresponder_from_email" class="default-item">
                <span class="default-label">From autoresponder:</span>
                <span class="default-values">
                  <code>{{ [p.default_autoresponder_from_name, p.default_autoresponder_from_email ? `<${p.default_autoresponder_from_email}>` : ''].filter(Boolean).join(' ') }}</code>
                </span>
              </div>
              <div v-if="p.default_autoresponder_reply_to" class="default-item">
                <span class="default-label">Reply-To autoresponder:</span>
                <span class="default-values">
                  <code>{{ p.default_autoresponder_reply_to }}</code>
                </span>
              </div>
            </div>
          </div>

          <div class="project-actions">
            <router-link
              class="btn small secondary"
              :to="{ name: 'forms', query: { project_id: String(p.id) } }"
            >
              Vedi form
            </router-link>
            <button type="button" class="btn small secondary" @click="openEdit(p)">Modifica</button>
            <button type="button" class="btn small danger" @click="openDelete(p)">Elimina</button>
          </div>
        </div>
      </div>
    </div>

    <!-- Modale Crea / Modifica Progetto -->
    <div v-if="modalOpen" class="modal-backdrop" role="dialog" aria-modal="true" @click.self="closeModal">
      <div class="modal card">
        <div class="flex between" style="margin-bottom:14px">
          <h3 style="margin:0">{{ editingId ? 'Modifica progetto' : 'Nuovo progetto' }}</h3>
          <button type="button" class="btn small ghost" :disabled="saving" @click="closeModal">✕</button>
        </div>

        <form @submit.prevent="save">
          <div class="field-group">
            <label class="field-label" for="proj-name">Nome progetto / cliente *</label>
            <input
              id="proj-name"
              v-model="draft.name"
              type="text"
              required
              maxlength="190"
              placeholder="Es. Arredo Bagno Mira, Nasole Consulting..."
            />
            <p v-if="firstError('name')" class="field-err">{{ firstError('name') }}</p>
          </div>

          <div class="field-group">
            <label class="field-label" for="proj-desc">Descrizione / note interne</label>
            <textarea
              id="proj-desc"
              v-model="draft.description"
              rows="2"
              placeholder="Note facoltative sul cliente o sui siti collegati..."
            ></textarea>
          </div>

          <div class="field-group">
            <label class="field-label" for="proj-origins">Origini CORS di default (una per riga)</label>
            <textarea
              id="proj-origins"
              v-model="draft.originsText"
              rows="3"
              placeholder="https://www.cliente.it&#10;https://cliente.it"
            ></textarea>
            <p class="muted small" style="margin:4px 0 0">
              Precompilate sui nuovi form creati nel progetto (e applicabili su richiesta dai form esistenti).
            </p>
            <p v-if="firstError('default_allowed_origins')" class="field-err">
              {{ firstError('default_allowed_origins') }}
            </p>
          </div>

          <div class="field-group">
            <label class="field-label" for="proj-recipients">Destinatari notifica email (To) di default (uno per riga)</label>
            <textarea
              id="proj-recipients"
              v-model="draft.recipientsText"
              rows="2"
              placeholder="info@cliente.it&#10;commerciale@cliente.it"
            ></textarea>
            <p class="muted small" style="margin:4px 0 0">
              Precompilati automaticamente sui nuovi form del progetto (anche da API/MCP).
            </p>
            <p v-if="firstError('default_notify_recipients')" class="field-err">
              {{ firstError('default_notify_recipients') }}
            </p>
          </div>

          <div class="grid-2">
            <div class="field-group">
              <label class="field-label" for="proj-cc">CC notifica di default (uno per riga)</label>
              <textarea
                id="proj-cc"
                v-model="draft.ccText"
                rows="2"
                placeholder="ufficio@cliente.it"
              ></textarea>
              <p v-if="firstError('default_notify_cc')" class="field-err">
                {{ firstError('default_notify_cc') }}
              </p>
            </div>
            <div class="field-group">
              <label class="field-label" for="proj-bcc">BCC notifica di default (uno per riga)</label>
              <textarea
                id="proj-bcc"
                v-model="draft.bccText"
                rows="2"
                placeholder="archivio@agenzia.it"
              ></textarea>
              <p v-if="firstError('default_notify_bcc')" class="field-err">
                {{ firstError('default_notify_bcc') }}
              </p>
            </div>
          </div>

          <div class="email-defaults-box">
            <div class="email-defaults-title">Mittente email di default (opzionale)</div>
            <div class="grid-2">
              <div class="field-group">
                <label class="field-label" for="proj-nfn">Nome mittente notifiche</label>
                <input
                  id="proj-nfn"
                  v-model="draft.notifyFromName"
                  type="text"
                  maxlength="190"
                  placeholder="Es. Richieste Sito Cliente"
                />
                <p v-if="firstError('default_notify_from_name')" class="field-err">
                  {{ firstError('default_notify_from_name') }}
                </p>
              </div>
              <div class="field-group">
                <label class="field-label" for="proj-nfe">Email mittente notifiche</label>
                <input
                  id="proj-nfe"
                  v-model="draft.notifyFromEmail"
                  type="email"
                  maxlength="190"
                  placeholder="noreply@dominio-autorizzato.it"
                />
                <p v-if="firstError('default_notify_from_email')" class="field-err">
                  {{ firstError('default_notify_from_email') }}
                </p>
              </div>
            </div>

            <div class="grid-2">
              <div class="field-group">
                <label class="field-label" for="proj-afn">Nome mittente autoresponder</label>
                <input
                  id="proj-afn"
                  v-model="draft.autoresponderFromName"
                  type="text"
                  maxlength="190"
                  placeholder="Es. Arredo Bagno Mira"
                />
                <p v-if="firstError('default_autoresponder_from_name')" class="field-err">
                  {{ firstError('default_autoresponder_from_name') }}
                </p>
              </div>
              <div class="field-group">
                <label class="field-label" for="proj-afe">Email mittente autoresponder</label>
                <input
                  id="proj-afe"
                  v-model="draft.autoresponderFromEmail"
                  type="email"
                  maxlength="190"
                  placeholder="noreply@dominio-autorizzato.it"
                />
                <p v-if="firstError('default_autoresponder_from_email')" class="field-err">
                  {{ firstError('default_autoresponder_from_email') }}
                </p>
              </div>
            </div>

            <div class="field-group" style="margin-bottom:4px">
              <label class="field-label" for="proj-art">Reply-To autoresponder</label>
              <input
                id="proj-art"
                v-model="draft.autoresponderReplyTo"
                type="email"
                maxlength="190"
                placeholder="info@cliente.it"
              />
              <p v-if="firstError('default_autoresponder_reply_to')" class="field-err">
                {{ firstError('default_autoresponder_reply_to') }}
              </p>
            </div>
            <p class="muted small" style="margin:4px 0 0">
              Le email mittente (<em>From Email</em>) personalizzate devono essere autorizzate dal server SMTP / DNS (SPF, DKIM).
            </p>
          </div>

          <div class="modal-actions">
            <button type="button" class="btn secondary" :disabled="saving" @click="closeModal">Annulla</button>
            <button type="submit" class="btn" :disabled="saving">
              {{ saving ? 'Salvataggio…' : (editingId ? 'Salva progetto' : 'Crea progetto') }}
            </button>
          </div>
        </form>
      </div>
    </div>

    <!-- Modale eliminazione progetto (non elimina i form) -->
    <div v-if="deleteTarget" class="modal-backdrop" role="dialog" aria-modal="true" @click.self="closeDelete">
      <div class="modal card">
        <div class="flex between" style="margin-bottom:12px">
          <h3 style="margin:0">Eliminare il progetto "{{ deleteTarget.name }}"?</h3>
          <button type="button" class="btn small ghost" :disabled="deleting" @click="closeDelete">✕</button>
        </div>

        <div class="alert info small" style="margin-bottom:14px">
          <template v-if="deleteTarget.forms_count > 0">
            I <strong>{{ deleteTarget.forms_count }} form</strong> collegati a questo progetto
            <strong>NON verranno eliminati</strong>: resteranno attivi e saranno spostati in <em>«Senza progetto»</em>.
          </template>
          <template v-else>
            Questo progetto non contiene alcun form e può essere eliminato senza impatto sui moduli esistenti.
          </template>
        </div>

        <div class="modal-actions">
          <button type="button" class="btn secondary" :disabled="deleting" @click="closeDelete">Annulla</button>
          <button type="button" class="btn danger-solid" :disabled="deleting" @click="confirmDelete">
            {{ deleting ? 'Eliminazione…' : 'Elimina progetto' }}
          </button>
        </div>
      </div>
    </div>
  </div>
</template>

<style scoped>
.empty-state {
  text-align: center;
  padding: 36px 20px;
}
.project-card {
  padding: 16px 18px;
  margin-bottom: 12px;
}
.project-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 18px;
}
.project-main {
  flex: 1 1 auto;
  min-width: 0;
}
.project-title-row {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
}
.project-name {
  font-size: 15.5px;
  color: var(--ed-ink);
}
.project-desc {
  margin: 6px 0 0;
}
.project-defaults {
  display: flex;
  flex-wrap: wrap;
  gap: 8px 18px;
  margin-top: 8px;
}
.default-item {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 6px;
}
.default-label {
  font-weight: 600;
  color: var(--ed-muted);
}
.default-values {
  display: inline-flex;
  flex-wrap: wrap;
  gap: 4px;
}
.project-actions {
  flex: none;
  display: flex;
  align-items: center;
  gap: 6px;
}
.modal-backdrop {
  position: fixed;
  inset: 0;
  background: rgba(10, 16, 22, 0.55);
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 20px;
  z-index: 90;
}
.modal {
  width: 100%;
  max-width: 640px;
  max-height: 90vh;
  overflow: auto;
  margin: 0;
  padding: 20px 22px;
  box-shadow: var(--ed-shadow-pop);
}
.grid-2 {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 12px;
}
.email-defaults-box {
  background: var(--ed-surface-alt, #f8fafc);
  border: 1px solid var(--ed-line-soft);
  border-radius: 8px;
  padding: 12px 14px;
  margin-bottom: 14px;
}
.email-defaults-title {
  font-size: 12.5px;
  font-weight: 700;
  color: var(--ed-muted);
  text-transform: uppercase;
  letter-spacing: 0.03em;
  margin-bottom: 10px;
}
.field-group {
  margin-bottom: 14px;
}
.field-label {
  display: block;
  margin-bottom: 5px;
  font-size: 13px;
  font-weight: 600;
}
.field-err {
  color: var(--ed-high);
  font-size: 12.5px;
  margin: 4px 0 0;
}
.modal-actions {
  display: flex;
  justify-content: flex-end;
  gap: 8px;
  padding-top: 12px;
  border-top: 1px solid var(--ed-line-soft);
}
@media (max-width: 900px) {
  .project-row {
    flex-direction: column;
    align-items: stretch;
    gap: 12px;
  }
  .project-actions {
    flex-wrap: wrap;
  }
  .grid-2 {
    grid-template-columns: 1fr;
  }
}
</style>
