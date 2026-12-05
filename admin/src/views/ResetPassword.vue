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
  <div class="login-wrap">
    <form class="card login-card" @submit.prevent="submit">
      <div class="login-brand">
        <img class="ed-logo-p" :src="logoPos" alt="Edysma" />
        <img class="ed-logo-n" :src="logoNeg" alt="Edysma" />
        <small>ECF · Centralized Forms</small>
      </div>

      <h1>Imposta la tua password</h1>
      <p class="muted small" style="margin:4px 0 18px">Scegli una nuova password di almeno 8 caratteri per accedere al pannello.</p>

      <div v-if="error" class="alert error small">{{ error }}</div>

      <div class="form-row">
        <label class="field-label" for="rp-pw">Nuova password</label>
        <input id="rp-pw" v-model="newPassword" type="password" minlength="8" required autocomplete="new-password" />
      </div>
      <div class="form-row">
        <label class="field-label" for="rp-cnf">Conferma password</label>
        <input id="rp-cnf" v-model="confirmPassword" type="password" minlength="8" required autocomplete="new-password" />
      </div>

      <button class="btn" type="submit" :disabled="loading || !token" style="width:100%;margin-top:4px">
        {{ loading ? 'Salvataggio...' : 'Imposta password' }}
      </button>

      <div style="margin-top:14px;text-align:center">
        <router-link class="small" :to="{ name: 'login' }">← Torna al login</router-link>
      </div>
    </form>
  </div>
</template>

<style scoped>
.login-wrap { min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 24px; }
.login-card { width: 100%; max-width: 390px; padding: 26px 26px 24px; margin-bottom: 0; }
.login-brand { padding-bottom: 14px; margin-bottom: 16px; border-bottom: 1px solid var(--ed-line); }
.login-brand img { width: 120px; height: auto; }
.login-brand small { display: block; margin-top: 6px; font-size: 11.5px; font-weight: 700; letter-spacing: .04em; text-transform: uppercase; color: var(--ed-muted); }
.login-card h1 { font-size: 19px; }
</style>
