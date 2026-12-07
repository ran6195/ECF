<script setup>
import { ref } from 'vue'
import { api, ApiError } from '../api/client'
import { useAuth } from '../api/auth'
import { useToast } from '../composables/useToast'

const { user, setSession } = useAuth()
const toast = useToast()

const currentPassword = ref('')
const newPassword = ref('')
const confirmPassword = ref('')
const saving = ref(false)
const errors = ref({})

const capabilityLabels = [
  { key: 'view_forms', label: 'Visualizza form e snippet' },
  { key: 'view_submissions', label: 'Consulta ed esporta submission per form' },
  { key: 'view_all_submissions', label: 'Vista globale filtrabile di tutte le submission' },
  { key: 'create_forms', label: 'Crea e duplica form' },
  { key: 'edit_forms', label: 'Modifica form' },
  { key: 'publish_forms', label: 'Pubblica / disattiva form e configura integrazioni' },
  { key: 'delete_forms', label: 'Elimina form' },
  { key: 'manage_users', label: 'Gestisce utenti subordinati' },
  { key: 'manage_api_keys', label: 'Gestisce Chiavi API (/api/v1)' },
  { key: 'view_audit_logs', label: 'Consulta ed esporta il registro attività' },
]

async function changePassword() {
  errors.value = {}
  if (newPassword.value !== confirmPassword.value) {
    errors.value = { confirm_password: ['Le password non coincidono.'] }
    return
  }

  saving.value = true
  try {
    const res = await api.post('/api/auth/change-password', {
      current_password: currentPassword.value,
      new_password: newPassword.value,
    })
    setSession(res.data.token, res.data.user)
    currentPassword.value = ''
    newPassword.value = ''
    confirmPassword.value = ''
    toast.success('Password aggiornata. Eventuali altre sessioni aperte sono state revocate.')
  } catch (e) {
    if (e instanceof ApiError && e.errors) errors.value = e.errors
    toast.error(e.message || 'Impossibile aggiornare la password.')
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <div class="container">
    <div class="page-head">
      <div>
        <h1>Il tuo profilo</h1>
        <p>Dettagli account, ruolo assegnato e gestione della password personale.</p>
      </div>
    </div>

    <div class="grid-2" style="align-items:start">
      <div class="card">
        <h2 style="margin:0 0 14px;font-size:16px">Account e permessi</h2>
        <div class="form-row">
          <div class="muted small">Nome</div>
          <strong>{{ user?.name || '—' }}</strong>
        </div>
        <div class="form-row">
          <div class="muted small">Email</div>
          <strong>{{ user?.email }}</strong>
        </div>
        <div class="form-row">
          <div class="muted small" style="margin-bottom:4px">Ruolo</div>
          <span class="badge active">{{ user?.role_label || user?.role }}</span>
        </div>

        <div style="border-top:1px solid var(--ed-line);padding-top:12px;margin-top:12px">
          <div class="field-label" style="margin-bottom:8px">Permessi attivi</div>
          <ul class="cap-list">
            <li v-for="c in capabilityLabels" :key="c.key" :class="{ enabled: user?.capabilities?.[c.key] }">
              <span class="cap-mark">{{ user?.capabilities?.[c.key] ? '✓' : '—' }}</span>
              <span>{{ c.label }}</span>
            </li>
          </ul>
        </div>
      </div>

      <div class="card">
        <h2 style="margin:0 0 14px;font-size:16px">Cambia password</h2>
        <form @submit.prevent="changePassword">
          <div class="form-row">
            <label class="field-label" for="cur-pw">Password attuale</label>
            <input id="cur-pw" v-model="currentPassword" type="password" required autocomplete="current-password" />
            <p v-if="errors.current_password" class="alert error small" style="margin-top:6px">{{ errors.current_password[0] }}</p>
          </div>
          <div class="form-row">
            <label class="field-label" for="new-pw">Nuova password (min. 8 caratteri)</label>
            <input id="new-pw" v-model="newPassword" type="password" minlength="8" required autocomplete="new-password" />
            <p v-if="errors.new_password" class="alert error small" style="margin-top:6px">{{ errors.new_password[0] }}</p>
          </div>
          <div class="form-row">
            <label class="field-label" for="cnf-pw">Conferma nuova password</label>
            <input id="cnf-pw" v-model="confirmPassword" type="password" minlength="8" required autocomplete="new-password" />
            <p v-if="errors.confirm_password" class="alert error small" style="margin-top:6px">{{ errors.confirm_password[0] }}</p>
          </div>
          <button type="submit" class="btn" :disabled="saving">
            {{ saving ? 'Aggiornamento...' : 'Aggiorna password' }}
          </button>
        </form>
      </div>
    </div>
  </div>
</template>

<style scoped>
.cap-list {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: 6px;
  font-size: 13.5px;
}
.cap-list li {
  display: flex;
  align-items: center;
  gap: 8px;
  color: var(--ed-muted);
}
.cap-list li.enabled {
  color: var(--ed-fg);
  font-weight: 600;
}
.cap-mark {
  width: 18px;
  text-align: center;
  font-weight: 700;
}
.cap-list li.enabled .cap-mark {
  color: var(--ed-ok);
}
</style>
