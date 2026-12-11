<script setup>
import { ref, reactive, computed, onMounted, onUnmounted } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import draggable from 'vuedraggable'
import { api, ApiError } from '../api/client'
import { useAuth } from '../api/auth'
import { useMailStatus } from '../composables/useMailStatus'
import { useToast } from '../composables/useToast'
import BrevoConfigModal from '../components/BrevoConfigModal.vue'
import FieldEditor from '../components/FieldEditor.vue'
import FormPreview from '../components/FormPreview.vue'
import SnippetBox from '../components/SnippetBox.vue'
import StyleEditor from '../components/StyleEditor.vue'
import { defaultStyle, hydrateStyle } from '../theme'

const route = useRoute()
const router = useRouter()
const { can } = useAuth()
const toast = useToast()
const isEdit = computed(() => !!route.params.id)
const canEdit = computed(() => can('edit_forms'))
const canPublish = computed(() => can('publish_forms'))
const canViewSecrets = computed(() => can('view_secrets'))

const form = reactive({
  id: null,
  project_id: null,
  uuid: '',
  name: '',
  description: '',
  success_message: '',
  redirect_url: '',
  status: 'draft',
  style: defaultStyle(),
  fields: [],
  recaptcha_enabled: false,
  recaptcha_site_key: '',
  recaptcha_secret_key: '',
  brevo_enabled: false,
  brevo_api_key: '',
  brevo_list_id: null,
  brevo_field_mapping: {},
  notify_enabled: false,
  notify_recipients: [],
  notify_cc: [],
  notify_bcc: [],
  notify_from_name: '',
  notify_from_email: '',
  notify_subject: '',
  notify_reply_to_field: '',
  notify_body: '',
  autoresponder_enabled: false,
  autoresponder_email_field: '',
  autoresponder_from_name: '',
  autoresponder_from_email: '',
  autoresponder_reply_to: '',
  autoresponder_subject: '',
  autoresponder_body: '',
  spam_alert_enabled: true,
  spam_alert_threshold: 5,
  spam_alert_window_minutes: 60,
  spam_alert_cooldown_minutes: 60,
  spam_alert_recipients: [],
  file_retention_months: null,
})

// Navigazione a tab dell'editor (elimina lo scroll verticale continuo).
const ALLOWED_TABS = ['fields', 'settings', 'style', 'integrations', 'antispam']
const initialTab = typeof route.query.tab === 'string' && ALLOWED_TABS.includes(route.query.tab)
  ? route.query.tab
  : (isEdit.value ? 'fields' : 'settings')
const activeTab = ref(initialTab)

// Campi file: abilitano conservazione dei file e avviso reCAPTCHA.
const hasFileFields = computed(() => form.fields.some((f) => f.type === 'file'))
const FILE_RETENTION_OPTIONS = [
  { value: null, label: 'Nessuna scadenza (finché esiste la submission)' },
  { value: 3, label: '3 mesi' },
  { value: 6, label: '6 mesi' },
  { value: 12, label: '12 mesi' },
  { value: 24, label: '24 mesi' },
  { value: 36, label: '36 mesi' },
]
const sideTab = ref('preview')
const showPreview = ref(true)

// Stato espansione campi: mappa _k -> boolean (nuovi campi nascono espansi).
const expandedFields = reactive({})

function isFieldExpanded(field) {
  return !!expandedFields[field._k]
}
function toggleField(field) {
  expandedFields[field._k] = !expandedFields[field._k]
}
function setAllFieldsExpanded(expanded) {
  form.fields.forEach((f) => { expandedFields[f._k] = expanded })
}

const brevoModalOpen = ref(false)
const brevoConfigured = computed(() => !!(
  form.brevo_api_key && form.brevo_list_id && form.brevo_field_mapping && form.brevo_field_mapping.EMAIL
))

function slugKey(raw, index) {
  const clean = String(raw || '')
    .trim()
    .toLowerCase()
    .normalize('NFD').replace(/[\u0300-\u036f]/g, '')
    .replace(/[^a-z0-9_]+/g, '_')
    .replace(/^_+|_+$/g, '')
  return clean || `field_${index + 1}`
}

const emailFields = computed(() =>
  form.fields
    .map((f, idx) => ({ ...f, resolvedKey: slugKey(f.key, idx) }))
    .filter((f) => f.type === 'email' && f.resolvedKey)
)

// Segnaposto reali disponibili per il form corrente (mostrati come chip cliccabili).
const placeholderChips = computed(() => {
  const chips = [{ token: '{form_name}', label: 'Nome form' }]
  const seen = new Set(['form_name'])
  form.fields.forEach((f, idx) => {
    if (f.type === 'section') return // le sezioni non hanno un valore da interpolare
    const key = slugKey(f.key, idx)
    if (!key || seen.has(key)) return
    seen.add(key)
    chips.push({ token: `{${key}}`, label: f.label || key })
  })
  return chips
})

const bodyPlaceholderChips = computed(() => [
  ...placeholderChips.value,
  { token: '{riepilogo}', label: 'Tabella riepilogo' },
])

const notifyBodyEl = ref(null)
const autoresponderBodyEl = ref(null)

function insertPlaceholder(targetField, token) {
  const textareaRef = targetField === 'notify_body'
    ? notifyBodyEl
    : (targetField === 'autoresponder_body' ? autoresponderBodyEl : null)

  if (textareaRef && textareaRef.value) {
    const el = textareaRef.value
    const current = String(form[targetField] || '')
    const start = el.selectionStart ?? current.length
    const end = el.selectionEnd ?? current.length
    form[targetField] = current.slice(0, start) + token + current.slice(end)
    requestAnimationFrame(() => {
      el.focus()
      const pos = start + token.length
      el.setSelectionRange(pos, pos)
    })
    return
  }

  const current = String(form[targetField] || '')
  const sep = current && !current.endsWith(' ') ? ' ' : ''
  form[targetField] = current + sep + token
}

const activeIntegrationsCount = computed(() => {
  let n = 0
  if (form.notify_enabled) n++
  if (form.autoresponder_enabled) n++
  if (form.brevo_enabled) n++
  return n
})

const hasDeliveryChannel = computed(() => {
  const hasNotifyRecipients = notifyRecipientsText.value
    .split('\n')
    .some((s) => s.trim() !== '')
  const notifyReady = !!form.notify_enabled && hasNotifyRecipients
  const brevoReady = !!form.brevo_enabled && brevoConfigured.value
  return notifyReady || brevoReady
})

const activeWithoutDelivery = computed(() => form.status === 'active' && !hasDeliveryChannel.value)

const activeAntiSpamCount = computed(() => {
  let n = 0
  if (form.spam_alert_enabled) n++
  if (form.recaptcha_enabled) n++
  return n
})

const statusLabel = computed(() => ({
  draft: 'Bozza',
  active: 'Attivo',
  disabled: 'Disabilitato',
}[form.status] || form.status))

// Destinatari notifica (To/CC/BCC) e avvisi spam gestiti come testo (un indirizzo per riga).
const notifyRecipientsText = ref('')
const notifyCcText = ref('')
const notifyBccText = ref('')
const spamAlertRecipientsText = ref('')

// Stato SMTP globale (cachato in sessione) + invio email di test.
const { mailStatus, ensureMailStatus } = useMailStatus()
const mailTestRecipient = ref('')
const mailTesting = ref(false)

