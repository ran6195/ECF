<script setup>
import { ref } from 'vue'
import { useRouter } from 'vue-router'
import { api } from '../api/client'
import { useAuth } from '../api/auth'
import { useToast } from '../composables/useToast'
import logoPos from '../assets/edysma-logo.svg'
import logoNeg from '../assets/edysma-logo-negativo.svg'

const email = ref('')
const password = ref('')
const remember = ref(true)
const showPassword = ref(false)
const error = ref('')
const loading = ref(false)
const forgotMode = ref(false)
const forgotSent = ref('')

const router = useRouter()
const { setSession } = useAuth()
const toast = useToast()

async function submit() {
  error.value = ''
  loading.value = true
  try {
    if (forgotMode.value) {
      const res = await api.post('/api/auth/forgot-password', { email: email.value })
      forgotSent.value = res.message || 'Se l\'email è registrata, riceverai un link di recupero.'
      toast.success('Richiesta di recupero inviata.')
    } else {
      const res = await api.post('/api/auth/login', {
        email: email.value,
        password: password.value,
        remember: remember.value,
      })
      setSession(res.data.token, res.data.user, remember.value)
      toast.success('Accesso effettuato.')
      router.push({ name: 'forms' })
    }
  } catch (e) {
    error.value = e.message || (forgotMode.value ? 'Impossibile inviare il link.' : 'Credenziali non valide.')
  } finally {
    loading.value = false
  }
}

function toggleForgot() {
  forgotMode.value = !forgotMode.value
  error.value = ''
  forgotSent.value = ''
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

        <h1 class="auth-title">{{ forgotMode ? 'Recupera password' : 'Accedi' }}</h1>

        <p v-if="forgotMode" class="auth-subtitle">
          Inserisci la tua email per ricevere il link di reimpostazione.
        </p>

        <div v-if="error" class="alert error small" style="margin-bottom:16px">{{ error }}</div>
        <div v-if="forgotSent" class="alert success small" style="margin-bottom:16px">{{ forgotSent }}</div>

        <div class="auth-field">
          <label class="auth-label" for="login-email">
            Email<span class="req" aria-hidden="true">*</span>
          </label>
          <input
            id="login-email"
            v-model="email"
            type="email"
            required
            autocomplete="username"
            placeholder="nome@edysma.com"
          />
        </div>

        <div v-if="!forgotMode" class="auth-field">
          <label class="auth-label" for="login-password">
            Password<span class="req" aria-hidden="true">*</span>
          </label>
          <div class="password-group">
            <input
              id="login-password"
              v-model="password"
              :type="showPassword ? 'text' : 'password'"
              required
              autocomplete="current-password"
              placeholder="••••••••"
            />
            <button
              type="button"
              class="pw-toggle"
              :aria-label="showPassword ? 'Nascondi password' : 'Mostra password'"
              :title="showPassword ? 'Nascondi password' : 'Mostra password'"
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

        <div v-if="!forgotMode" class="auth-options">
          <label class="remember-row">
            <input type="checkbox" v-model="remember" />
            <span>Ricordami</span>
          </label>
          <button type="button" class="link-btn" @click="toggleForgot">
            Password dimenticata?
          </button>
        </div>

        <button class="btn auth-submit" type="submit" :disabled="loading">
          {{ loading ? 'Attendere...' : (forgotMode ? 'Invia link di recupero' : 'Accedi') }}
        </button>

        <div v-if="forgotMode" style="margin-top:16px;text-align:center">
          <button type="button" class="link-btn" @click="toggleForgot">
            ← Torna ad Accedi
          </button>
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
.auth-page {
  min-height: 100vh;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: space-between;
  padding: 36px 20px 28px;
  background: var(--ed-bg);
}

.auth-center {
  flex: 1;
  width: 100%;
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 16px 0;
}

.auth-card {
  width: 100%;
  max-width: 440px;
  background: var(--ed-surface);
  border: 1px solid var(--ed-line);
  border-radius: 10px;
  box-shadow: 0 2px 10px rgba(21, 32, 43, .05);
  padding: 38px 40px 40px;
}

.auth-brand {
  display: flex;
  justify-content: center;
  margin-bottom: 14px;
}

.auth-brand-lockup {
  display: inline-flex;
  flex-direction: column;
  align-items: flex-start;
}

.auth-brand-lockup img {
  width: 96px;
  height: auto;
  display: block;
}

.auth-product {
  margin-top: 2px;
  font-size: 11px;
  font-weight: 700;
  letter-spacing: .06em;
  text-transform: uppercase;
  color: var(--ed-muted);
}

.auth-title {
  text-align: center;
  font-size: 21px;
  font-weight: 700;
  color: var(--ed-fg);
  margin: 0 0 24px;
}

.auth-subtitle {
  text-align: center;
  color: var(--ed-muted);
  font-size: 13.5px;
  margin: -14px 0 20px;
}

.auth-field {
  margin-bottom: 18px;
}

.auth-label {
  display: block;
  font-size: 13px;
  font-weight: 600;
  color: var(--ed-fg);
  margin-bottom: 6px;
}

.req {
  color: var(--ed-high);
  margin-left: 2px;
}

.auth-card input[type="email"],
.auth-card input[type="password"],
.auth-card input[type="text"] {
  height: 40px;
  padding: 0 13px;
  font-size: 14px;
  border-color: var(--ed-line);
  border-radius: var(--ed-r-md);
}

.password-group {
  display: flex;
  align-items: stretch;
  border: 1px solid var(--ed-line);
  border-radius: var(--ed-r-md);
  background: var(--ed-surface);
  overflow: hidden;
  transition: border-color .12s, box-shadow .12s;
}

.password-group:hover {
  border-color: var(--ed-muted);
}

.password-group:focus-within {
  border-color: var(--ed-brand);
  box-shadow: 0 0 0 3px var(--ed-brand-soft);
}

.password-group input {
  flex: 1;
  min-width: 0;
  border: 0 !important;
  box-shadow: none !important;
  border-radius: 0 !important;
}

.pw-toggle {
  flex: none;
  width: 42px;
  border: 0;
  border-left: 1px solid var(--ed-line);
  background: var(--ed-surface);
  color: var(--ed-muted);
  display: inline-grid;
  place-items: center;
  cursor: pointer;
  transition: background .12s, color .12s;
}

.pw-toggle:hover {
  background: var(--ed-line-soft);
  color: var(--ed-fg);
}

.auth-options {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  margin: 4px 0 22px;
}

.remember-row {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  font-size: 13.5px;
  color: var(--ed-fg);
  cursor: pointer;
  user-select: none;
}

.remember-row input {
  width: 16px;
  height: 16px;
  margin: 0;
}

.link-btn {
  border: 0;
  background: transparent;
  padding: 0;
  font-family: var(--ed-font);
  font-size: 13px;
  font-weight: 600;
  color: var(--ed-muted);
  cursor: pointer;
}

.link-btn:hover {
  color: var(--ed-brand);
  text-decoration: underline;
}

.auth-submit {
  width: 100%;
  height: 40px;
  font-size: 14.5px;
  font-weight: 600;
}

.auth-footer {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 8px;
  padding-top: 20px;
  text-align: center;
}

.auth-footer-logo {
  display: inline-flex;
  line-height: 0;
}

.auth-footer-logo img {
  width: 88px;
  height: auto;
}

.auth-footer p {
  margin: 0;
  font-size: 12.5px;
  color: var(--ed-muted);
}

@media (max-width: 480px) {
  .auth-card {
    padding: 28px 22px 30px;
  }
}
</style>
