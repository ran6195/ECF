<script setup>
import { ref, computed, onMounted } from 'vue'
import { api } from '../api/client'

const keys = ref([])
const availableScopes = ref({})
const loading = ref(true)
const creating = ref(false)
const error = ref('')
const copied = ref('')

// Form creazione nuova chiave
const name = ref('')
const selectedScopes = ref(['forms:read', 'forms:write'])
const expiresInDays = ref('')

// Token appena creato (visibile una sola volta)
const createdKey = ref(null)

const apiOrigin = computed(() => {
  if (api.base && /^https?:\/\//i.test(api.base)) {
    return api.base
  }
  return window.location.origin
})

const schemaUrl = computed(() => `${apiOrigin.value}/api/v1/schema`)
const openApiUrl = computed(() => `${apiOrigin.value}/api/v1/openapi.json`)

const curlExample = computed(() => {
  const token = createdKey.value?.token || 'ecf_LA_TUA_CHIAVE'
  return `curl -X POST "${apiOrigin.value}/api/v1/forms" \\
  -H "Authorization: Bearer ${token}" \\
  -H "Content-Type: application/json" \\
  -d '{"name":"Contatto AI","status":"draft","fields":[{"key":"email","label":"Email","type":"email","required":true}]}'`
})

async function load() {
  loading.value = true
  error.value = ''
  try {
    const res = await api.get('/api/api-keys')
    keys.value = res.data.items || []
    availableScopes.value = res.data.available_scopes || {}
    if (res.data.default_scopes?.length && !selectedScopes.value.length) {
      selectedScopes.value = [...res.data.default_scopes]
    }
  } catch (e) {
    error.value = e.message
  } finally {
    loading.value = false
  }
}

function toggleScope(scope) {
  const idx = selectedScopes.value.indexOf(scope)
  if (idx >= 0) {
    selectedScopes.value.splice(idx, 1)
  } else {
    selectedScopes.value.push(scope)
  }
}

async function createKey() {
  error.value = ''
  if (!name.value.trim()) {
    error.value = 'Inserisci un nome per identificare la chiave API.'
    return
  }
  if (!selectedScopes.value.length) {
    error.value = 'Seleziona almeno uno scope.'
    return
  }

  creating.value = true
  try {
    const payload = {
      name: name.value.trim(),
      scopes: [...selectedScopes.value],
    }
    if (expiresInDays.value !== '') {
      payload.expires_in_days = Number(expiresInDays.value)
    }

    const res = await api.post('/api/api-keys', payload)
    createdKey.value = res.data
    name.value = ''
    expiresInDays.value = ''
    await load()
  } catch (e) {
    error.value = e.message
  } finally {
    creating.value = false
  }
}

async function revokeKey(item) {
  if (!confirm(`Revocare la chiave "${item.name}" (${item.key_prefix}...)? Le chiamate con questa chiave verranno subito bloccate.`)) {
    return
  }
  error.value = ''
  try {
    await api.del(`/api/api-keys/${item.id}`)
    await load()
  } catch (e) {
    error.value = e.message
  }
}

async function purgeKey(item) {
  if (!confirm(`Eliminare definitivamente dalla lista la chiave revocata "${item.name}"?`)) {
    return
  }
  error.value = ''
  try {
    await api.del(`/api/api-keys/${item.id}?purge=1`)
    await load()
  } catch (e) {
    error.value = e.message
  }
}

async function copyText(text, label) {
  try {
    await navigator.clipboard.writeText(text)
    copied.value = label
    setTimeout(() => {
      if (copied.value === label) copied.value = ''
    }, 2000)
  } catch {
    error.value = 'Impossibile copiare negli appunti.'
  }
}

function keyStatus(item) {
  if (item.revoked_at) return { label: 'revocata', cls: 'disabled' }
  if (!item.active) return { label: 'scaduta', cls: 'draft' }
  return { label: 'attiva', cls: 'active' }
}

onMounted(load)
</script>