async function sendTestEmail() {
  if (!form.id) return
  mailTesting.value = true
  try {
    const firstRecipient = notifyRecipientsText.value.split('\n').map((s) => s.trim()).find(Boolean) || ''
    const recipient = mailTestRecipient.value.trim() || firstRecipient
    const payload = recipient ? { recipient } : {}
    const res = await api.post(`/api/forms/${form.id}/mail/test`, payload)
    toast.success(res.message || `Email di test inviata a ${res.data?.recipient || recipient}.`, {
      title: 'Test SMTP riuscito',
    })
  } catch (e) {
    toast.error(e instanceof ApiError ? e.message : 'Errore durante l\'invio di test.', {
      title: 'Test SMTP fallito',
    })
  } finally {
    mailTesting.value = false
  }
}

function onBrevoToggle(checked) {
  form.brevo_enabled = checked
  if (checked && !brevoConfigured.value) {
    brevoModalOpen.value = true
  }
}

function onBrevoSave({ api_key, list_id, mapping }) {
  form.brevo_api_key = api_key
  form.brevo_list_id = list_id
  form.brevo_field_mapping = mapping
  brevoModalOpen.value = false
  toast.info('Configurazione Brevo pronta: clicca "Salva modifiche" per applicarla.')
}

// Progetti disponibili per associare il form e precompilare/applicare i default del cliente.
const projects = ref([])
const selectedProject = computed(() =>
  projects.value.find((p) => Number(p.id) === Number(form.project_id)) || null
)
const selectedProjectHasDefaults = computed(() => {
  const p = selectedProject.value
  if (!p) return false
  return (
    (Array.isArray(p.default_allowed_origins) && p.default_allowed_origins.length > 0) ||
    (Array.isArray(p.default_notify_recipients) && p.default_notify_recipients.length > 0) ||
    (Array.isArray(p.default_notify_cc) && p.default_notify_cc.length > 0) ||
    (Array.isArray(p.default_notify_bcc) && p.default_notify_bcc.length > 0) ||
    !!p.default_notify_from_name ||
    !!p.default_notify_from_email ||
    !!p.default_autoresponder_from_name ||
    !!p.default_autoresponder_from_email ||
    !!p.default_autoresponder_reply_to
  )
})

function applyProjectDefaults(project, { onlyEmpty = false, silent = false } = {}) {
  if (!project) return
  let applied = 0
  const origins = Array.isArray(project.default_allowed_origins) ? project.default_allowed_origins : []
  if (origins.length && (!onlyEmpty || !originsText.value.trim())) {
    originsText.value = origins.join('\n')
    applied++
  }
  const recipients = Array.isArray(project.default_notify_recipients) ? project.default_notify_recipients : []
  if (recipients.length && (!onlyEmpty || !notifyRecipientsText.value.trim())) {
    notifyRecipientsText.value = recipients.join('\n')
    if (!onlyEmpty || !form.notify_enabled) {
      form.notify_enabled = true
    }
    applied++
  }
  const cc = Array.isArray(project.default_notify_cc) ? project.default_notify_cc : []
  if (cc.length && (!onlyEmpty || !notifyCcText.value.trim())) {
    notifyCcText.value = cc.join('\n')
    applied++
  }
  const bcc = Array.isArray(project.default_notify_bcc) ? project.default_notify_bcc : []
  if (bcc.length && (!onlyEmpty || !notifyBccText.value.trim())) {
    notifyBccText.value = bcc.join('\n')
    applied++
  }
  const scalarDefaults = [
    ['default_notify_from_name', 'notify_from_name'],
    ['default_notify_from_email', 'notify_from_email'],
    ['default_autoresponder_from_name', 'autoresponder_from_name'],
    ['default_autoresponder_from_email', 'autoresponder_from_email'],
    ['default_autoresponder_reply_to', 'autoresponder_reply_to'],
  ]
  for (const [projKey, formKey] of scalarDefaults) {
    const val = typeof project[projKey] === 'string' ? project[projKey].trim() : ''
    if (val && (!onlyEmpty || !String(form[formKey] || '').trim())) {
      form[formKey] = val
      applied++
    }
  }
  if (!silent && applied > 0) {
    toast.info(`Default del progetto "${project.name}" applicati (ricorda di salvare il form).`)
  }
}

function onProjectSelectChange() {
  // Su un nuovo form, cambiare progetto precompila automaticamente i campi ancora vuoti.
  if (!isEdit.value && selectedProject.value) {
    applyProjectDefaults(selectedProject.value, { onlyEmpty: true, silent: false })
  }
}

async function loadProjects() {
  try {
    const res = await api.get('/api/projects')
    projects.value = Array.isArray(res.data) ? res.data : []
    // Se arriviamo su /forms/new?project_id=..., preseleziona il progetto e applica i default.
    if (!isEdit.value && route.query.project_id) {
      const qid = Number(route.query.project_id)
      const match = projects.value.find((p) => Number(p.id) === qid)
      if (match) {
        form.project_id = match.id
        applyProjectDefaults(match, { onlyEmpty: true, silent: true })
      }
    }
  } catch {
    // Non bloccante
  }
}

// allowed_origins gestito come testo (una origine per riga).
const originsText = ref('')

const loading = ref(false)
const saving = ref(false)
const fieldErrors = ref({})

// Indicatori di errore per tab, così l'utente vede subito dove intervenire.
const tabErrors = computed(() => {
  const keys = Object.keys(fieldErrors.value || {})
  return {
    settings: keys.some((k) => ['name', 'description', 'status', 'redirect_url', 'allowed_origins', 'success_message'].includes(k)),
    fields: keys.some((k) => k.startsWith('fields.')),
    style: keys.some((k) => k.startsWith('style')),
    integrations: keys.some((k) => k.startsWith('brevo_') || k.startsWith('notify_') || k.startsWith('autoresponder_')),
    antispam: keys.some((k) => k.startsWith('recaptcha_') || k.startsWith('spam_alert_')),
  }
})

let keySeq = 1
function newField() {
  const k = keySeq++
  expandedFields[k] = true
  return { _k: k, id: null, key: '', label: '', type: 'text', required: false, placeholder: '', options: null, validation: null, content: '', help: '', sort_order: 0 }
}

function addField() {
  form.fields.push(newField())
  activeTab.value = 'fields'
}

// Campi data disponibili come riferimento per le date collegate (min_field/max_field).
const dateFields = computed(() =>
  form.fields
    .map((f, idx) => ({ key: slugKey(f.key, idx), label: f.label, type: f.type }))
    .filter((f) => f.type === 'date')
)

// Sezione: blocco di titolo + testo che raggruppa i campi successivi.
function addSection() {
  form.fields.push({ ...newField(), type: 'section' })
  activeTab.value = 'fields'
}
function removeField(i) {
  const removed = form.fields[i]
  if (removed) delete expandedFields[removed._k]
  form.fields.splice(i, 1)
}

// Applica lo style ricevuto dal backend MUTANDO l'oggetto form.style esistente,
// preservando l'identità del Proxy reattivo condiviso con StyleEditor e FormPreview
// (passato via :form-style, MAI via :style che Vue 3 clona in _createVNode).
function applyStyle(rawStyle) {
  const hydrated = hydrateStyle(rawStyle)
  Object.keys(form.style.theme).forEach((k) => {
    if (!(k in hydrated.theme)) delete form.style.theme[k]
  })
  Object.assign(form.style.theme, hydrated.theme)
  form.style.customCss = hydrated.customCss
}

