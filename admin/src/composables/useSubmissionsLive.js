import { ref, reactive } from 'vue'
import { api } from '../api/client'
import { useToast } from './useToast'

/**
 * Polling leggero ogni 10 secondi su GET /api/submissions/latest per gli utenti
 * admin e super_admin collegati:
 * - sospende automaticamente il polling quando la tab è nascosta;
 * - alla ricezione di una o più nuove submission mostra un toast in basso a destra,
 *   aggiorna il contatore non lette nella sidebar e segnala alle tabelle live di
 *   ricaricarsi silenziosamente senza flickering.
 */
const POLL_MS = 10000

const liveEnabled = ref(true)
const polling = ref(false)
const unreadCount = ref(0)
const liveTick = ref(0)
const lastEventFormIds = ref([])
const lastCheckedAt = ref(null)
const recentIds = reactive(new Set())

let lastSeenId = null
let timer = null
let active = false
let inFlight = false
let isViewingAllSubmissions = () => false

function markRecent(ids) {
  ids.forEach((id) => {
    recentIds.add(id)
    setTimeout(() => recentIds.delete(id), 8000)
  })
}

async function pollNow(isInitial = false) {
  if (!active || !liveEnabled.value || inFlight) return
  if (document.visibilityState === 'hidden') return

  inFlight = true
  try {
    const qs = lastSeenId !== null ? `?since_id=${lastSeenId}` : ''
    const res = await api.get(`/api/submissions/latest${qs}`)
    const data = res.data || {}
    const latestId = Number(data.latest_id || 0)
    const newCount = Number(data.new_count || 0)
    const items = Array.isArray(data.items) ? data.items : []

    lastCheckedAt.value = new Date()

    // Prima chiamata: registra solo l'ultimo ID noto senza generare notifiche.
    if (lastSeenId === null || isInitial) {
      lastSeenId = latestId
      return
    }

    if (newCount > 0 && latestId > lastSeenId) {
      lastSeenId = latestId
      const toast = useToast()

      const ids = items.map((i) => i.id)
      const formIds = [...new Set(items.map((i) => Number(i.form_id)))]
      markRecent(ids)
      lastEventFormIds.value = formIds
      liveTick.value++

      if (!isViewingAllSubmissions()) {
        unreadCount.value += newCount
      }

      if (newCount === 1 && items[0]) {
        toast.info(`Nuova submission #${items[0].id} su «${items[0].form_name}».`, {
          title: 'Nuova submission ricevuta',
          duration: 6000,
        })
      } else {
        const details = items.slice(0, 3).map((i) => `#${i.id} · ${i.form_name}`)
        if (newCount > 3) details.push(`…e altre ${newCount - 3}`)
        toast.info(`${newCount} nuove submission ricevute.`, {
          title: 'Nuove submission',
          details,
          duration: 6500,
        })
      }
    }
  } catch {
    // Errori temporanei di rete (o 401 già gestito dal client): riproverà al tick successivo.
  } finally {
    inFlight = false
  }
}

function onVisibilityChange() {
  if (document.visibilityState === 'visible' && active && liveEnabled.value) {
    pollNow(false)
  }
}

function start(checkViewingAllFn) {
  if (typeof checkViewingAllFn === 'function') {
    isViewingAllSubmissions = checkViewingAllFn
  }
  if (active) return
  active = true
  polling.value = true
  lastSeenId = null

  pollNow(true)
  timer = setInterval(() => pollNow(false), POLL_MS)
  document.addEventListener('visibilitychange', onVisibilityChange)
}

function stop() {
  active = false
  polling.value = false
  if (timer) {
    clearInterval(timer)
    timer = null
  }
  document.removeEventListener('visibilitychange', onVisibilityChange)
  lastSeenId = null
  unreadCount.value = 0
}

function toggleLive() {
  liveEnabled.value = !liveEnabled.value
  if (liveEnabled.value && active) {
    pollNow(false)
  }
}

function clearUnread() {
  unreadCount.value = 0
}

function syncLatestId(id) {
  const num = Number(id || 0)
  if (num > 0 && (lastSeenId === null || num > lastSeenId)) {
    lastSeenId = num
  }
}

export function useSubmissionsLive() {
  return {
    liveEnabled,
    polling,
    unreadCount,
    liveTick,
    lastEventFormIds,
    lastCheckedAt,
    recentIds,
    start,
    stop,
    toggleLive,
    clearUnread,
    syncLatestId,
  }
}