<template>
  <div class="container">
    <div class="flex between" style="margin-bottom:18px">
      <div>
        <h1 style="margin:0">Chiavi API (v1)</h1>
        <p class="muted small" style="margin:4px 0 0">
          Accesso RESTful per agenti AI e automazioni. Ogni chiave ha permessi granulari (scope) ed è revocabile in qualsiasi momento.
        </p>
      </div>
      <div class="flex">
        <a :href="schemaUrl" target="_blank" rel="noopener" class="btn small secondary">Schema AI</a>
        <a :href="openApiUrl" target="_blank" rel="noopener" class="btn small secondary">OpenAPI 3.1</a>
      </div>
    </div>

    <div v-if="error" class="alert error">{{ error }}</div>

    <!-- Token appena generato (mostrato una sola volta) -->
    <div v-if="createdKey" class="card reveal-card">
      <div class="flex between" style="margin-bottom:10px">
        <strong style="color:#065f46">Chiave API creata: {{ createdKey.name }}</strong>
        <button class="btn small ghost" @click="createdKey = null">Chiudi</button>
      </div>
      <p class="small" style="margin:0 0 10px; color:#065f46">
        Copia questa chiave adesso: per sicurezza è salvata solo come hash e <strong>non potrà più essere visualizzata</strong>.
      </p>

      <div class="flex" style="margin-bottom:14px">
        <code class="snippet" style="flex:1; margin:0">{{ createdKey.token }}</code>
        <button class="btn small" @click="copyText(createdKey.token, 'token')">
          {{ copied === 'token' ? 'Copiata!' : 'Copia chiave' }}
        </button>
      </div>

      <div class="small muted" style="margin-bottom:6px">Esempio rapido di chiamata:</div>
      <code class="snippet">{{ curlExample }}</code>
      <div style="margin-top:8px">
        <button class="btn small secondary" @click="copyText(curlExample, 'curl')">
          {{ copied === 'curl' ? 'Copiato!' : 'Copia comando curl' }}
        </button>
      </div>
    </div>

    <!-- Form creazione nuova chiave -->
    <div class="card">
      <h2 style="margin:0 0 14px; font-size:1.05rem">Genera nuova chiave API</h2>

      <form @submit.prevent="createKey">
        <div class="grid-2">
          <div class="form-row">
            <label class="field-label" for="key-name">Nome identificativo</label>
            <input
              id="key-name"
              v-model="name"
              type="text"
              placeholder="es. Agente AI Lead Generation"
              maxlength="190"
              required
            />
          </div>

          <div class="form-row">
            <label class="field-label" for="key-expiry">Scadenza (opzionale)</label>
            <select id="key-expiry" v-model="expiresInDays">
              <option value="">Nessuna scadenza</option>
              <option value="30">30 giorni</option>
              <option value="90">90 giorni</option>
              <option value="180">180 giorni</option>
              <option value="365">1 anno</option>
            </select>
          </div>
        </div>

        <div class="form-row">
          <label class="field-label">Permessi (scope)</label>
          <div class="scope-grid">
            <label
              v-for="(desc, scope) in availableScopes"
              :key="scope"
              class="scope-item"
              :class="{ checked: selectedScopes.includes(scope) }"
            >
              <input
                type="checkbox"
                :checked="selectedScopes.includes(scope)"
                @change="toggleScope(scope)"
              />
              <div>
                <code>{{ scope }}</code>
                <div class="muted small">{{ desc }}</div>
              </div>
            </label>
          </div>
        </div>

        <div class="flex between" style="margin-top:10px">
          <span class="muted small">
            Consiglio: lascia disattivato <code>forms:publish</code> se vuoi rivedere i form creati dall'AI prima di attivarli.
          </span>
          <button class="btn" type="submit" :disabled="creating">
            {{ creating ? 'Generazione...' : '+ Genera chiave API' }}
          </button>
        </div>
      </form>
    </div>

    <!-- Lista chiavi esistenti -->
    <div class="card">
      <h2 style="margin:0 0 14px; font-size:1.05rem">Chiavi configurate</h2>

      <div v-if="loading" class="muted">Caricamento...</div>
      <div v-else-if="!keys.length" class="muted small">
        Nessuna chiave API generata. Creane una qui sopra per abilitare l'accesso su <code>/api/v1/</code>.
      </div>

      <table v-else>
        <thead>
          <tr>
            <th>Nome / Prefisso</th>
            <th>Scope</th>
            <th>Stato</th>
            <th>Ultimo uso</th>
            <th>Scadenza</th>
            <th style="text-align:right">Azioni</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="item in keys" :key="item.id">
            <td>
              <strong>{{ item.name }}</strong>
              <div class="muted small"><code>{{ item.key_prefix }}…</code></div>
            </td>
            <td>
              <div class="scope-badges">
                <span v-for="sc in item.scopes" :key="sc" class="scope-badge">{{ sc }}</span>
              </div>
            </td>
            <td>
              <span class="badge" :class="keyStatus(item).cls">{{ keyStatus(item).label }}</span>
            </td>
            <td class="small muted">{{ item.last_used_at || 'Mai usata' }}</td>
            <td class="small muted">{{ item.expires_at || '—' }}</td>
            <td style="text-align:right">
              <button
                v-if="!item.revoked_at"
                class="btn small danger"
                @click="revokeKey(item)"
              >
                Revoca
              </button>
              <button
                v-else
                class="btn small secondary"
                @click="purgeKey(item)"
              >
                Elimina
              </button>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
  </div>
</template>

<style scoped>
.reveal-card {
  background: #ecfdf5;
  border-color: #a7f3d0;
}
.scope-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(260px, 1fr));
  gap: 10px;
}
.scope-item {
  display: flex;
  align-items: flex-start;
  gap: 10px;
  padding: 10px 12px;
  border: 1px solid var(--border);
  border-radius: 8px;
  cursor: pointer;
  background: #fff;
}
.scope-item.checked {
  border-color: var(--primary);
  background: #eef2ff;
}
.scope-item input[type="checkbox"] {
  width: auto;
  margin-top: 3px;
}
.scope-badges {
  display: flex;
  flex-wrap: wrap;
  gap: 4px;
}
.scope-badge {
  display: inline-block;
  padding: 2px 7px;
  border-radius: 6px;
  font-size: 0.74rem;
  font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
  background: #f1f5f9;
  color: #334155;
  border: 1px solid #e2e8f0;
}
</style>