function hydrateFields(fields, preserveState = false) {
  const previousExpandedByKey = {}
  if (preserveState) {
    form.fields.forEach((f) => {
      if (f.key) previousExpandedByKey[f.key] = !!expandedFields[f._k]
    })
  }
  Object.keys(expandedFields).forEach((k) => delete expandedFields[k])

  form.fields = fields.map((f, idx) => {
    const k = keySeq++
    if (preserveState && f.key && f.key in previousExpandedByKey) {
      expandedFields[k] = previousExpandedByKey[f.key]
    } else {
      // Al primo caricamento espande i primi 2 campi se sono pochi, altrimenti li mostra compatti.
      expandedFields[k] = fields.length <= 3 ? true : idx === 0
    }
    return { ...f, _k: k }
  })
}

async function load() {
  if (!isEdit.value) return
  loading.value = true
  try {
    const res = await api.get(`/api/forms/${route.params.id}`)
    const { style, fields, ...rest } = res.data
    Object.assign(form, rest, {
      notify_from_name: rest.notify_from_name || '',
      notify_from_email: rest.notify_from_email || '',
      notify_reply_to_field: rest.notify_reply_to_field || '',
      notify_body: rest.notify_body || '',
      autoresponder_email_field: rest.autoresponder_email_field || '',
      autoresponder_from_name: rest.autoresponder_from_name || '',
      autoresponder_from_email: rest.autoresponder_from_email || '',
      autoresponder_reply_to: rest.autoresponder_reply_to || '',
      spam_alert_enabled: rest.spam_alert_enabled ?? true,
      spam_alert_threshold: rest.spam_alert_threshold ?? 5,
      spam_alert_window_minutes: rest.spam_alert_window_minutes ?? 60,
      spam_alert_cooldown_minutes: rest.spam_alert_cooldown_minutes ?? 60,
    })
    applyStyle(style)
    hydrateFields(fields, false)
    originsText.value = Array.isArray(res.data.allowed_origins) ? res.data.allowed_origins.join('\n') : ''
    notifyRecipientsText.value = Array.isArray(res.data.notify_recipients) ? res.data.notify_recipients.join('\n') : ''
    notifyCcText.value = Array.isArray(res.data.notify_cc) ? res.data.notify_cc.join('\n') : ''
    notifyBccText.value = Array.isArray(res.data.notify_bcc) ? res.data.notify_bcc.join('\n') : ''
    spamAlertRecipientsText.value = Array.isArray(res.data.spam_alert_recipients) ? res.data.spam_alert_recipients.join('\n') : ''
  } catch (e) {
    toast.error(e.message || 'Errore nel caricamento del form.')
  } finally {
    loading.value = false
  }
}

function buildPayload() {
  const origins = originsText.value
    .split('\n')
    .map((o) => o.trim())
    .filter(Boolean)

  const notifyRecipients = notifyRecipientsText.value
    .split('\n')
    .map((r) => r.trim())
    .filter(Boolean)

  const notifyCc = notifyCcText.value
    .split('\n')
    .map((r) => r.trim())
    .filter(Boolean)

  const notifyBcc = notifyBccText.value
    .split('\n')
    .map((r) => r.trim())
    .filter(Boolean)

  const spamAlertRecipients = spamAlertRecipientsText.value
    .split('\n')
    .map((r) => r.trim())
    .filter(Boolean)

  return {
    project_id: form.project_id ? Number(form.project_id) : null,
    name: form.name,
    description: form.description,
    success_message: form.success_message,
    redirect_url: form.redirect_url || null,
    status: form.status,
    allowed_origins: origins.length ? origins : null,
    style: form.style,
    recaptcha_enabled: !!form.recaptcha_enabled,
    recaptcha_site_key: form.recaptcha_site_key || null,
    recaptcha_secret_key: form.recaptcha_secret_key || null,
    brevo_enabled: !!form.brevo_enabled,
    brevo_api_key: form.brevo_api_key || null,
    brevo_list_id: form.brevo_list_id || null,
    brevo_field_mapping: form.brevo_field_mapping && Object.keys(form.brevo_field_mapping).length ? form.brevo_field_mapping : null,
    notify_enabled: !!form.notify_enabled,
    notify_recipients: notifyRecipients.length ? notifyRecipients : null,
    notify_cc: notifyCc.length ? notifyCc : null,
    notify_bcc: notifyBcc.length ? notifyBcc : null,
    notify_from_name: form.notify_from_name || null,
    notify_from_email: form.notify_from_email || null,
    notify_subject: form.notify_subject || null,
    notify_reply_to_field: form.notify_reply_to_field || null,
    notify_body: form.notify_body || null,
    autoresponder_enabled: !!form.autoresponder_enabled,
    autoresponder_email_field: form.autoresponder_email_field || null,
    autoresponder_from_name: form.autoresponder_from_name || null,
    autoresponder_from_email: form.autoresponder_from_email || null,
    autoresponder_reply_to: form.autoresponder_reply_to || null,
    autoresponder_subject: form.autoresponder_subject || null,
    autoresponder_body: form.autoresponder_body || null,
    spam_alert_enabled: !!form.spam_alert_enabled,
    spam_alert_threshold: Number(form.spam_alert_threshold) || 5,
    spam_alert_window_minutes: Number(form.spam_alert_window_minutes) || 60,
    spam_alert_cooldown_minutes: Number(form.spam_alert_cooldown_minutes) || 60,
    spam_alert_recipients: spamAlertRecipients.length ? spamAlertRecipients : null,
    file_retention_months: form.file_retention_months ? Number(form.file_retention_months) : null,
    fields: form.fields.map((f, i) => ({
      id: f.id || undefined,
      key: f.key,
      label: f.label,
      type: f.type,
      required: !!f.required,
      placeholder: f.placeholder || null,
      options: Array.isArray(f.options) && f.options.length ? f.options : null,
      validation: f.validation && Object.keys(f.validation).length ? f.validation : null,
      content: f.type === 'section' ? f.content || null : null,
      help: ['section', 'hidden'].includes(f.type) ? null : (f.help || '').trim() || null,
      sort_order: i,
    })),
  }
}

async function save() {
  fieldErrors.value = {}
  saving.value = true
  try {
    const wasEdit = isEdit.value
    const payload = buildPayload()
    const res = wasEdit
      ? await api.put(`/api/forms/${form.id}`, payload)
      : await api.post('/api/forms', payload)

    const { style, fields, ...rest } = res.data
    Object.assign(form, rest, {
      notify_from_name: rest.notify_from_name || '',
      notify_from_email: rest.notify_from_email || '',
      notify_reply_to_field: rest.notify_reply_to_field || '',
      notify_body: rest.notify_body || '',
      autoresponder_email_field: rest.autoresponder_email_field || '',
      autoresponder_from_name: rest.autoresponder_from_name || '',
      autoresponder_from_email: rest.autoresponder_from_email || '',
      autoresponder_reply_to: rest.autoresponder_reply_to || '',
      spam_alert_enabled: rest.spam_alert_enabled ?? true,
      spam_alert_threshold: rest.spam_alert_threshold ?? 5,
      spam_alert_window_minutes: rest.spam_alert_window_minutes ?? 60,
      spam_alert_cooldown_minutes: rest.spam_alert_cooldown_minutes ?? 60,
    })
    applyStyle(style)
    hydrateFields(fields, true)
    originsText.value = Array.isArray(res.data.allowed_origins) ? res.data.allowed_origins.join('\n') : ''
    notifyRecipientsText.value = Array.isArray(res.data.notify_recipients) ? res.data.notify_recipients.join('\n') : ''
    notifyCcText.value = Array.isArray(res.data.notify_cc) ? res.data.notify_cc.join('\n') : ''
    notifyBccText.value = Array.isArray(res.data.notify_bcc) ? res.data.notify_bcc.join('\n') : ''
    spamAlertRecipientsText.value = Array.isArray(res.data.spam_alert_recipients) ? res.data.spam_alert_recipients.join('\n') : ''

    toast.success(wasEdit ? 'Modifiche salvate correttamente.' : 'Form creato correttamente.', {
      title: form.name || 'Form',
    })

    if (!wasEdit) {
      router.replace({ name: 'form-edit', params: { id: res.data.id } })
    }
  } catch (e) {
    const details = []
    if (e instanceof ApiError && e.errors) {
      fieldErrors.value = e.errors
      for (const msgs of Object.values(e.errors)) {
        if (Array.isArray(msgs) && msgs[0]) details.push(msgs[0])
      }
      // Porta subito l'utente sul primo tab che contiene errori.
      if (tabErrors.value.settings) activeTab.value = 'settings'
      else if (tabErrors.value.fields) activeTab.value = 'fields'
      else if (tabErrors.value.integrations) activeTab.value = 'integrations'
      else if (tabErrors.value.antispam) activeTab.value = 'antispam'
      else if (tabErrors.value.style) activeTab.value = 'style'
    }
    toast.error(e.message || 'Impossibile salvare il form.', {
      title: 'Controlla i dati inseriti',
      details,
    })
  } finally {
    saving.value = false
  }
}

