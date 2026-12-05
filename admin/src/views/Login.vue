<script setup>
import { ref } from 'vue'
import { useRouter } from 'vue-router'
import { api } from '../api/client'
import { useAuth } from '../api/auth'
import { useToast } from '../composables/useToast'
import logoPos from '../assets/edysma-logo.svg'
import logoNeg from '../assets/edysma-logo-negativo.svg'

const email = ref('admin@edysma.test')
const password = ref('')
const error = ref('')
const loading = ref(false)

const router = useRouter()
const { setSession } = useAuth()
const toast = useToast()

async function submit() {
  error.value = ''
  loading.value = true
  try {
    const res = await api.post('/api/auth/login', { email: email.value, password: password.value })
    setSession(res.data.token, res.data.user)
    toast.success('Accesso effettuato.')
    router.push({ name: 'forms' })
  } catch (e) {
    error.value = e.message || 'Login fallito.'
  } finally {
    loading.value = false
  }
}
</script>

<template>
  <div class="login-wrap">
    <form class="card login-card" @submit.prevent="submit">
      <div class="login-brand">
        <img class="ed-logo-p" :src="logoPos" alt="Edysma" />
        <img class="ed-logo-n" :src="logoNeg" alt="Edysma" />
        <small>ECF · Centralized Forms</small>
      </div>

      <h1>Accesso amministrazione</h1>
      <p class="muted small" style="margin:4px 0 18px">Inserisci le credenziali per gestire i form.</p>

      <div v-if="error" class="alert error small">{{ error }}</div>

      <div class="form-row">
        <label class="field-label" for="login-email">Email</label>
        <input id="login-email" v-model="email" type="email" required autocomplete="username" />
      </div>
      <div class="form-row">
        <label class="field-label" for="login-password">Password</label>
        <input id="login-password" v-model="password" type="password" required autocomplete="current-password" />
      </div>

      <button class="btn" type="submit" :disabled="loading" style="width:100%;margin-top:4px">
        {{ loading ? 'Accesso...' : 'Accedi' }}
      </button>
    </form>
  </div>
</template>

<style scoped>
.login-wrap {
  min-height: 100vh;
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 24px;
}
.login-card {
  width: 100%;
  max-width: 390px;
  padding: 26px 26px 24px;
  margin-bottom: 0;
}
.login-brand {
  padding-bottom: 14px;
  margin-bottom: 16px;
  border-bottom: 1px solid var(--ed-line);
}
.login-brand img {
  width: 120px;
  height: auto;
}
.login-brand small {
  display: block;
  margin-top: 6px;
  font-size: 11.5px;
  font-weight: 700;
  letter-spacing: .04em;
  text-transform: uppercase;
  color: var(--ed-muted);
}
.login-card h1 {
  font-size: 19px;
}
</style>
