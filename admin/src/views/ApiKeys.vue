<script setup>
import { ref, computed, onMounted } from 'vue'
import { api } from '../api/client'
import { useToast } from '../composables/useToast'

const toast = useToast()

const keys = ref([])
const availableScopes = ref({})
const loading = ref(true)
const creating = ref(false)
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
const mcpUrl = computed(() => `${apiOrigin.value}/mcp`)

const mcpConfigExample = computed(() => {
  const token = createdKey.value?.token || 'ecf_LA_TUA_CHIAVE'
  return JSON.stringify(
    {
      mcpServers: {
        ecf: {
          url: mcpUrl.value,
          headers: {
            Authorization: `Bearer ${token}`,
          },
        },
      },
    },
    null,
    2,
  )
})

const curlExample = computed(() => {
  const token = createdKey.value?.token || 'ecf_LA_TUA_CHIAVE'
  return `curl -X POST "${apiOrigin.value}/api/v1/forms" \\
  -H "Authorization: Bearer ${token}" \\
  -H "Content-Type: application/json" \\
  -d '{"name":"Contatto AI","status":"draft","fields":[{"key":"email","label":"Email","type":"email","required":true}]}'`
})

async function load() {
  loading.value = true
  try {
    const res = await api.get('/api/api-keys')
    keys.value = res.data.items || []
    availableScopes.value = res.data.available_scopes || {}
    if (res.data.default_scopes?.length && !selectedScopes.value.length) {
      selectedScopes.value = [...res.data.default_scopes]
    }
  } catch (e) {
    toast.error(e.message || 'Errore nel caricamento delle chiavi API.')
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
  if (!name.value.trim()) {
    toast.warning('Inserisci un nome per identificare la chiave API.')
    return
  }
  if (!selectedScopes.value.length) {
    toast.warning('Seleziona almeno uno scope.')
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
    toast.success('Chiave API creata. Copiala subito: non sarà più mostrabile in seguito.')
    await load()
  } catch (e) {
    toast.error(e.message || 'Impossibile creare la chiave API.')
  } finally {
    creating.value = false
  }
}

async function revokeKey(item) {
  if (!confirm(`Revocare la chiave "${item.name}" (${item.key_prefix}...)? Le chiamate con questa chiave verranno subito bloccate.`)) {
    return
  }
  try {
    await api.del(`/api/api-keys/${item.id}`)
    toast.success(`Chiave "${item.name}" revocata.`)
    await load()
  } catch (e) {
    toast.error(e.message || 'Impossibile revocare la chiave.')
  }
}

async function purgeKey(item) {
  if (!confirm(`Eliminare definitivamente dalla lista la chiave revocata "${item.name}"?`)) {
    return
  }
  try {
    await api.del(`/api/api-keys/${item.id}?purge=1`)
    toast.success(`Chiave "${item.name}" eliminata dalla lista.`)
    await load()
  } catch (e) {
    toast.error(e.message || 'Impossibile eliminare la chiave.')
  }
}

async function copyText(text, label) {
  const messages = {
    token: 'Chiave API copiata negli appunti.',
    curl: 'Comando curl copiato negli appunti.',
    mcp: 'Configurazione MCP copiata negli appunti.',
    'mcp-url': 'URL endpoint MCP copiato negli appunti.',
  }
  try {
    await navigator.clipboard.writeText(text)
    copied.value = label
    toast.success(messages[label] || 'Copiato negli appunti.')
    setTimeout(() => {
      if (copied.value === label) copied.value = ''
    }, 2000)
  } catch {
    toast.error('Impossibile copiare negli appunti.')
  }
}

function keyStatus(item) {
  if (item.revoked_at) return { label: 'Revocata', cls: 'disabled' }
  if (!item.active) return { label: 'Scaduta', cls: 'draft' }
  return { label: 'Attiva', cls: 'active' }
}

onMounted(load)
</script>

<template>
  <div class="container">
    <div class="page-head">
      <div>
        <h1>Chiavi API &amp; MCP</h1>
        <p>Accesso RESTful (<code>/api/v1</code>) e Server MCP (<code>/mcp</code>) per agenti AI e automazioni, con permessi granulari (scope) e revoca immediata.</p>
      </div>
      <div class="flex wrap">
        <a :href="schemaUrl" target="_blank" rel="noopener" class="btn small secondary">Schema AI</a>
        <a :href="openApiUrl" target="_blank" rel="noopener" class="btn small secondary">OpenAPI 3.1</a>
      </div>
    </div>

    <!-- Token appena generato (mostrato una sola volta) -->
    <div v-if="createdKey" class="card reveal-card">
      <div class="flex between" style="margin-bottom:8px">
        <strong style="color:var(--ed-ok)">Chiave API creata: {{ createdKey.name }}</strong>
        <button class="btn small ghost" type="button" @click="createdKey = null">Chiudi</button>
      </div>
      <p class="small" style="margin:0 0 10px; color:var(--ed-ok)">
        Copia questa chiave adesso: per sicurezza è salvata solo come hash e <strong>non potrà più essere visualizzata</strong>.
      </p>

      <div class="flex wrap" style="margin-bottom:14px">
        <code class="snippet" style="flex:1; margin:0">{{ createdKey.token }}</code>
        <button class="btn small" type="button" @click="copyText(createdKey.token, 'token')">
          {{ copied === 'token' ? 'Copiata!' : 'Copia chiave' }}
        </button>
      </div>

      <div class="small muted" style="margin-bottom:6px">Esempio rapido di chiamata REST:</div>
      <code class="snippet">{{ curlExample }}</code>
      <div class="flex wrap" style="margin-top:8px">
        <button class="btn small secondary" type="button" @click="copyText(curlExample, 'curl')">
          {{ copied === 'curl' ? 'Copiato!' : 'Copia comando curl' }}
        </button>
        <button class="btn small secondary" type="button" @click="copyText(mcpConfigExample, 'mcp')">
          {{ copied === 'mcp' ? 'Copiato!' : 'Copia config MCP' }}
        </button>
      </div>
    </div>

    <!-- Form creazione nuova chiave -->
    <div class="card">
      <h2 style="margin:0 0 14px; font-size:16px">Genera nuova chiave API</h2>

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
                <div class="muted small" style="margin-top:2px">{{ desc }}</div>
              </div>
            </label>
          </div>
        </div>

        <div class="flex between wrap" style="margin-top:10px">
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
    <div class="card" style="padding:0;overflow:hidden">
      <div style="padding:16px 20px 12px">
        <h2 style="margin:0; font-size:16px">Chiavi configurate</h2>
      </div>

      <div v-if="loading" style="padding:0 20px 18px" class="muted">Caricamento...</div>
      <div v-else-if="!keys.length" style="padding:0 20px 18px" class="muted small">
        Nessuna chiave API generata. Creane una qui sopra per abilitare l'accesso su <code>/api/v1/</code> e <code>/mcp</code>.
      </div>

      <div v-else style="overflow-x:auto">
        <table>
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
                  type="button"
                  @click="revokeKey(item)"
                >
                  Revoca
                </button>
                <button
                  v-else
                  class="btn small secondary"
                  type="button"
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

    <!-- Configurazione Server MCP (Streamable HTTP) -->
    <div class="card">
      <div class="flex between wrap" style="margin-bottom:10px">
        <div>
          <h2 style="margin:0 0 4px; font-size:16px">Server MCP (Streamable HTTP)</h2>
          <p class="muted small" style="margin:0">
            Collega Antigravity, Claude Desktop, Cursor o qualsiasi client MCP compatibile direttamente a ECF.
            I tool esposti si adattano automaticamente agli scope della chiave API usata.
          </p>
        </div>
        <span class="scope-badge">JSON-RPC 2.0 · Stateless</span>
      </div>

      <div class="form-row" style="margin-bottom:12px">
        <label class="field-label">Endpoint MCP</label>
        <div class="flex wrap">
          <code class="snippet" style="flex:1; margin:0">{{ mcpUrl }}</code>
          <button class="btn small secondary" type="button" @click="copyText(mcpUrl, 'mcp-url')">
            {{ copied === 'mcp-url' ? 'Copiato!' : 'Copia URL' }}
          </button>
        </div>
      </div>

      <div class="form-row" style="margin-bottom:0">
        <div class="flex between wrap" style="margin-bottom:6px">
          <label class="field-label" style="margin:0">
            Configurazione JSON client MCP
            <span v-if="createdKey" class="muted" style="font-weight:400"> (con la chiave appena creata)</span>
          </label>
          <button class="btn small secondary" type="button" @click="copyText(mcpConfigExample, 'mcp')">
            {{ copied === 'mcp' ? 'Copiato!' : 'Copia JSON' }}
          </button>
        </div>
        <pre class="snippet mcp-pre">{{ mcpConfigExample }}</pre>
      </div>
    </div>
  </div>
</template>

<style scoped>
.reveal-card {
  background: var(--ed-ok-bg);
  border-color: var(--ed-ok);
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
  border: 1px solid var(--ed-line);
  border-radius: var(--ed-r-md);
  cursor: pointer;
  background: var(--ed-surface);
  transition: border-color .12s, background .12s;
}
.scope-item.checked {
  border-color: var(--ed-brand);
  background: var(--ed-brand-soft);
}
.scope-item input[type="checkbox"] {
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
  border-radius: var(--ed-r-sm);
  font-size: 11.5px;
  font-family: var(--ed-mono);
  background: var(--ed-line-soft);
  color: var(--ed-ink);
  border: 1px solid var(--ed-line);
}
.mcp-pre {
  margin: 0;
  white-space: pre;
  overflow-x: auto;
  display: block;
}
</style>