function onKeydown(e) {
  if ((e.metaKey || e.ctrlKey) && e.key.toLowerCase() === 's') {
    e.preventDefault()
    if (canEdit.value && !saving.value && !loading.value) save()
  }
}

onMounted(() => {
  load()
  loadProjects()
  // Solo chi può modificare il form ha accesso alle impostazioni email/SMTP.
  if (canEdit.value) {
    ensureMailStatus()
  }
  window.addEventListener('keydown', onKeydown)
})

onUnmounted(() => {
  window.removeEventListener('keydown', onKeydown)
})
</script>

<template>
  <div class="container wide builder-page">
    <!-- Barra superiore sticky: titolo, stato, azioni principali tutte allineate alla stessa altezza -->
    <div class="builder-topbar">
      <div class="builder-title-group">
        <router-link class="btn secondary" :to="{ name: 'forms' }">← Form</router-link>
        <h1 class="builder-title">
          {{ form.name || (isEdit ? 'Modifica form' : 'Nuovo form') }}
        </h1>
        <span class="badge" :class="form.status">{{ statusLabel }}</span>
        <span v-if="form.id" class="muted small" title="ID del form">ID <code>{{ form.id }}</code></span>
      </div>

      <div class="builder-actions">
        <button
          type="button"
          class="btn secondary"
          @click="showPreview = !showPreview"
          :title="showPreview ? 'Espandi l\'editor a tutta larghezza' : 'Mostra pannello anteprima'"
        >
          {{ showPreview ? 'Nascondi anteprima' : 'Mostra anteprima' }}
        </button>
        <router-link
          v-if="form.id"
          class="btn secondary"
          :to="{ name: 'submissions', params: { id: form.id } }"
        >
          Submission
        </router-link>
        <button
          v-if="canEdit"
          type="button"
          class="btn"
          :disabled="saving || loading"
          @click="save"
          title="Salva (Ctrl/Cmd + S)"
        >
          {{ saving ? 'Salvataggio...' : (isEdit ? 'Salva modifiche' : 'Crea form') }}
        </button>
      </div>
    </div>

    <div v-if="!canEdit" class="alert info small" style="margin-bottom:14px">
      Stai visualizzando questo form in <strong>sola lettura</strong> (ruolo Viewer). Puoi consultare la configurazione, lo snippet e le submission.
    </div>

    <div v-if="!loading && activeWithoutDelivery" class="alert warning small flex between wrap" style="margin-bottom:14px;gap:10px;align-items:center">
      <span>
        <strong>Nessuna notifica attiva su questo form pubblicato:</strong>
        le nuove submission saranno salvate solo nel pannello ECF (né email né Brevo configurati).
      </span>
      <button
        v-if="canEdit && activeTab !== 'integrations'"
        type="button"
        class="btn small secondary"
        @click="activeTab = 'integrations'"
      >
        Configura notifiche →
      </button>
    </div>

    <div v-if="loading" class="card muted">Caricamento configurazione form...</div>

    <div v-else class="builder-grid" :class="{ 'no-preview': !showPreview }">
      <!-- Colonna editor a tab -->
      <div class="builder-main">
        <div class="builder-pane-head">
          <div class="ed-tabs" role="tablist">
            <button
              type="button"
              role="tab"
              :aria-selected="activeTab === 'fields'"
              @click="activeTab = 'fields'"
            >
              Campi
              <span class="tab-count">{{ form.fields.length }}</span>
              <span v-if="tabErrors.fields" class="tab-dot error" title="Errori di validazione"></span>
            </button>
            <button
              type="button"
              role="tab"
              :aria-selected="activeTab === 'settings'"
              @click="activeTab = 'settings'"
            >
              Impostazioni
              <span v-if="tabErrors.settings" class="tab-dot error" title="Errori di validazione"></span>
            </button>
            <button
              type="button"
              role="tab"
              :aria-selected="activeTab === 'style'"
              @click="activeTab = 'style'"
            >
              Stile
              <span v-if="tabErrors.style" class="tab-dot error" title="Errori di validazione"></span>
            </button>
            <button
              type="button"
              role="tab"
              :aria-selected="activeTab === 'integrations'"
              @click="activeTab = 'integrations'"
            >
              Integrazioni & Email
              <span v-if="activeIntegrationsCount" class="tab-count">{{ activeIntegrationsCount }}</span>
              <span v-if="tabErrors.integrations" class="tab-dot error" title="Errori di validazione"></span>
            </button>
            <button
              type="button"
              role="tab"
              :aria-selected="activeTab === 'antispam'"
              @click="activeTab = 'antispam'"
            >
              Anti-spam
              <span v-if="activeAntiSpamCount" class="tab-count">{{ activeAntiSpamCount }}</span>
              <span v-if="tabErrors.antispam" class="tab-dot error" title="Errori di validazione"></span>
            </button>
          </div>
        </div>

        <!-- TAB 1: CAMPI -->
        <section v-show="activeTab === 'fields'" class="card">
          <div class="flex between wrap" style="margin-bottom:14px">
            <div>
              <h3 style="margin:0">Campi del form</h3>
              <p class="muted small" style="margin:2px 0 0">Trascina la maniglia ⠿ per riordinare. Clicca su un campo per espanderlo o comprimerlo.</p>
            </div>
            <div class="flex">
              <template v-if="form.fields.length > 1">
                <button type="button" class="btn small ghost" @click="setAllFieldsExpanded(true)">Espandi tutti</button>
                <button type="button" class="btn small ghost" @click="setAllFieldsExpanded(false)">Comprimi tutti</button>
              </template>
              <button v-if="canEdit" type="button" class="btn small" @click="addField">+ Aggiungi campo</button>
            </div>
          </div>

          <div v-if="!form.fields.length" class="empty-fields">
            <strong>Nessun campo configurato</strong>
            <p class="muted small" style="margin:4px 0 12px">Aggiungi il primo campo per iniziare a costruire il form.</p>
            <button type="button" class="btn small" @click="addField">+ Aggiungi primo campo</button>
          </div>

          <draggable v-model="form.fields" :item-key="(el) => el._k" handle=".drag-handle" :animation="150">
            <template #item="{ element, index }">
              <FieldEditor
                :field="element"
                :index="index"
                :expanded="isFieldExpanded(element)"
                :date-fields="dateFields"
                @toggle="toggleField(element)"
                @remove="removeField(index)"
              />
            </template>
          </draggable>

          <div v-if="form.fields.length && canEdit" style="margin-top:10px">
            <button type="button" class="btn small secondary" @click="addField">+ Aggiungi campo</button>
            <button type="button" class="btn small ghost" style="margin-left:6px" @click="addSection">+ Aggiungi sezione</button>
          </div>

          <div v-if="hasFileFields" class="file-settings">
            <p v-if="!form.recaptcha_enabled" class="alert warning small" style="margin:0 0 10px">
              Questo form accetta file: è consigliato attivare reCAPTCHA (tab Anti-spam) per limitare gli invii automatici.
            </p>
            <div class="form-row" style="margin-bottom:0">
              <label class="field-label">Conservazione dei file caricati</label>
              <select v-model="form.file_retention_months" :disabled="!canEdit">
                <option v-for="o in FILE_RETENTION_OPTIONS" :key="String(o.value)" :value="o.value">{{ o.label }}</option>
              </select>
              <p class="muted small" style="margin:4px 0 0">
                Oltre il periodo i file vengono eliminati automaticamente; la submission resta con i nomi dei file. Eliminando il form si eliminano anche i suoi file.
              </p>
            </div>
          </div>
        </section>

        <!-- TAB 2: IMPOSTAZIONI -->
        <section v-show="activeTab === 'settings'" class="card">
          <h3 style="margin:0 0 14px">Impostazioni generali</h3>

          <div class="grid-2">
            <div class="form-row">
              <label class="field-label">Nome del form *</label>
              <input v-model="form.name" placeholder="Es. Modulo contatti" />
              <p v-if="fieldErrors.name" class="alert error small" style="margin-top:6px">{{ fieldErrors.name[0] }}</p>
            </div>
            <div class="form-row">
              <label class="field-label">Stato pubblicazione</label>
              <select v-model="form.status" :disabled="!canPublish">
                <option value="draft">Bozza (non pubblico)</option>
                <option value="active">Attivo (embeddabile)</option>
                <option value="disabled">Disabilitato</option>
              </select>
              <p v-if="!canPublish" class="muted small" style="margin:4px 0 0">
                Solo Admin e Super Admin possono cambiare lo stato di pubblicazione.
              </p>
            </div>
          </div>

          <div class="form-row">
            <label class="field-label">Progetto (cliente / sito)</label>
            <div class="flex wrap" style="gap:8px;align-items:center">
              <select
                v-model="form.project_id"
                :disabled="!canEdit"
                style="flex:1;min-width:220px"
                @change="onProjectSelectChange"
              >
                <option :value="null">— Senza progetto —</option>
                <option v-for="p in projects" :key="p.id" :value="p.id">{{ p.name }}</option>
              </select>
              <button
                v-if="canEdit && selectedProjectHasDefaults"
                type="button"
                class="btn small secondary"
                title="Copia origini CORS e destinatari notifica dal progetto selezionato"
                @click="applyProjectDefaults(selectedProject, { onlyEmpty: false, silent: false })"
              >
                Applica default progetto
              </button>
            </div>
            <p v-if="fieldErrors.project_id" class="alert error small" style="margin-top:6px">{{ fieldErrors.project_id[0] }}</p>
            <p v-else class="muted small" style="margin:4px 0 0">
              Raggruppa il form nell'elenco e consente di precompilare origini CORS e destinatari notifica del cliente.
            </p>
          </div>

          <div class="form-row">
            <label class="field-label">Descrizione</label>
            <textarea v-model="form.description" rows="2" placeholder="Mostrata sotto il titolo del form"></textarea>
          </div>

          <div class="grid-2">
            <div class="form-row">
              <label class="field-label">Messaggio di successo</label>
              <input v-model="form.success_message" placeholder="Grazie per averci contattato!" />
            </div>
            <div class="form-row">
              <label class="field-label">Thank-you page (opzionale)</label>
              <input v-model="form.redirect_url" placeholder="https://www.miosito.it/grazie" />
              <p v-if="fieldErrors.redirect_url" class="alert error small" style="margin-top:6px">{{ fieldErrors.redirect_url[0] }}</p>
            </div>
          </div>
          <p class="muted small" style="margin:-6px 0 14px">
            Se la thank-you page è impostata, l'utente viene reindirizzato subito dopo l'invio invece di vedere il messaggio di successo.
          </p>

          <div class="form-row" style="margin-bottom:0">
            <label class="field-label">
              Origini autorizzate (una per riga)<span v-if="form.recaptcha_enabled" style="color:var(--ed-high)" aria-hidden="true"> *</span>
            </label>
            <textarea v-model="originsText" rows="3" placeholder="https://www.miosito.it&#10;Lascia vuoto per accettare da qualsiasi origine"></textarea>
            <p class="muted small" style="margin:4px 0 0">Vuoto = modalità aperta (qualsiasi dominio).</p>
            <p v-if="form.recaptcha_enabled && !originsText.trim()" class="alert error small" style="margin-top:6px">
              Obbligatorie perché reCAPTCHA è attivo: la site key è valida solo per i domini registrati su Google.
            </p>
            <p v-if="fieldErrors.allowed_origins" class="alert error small" style="margin-top:6px">{{ fieldErrors.allowed_origins[0] }}</p>
          </div>
        </section>

        <!-- TAB 3: STILE -->
        <section v-show="activeTab === 'style'" class="card">
          <h3 style="margin:0 0 14px">Stile e aspetto</h3>
          <StyleEditor :form-style="form.style" />
        </section>

        <!-- TAB 4: INTEGRAZIONI & EMAIL -->
        <div v-show="activeTab === 'integrations'">
          <!-- Notifiche email & Autoresponder -->
          <section class="card">
            <div class="flex between" style="margin-bottom:12px">
              <h3 style="margin:0">Notifiche email & Autoresponder</h3>
              <span v-if="mailStatus.loaded && mailStatus.configured && mailStatus.from_address" class="muted small">
                SMTP: <code>{{ mailStatus.from_address }}</code>
              </span>
            </div>

            <div v-if="mailStatus.loaded && !mailStatus.configured" class="alert error small" style="margin-bottom:12px">
              Posta in uscita non configurata sul server: imposta <code>MAIL_HOST</code>, <code>MAIL_USERNAME</code>, <code>MAIL_PASSWORD</code> e <code>MAIL_FROM_ADDRESS</code> in <code>app/.env</code>.
            </div>

            <label class="checkbox-row small">
              <input type="checkbox" v-model="form.notify_enabled" />
              Invia notifica email ad ogni nuova submission
            </label>
            <div v-if="form.notify_enabled" class="nested-box">
              <div class="form-row">
                <label class="field-label small">Destinatari — A / To (un indirizzo per riga) <span style="color:var(--ed-high)">*</span></label>
                <textarea v-model="notifyRecipientsText" rows="2" placeholder="info@cliente.it&#10;commerciale@cliente.it"></textarea>
                <p v-if="fieldErrors.notify_recipients" class="alert error small" style="margin-top:6px">{{ fieldErrors.notify_recipients[0] }}</p>
              </div>
              <div class="grid-2">
                <div class="form-row">
                  <label class="field-label small">CC (opzionale, uno per riga)</label>
                  <textarea v-model="notifyCcText" rows="2" placeholder="ufficio@cliente.it"></textarea>
                  <p v-if="fieldErrors.notify_cc" class="alert error small" style="margin-top:6px">{{ fieldErrors.notify_cc[0] }}</p>
                </div>
                <div class="form-row">
                  <label class="field-label small">BCC — copia nascosta (opzionale, uno per riga)</label>
                  <textarea v-model="notifyBccText" rows="2" placeholder="archivio@agenzia.it"></textarea>
                  <p v-if="fieldErrors.notify_bcc" class="alert error small" style="margin-top:6px">{{ fieldErrors.notify_bcc[0] }}</p>
                </div>
              </div>
              <div class="grid-2">
                <div class="form-row">
                  <label class="field-label small">Nome mittente — From Name (opzionale)</label>
                  <input v-model="form.notify_from_name" maxlength="190" :placeholder="mailStatus.from_name || 'ECF Forms'" />
                  <p v-if="fieldErrors.notify_from_name" class="alert error small" style="margin-top:6px">{{ fieldErrors.notify_from_name[0] }}</p>
                </div>
                <div class="form-row">
                  <label class="field-label small">Email mittente — From Email (opzionale)</label>
                  <input v-model="form.notify_from_email" type="email" maxlength="190" :placeholder="mailStatus.from_address || 'noreply@esempio.it'" />
                  <p v-if="fieldErrors.notify_from_email" class="alert error small" style="margin-top:6px">{{ fieldErrors.notify_from_email[0] }}</p>
                </div>
              </div>
              <p class="muted small" style="margin:-6px 0 12px">
                Lascia vuoto per usare il mittente SMTP predefinito del server. Un'email mittente personalizzata deve essere autorizzata dal server SMTP / DNS (SPF, DKIM).
              </p>
              <div class="grid-2">
                <div class="form-row">
                  <label class="field-label small">Oggetto (opzionale)</label>
                  <input v-model="form.notify_subject" placeholder="Nuova richiesta da {form_name}" />
                  <div class="placeholder-chips" style="margin-top:6px">
                    <button
                      v-for="c in placeholderChips"
                      :key="`ns-${c.token}`"
                      type="button"
                      class="ph-chip"
                      :title="`Inserisci ${c.token} (${c.label}) nell'oggetto`"
                      @click="insertPlaceholder('notify_subject', c.token)"
                    >
                      <code>{{ c.token }}</code>
                    </button>
                  </div>
                </div>
                <div class="form-row">
                  <label class="field-label small">Reply-To (opzionale)</label>
                  <select v-model="form.notify_reply_to_field">
                    <option value="">Nessuno (rispondi al mittente SMTP)</option>
                    <option v-for="f in emailFields" :key="f.resolvedKey" :value="f.resolvedKey">{{ f.label || f.resolvedKey }} ({{ f.resolvedKey }})</option>
                  </select>
                </div>
              </div>
              <div class="form-row" style="margin-bottom:0">
                <label class="field-label small">Testo del messaggio (opzionale)</label>
                <textarea ref="notifyBodyEl" v-model="form.notify_body" rows="4" placeholder="Nuova richiesta ricevuta da {nome} ({email}).&#10;&#10;{riepilogo}"></textarea>
                <p class="muted small" style="margin:4px 0 6px">
                  Se vuoto viene inviato il riepilogo standard di tutti i campi. Inserisci <code>{riepilogo}</code> dove vuoi includere la tabella dei dati.
                </p>
                <div class="placeholder-bar">
                  <span class="muted small">Segnaposto disponibili (clicca per inserire nel testo):</span>
                  <div class="placeholder-chips">
                    <button
                      v-for="c in bodyPlaceholderChips"
                      :key="`nb-${c.token}`"
                      type="button"
                      class="ph-chip"
                      :title="`Inserisci ${c.token} (${c.label})`"
                      @click="insertPlaceholder('notify_body', c.token)"
                    >
                      <code>{{ c.token }}</code>
                    </button>
                  </div>
                </div>
              </div>
            </div>

            <div class="sub-block">
              <label class="checkbox-row small">
                <input type="checkbox" v-model="form.autoresponder_enabled" />
                Invia email di conferma automatica (autoresponder) a chi compila il form
              </label>
              <div v-if="form.autoresponder_enabled" class="nested-box">
                <p v-if="!emailFields.length" class="alert error small">
                  Il form non ha nessun campo di tipo Email: aggiungine uno nel tab Campi per attivare l'autoresponder.
                </p>
                <div class="grid-2">
                  <div class="form-row">
                    <label class="field-label small">Campo Email destinatario <span style="color:var(--ed-high)">*</span></label>
                    <select v-model="form.autoresponder_email_field">
                      <option value="">— Seleziona campo email —</option>
                      <option v-for="f in emailFields" :key="f.resolvedKey" :value="f.resolvedKey">{{ f.label || f.resolvedKey }} ({{ f.resolvedKey }})</option>
                    </select>
                    <p v-if="fieldErrors.autoresponder_email_field" class="alert error small" style="margin-top:6px">{{ fieldErrors.autoresponder_email_field[0] }}</p>
                  </div>
                  <div class="form-row">
                    <label class="field-label small">Oggetto (opzionale)</label>
                    <input v-model="form.autoresponder_subject" placeholder="Abbiamo ricevuto la tua richiesta — {form_name}" />
                    <div class="placeholder-chips" style="margin-top:6px">
                      <button
                        v-for="c in placeholderChips"
                        :key="`as-${c.token}`"
                        type="button"
                        class="ph-chip"
                        :title="`Inserisci ${c.token} (${c.label}) nell'oggetto`"
                        @click="insertPlaceholder('autoresponder_subject', c.token)"
                      >
                        <code>{{ c.token }}</code>
                      </button>
                    </div>
                  </div>
                </div>
                <div class="grid-2">
                  <div class="form-row">
                    <label class="field-label small">Nome mittente — From Name (opzionale)</label>
                    <input v-model="form.autoresponder_from_name" maxlength="190" :placeholder="mailStatus.from_name || 'Es. Nome Azienda'" />
                    <p v-if="fieldErrors.autoresponder_from_name" class="alert error small" style="margin-top:6px">{{ fieldErrors.autoresponder_from_name[0] }}</p>
                  </div>
                  <div class="form-row">
                    <label class="field-label small">Email mittente — From Email (opzionale)</label>
                    <input v-model="form.autoresponder_from_email" type="email" maxlength="190" :placeholder="mailStatus.from_address || 'noreply@esempio.it'" />
                    <p v-if="fieldErrors.autoresponder_from_email" class="alert error small" style="margin-top:6px">{{ fieldErrors.autoresponder_from_email[0] }}</p>
                  </div>
                </div>
                <div class="form-row">
                  <label class="field-label small">Reply-To (opzionale)</label>
                  <input v-model="form.autoresponder_reply_to" type="email" maxlength="190" placeholder="info@cliente.it" />
                  <p class="muted small" style="margin:4px 0 0">
                    Indirizzo a cui arriveranno le risposte se l'utente risponde all'email automatica. L'eventuale <em>From Email</em> personalizzato deve essere autorizzato dal server SMTP / DNS (SPF, DKIM).
                  </p>
                  <p v-if="fieldErrors.autoresponder_reply_to" class="alert error small" style="margin-top:6px">{{ fieldErrors.autoresponder_reply_to[0] }}</p>
                </div>
                <div class="form-row" style="margin-bottom:0">
                  <label class="field-label small">Testo del messaggio <span style="color:var(--ed-high)">*</span></label>
                  <textarea ref="autoresponderBodyEl" v-model="form.autoresponder_body" rows="4" placeholder="Ciao {nome},&#10;&#10;abbiamo ricevuto la tua richiesta e ti risponderemo al più presto.&#10;&#10;{riepilogo}"></textarea>
                  <div class="placeholder-bar" style="margin-top:6px">
                    <span class="muted small">Segnaposto disponibili (clicca per inserire nel testo):</span>
                    <div class="placeholder-chips">
                      <button
                        v-for="c in bodyPlaceholderChips"
                        :key="`ab-${c.token}`"
                        type="button"
                        class="ph-chip"
                        :title="`Inserisci ${c.token} (${c.label})`"
                        @click="insertPlaceholder('autoresponder_body', c.token)"
                      >
                        <code>{{ c.token }}</code>
                      </button>
                    </div>
                  </div>
                  <p v-if="fieldErrors.autoresponder_body" class="alert error small" style="margin-top:6px">{{ fieldErrors.autoresponder_body[0] }}</p>
                </div>
              </div>
            </div>

            <div v-if="form.id && canPublish" class="sub-block">
              <label class="field-label small">Test configurazione SMTP</label>
              <div class="smtp-test-row">
                <input v-model="mailTestRecipient" type="email" placeholder="Destinatario test (vuoto = tua email admin)" />
                <button class="btn secondary" type="button" :disabled="mailTesting" @click="sendTestEmail">
                  {{ mailTesting ? 'Invio...' : 'Invia email di test' }}
                </button>
              </div>
              <p class="muted small" style="margin:6px 0 0">
                Usa il mittente <em>From</em> salvato sul form (se impostato), utile per verificare subito che il server SMTP lo accetti.
              </p>
            </div>
          </section>

          <!-- Brevo CRM (solo Admin/Super Admin) -->
          <div v-if="!canViewSecrets" class="alert info small" style="margin-bottom:0">
            La configurazione Brevo CRM (chiave API) è gestita esclusivamente da Admin e Super Admin e viene preservata automaticamente al salvataggio.
          </div>
          <section v-else class="card" style="margin-bottom:0">
            <div class="flex between" style="margin-bottom:10px">
              <h3 style="margin:0">Brevo CRM</h3>
              <span class="badge" :class="form.brevo_enabled && brevoConfigured ? 'active' : 'disabled'">
                {{ form.brevo_enabled && brevoConfigured ? 'Attivo' : 'Spento' }}
              </span>
            </div>
            <label class="checkbox-row small">
              <input type="checkbox" :checked="form.brevo_enabled" :disabled="!form.id" @change="onBrevoToggle($event.target.checked)" />
              Sincronizza le submission su Brevo
            </label>
            <p v-if="!form.id" class="muted small" style="margin:8px 0 0">Salva il form per configurare l'integrazione Brevo.</p>
            <template v-else-if="form.brevo_enabled">
              <p v-if="brevoConfigured" class="muted small" style="margin:8px 0 0">
                Lista #{{ form.brevo_list_id }} · {{ Object.keys(form.brevo_field_mapping || {}).length }} campi mappati
              </p>
              <p v-else class="alert error small" style="margin-top:8px">Configurazione incompleta: completa la connessione a Brevo.</p>
              <button class="btn small secondary" type="button" style="margin-top:10px" @click="brevoModalOpen = true">
                {{ brevoConfigured ? 'Modifica configurazione' : 'Configura Brevo' }}
              </button>
            </template>
            <p v-if="fieldErrors.brevo_api_key" class="alert error small" style="margin-top:8px">{{ fieldErrors.brevo_api_key[0] }}</p>
            <p v-if="fieldErrors.brevo_list_id" class="alert error small" style="margin-top:6px">{{ fieldErrors.brevo_list_id[0] }}</p>
            <p v-if="fieldErrors['brevo_field_mapping.EMAIL']" class="alert error small" style="margin-top:6px">{{ fieldErrors['brevo_field_mapping.EMAIL'][0] }}</p>
          </section>
        </div>

        <!-- TAB 5: ANTI-SPAM (Honeypot + Avvisi email + reCAPTCHA v2) -->
        <div v-show="activeTab === 'antispam'">
          <section class="card">
            <div class="flex between wrap" style="margin-bottom:10px;gap:8px">
              <div>
                <h3 style="margin:0">Honeypot & Avvisi spam</h3>
                <p class="muted small" style="margin:3px 0 0">
                  Il campo trappola invisibile (<code>_ecf_hp</code>) è sempre attivo: scarta i bot in silenzio e registra ogni tentativo nel Registro attività.
                </p>
              </div>
              <span class="badge" :class="form.spam_alert_enabled ? 'active' : 'disabled'">
                {{ form.spam_alert_enabled ? 'Alert email attivo' : 'Solo log' }}
              </span>
            </div>

            <div v-if="form.spam_alert_enabled && mailStatus.loaded && !mailStatus.configured" class="alert error small" style="margin-bottom:12px">
              Posta in uscita non configurata sul server: gli avvisi email non potranno partire finché SMTP non è configurato in <code>app/.env</code>.
            </div>

            <label class="checkbox-row small">
              <input type="checkbox" v-model="form.spam_alert_enabled" :disabled="!canEdit" />
              Invia avviso email quando i tentativi bloccati dall'honeypot superano la soglia
            </label>

            <div v-if="form.spam_alert_enabled" class="nested-box">
              <div class="grid-3">
                <div class="form-row">
                  <label class="field-label small" for="spam-thr">Soglia tentativi</label>
                  <input
                    id="spam-thr"
                    v-model.number="form.spam_alert_threshold"
                    type="number"
                    min="1"
                    max="1000"
                    :disabled="!canEdit"
                  />
                  <p v-if="fieldErrors.spam_alert_threshold" class="alert error small" style="margin-top:6px">{{ fieldErrors.spam_alert_threshold[0] }}</p>
                </div>
                <div class="form-row">
                  <label class="field-label small" for="spam-win">Finestra (minuti)</label>
                  <input
                    id="spam-win"
                    v-model.number="form.spam_alert_window_minutes"
                    type="number"
                    min="1"
                    max="1440"
                    :disabled="!canEdit"
                  />
                  <p v-if="fieldErrors.spam_alert_window_minutes" class="alert error small" style="margin-top:6px">{{ fieldErrors.spam_alert_window_minutes[0] }}</p>
                </div>
                <div class="form-row">
                  <label class="field-label small" for="spam-cd">Cooldown avvisi (minuti)</label>
                  <input
                    id="spam-cd"
                    v-model.number="form.spam_alert_cooldown_minutes"
                    type="number"
                    min="1"
                    max="1440"
                    :disabled="!canEdit"
                  />
                  <p v-if="fieldErrors.spam_alert_cooldown_minutes" class="alert error small" style="margin-top:6px">{{ fieldErrors.spam_alert_cooldown_minutes[0] }}</p>
                </div>
              </div>

              <p class="muted small" style="margin:0 0 12px">
                Regola attiva: invia un avviso email dopo <strong>{{ form.spam_alert_threshold || 5 }}</strong> tentativi bloccati in
                <strong>{{ form.spam_alert_window_minutes || 60 }}</strong> minuti (al massimo 1 email ogni
                <strong>{{ form.spam_alert_cooldown_minutes || 60 }}</strong> minuti).
              </p>

              <div class="form-row" style="margin-bottom:0">
                <label class="field-label small" for="spam-rec">Destinatari avviso (opzionale, un indirizzo per riga)</label>
                <textarea
                  id="spam-rec"
                  v-model="spamAlertRecipientsText"
                  rows="2"
                  :disabled="!canEdit"
                  placeholder="Lascia vuoto per avvisare automaticamente tutti i Super Admin attivi"
                ></textarea>
                <p class="muted small" style="margin:4px 0 0">
                  Se vuoto, l'avviso viene inviato a tutti gli account Super Admin attivi.
                </p>
                <p v-if="fieldErrors.spam_alert_recipients" class="alert error small" style="margin-top:6px">{{ fieldErrors.spam_alert_recipients[0] }}</p>
              </div>
            </div>

            <div v-if="form.id && can('view_audit_logs')" style="margin-top:12px">
              <router-link
                class="btn small secondary"
                :to="{ name: 'audit-logs', query: { form_id: String(form.id), category: 'security' } }"
              >
                Apri log anti-spam di questo form →
              </router-link>
            </div>
          </section>

          <div v-if="!canViewSecrets" class="alert info small" style="margin-bottom:0">
            La configurazione Google reCAPTCHA v2 (chiave segreta) è gestita esclusivamente da Admin e Super Admin e viene preservata automaticamente al salvataggio.
          </div>
          <section v-else class="card" style="margin-bottom:0">
            <div class="flex between" style="margin-bottom:10px">
              <h3 style="margin:0">Google reCAPTCHA v2</h3>
              <span class="badge" :class="form.recaptcha_enabled ? 'active' : 'disabled'">
                {{ form.recaptcha_enabled ? 'Attivo' : 'Spento' }}
              </span>
            </div>
            <label class="checkbox-row small">
              <input type="checkbox" v-model="form.recaptcha_enabled" />
              Attiva Google reCAPTCHA v2 ("Non sono un robot")
            </label>
            <div v-if="form.recaptcha_enabled" class="nested-box">
              <p class="muted small" style="margin:0 0 10px">
                La site key è legata al dominio registrato nella
                <a href="https://www.google.com/recaptcha/admin" target="_blank" rel="noopener noreferrer">console Google</a>
                e deve coincidere con le origini autorizzate nel tab Impostazioni.
              </p>
              <div class="form-row">
                <label class="field-label small">Site key</label>
                <input v-model="form.recaptcha_site_key" placeholder="6Lc..." />
                <p v-if="fieldErrors.recaptcha_site_key" class="alert error small" style="margin-top:6px">{{ fieldErrors.recaptcha_site_key[0] }}</p>
              </div>
              <div class="form-row" style="margin-bottom:0">
                <label class="field-label small">Secret key</label>
                <input v-model="form.recaptcha_secret_key" type="password" placeholder="6Lc..." />
                <p v-if="fieldErrors.recaptcha_secret_key" class="alert error small" style="margin-top:6px">{{ fieldErrors.recaptcha_secret_key[0] }}</p>
              </div>
            </div>
          </section>
        </div>
      </div>

      <!-- Colonna destra sticky: intestazione tab allineata alla colonna sinistra + card anteprima -->
      <aside v-show="showPreview" class="builder-side">
        <div class="builder-pane-head">
          <div class="ed-tabs" role="tablist">
            <button type="button" role="tab" :aria-selected="sideTab === 'preview'" @click="sideTab = 'preview'">
              Anteprima live
            </button>
            <button v-if="form.uuid" type="button" role="tab" :aria-selected="sideTab === 'snippet'" @click="sideTab = 'snippet'">
              Snippet embed
            </button>
          </div>
          <span class="muted small">Shadow DOM reale</span>
        </div>

        <div class="card preview-card">
          <div v-show="sideTab === 'preview'" class="preview-scroll">
            <FormPreview :name="form.name" :description="form.description" :fields="form.fields" :form-style="form.style" />
          </div>

          <div v-if="form.uuid" v-show="sideTab === 'snippet'">
            <SnippetBox :uuid="form.uuid" />
          </div>
        </div>
      </aside>
    </div>

    <BrevoConfigModal
      :open="brevoModalOpen"
      :form-id="form.id"
      :api-key="form.brevo_api_key"
      :list-id="form.brevo_list_id"
      :mapping="form.brevo_field_mapping || {}"
      :fields="form.fields"
      @close="brevoModalOpen = false"
      @save="onBrevoSave"
    />
  </div>
