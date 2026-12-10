<script setup>
import { computed, watch, onMounted, onUnmounted } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { api } from './api/client'
import { useAuth } from './api/auth'
import { useTheme } from './composables/useTheme'
import { useSidebar } from './composables/useSidebar'
import { useSubmissionsLive } from './composables/useSubmissionsLive'
import { resetMailStatus } from './composables/useMailStatus'
import { clearThumbCache } from './composables/useFileThumbCache'
import { useToast } from './composables/useToast'
import ToastContainer from './components/ToastContainer.vue'
import logoPos from './assets/edysma-logo.svg'
import logoNeg from './assets/edysma-logo-negativo.svg'

const { isAuthenticated, user, roleLabel, can, setUser, logout } = useAuth()
const { theme, cycleTheme } = useTheme()
const { collapsed, syncForRoute, toggleSidebar } = useSidebar()
const live = useSubmissionsLive()
const toast = useToast()
const route = useRoute()
const router = useRouter()

watch(() => route.name, (name) => {
  syncForRoute(name)
  if (name === 'all-submissions') live.clearUnread()
}, { immediate: true })

// Avvia il polling live ogni 10s solo quando l'utente autenticato è admin/super_admin.
watch(
  () => isAuthenticated.value && can('view_all_submissions'),
  (enabled) => {
    if (enabled) live.start(() => route.name === 'all-submissions')
    else live.stop()
  },
  { immediate: true }
)

onUnmounted(() => live.stop())

async function syncProfile() {
  if (!isAuthenticated.value) return
  try {
    const res = await api.get('/api/auth/me')
    if (res.data) setUser(res.data)
  } catch {
    // 401 già gestito dal client (logout + redirect login)
  }
}

onMounted(syncProfile)

const isFormsNav = computed(() => ['forms', 'form-edit', 'submissions'].includes(route.name))

const themeLabel = computed(() => {
  if (theme.value === 'light') return 'Tema: Chiaro'
  if (theme.value === 'dark') return 'Tema: Scuro'
  return 'Tema: Auto'
})

function doLogout() {
  live.stop()
  resetMailStatus()
  clearThumbCache()
  toast.clearAll()
  toast.suppressAuthErrors(1500)
  // Registra l'evento di uscita sul backend prima di rimuovere il token locale.
  api.post('/api/auth/logout').catch(() => {})
  logout()
  router.push({ name: 'login' })
}
</script>

