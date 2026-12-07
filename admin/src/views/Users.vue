<script setup>
import { ref, reactive, computed, onMounted } from 'vue'
import { api, ApiError } from '../api/client'
import { useToast } from '../composables/useToast'

const toast = useToast()

const users = ref([])
const assignableRoles = ref([])
const roleLabels = ref({})
const mailConfigured = ref(false)
const canGrantAuditLogs = ref(false)
const loading = ref(true)
const roleFilter = ref('all')
const query = ref('')

// Modale creazione / modifica
const modalOpen = ref(false)
const saving = ref(false)
const editingId = ref(null)
const formErrors = ref({})
const form = reactive({
  name: '',
  email: '',
  role: 'viewer',
  is_active: true,
  can_view_audit_logs: false,
  send_invite: false,
  password: '',
})

const filteredUsers = computed(() => {
  const q = query.value.trim().toLowerCase()
  return users.value.filter((u) => {
    if (roleFilter.value !== 'all' && u.role !== roleFilter.value) return false
    if (q) {
      const hay = `${u.name || ''} ${u.email || ''}`.toLowerCase()
      if (!hay.includes(q)) return false
    }
    return true
  })
})

function roleBadgeClass(role) {
  if (role === 'super_admin') return 'active'
  if (role === 'admin') return 'info'
  if (role === 'editor') return 'draft'
  return 'disabled'
}

async function load() {
  loading.value = true
  try {
    const res = await api.get('/api/users')
    users.value = res.data.items || []
    assignableRoles.value = res.data.assignable_roles || []
    roleLabels.value = res.data.role_labels || {}
    mailConfigured.value = !!res.data.mail_configured
    canGrantAuditLogs.value = !!res.data.can_grant_audit_logs
  } catch (e) {
    toast.error(e.message || 'Errore nel caricamento degli utenti.')
  } finally {
    loading.value = false
  }
}

function openCreate() {
  editingId.value = null
  formErrors.value = {}
  form.name = ''
  form.email = ''
  form.role = assignableRoles.value.includes('editor')
    ? 'editor'
    : (assignableRoles.value[0] || 'viewer')
  form.is_active = true
  form.can_view_audit_logs = false
  form.send_invite = mailConfigured.value
  form.password = ''
  modalOpen.value = true
}

function openEdit(u) {
  editingId.value = u.id
  formErrors.value = {}
  form.name = u.name || ''
  form.email = u.email
  form.role = u.role
  form.is_active = !!u.is_active
  form.can_view_audit_logs = !!u.audit_logs_granted
  form.send_invite = false
  form.password = ''
  modalOpen.value = true
}

async function submitModal() {
  saving.value = true
  formErrors.value = {}
  try {
    if (editingId.value) {
      const payload = {
        name: form.name,
        email: form.email,
        role: form.role,
        is_active: form.is_active,
      }
      if (canGrantAuditLogs.value && form.role === 'admin') {
        payload.can_view_audit_logs = !!form.can_view_audit_logs
      }
      if (form.password) payload.password = form.password
      const res = await api.put(`/api/users/${editingId.value}`, payload)
      toast.success(res.message || 'Utente aggiornato.')
    } else {
      const payload = {
        name: form.name,
        email: form.email,
        role: form.role,
        send_invite: form.send_invite,
      }
      if (canGrantAuditLogs.value && form.role === 'admin') {
        payload.can_view_audit_logs = !!form.can_view_audit_logs
      }
      if (!form.send_invite) payload.password = form.password
      const res = await api.post('/api/users', payload)
      if (res.data?.warning) {
        toast.warning(res.data.warning)
      } else {
        toast.success(res.message || 'Utente creato.')
      }
    }
    modalOpen.value = false
    await load()
  } catch (e) {
    if (e instanceof ApiError && e.errors) formErrors.value = e.errors
    toast.error(e.message || 'Errore durante il salvataggio.')
  } finally {
    saving.value = false
  }
}

async function toggleActive(u) {
  const next = !u.is_active
  const verb = next ? 'riattivare' : 'disattivare'
  if (!confirm(`Vuoi ${verb} l'account di ${u.name || u.email}?`)) return
  try {
    await api.put(`/api/users/${u.id}`, { is_active: next })
    toast.success(next ? 'Account riattivato.' : 'Account disattivato e sessioni revocate.')
    await load()
  } catch (e) {
    toast.error(e.message || 'Operazione non riuscita.')
  }
}

async function resendInvite(u) {
  try {
    const res = await api.post(`/api/users/${u.id}/invite`)
    toast.success(res.message || `Invito inviato a ${u.email}.`)
  } catch (e) {
    toast.error(e.message || 'Impossibile inviare l\'email di invito.')
  }
}

async function removeUser(u) {
  if (!confirm(`Eliminare definitivamente l'utente "${u.name || u.email}"?`)) return
  try {
    await api.del(`/api/users/${u.id}`)
    toast.success('Utente eliminato.')
    await load()
  } catch (e) {
    toast.error(e.message || 'Impossibile eliminare l\'utente.')
  }
}

