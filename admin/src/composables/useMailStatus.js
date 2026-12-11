import { reactive } from 'vue'
import { api } from '../api/client'

// Cache di sessione per GET /api/mail/status: la configurazione SMTP è globale
// sull'istanza, quindi basta interrogarla una volta per sessione invece che ad
// ogni apertura di FormBuilder (riduce anche la concorrenza su hosting condivisi).
const state = reactive({
  loaded: false,
  configured: true,
  from_address: null,
  from_name: null,
})

let inflight = null

export function useMailStatus() {
  async function ensureLoaded() {
    if (state.loaded) return state
    if (inflight) return inflight

    inflight = api
      .get('/api/mail/status')
      .then((res) => {
        state.configured = !!res.data?.configured
        state.from_address = res.data?.from_address || null
        state.from_name = res.data?.from_name || null
        state.loaded = true
        return state
      })
      .catch(() => {
        // Non bloccante: se fallisce lasciamo loaded = false per poter riprovare.
        return state
      })
      .finally(() => {
        inflight = null
      })

    return inflight
  }

  return { mailStatus: state, ensureMailStatus: ensureLoaded }
}

export function resetMailStatus() {
  state.loaded = false
  state.configured = true
  state.from_address = null
  state.from_name = null
  inflight = null
}
