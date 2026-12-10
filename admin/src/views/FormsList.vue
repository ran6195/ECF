<script setup>
import { ref, computed, onMounted } from 'vue'
import { useRouter } from 'vue-router'
import { api } from '../api/client'
import { useAuth } from '../api/auth'
import { useToast } from '../composables/useToast'
import SnippetBox from '../components/SnippetBox.vue'

const router = useRouter()
const { can } = useAuth()
const toast = useToast()

const forms = ref([])
const loading = ref(true)
const expanded = ref(null)
const statusFilter = ref('all')
const query = ref('')

const filteredForms = computed(() => {
  const q = query.value.trim().toLowerCase()
  return forms.value.filter((f) => {
    if (statusFilter.value !== 'all' && f.status !== statusFilter.value) return false
    // Ricerca anche per ID numerico ("15" o "#15"), utile come riferimento rapido.
    if (q && !f.name.toLowerCase().includes(q) && !f.uuid.toLowerCase().includes(q) && String(f.id) !== q.replace(/^#/, '')) return false
    return true
  })
})

function statusLabel(status) {
  return { active: 'Attivo', draft: 'Bozza', disabled: 'Disabilitato' }[status] || status
}

async function load() {
  loading.value = true
  try {
    const res = await api.get('/api/forms')
    forms.value = res.data
  } catch (e) {
    toast.error(e.message || 'Errore nel caricamento dei form.')
  } finally {
    loading.value = false
  }
}

async function remove(form) {
  if (!confirm(`Eliminare il form "${form.name}" e tutte le sue submission?`)) return
  try {
    await api.del(`/api/forms/${form.id}`)
    toast.success(`Form "${form.name}" eliminato.`)
    await load()
  } catch (e) {
    toast.error(e.message || 'Impossibile eliminare il form.')
  }
}

async function duplicate(form) {
  try {
    const res = await api.post(`/api/forms/${form.id}/duplicate`)
    toast.success(`Form "${form.name}" duplicato in bozza.`)
    router.push({ name: 'form-edit', params: { id: res.data.id } })
  } catch (e) {
    toast.error(e.message || 'Impossibile duplicare il form.')
  }
}

function toggleSnippet(id) {
  expanded.value = expanded.value === id ? null : id
}

onMounted(load)
</script>

<template>
  <div class="container">
    <div class="page-head">
      <div>
        <h1>Form</h1>
        <p>Gestisci i moduli centralizzati, lo stile, le integrazioni e gli snippet di embed.</p>
      </div>
      <router-link v-if="can('create_forms')" class="btn" :to="{ name: 'form-new' }">+ Nuovo form</router-link>
    </div>

    <div v-if="!loading && forms.length" class="toolbar">
      <div class="search-box">
        <input v-model="query" type="search" placeholder="Cerca per nome, ID o UUID..." aria-label="Cerca form" />
      </div>
      <div class="ed-tabs" role="tablist">
        <button type="button" role="tab" :aria-selected="statusFilter === 'all'" @click="statusFilter = 'all'">
          Tutti <span class="tab-count">{{ forms.length }}</span>
        </button>
        <button type="button" role="tab" :aria-selected="statusFilter === 'active'" @click="statusFilter = 'active'">
          Attivi
        </button>
        <button type="button" role="tab" :aria-selected="statusFilter === 'draft'" @click="statusFilter = 'draft'">
          Bozze
        </button>
        <button type="button" role="tab" :aria-selected="statusFilter === 'disabled'" @click="statusFilter = 'disabled'">
          Disabilitati
        </button>
      </div>
      <span class="muted small toolbar-count">{{ filteredForms.length }} risultati</span>
    </div>

    <div v-if="loading" class="card muted">Caricamento...</div>

    <div v-else-if="!forms.length" class="card empty-state">
      <strong>Nessun form configurato</strong>
      <p class="muted small" style="margin:4px 0 14px">Crea il tuo primo modulo per generare lo snippet di embed.</p>
      <router-link class="btn small" :to="{ name: 'form-new' }">+ Nuovo form</router-link>
    </div>

    <div v-else-if="!filteredForms.length" class="card empty-state">
      <strong>Nessun risultato</strong>
      <p class="muted small" style="margin:4px 0 0">Prova a cambiare filtro o testo di ricerca.</p>
    </div>

    <div v-for="form in filteredForms" :key="form.id" class="card form-item">
      <div class="flex between wrap">
        <div>
          <div class="flex wrap" style="gap:8px">
            <strong style="font-size:15.5px;color:var(--ed-ink)">{{ form.name }}</strong>
            <span class="badge" :class="form.status">{{ statusLabel(form.status) }}</span>
            <span
              v-if="form.status === 'active' && Array.isArray(form.warnings) && form.warnings.length"
              class="badge draft"
              :title="form.warnings.join(' ')"
            >Senza notifiche</span>
          </div>
          <div class="muted small" style="margin-top:5px">
            ID: <code>{{ form.id }}</code> · UUID: <code>{{ form.uuid }}</code> · <strong>{{ form.submissions_count }}</strong> submission
          </div>
        </div>
        <div class="flex wrap" style="gap:6px">
          <button class="btn small secondary" type="button" @click="toggleSnippet(form.id)">
            {{ expanded === form.id ? 'Chiudi snippet' : 'Snippet' }}
          </button>
          <router-link class="btn small secondary" :to="{ name: 'submissions', params: { id: form.id } }">
            Submission
          </router-link>
          <router-link class="btn small" :to="{ name: 'form-edit', params: { id: form.id } }">
            {{ can('edit_forms') ? 'Modifica' : 'Dettaglio' }}
          </router-link>
          <button v-if="can('create_forms')" class="btn small secondary" type="button" @click="duplicate(form)">Duplica</button>
          <button v-if="can('delete_forms')" class="btn small danger" type="button" @click="remove(form)">Elimina</button>
        </div>
      </div>

      <div v-if="expanded === form.id" class="snippet-wrap">
        <SnippetBox :uuid="form.uuid" />
      </div>
    </div>
  </div>
</template>

<style scoped>
.toolbar {
  display: flex;
  align-items: center;
  gap: 12px;
  flex-wrap: wrap;
  margin-bottom: 16px;
}
.search-box {
  width: 260px;
}
.toolbar-count {
  margin-left: auto;
}
.form-item {
  padding: 15px 18px;
  margin-bottom: 12px;
}
.snippet-wrap {
  margin-top: 14px;
  padding-top: 14px;
  border-top: 1px solid var(--ed-line-soft);
}
.empty-state {
  text-align: center;
  padding: 36px 20px;
}
@media (max-width: 640px) {
  .search-box { width: 100%; }
  .toolbar-count { margin-left: 0; }
}
</style>