onMounted(load)
</script>

<template>
  <div class="container">
    <div class="page-head">
      <div>
        <h1>Utenti e permessi</h1>
        <p>Gerarchia del team interno (Super Admin &gt; Admin &gt; Editor &gt; Viewer). Ogni modifica di ruolo o stato revoca subito le sessioni attive.</p>
      </div>
      <button v-if="assignableRoles.length" type="button" class="btn" @click="openCreate">+ Nuovo utente</button>
    </div>

    <div v-if="!loading && users.length" class="toolbar">
      <div class="search-box">
        <input v-model="query" type="search" placeholder="Cerca per nome o email..." aria-label="Cerca utente" />
      </div>
      <div class="ed-tabs" role="tablist">
        <button type="button" role="tab" :aria-selected="roleFilter === 'all'" @click="roleFilter = 'all'">
          Tutti <span class="tab-count">{{ users.length }}</span>
        </button>
        <button
          v-for="(label, roleKey) in roleLabels"
          :key="roleKey"
          type="button"
          role="tab"
          :aria-selected="roleFilter === roleKey"
          @click="roleFilter = roleKey"
        >
          {{ label }}
        </button>
      </div>
      <span class="muted small toolbar-count">{{ filteredUsers.length }} utenti</span>
    </div>

    <div v-if="loading" class="card muted">Caricamento...</div>

    <div v-else class="card" style="padding:0;overflow:hidden">
      <div v-if="!filteredUsers.length" style="padding:30px 20px;text-align:center" class="muted">
        Nessun utente trovato con i filtri correnti.
      </div>
      <div v-else style="overflow-x:auto">
        <table>
          <thead>
            <tr>
              <th>Utente</th>
              <th>Ruolo</th>
              <th>Stato</th>
              <th>Creato da</th>
              <th>Ultimo accesso</th>
              <th style="text-align:right">Azioni</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="u in filteredUsers" :key="u.id">
              <td>
                <div class="flex" style="gap:6px">
                  <strong>{{ u.name || '—' }}</strong>
                  <span v-if="u.is_self" class="badge info">Tu</span>
                </div>
                <div class="muted small">{{ u.email }}</div>
              </td>
              <td>
                <div class="flex" style="gap:6px;flex-wrap:wrap">
                  <span class="badge" :class="roleBadgeClass(u.role)">{{ u.role_label }}</span>
                  <span
                    v-if="u.audit_logs_granted"
                    class="badge draft"
                    title="Accesso al Registro attività e scope API/MCP audit:read concesso da un Super Admin"
                  >
                    + Log
                  </span>
                </div>
              </td>
              <td>
                <span class="badge" :class="u.is_active ? 'active' : 'error'">
                  {{ u.is_active ? 'Attivo' : 'Disattivato' }}
                </span>
              </td>
              <td class="small muted">{{ u.parent_label || 'Sistema' }}</td>
              <td class="small muted" style="white-space:nowrap">{{ u.last_login_at || 'Mai' }}</td>
              <td style="text-align:right;white-space:nowrap">
                <template v-if="u.can_manage">
                  <div class="flex" style="justify-content:flex-end;gap:6px">
                    <button type="button" class="btn small secondary" @click="openEdit(u)">Modifica</button>
                    <button
                      v-if="mailConfigured && u.is_active"
                      type="button"
                      class="btn small secondary"
                      title="Invia link via email per impostare/reimpostare la password"
                      @click="resendInvite(u)"
                    >
                      Invita
                    </button>
                    <button type="button" class="btn small secondary" @click="toggleActive(u)">
                      {{ u.is_active ? 'Disattiva' : 'Riattiva' }}
                    </button>
                    <button type="button" class="btn small danger" @click="removeUser(u)">Elimina</button>
                  </div>
                </template>
                <span v-else class="muted small">{{ u.is_self ? 'Usa Profilo' : 'Protetto' }}</span>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>

    <!-- Legenda rapida ruoli -->
    <div class="card role-guide">
      <h3 style="margin:0 0 10px;font-size:15px">Riepilogo permessi per ruolo</h3>
      <div class="role-grid">
        <div>
          <span class="badge active">Super Admin</span>
          <p class="muted small">Accesso completo: form, submission, utenti di ogni livello, tutte le Chiavi API/MCP e Registro attività.</p>
        </div>
        <div>
          <span class="badge info">Admin</span>
          <p class="muted small">Gestisce form, pubblicazione, integrazioni, submission, utenti Editor/Viewer e le proprie Chiavi API/MCP (log solo se autorizzato).</p>
        </div>
        <div>
          <span class="badge draft">Editor</span>
          <p class="muted small">Crea e modifica form (in bozza), duplica e consulta/esporta submission. Segreti nascosti.</p>
        </div>
        <div>
          <span class="badge disabled">Viewer</span>
          <p class="muted small">Sola lettura su form, snippet e submission (incluso export CSV).</p>
        </div>
      </div>
    </div>

    <!-- Modale Crea / Modifica Utente -->
    <div v-if="modalOpen" class="modal-backdrop" @click.self="modalOpen = false">
      <div class="modal card">
        <div class="flex between" style="margin-bottom:14px">
          <h3 style="margin:0">{{ editingId ? 'Modifica utente' : 'Nuovo utente' }}</h3>
          <button type="button" class="btn small ghost" @click="modalOpen = false">✕</button>
        </div>

        <form @submit.prevent="submitModal">
          <div class="grid-2">
            <div class="form-row">
              <label class="field-label">Nome e cognome</label>
              <input v-model="form.name" type="text" placeholder="Es. Giulia Verdi" maxlength="190" />
              <p v-if="formErrors.name" class="alert error small" style="margin-top:6px">{{ formErrors.name[0] }}</p>
            </div>
            <div class="form-row">
              <label class="field-label">Ruolo *</label>
              <select v-model="form.role" required>
                <option v-for="r in assignableRoles" :key="r" :value="r">{{ roleLabels[r] || r }}</option>
              </select>
              <p v-if="formErrors.role" class="alert error small" style="margin-top:6px">{{ formErrors.role[0] }}</p>
            </div>
          </div>

          <div class="form-row">
            <label class="field-label">Email *</label>
            <input v-model="form.email" type="email" placeholder="nome@edysma.com" required />
            <p v-if="formErrors.email" class="alert error small" style="margin-top:6px">{{ formErrors.email[0] }}</p>
          </div>

          <div v-if="canGrantAuditLogs && form.role === 'admin'" class="form-row audit-grant-box">
            <label class="flex" style="font-weight:600;font-size:13.5px;cursor:pointer">
              <input type="checkbox" v-model="form.can_view_audit_logs" />
              Consenti accesso al Registro attività e allo scope API <code>audit:read</code>
            </label>
            <div class="muted small" style="margin-top:4px;padding-left:22px">
              Di default gli Admin non vedono i log. Attivando questa opzione potranno consultare il Registro attività e assegnare <code>audit:read</code> alle proprie chiavi API/MCP.
            </div>
          </div>

          <template v-if="!editingId">
            <div v-if="mailConfigured" class="form-row">
              <label class="flex" style="font-weight:600;font-size:13.5px;cursor:pointer">
                <input type="checkbox" v-model="form.send_invite" />
                Invia email di invito con link per scegliere la password
              </label>
            </div>
            <div v-if="!form.send_invite" class="form-row">
              <label class="field-label">Password iniziale * (min. 8 caratteri)</label>
              <input v-model="form.password" type="password" minlength="8" required autocomplete="new-password" />
              <p v-if="formErrors.password" class="alert error small" style="margin-top:6px">{{ formErrors.password[0] }}</p>
            </div>
          </template>

          <template v-else>
            <div class="form-row">
              <label class="flex" style="font-weight:600;font-size:13.5px;cursor:pointer">
                <input type="checkbox" v-model="form.is_active" />
                Account attivo
              </label>
            </div>
            <div class="form-row">
              <label class="field-label">Imposta nuova password (opzionale)</label>
              <input v-model="form.password" type="password" minlength="8" placeholder="Lascia vuoto per mantenere quella attuale" autocomplete="new-password" />
              <p v-if="formErrors.password" class="alert error small" style="margin-top:6px">{{ formErrors.password[0] }}</p>
            </div>
          </template>

          <div class="flex" style="justify-content:flex-end;margin-top:16px">
            <button type="button" class="btn secondary" @click="modalOpen = false">Annulla</button>
            <button type="submit" class="btn" :disabled="saving">
              {{ saving ? 'Salvataggio...' : (editingId ? 'Salva modifiche' : 'Crea utente') }}
            </button>
          </div>
        </form>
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
.search-box { width: 250px; }
.toolbar-count { margin-left: auto; }
.role-guide { padding: 16px 20px; }
.role-grid {
  display: grid;
  grid-template-columns: repeat(4, 1fr);
  gap: 14px;
}
.role-grid p { margin: 6px 0 0; }
.modal-backdrop { position: fixed; inset: 0; background: rgba(10,16,22,.55); display: flex; align-items: center; justify-content: center; padding: 20px; z-index: 80; }
.modal { width: 100%; max-width: 520px; margin: 0; box-shadow: var(--ed-shadow-pop); }
.audit-grant-box { padding: 10px 12px; border: 1px solid var(--ed-line); border-radius: var(--ed-r-md); background: var(--ed-line-soft); }
@media (max-width: 900px) {
  .role-grid { grid-template-columns: 1fr 1fr; }
}
@media (max-width: 600px) {
  .search-box { width: 100%; }
  .toolbar-count { margin-left: 0; }
  .role-grid { grid-template-columns: 1fr; }
}
</style>
