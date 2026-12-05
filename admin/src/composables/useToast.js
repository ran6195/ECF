import { reactive } from 'vue'

/**
 * Sistema globale di notifiche toast fissate nel viewport (in basso a destra).
 * Garantisce che ogni esito (salvataggio, errore di validazione, copia, invio test)
 * sia sempre visibile anche quando la pagina è scrollata, senza coprire la topbar.
 */
const toasts = reactive([])
const timers = new Map()
let nextId = 1
let suppressErrorsUntil = 0

function scheduleDismiss(id, duration) {
  if (!duration || duration <= 0) return
  clearTimer(id)
  const handle = setTimeout(() => dismiss(id), duration)
  timers.set(id, handle)
}

function clearTimer(id) {
  const existing = timers.get(id)
  if (existing) {
    clearTimeout(existing)
    timers.delete(id)
  }
}

export function dismiss(id) {
  clearTimer(id)
  const idx = toasts.findIndex((t) => t.id === id)
  if (idx >= 0) toasts.splice(idx, 1)
}

export function clearAll() {
  for (const id of [...timers.keys()]) {
    clearTimer(id)
  }
  toasts.splice(0, toasts.length)
}

/**
 * Silenzia temporaneamente i toast di errore (es. durante logout o redirect 401),
 * evitando che chiamate in volo o la scadenza sessione mostrino avvisi sul login.
 */
export function suppressAuthErrors(ms = 1500) {
  suppressErrorsUntil = Date.now() + ms
}

export function pause(id) {
  clearTimer(id)
}

export function resume(id) {
  const item = toasts.find((t) => t.id === id)
  if (item && item.duration > 0) {
    scheduleDismiss(id, Math.min(item.duration, 2500))
  }
}

/**
 * Mostra una notifica toast.
 * @param {object} opts
 * @param {'success'|'error'|'warning'|'info'} [opts.type='info']
 * @param {string} opts.message
 * @param {string} [opts.title]
 * @param {string[]} [opts.details]
 * @param {number} [opts.duration] ms (0 = persistente finché non chiuso)
 */
export function notify({ type = 'info', message, title = '', details = [], duration } = {}) {
  if (type === 'error' && Date.now() < suppressErrorsUntil) {
    return null
  }

  const defaultDuration = type === 'error' ? 7500 : type === 'warning' ? 6000 : 4200
  const resolvedDuration = duration !== undefined ? duration : defaultDuration

  // Mantiene al massimo 4 toast impilati per non invadere lo schermo.
  while (toasts.length >= 4) {
    dismiss(toasts[0].id)
  }

  const item = {
    id: nextId++,
    type,
    title,
    message,
    details: Array.isArray(details) ? details.slice(0, 4) : [],
    duration: resolvedDuration,
  }
  toasts.push(item)
  scheduleDismiss(item.id, resolvedDuration)
  return item.id
}

export function useToast() {
  return {
    toasts,
    notify,
    dismiss,
    clearAll,
    suppressAuthErrors,
    pause,
    resume,
    success: (message, opts = {}) => notify({ ...opts, type: 'success', message }),
    error: (message, opts = {}) => notify({ ...opts, type: 'error', message }),
    warning: (message, opts = {}) => notify({ ...opts, type: 'warning', message }),
    info: (message, opts = {}) => notify({ ...opts, type: 'info', message }),
  }
}
