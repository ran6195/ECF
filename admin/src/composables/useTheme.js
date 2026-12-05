import { ref } from 'vue'

const THEME_KEY = 'ed-theme'
const theme = ref(loadInitial())

function loadInitial() {
  try {
    const saved = localStorage.getItem(THEME_KEY)
    if (saved === 'light' || saved === 'dark') {
      document.documentElement.setAttribute('data-theme', saved)
      return saved
    }
  } catch {
    // localStorage non disponibile
  }
  return 'auto'
}

function applyTheme(next) {
  theme.value = next
  const root = document.documentElement
  if (next === 'light' || next === 'dark') {
    root.setAttribute('data-theme', next)
    try { localStorage.setItem(THEME_KEY, next) } catch {}
  } else {
    root.removeAttribute('data-theme')
    try { localStorage.removeItem(THEME_KEY) } catch {}
  }
}

export function useTheme() {
  function cycleTheme() {
    const next = theme.value === 'auto' ? 'light' : theme.value === 'light' ? 'dark' : 'auto'
    applyTheme(next)
  }

  return { theme, cycleTheme, applyTheme }
}
