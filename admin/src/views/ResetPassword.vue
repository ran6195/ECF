<script setup>
import { ref, computed } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { api } from '../api/client'
import { useToast } from '../composables/useToast'
import logoPos from '../assets/edysma-logo.svg'
import logoNeg from '../assets/edysma-logo-negativo.svg'

const route = useRoute()
const router = useRouter()
const toast = useToast()

const token = computed(() => String(route.query.token || ''))
const newPassword = ref('')
const confirmPassword = ref('')
const showPassword = ref(false)
const loading = ref(false)
const error = ref('')

async function submit() {
  error.value = ''
  if (!token.value) {
    error.value = 'Link non valido o incompleto.'
    return
  }
  if (newPassword.value.length < 8) {
    error.value = 'La password deve avere almeno 8 caratteri.'
    return
  }
  if (newPassword.value !== confirmPassword.value) {
    error.value = 'Le password non coincidono.'
    return
  }

  loading.value = true
  try {
    const res = await api.post('/api/auth/reset-password', {
      token: token.value,
      new_password: newPassword.value,
    })
    toast.success(res.message || 'Password impostata. Ora puoi accedere.')
    router.push({ name: 'login' })
  } catch (e) {
    error.value = e.message || 'Impossibile impostare la password.'
  } finally {
    loading.value = false
  }
}
</script>

<template>
  <div class="auth-page">
    <main class="auth-center">
      <form class="auth-card" @submit.prevent="submit">
        <div class="auth-brand">
          <div class="auth-brand-lockup">
            <img class="ed-logo-p" :src="logoPos" alt="Edysma" />
            <img class="ed-logo-n" :src="logoNeg" alt="Edysma" />
            <span class="auth-product">ECF</span>
          </div>
        </div>

        <h1 class="auth-title">Imposta password</h1>
        <p class="auth-subtitle">Scegli una nuova password di almeno 8 caratteri.</p>

        <div v-if="error" class="alert error small" style="margin-bottom:16px">{{ error }}</div>

        <div class="auth-field">
          <label class="auth-label" for="rp-pw">
            Nuova password<span class="req" aria-hidden="true">*</span>
          </label>
          <div class="password-group">
            <input
              id="rp-pw"
              v-model="newPassword"
              :type="showPassword ? 'text' : 'password'"
              minlength="8"
              required
              autocomplete="new-password"
              placeholder="Minimo 8 caratteri"
            />
            <button
              type="button"
              class="pw-toggle"
              :aria-label="showPassword ? 'Nascondi password' : 'Mostra password'"
              @click="showPassword = !showPassword"
            >
              <svg v-if="!showPassword" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
                <path d="M2 12s3.8-7 10-7 10 7 10 7-3.8 7-10 7S2 12 2 12z" />
                <circle cx="12" cy="12" r="3" />
              </svg>
              <svg v-else width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
                <path d="M17.94 17.94A10.94 10.94 0 0 1 12 19c-6.2 0-10-7-10-7a21.8 21.8 0 0 1 5.06-5.94" />
                <path d="M9.9 4.24A10.94 10.94 0 0 1 12 5c6.2 0 10 7 10 7a21.8 21.8 0 0 1-3.16 4.19" />
                <path d="M14.12 14.12a3 3 0 1 1-4.24-4.24" />
                <line x1="2" y1="2" x2="22" y2="22" />
              </svg>
            </button>
          </div>
        </div>

        <div class="auth-field">
          <label class="auth-label" for="rp-cnf">
            Conferma password<span class="req" aria-hidden="true">*</span>
          </label>
          <input
            id="rp-cnf"
            v-model="confirmPassword"
            :type="showPassword ? 'text' : 'password'"
            minlength="8"
            required
            autocomplete="new-password"
            placeholder="Ripeti la password"
          />
        </div>

        <button class="btn auth-submit" type="submit" :disabled="loading || !token">
          {{ loading ? 'Salvataggio...' : 'Imposta password' }}
        </button>

        <div style="margin-top:16px;text-align:center">
          <router-link class="small" :to="{ name: 'login' }">← Torna ad Accedi</router-link>
        </div>
      </form>
    </main>

    <footer class="auth-footer">
      <a class="auth-footer-logo" href="https://www.edysma.com" target="_blank" rel="noopener" aria-label="Edysma">
        <img class="ed-logo-p" :src="logoPos" alt="Edysma" />
        <img class="ed-logo-n" :src="logoNeg" alt="Edysma" />
      </a>
      <p>
        Tutti i diritti riservati · Sistema realizzato da
        <a href="https://www.edysma.com" target="_blank" rel="noopener">Edysma</a>
      </p>
    </footer>
  </div>
</template>

<style scoped>
.auth-page { min-height: 100vh; display: flex; flex-direction: column; align-items: center; justify-content: space-between; padding: 36px 20px 28px; background: var(--ed-bg); }
.auth-center { flex: 1; width: 100%; display: flex; align-items: center; justify-content: center; padding: 16px 0; }
.auth-card { width: 100%; max-width: 440px; background: var(--ed-surface); border: 1px solid var(--ed-line); border-radius: 10px; box-shadow: 0 2px 10px rgba(21, 32, 43, .05); padding: 38px 40px 40px; }
.auth-brand { display: flex; justify-content: center; margin-bottom: 14px; }
.auth-brand-lockup { display: inline-flex; flex-direction: column; align-items: flex-start; }
.auth-brand-lockup img { width: 96px; height: auto; display: block; }
.auth-product { margin-top: 2px; font-size: 11px; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; color: var(--ed-muted); }
.auth-title { text-align: center; font-size: 21px; font-weight: 700; color: var(--ed-fg); margin: 0 0 8px; }
.auth-subtitle { text-align: center; color: var(--ed-muted); font-size: 13.5px; margin: 0 0 22px; }
.auth-field { margin-bottom: 18px; }
.auth-label { display: block; font-size: 13px; font-weight: 600; color: var(--ed-fg); margin-bottom: 6px; }
.req { color: var(--ed-high); margin-left: 2px; }
.auth-card input[type="password"], .auth-card input[type="text"] { height: 40px; padding: 0 13px; font-size: 14px; border-color: var(--ed-line); border-radius: var(--ed-r-md); }
.password-group { display: flex; align-items: stretch; border: 1px solid var(--ed-line); border-radius: var(--ed-r-md); background: var(--ed-surface); overflow: hidden; }
.password-group:focus-within { border-color: var(--ed-brand); box-shadow: 0 0 0 3px var(--ed-brand-soft); }
.password-group input { flex: 1; min-width: 0; border: 0 !important; box-shadow: none !important; border-radius: 0 !important; }
.pw-toggle { flex: none; width: 42px; border: 0; border-left: 1px solid var(--ed-line); background: var(--ed-surface); color: var(--ed-muted); display: inline-grid; place-items: center; cursor: pointer; }
.pw-toggle:hover { background: var(--ed-line-soft); color: var(--ed-fg); }
.auth-submit { width: 100%; height: 40px; font-size: 14.5px; font-weight: 600; margin-top: 4px; }
.auth-footer { display: flex; flex-direction: column; align-items: center; gap: 8px; padding-top: 20px; text-align: center; }
.auth-footer-logo { display: inline-flex; line-height: 0; }
.auth-footer-logo img { width: 88px; height: auto; }
.auth-footer p { margin: 0; font-size: 12.5px; color: var(--ed-muted); }
@media (max-width: 480px) { .auth-card { padding: 28px 22px 30px; } }
</style>