</template>

<style scoped>
.file-settings {
  border-top: 1px solid var(--ed-line-soft);
  margin-top: 14px;
  padding-top: 12px;
}
.builder-topbar {
  position: sticky;
  top: 0;
  z-index: 30;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  flex-wrap: wrap;
  background: var(--ed-surface);
  border: 1px solid var(--ed-line);
  border-radius: var(--ed-r-sm);
  box-shadow: var(--ed-shadow);
  padding: 10px 16px;
  margin-bottom: 16px;
}
.builder-title-group {
  display: flex;
  align-items: center;
  gap: 10px;
  min-width: 0;
  flex-wrap: wrap;
}
.builder-actions {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}
.builder-title {
  font-size: 18px;
  margin: 0;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
  max-width: 420px;
}

.builder-grid {
  display: grid;
  grid-template-columns: minmax(0, 1.2fr) minmax(380px, 1fr);
  gap: 18px;
  align-items: start;
}
.builder-grid.no-preview {
  grid-template-columns: minmax(0, 1fr);
}
.builder-main {
  min-width: 0;
}
.builder-pane-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  min-height: 36px;
  margin-bottom: 12px;
}

.builder-side {
  position: sticky;
  top: 72px;
  min-width: 0;
}
.preview-card {
  margin-bottom: 0;
}
.preview-scroll {
  max-height: calc(100vh - 195px);
  overflow-y: auto;
  padding: 4px 2px;
  border-radius: var(--ed-r-sm);
}

