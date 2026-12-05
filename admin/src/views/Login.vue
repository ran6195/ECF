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
      toast.success('Richiesta inviata.')
    } else {
      const res = await api.post('/api/auth/login', { email: email.value, password: password.value })
      setSession(res.data.token, res.data.user)
      toast.success('Accesso effettuato.')
      router.push({ name: 'forms' })
    }
  } catch (e) {
    error.value = e.message || (forgotMode.value ? 'Impossibile inviare il link.' : 'Login fallito.')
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
  <div class="login-wrap">
    <form class="card login-card" @submit.prevent="submit">
      <div class="login-brand">
        <img class="ed-logo-p" :src="logoPos" alt="Edysma" />
        <img class="ed-logo-n" :src="logoNeg" alt="Edysma" />
        <small>ECF · Centralized Forms</small>
      </div>

      <h1>{{ forgotMode ? 'Recupero password' : 'Accesso amministrazione' }}</h1>
      <p class="muted small" style="margin:4px 0 18px">
        {{ forgotMode ? 'Inserisci la tua email per ricevere un link di reimpostazione.' : 'Inserisci le credenziali per gestire i form.' }}
      </p>

      <div v-if="error" class="alert error small">{{ error }}</div>
      <div v-if="forgotSent" class="alert success small">{{ forgotSent }}</div>

      <div class="form-row">
        <label class="field-label" for="login-email">Email</label>
        <input id="login-email" v-model="email" type="email" required autocomplete="username" placeholder="nome@edysma.com" />
      </div>
      <div v-if="!forgotMode" class="form-row">
        <label class="field-label" for="login-password">Password</label>
        <input id="login-password" v-model="password" type="password" required autocomplete="current-password" />
      </div>

      <button class="btn" type="submit" :disabled="loading" style="width:100%;margin-top:4px">
        {{ loading ? 'Attendere...' : (forgotMode ? 'Invia link di recupero' : 'Accedi') }}
      </button>

      <div style="margin-top:14px;text-align:center">
        <button type="button" class="btn small ghost" @click="toggleForgot">
          {{ forgotMode ? '← Torna al login' : 'Password dimenticata?' }}
        </button>
      </div>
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
