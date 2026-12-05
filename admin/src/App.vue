<script setup>
import { computed, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useAuth } from './api/auth'
import { useTheme } from './composables/useTheme'
import { useSidebar } from './composables/useSidebar'
import ToastContainer from './components/ToastContainer.vue'
import logoPos from './assets/edysma-logo.svg'
import logoNeg from './assets/edysma-logo-negativo.svg'
import ecfIcon from './assets/ecf-icon.svg'

const { isAuthenticated, user, logout } = useAuth()
const { theme, cycleTheme } = useTheme()
const { collapsed, syncForRoute, toggleSidebar } = useSidebar()
const route = useRoute()
const router = useRouter()

watch(() => route.name, (name) => syncForRoute(name), { immediate: true })

const isFormsNav = computed(() => ['forms', 'form-edit', 'submissions'].includes(route.name))

const themeLabel = computed(() => {
  if (theme.value === 'light') return 'Tema: Chiaro'
  if (theme.value === 'dark') return 'Tema: Scuro'
  return 'Tema: Auto'
})

function doLogout() {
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
        <div v-else class="ed-brand-mini">
          <img :src="ecfIcon" alt="ECF" title="ECF · Edysma Centralized Forms" />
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

        <div v-if="!collapsed" class="ed-group">Integrazioni</div>
        <router-link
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
            <div class="ed-user-email">{{ user?.email }}</div>
            <button type="button" class="btn small ghost" style="padding:0;height:auto" @click="doLogout">
              Esci dall'account
            </button>
          </div>
        </template>

        <template v-else>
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
