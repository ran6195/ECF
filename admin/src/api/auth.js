import { ref, computed } from 'vue'

const TOKEN_KEY = 'ecf_token'
const USER_KEY = 'ecf_user'

// Stato di autenticazione condiviso (singleton a livello di modulo).
const token = ref(localStorage.getItem(TOKEN_KEY) || '')
const user = ref(JSON.parse(localStorage.getItem(USER_KEY) || 'null'))

export function useAuth() {
  const isAuthenticated = computed(() => !!token.value)
  const capabilities = computed(() => user.value?.capabilities || {})
  const roleLabel = computed(() => user.value?.role_label || user.value?.role || '')

  function can(capability) {
    return !!capabilities.value[capability]
  }

  function setSession(newToken, newUser) {
    token.value = newToken
    user.value = newUser
    localStorage.setItem(TOKEN_KEY, newToken)
    localStorage.setItem(USER_KEY, JSON.stringify(newUser))
  }

  function setUser(newUser) {
    user.value = newUser
    localStorage.setItem(USER_KEY, JSON.stringify(newUser))
  }

  function logout() {
    token.value = ''
    user.value = null
    localStorage.removeItem(TOKEN_KEY)
    localStorage.removeItem(USER_KEY)
  }

  return { token, user, isAuthenticated, capabilities, roleLabel, can, setSession, setUser, logout }
}

export function getToken() {
  return token.value
}

export function getUser() {
  return user.value
}

export function hasCapability(capability) {
  return !!user.value?.capabilities?.[capability]
}

export function clearSession() {
  token.value = ''
  user.value = null
  localStorage.removeItem(TOKEN_KEY)
  localStorage.removeItem(USER_KEY)
}