<template>
  <div v-if="isAuthenticated" class="ed-app" :class="{ 'is-collapsed': collapsed }">
    <aside class="ed-side">
      <div class="ed-brandbox">
        <div v-if="!collapsed" class="ed-brand-mark">
          <img class="ed-logo-p" :src="logoPos" alt="Edysma" />
          <img class="ed-logo-n" :src="logoNeg" alt="Edysma" />
          <small>ECF · Centralized Forms</small>
        </div>
        <button
          type="button"
          class="ed-side-toggle"
          :title="collapsed ? 'Espandi barra laterale' : 'Comprimi barra laterale'"
          :aria-label="collapsed ? 'Espandi barra laterale' : 'Comprimi barra laterale'"
          @click="toggleSidebar"
        >
          <svg class="ed-icon" style="width:16px;height:16px" viewBox="0 0 24 24">
            <rect x="3" y="4" width="18" height="16" rx="2" />
            <path d="M9 4v16" />
            <path v-if="collapsed" d="M13 10l2.5 2-2.5 2" />
            <path v-else d="M15.5 10L13 12l2.5 2" />
          </svg>
        </button>
      </div>

      <nav class="ed-nav" aria-label="Principale">
        <div v-if="!collapsed" class="ed-group">Gestione</div>
        <router-link
          :to="{ name: 'forms' }"
          active-class=""
          exact-active-class=""
          :aria-current="isFormsNav ? 'page' : undefined"
          :title="collapsed ? 'Form' : undefined"
        >
          <svg class="ed-icon" viewBox="0 0 24 24">
            <rect x="4" y="3" width="16" height="18" rx="2" />
            <path d="M8 8h8M8 12h8M8 16h5" />
          </svg>
          <span v-if="!collapsed">Form</span>
        </router-link>
        <router-link
          v-if="can('manage_projects')"
          :to="{ name: 'projects' }"
          active-class=""
          exact-active-class=""
          :aria-current="route.name === 'projects' ? 'page' : undefined"
          :title="collapsed ? 'Progetti' : undefined"
        >
          <svg class="ed-icon" viewBox="0 0 24 24">
            <path d="M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V7z" />
          </svg>
          <span v-if="!collapsed">Progetti</span>
        </router-link>
        <router-link
          v-if="can('create_forms')"
          :to="{ name: 'form-new' }"
          active-class=""
          exact-active-class=""
          :aria-current="route.name === 'form-new' ? 'page' : undefined"
          :title="collapsed ? 'Nuovo form' : undefined"
        >
          <svg class="ed-icon" viewBox="0 0 24 24">
            <circle cx="12" cy="12" r="9" />
            <path d="M12 8v8M8 12h8" />
          </svg>
          <span v-if="!collapsed">Nuovo form</span>
        </router-link>
        <router-link
          v-if="can('view_all_submissions')"
          :to="{ name: 'all-submissions' }"
          active-class=""
          exact-active-class=""
          :aria-current="route.name === 'all-submissions' ? 'page' : undefined"
          :title="collapsed ? (live.unreadCount.value ? `Tutte le submission (${live.unreadCount.value} nuove)` : 'Tutte le submission') : undefined"
          style="position:relative"
        >
          <svg class="ed-icon" viewBox="0 0 24 24">
            <path d="M4 5h16a1 1 0 0 1 1 1v12a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V6a1 1 0 0 1 1-1z" />
            <path d="M3 13h5l2 3h4l2-3h5" />
          </svg>
          <span v-if="!collapsed">Submission</span>
          <span
            v-if="live.unreadCount.value > 0"
            class="nav-unread"
            :class="{ 'is-rail': collapsed }"
          >{{ live.unreadCount.value > 99 ? '99+' : live.unreadCount.value }}</span>
        </router-link>

        <template v-if="can('manage_users') || can('manage_api_keys') || can('view_audit_logs')">
          <div v-if="!collapsed" class="ed-group">Amministrazione</div>
          <router-link
            v-if="can('manage_users')"
            :to="{ name: 'users' }"
            active-class=""
            exact-active-class=""
            :aria-current="route.name === 'users' ? 'page' : undefined"
            :title="collapsed ? 'Utenti' : undefined"
          >
            <svg class="ed-icon" viewBox="0 0 24 24">
              <circle cx="9" cy="8" r="3.5" />
              <path d="M2.5 20c.6-3.4 3.2-5.5 6.5-5.5s5.9 2.1 6.5 5.5" />
              <circle cx="17" cy="9" r="2.5" />
              <path d="M16.5 14.5c2.2.3 4 1.8 4.5 4.5" />
            </svg>
            <span v-if="!collapsed">Utenti</span>
          </router-link>
          <router-link
            v-if="can('manage_api_keys')"
            :to="{ name: 'api-keys' }"
            active-class=""
            exact-active-class=""
            :aria-current="route.name === 'api-keys' ? 'page' : undefined"
            :title="collapsed ? 'Chiavi API' : undefined"
          >
            <svg class="ed-icon" viewBox="0 0 24 24">
              <circle cx="8" cy="15" r="4" />
              <path d="M11 12l9-9M16 7l3 3M19 4l2 2" />
            </svg>
            <span v-if="!collapsed">Chiavi API</span>
          </router-link>
          <router-link
            v-if="can('view_audit_logs')"
            :to="{ name: 'audit-logs' }"
            active-class=""
            exact-active-class=""
            :aria-current="route.name === 'audit-logs' ? 'page' : undefined"
            :title="collapsed ? 'Registro attività' : undefined"
          >
            <svg class="ed-icon" viewBox="0 0 24 24">
              <path d="M9 5H7a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2h-2" />
              <rect x="9" y="3" width="6" height="4" rx="1" />
              <path d="M9 12h6M9 16h4" />
            </svg>
            <span v-if="!collapsed">Registro attività</span>
          </router-link>
        </template>
      </nav>

      <div class="ed-side-footer">
        <template v-if="!collapsed">
          <button type="button" class="btn small secondary" style="width:100%; justify-content:flex-start" @click="cycleTheme">
            <svg class="ed-icon" style="width:15px;height:15px" viewBox="0 0 24 24">
              <circle cx="12" cy="12" r="4" />
              <path d="M12 2v2M12 20v2M4.93 4.93l1.41 1.41M17.66 17.66l1.41 1.41M2 12h2M20 12h2M6.34 17.66l-1.41 1.41M19.07 4.93l-1.41 1.41" />
            </svg>
            {{ themeLabel }}
          </button>

          <div class="ed-user">
            <div class="ed-user-email">{{ user?.name || user?.email }}</div>
            <div v-if="roleLabel" style="margin-bottom:8px">
              <span class="badge info">{{ roleLabel }}</span>
            </div>
            <div class="flex" style="gap:12px">
              <router-link :to="{ name: 'profile' }" class="small" style="font-weight:600">Profilo</router-link>
              <button type="button" class="btn small ghost" style="padding:0;height:auto" @click="doLogout">
                Esci
              </button>
            </div>
          </div>
        </template>

        <template v-else>
          <router-link
            :to="{ name: 'profile' }"
            class="ed-rail-btn"
            :title="`Profilo (${user?.email || ''})`"
            aria-label="Profilo"
          >
            <svg class="ed-icon" style="width:16px;height:16px" viewBox="0 0 24 24">
              <circle cx="12" cy="8" r="4" />
              <path d="M4 20c.8-3.8 4-6 8-6s7.2 2.2 8 6" />
            </svg>
          </router-link>
          <button type="button" class="ed-rail-btn" :title="themeLabel" :aria-label="themeLabel" @click="cycleTheme">
            <svg class="ed-icon" style="width:16px;height:16px" viewBox="0 0 24 24">
              <circle cx="12" cy="12" r="4" />
              <path d="M12 2v2M12 20v2M4.93 4.93l1.41 1.41M17.66 17.66l1.41 1.41M2 12h2M20 12h2M6.34 17.66l-1.41 1.41M19.07 4.93l-1.41 1.41" />
            </svg>
          </button>
          <button type="button" class="ed-rail-btn" :title="`Esci (${user?.email || ''})`" aria-label="Esci" @click="doLogout">
            <svg class="ed-icon" style="width:16px;height:16px" viewBox="0 0 24 24">
              <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4" />
              <polyline points="16 17 21 12 16 7" />
              <line x1="21" y1="12" x2="9" y2="12" />
            </svg>
          </button>
        </template>
      </div>
    </aside>

    <div class="ed-main-shell">
      <main class="ed-main-content">
        <router-view :key="route.fullPath" />
      </main>
      <footer class="ed-sign">
        <a class="ed-lg" href="https://www.edysma.com" target="_blank" rel="noopener" aria-label="Edysma">
          <img class="ed-logo-p" :src="logoPos" alt="Edysma" />
          <img class="ed-logo-n" :src="logoNeg" alt="Edysma" />
        </a>
        <span>ECF · Sistema realizzato da <a href="https://www.edysma.com" target="_blank" rel="noopener">Edysma</a></span>
      </footer>
    </div>
  </div>

  <router-view v-else />

  <ToastContainer />
</template>
