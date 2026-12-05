import { ref } from 'vue'

/**
 * Stato globale della barra laterale.
 * Si collassa automaticamente in modalità "icon rail" (58px) quando si entra
 * nel Form Builder, lasciando massimo spazio orizzontale alla progettazione.
 * L'utente può sempre espanderla o comprimerla manualmente in qualsiasi vista.
 */
const collapsed = ref(false)
let manualOverride = null

export function useSidebar() {
  function syncForRoute(routeName) {
    const isBuilder = routeName === 'form-new' || routeName === 'form-edit'
    if (isBuilder) {
      // In progettazione form parte sempre collassata (salvo toggle manuale dentro il builder).
      if (manualOverride === null) collapsed.value = true
    } else {
      manualOverride = null
      collapsed.value = false
    }
  }

  function toggleSidebar() {
    collapsed.value = !collapsed.value
    manualOverride = collapsed.value
  }

  function resetManualOverride() {
    manualOverride = null
  }

  return { collapsed, syncForRoute, toggleSidebar, resetManualOverride }
}
