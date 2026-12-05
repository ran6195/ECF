import { ref, computed } from 'vue'

const TOKEN_KEY = 'ecf_token'
const USER_KEY = 'ecf_user'

function readStored(key) {
  return localStorage.getItem(key) || sessionStorage.getItem(key) || ''
}

function readStoredUser() {
  const raw = localStorage.getItem(USER_KEY) || sessionStorage.getItem(USER_KEY)
  try {
    return raw ? JSON.parse(raw) : null
  } catch {
    return null
  }
}

// Stato di autenticazione condiviso (singleton a livello di modulo).
const token = ref(readStored(TOKEN_KEY))
const user = ref(readStoredUser())

export function useAuth() {
  const isAuthenticated = computed(() => !!token.value)
  const capabilities = computed(() => user.value?.capabilities || {})
  const roleLabel = computed(() => user.value?.role_label || user.value?.role || '')

  function can(capability) {
    return !!capabilities.value[capability]
  }

  function setSession(newToken, newUser, remember = true) {
    token.value = newToken
    user.value = newUser
    const target = remember ? localStorage : sessionStorage
    const other = remember ? sessionStorage : localStorage
    other.removeItem(TOKEN_KEY)
    other.removeItem(USER_KEY)
    target.setItem(TOKEN_KEY, newToken)
    target.setItem(USER_KEY, JSON.stringify(newUser))
  }

  function setUser(newUser) {
    user.value = newUser
    if (localStorage.getItem(TOKEN_KEY)) {
      localStorage.setItem(USER_KEY, JSON.stringify(newUser))
    } else if (sessionStorage.getItem(TOKEN_KEY)) {
      sessionStorage.setItem(USER_KEY, JSON.stringify(newUser))
    }
  }

  function logout() {
    token.value = ''
    user.value = null
    localStorage.removeItem(TOKEN_KEY)
    localStorage.removeItem(USER_KEY)
    sessionStorage.removeItem(TOKEN_KEY)
    sessionStorage.removeItem(USER_KEY)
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
  sessionStorage.removeItem(TOKEN_KEY)
  sessionStorage.removeItem(USER_KEY)
}