.smtp-test-row {
  display: flex;
  align-items: center;
  gap: 8px;
}
.smtp-test-row input {
  flex: 1;
  min-width: 0;
}
.smtp-test-row .btn {
  height: 35px;
}

.checkbox-row {
  display: flex;
  align-items: center;
  gap: 8px;
  cursor: pointer;
  font-weight: 600;
}
.checkbox-row input { margin: 0; }
.sub-block {
  border-top: 1px solid var(--ed-line);
  margin-top: 14px;
  padding-top: 14px;
}
.nested-box {
  margin-top: 10px;
  padding: 12px 14px;
  background: var(--ed-surface-alt);
  border: 1px solid var(--ed-line-soft);
  border-radius: var(--ed-r-sm);
}
.placeholder-bar {
  display: flex;
  flex-direction: column;
  gap: 5px;
}
.placeholder-chips {
  display: flex;
  flex-wrap: wrap;
  gap: 5px;
}
.ph-chip {
  border: 1px solid var(--ed-line);
  background: var(--ed-surface);
  color: var(--ed-brand);
  border-radius: var(--ed-r-sm);
  padding: 2px 7px;
  font-size: 11.5px;
  line-height: 1.4;
  cursor: pointer;
  transition: border-color .12s, background .12s;
}
.ph-chip:hover {
  border-color: var(--ed-brand);
  background: var(--ed-brand-soft);
}
.ph-chip code {
  background: transparent;
  padding: 0;
  color: inherit;
  font-size: 11.5px;
}
.integrations-row {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 16px;
  align-items: stretch;
}
.integrations-row > .card {
  margin-bottom: 0;
}
.empty-fields {
  text-align: center;
  padding: 28px 16px;
  border: 1px dashed var(--ed-line);
  border-radius: var(--ed-r-sm);
  background: var(--ed-surface-alt);
}

@media (max-width: 1180px) {
  .builder-grid {
    grid-template-columns: 1fr;
  }
  .builder-side {
    position: static;
  }
  .preview-scroll {
    max-height: none;
  }
}
@media (max-width: 780px) {
  .integrations-row {
    grid-template-columns: 1fr;
  }
}
</style>
