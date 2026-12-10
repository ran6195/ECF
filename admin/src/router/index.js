import { createRouter, createWebHashHistory } from 'vue-router'
import { getToken, hasCapability } from '../api/auth'

const routes = [
  { path: '/login', name: 'login', component: () => import('../views/Login.vue'), meta: { public: true } },
  { path: '/reset-password', name: 'reset-password', component: () => import('../views/ResetPassword.vue'), meta: { public: true } },
  { path: '/', name: 'forms', component: () => import('../views/FormsList.vue') },
  { path: '/projects', name: 'projects', component: () => import('../views/Projects.vue'), meta: { capability: 'manage_projects' } },
  { path: '/forms/new', name: 'form-new', component: () => import('../views/FormBuilder.vue'), meta: { capability: 'create_forms' } },
  { path: '/forms/:id', name: 'form-edit', component: () => import('../views/FormBuilder.vue'), props: true },
  { path: '/forms/:id/submissions', name: 'submissions', component: () => import('../views/Submissions.vue'), props: true },
  { path: '/submissions', name: 'all-submissions', component: () => import('../views/AllSubmissions.vue'), meta: { capability: 'view_all_submissions' } },
  { path: '/users', name: 'users', component: () => import('../views/Users.vue'), meta: { capability: 'manage_users' } },
  { path: '/api-keys', name: 'api-keys', component: () => import('../views/ApiKeys.vue'), meta: { capability: 'manage_api_keys' } },
  { path: '/audit-logs', name: 'audit-logs', component: () => import('../views/AuditLogs.vue'), meta: { capability: 'view_audit_logs' } },
  { path: '/profile', name: 'profile', component: () => import('../views/Profile.vue') },
]

const router = createRouter({
  history: createWebHashHistory(),
  routes,
})

// Guard: blocca le rotte private se non autenticati e verifica eventuali capability RBAC.
router.beforeEach((to) => {
  if (!to.meta.public && !getToken()) {
    return { name: 'login' }
  }
  if (to.name === 'login' && getToken()) {
    return { name: 'forms' }
  }
  if (to.meta.capability && !hasCapability(to.meta.capability)) {
    return { name: 'forms' }
  }
})

// Recupero automatico dopo un deploy:
// 1) Controlla /version.json (generato ad ogni build) all'avvio, al cambio rotta
//    e al ritorno sulla tab (throttle 30s): se la versione sul server è cambiata,
//    ricarica la pagina per caricare il nuovo index.html e i nuovi chunk.
// 2) Come rete di sicurezza immediata, intercetta anche vite:preloadError e gli
//    errori di dynamic import se un utente clicca prima del controllo periodico.
const RELOAD_GUARD_KEY = 'ecf_chunk_reload_at'
let activeVersion = null
let lastVersionCheck = 0

function reloadOnceForNewRelease() {
  const last = Number(sessionStorage.getItem(RELOAD_GUARD_KEY) || 0)
  if (Date.now() - last < 15000) return
  sessionStorage.setItem(RELOAD_GUARD_KEY, String(Date.now()))
  window.location.reload()
}

async function checkReleaseVersion(force = false) {
  const now = Date.now()
  if (!force && now - lastVersionCheck < 30000) return
  lastVersionCheck = now

  try {
    const base = (import.meta.env.BASE_URL || '/').replace(/\/$/, '')
    const res = await fetch(`${base}/version.json?t=${now}`, { cache: 'no-store' })
    if (!res.ok) return
    const data = await res.json().catch(() => null)
    if (!data || typeof data.version !== 'string' || !data.version) return

    if (activeVersion === null) {
      activeVersion = data.version
    } else if (activeVersion !== data.version) {
      reloadOnceForNewRelease()
    }
  } catch {
    // Offline o dev locale senza version.json: ignora silenziosamente.
  }
}

checkReleaseVersion(true)

router.afterEach(() => {
  checkReleaseVersion()
})

document.addEventListener('visibilitychange', () => {
  if (document.visibilityState === 'visible') {
    checkReleaseVersion()
  }
})

window.addEventListener('vite:preloadError', (event) => {
  event.preventDefault()
  reloadOnceForNewRelease()
})

router.onError((error) => {
  const msg = String(error?.message || error || '')
  if (/Failed to fetch dynamically imported module|Importing a module script failed|Loading chunk/i.test(msg)) {
    reloadOnceForNewRelease()
  }
})

export default router
