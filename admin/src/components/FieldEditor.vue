<script setup>
import { computed, watch } from 'vue'
import { ICON_SUPPORTED_TYPES } from '../fieldIcons'
import IconPicker from './IconPicker.vue'

// Il field è un oggetto reattivo del parent: lo mutiamo direttamente.
const props = defineProps({
  field: { type: Object, required: true },
  index: { type: Number, required: true },
  expanded: { type: Boolean, default: true },
  // Altri campi data del form ({ key, label }), per le date collegate.
  dateFields: { type: Array, default: () => [] },
})
const emit = defineEmits(['remove', 'toggle'])

const TYPES = [
  { value: 'text', label: 'Testo' },
  { value: 'email', label: 'Email' },
  { value: 'tel', label: 'Telefono' },
  { value: 'textarea', label: 'Testo lungo' },
  { value: 'number', label: 'Numero' },
  { value: 'select', label: 'Menu a tendina' },
  { value: 'radio', label: 'Scelta singola (radio)' },
  { value: 'checkbox', label: 'Caselle (checkbox)' },
  { value: 'date', label: 'Data' },
  { value: 'hidden', label: 'Nascosto' },
  { value: 'privacy_consent', label: 'Consenso privacy (obbligatorio)' },
  { value: 'time_slot', label: 'Fascia oraria' },
  { value: 'file', label: 'Caricamento file' },
  { value: 'section', label: 'Sezione (titolo e testo)' },
]

// Formati ammessi per il tipo "file": devono combaciare con FileTypes::TYPES lato server.
const FILE_FORMATS = [
  { value: 'jpg', label: 'JPG' },
  { value: 'png', label: 'PNG' },
  { value: 'gif', label: 'GIF' },
  { value: 'webp', label: 'WEBP' },
  { value: 'pdf', label: 'PDF' },
  { value: 'doc', label: 'Word (.doc)' },
  { value: 'docx', label: 'Word (.docx)' },
  { value: 'xls', label: 'Excel (.xls)' },
  { value: 'xlsx', label: 'Excel (.xlsx)' },
]
const FILE_DEFAULT_ACCEPT = ['jpg', 'png', 'gif', 'webp', 'pdf']
const FILE_MAX_FILES = 10

const TIME_SLOT_STEPS = [15, 30]
const TIME_SLOT_DEFAULTS = { start_time: '08:00', end_time: '17:00', step: 30 }

const typeLabel = computed(() => TYPES.find((t) => t.value === props.field.type)?.label || props.field.type)
const hasOptions = computed(() => ['select', 'radio', 'checkbox'].includes(props.field.type))
const hasValidation = computed(() => ['text', 'email', 'textarea', 'number'].includes(props.field.type))
const isNumber = computed(() => props.field.type === 'number')
const isPrivacyConsent = computed(() => props.field.type === 'privacy_consent')
const isTimeSlot = computed(() => props.field.type === 'time_slot')
const isDate = computed(() => props.field.type === 'date')
const linkableDates = computed(() => props.dateFields.filter((f) => f.key !== props.field.key))
function setLinkedDate(rule, value) {
  ensureValidation()
  if (value) props.field.validation[rule] = value
  else delete props.field.validation[rule]
}
const hasPlaceholderOption = computed(() => ['select', 'time_slot'].includes(props.field.type))
const hasIconOption = computed(() => ICON_SUPPORTED_TYPES.includes(props.field.type))
const isFile = computed(() => props.field.type === 'file')
const isSection = computed(() => props.field.type === 'section')
const hasPlaceholder = computed(() => !['file', 'section'].includes(props.field.type))
// Testo di aiuto sotto il controllo: non per sezioni (hanno già il testo) né campi nascosti.
const isHidden = computed(() => props.field.type === 'hidden')
const AUTO_SOURCES = [
  { value: 'page_url', label: 'URL della pagina' },
  { value: 'page_title', label: 'Titolo della pagina' },
  { value: 'referrer', label: 'Pagina di provenienza (referrer)' },
  { value: 'utm_source', label: 'utm_source' },
  { value: 'utm_medium', label: 'utm_medium' },
  { value: 'utm_campaign', label: 'utm_campaign' },
  { value: 'utm_term', label: 'utm_term' },
  { value: 'utm_content', label: 'utm_content' },
  { value: 'gclid', label: 'gclid (Google Ads)' },
  { value: 'fbclid', label: 'fbclid (Meta)' },
]
function setAuto(value) {
  ensureValidation()
  if (value) props.field.validation.auto = value
  else delete props.field.validation.auto
}
const hasHelp = computed(() => !['section', 'hidden'].includes(props.field.type))
const fileAccept = computed(() => {
  const a = props.field.validation?.accept
  return Array.isArray(a) && a.length ? a : FILE_DEFAULT_ACCEPT
})

function toggleFileFormat(value, checked) {
  ensureValidation()
  const next = new Set(fileAccept.value)
  if (checked) next.add(value)
  else next.delete(value)
  // Almeno un formato: senza, il server tornerebbe ai default e l'admin
  // vedrebbe un comportamento diverso da quello configurato.
  if (next.size === 0) return
  props.field.validation.accept = FILE_FORMATS.map((f) => f.value).filter((v) => next.has(v))
}

function setIcon(name) {
  ensureValidation()
  if (name) props.field.validation.icon = name
  else delete props.field.validation.icon
}

// La checkbox privacy è sempre obbligatoria: forza il flag in UI (l'autorità
// resta comunque il backend, che lo forza a prescindere da cosa arriva dal client).
// La fascia oraria parte precompilata (08:00-17:00, step 30') così l'anteprima
// mostra subito delle opzioni sensate.
watch(() => props.field.type, (type) => {
  if (type === 'privacy_consent') props.field.required = true
  if (type === 'time_slot') {
    ensureValidation()
    for (const k in TIME_SLOT_DEFAULTS) {
      if (!props.field.validation[k]) props.field.validation[k] = TIME_SLOT_DEFAULTS[k]
    }
  }
})

function ensureOptions() {
  if (!Array.isArray(props.field.options)) props.field.options = []
}
function addOption() {
  ensureOptions()
  props.field.options.push({ value: '', label: '' })
}
function removeOption(i) {
  props.field.options.splice(i, 1)
}
function ensureValidation() {
  if (!props.field.validation || typeof props.field.validation !== 'object') props.field.validation = {}
}

// Genera una key automatica dalla label se la key è vuota.
function autoKey() {
  if (!props.field.key && props.field.label) {
    props.field.key = props.field.label
      .toLowerCase()
      .normalize('NFD').replace(/[\u0300-\u036f]/g, '')
      .replace(/[^a-z0-9_]+/g, '_')
      .replace(/^_+|_+$/g, '')
  }
}
</script>

<template>
  <div class="field-editor" :class="{ collapsed: !expanded }">
    <div class="field-header" @click="emit('toggle')">
      <div class="flex" style="min-width:0; gap:8px">
        <span class="drag-handle" title="Trascina per riordinare" @click.stop>⠿</span>
        <span class="field-idx">#{{ index + 1 }}</span>
        <strong class="field-summary-label">{{ field.label || (isSection ? 'Sezione senza titolo' : 'Campo senza titolo') }}</strong>
        <code v-if="field.key" class="field-summary-key">{{ field.key }}</code>
        <span class="badge info">{{ typeLabel }}</span>
        <span v-if="!isSection && !isHidden && (field.required || isPrivacyConsent)" class="badge active">Obbligatorio</span>
      </div>
      <div class="flex" style="gap:6px" @click.stop>
        <button class="btn small ghost" type="button" @click="emit('toggle')">
          {{ expanded ? 'Comprimi ▴' : 'Modifica ▾' }}
        </button>
        <button class="btn small danger" type="button" @click="emit('remove')">Elimina</button>
      </div>
    </div>

    <div v-show="expanded" class="field-body">
      <div class="grid-2">
        <div class="form-row">
          <label class="field-label">{{ isSection ? 'Titolo della sezione' : 'Label' }}</label>
          <input v-model="field.label" @blur="autoKey" placeholder="Es. Nome completo" />
        </div>
        <div class="form-row">
          <label class="field-label">Key (chiave macchina)</label>
          <input v-model="field.key" placeholder="es. nome_completo" />
        </div>
      </div>

      <div :class="hasIconOption && hasPlaceholder ? 'grid-3' : 'grid-2'">
        <div class="form-row">
          <label class="field-label">Tipo</label>
          <select v-model="field.type">
            <option v-for="t in TYPES" :key="t.value" :value="t.value">{{ t.label }}</option>
          </select>
        </div>
        <div v-if="hasPlaceholder" class="form-row">
          <label class="field-label">{{ isHidden ? 'Valore predefinito' : 'Placeholder' }}</label>
          <input v-model="field.placeholder" :placeholder="isHidden ? 'Valore fisso o di ripiego' : 'Testo segnaposto'" />
        </div>
        <div v-if="hasIconOption" class="form-row">
          <label class="field-label">Icona (opzionale)</label>
          <IconPicker :model-value="field.validation?.icon || ''" @update:model-value="setIcon" />
        </div>
      </div>

      <div v-if="!isSection && !isHidden" class="form-row">
        <label v-if="!isPrivacyConsent" class="flex" style="font-weight:600;font-size:13px;cursor:pointer">
          <input type="checkbox" v-model="field.required" /> Campo obbligatorio
        </label>
        <span v-else class="muted small">Consenso privacy: sempre obbligatorio lato server.</span>
      </div>

      <div v-if="hasHelp" class="form-row">
        <label class="field-label">Testo di aiuto (facoltativo)</label>
        <input v-model="field.help" maxlength="500" placeholder="Es. Indica il piano e se c'è l'ascensore." />
        <span class="muted small">Mostrato sotto il campo, in testo semplice (max 500 caratteri).</span>
      </div>

      <!-- Link alla pagina privacy -->
      <div v-if="isPrivacyConsent" class="sub-section">
        <span class="field-label">Link informativa privacy</span>
        <div class="grid-2">
          <div>
            <label class="field-label small">URL o percorso pagina privacy</label>
            <input type="text" :value="field.validation?.link_url" @input="ensureValidation(); field.validation.link_url = $event.target.value" placeholder="https://esempio.it/privacy oppure /privacy.html" />
          </div>
          <div>
            <label class="field-label small">Testo del link</label>
            <input :value="field.validation?.link_text" @input="ensureValidation(); field.validation.link_text = $event.target.value" placeholder="informativa sulla privacy" />
          </div>
        </div>
      </div>

      <!-- Prima opzione (placeholder) del <select>: comune a menu a tendina e fascia oraria -->
      <div v-if="hasPlaceholderOption" class="sub-section">
        <label class="field-label small">Testo prima opzione</label>
        <input :value="field.validation?.placeholder_label" @input="ensureValidation(); field.validation.placeholder_label = $event.target.value" placeholder="— Seleziona —" />
      </div>

      <!-- Fascia oraria: ora inizio/fine + step -->
      <div v-if="isTimeSlot" class="sub-section">
        <span class="field-label">Fascia oraria</span>
        <div class="grid-3">
          <div>
            <label class="field-label small">Ora inizio</label>
            <input type="time" :value="field.validation?.start_time" @input="ensureValidation(); field.validation.start_time = $event.target.value" />
          </div>
          <div>
            <label class="field-label small">Ora fine</label>
            <input type="time" :value="field.validation?.end_time" @input="ensureValidation(); field.validation.end_time = $event.target.value" />
          </div>
          <div>
            <label class="field-label small">Intervallo</label>
            <select :value="field.validation?.step" @change="ensureValidation(); field.validation.step = Number($event.target.value)">
              <option v-for="s in TIME_SLOT_STEPS" :key="s" :value="s">{{ s }} minuti</option>
            </select>
          </div>
        </div>
      </div>

      <!-- Vincoli per il tipo data -->
      <div v-if="isDate" class="sub-section">
        <span class="field-label">Vincoli data</span>
        <div class="flex wrap" style="gap:16px;margin-top:6px">
          <label class="flex" style="font-weight:500;font-size:13.5px;cursor:pointer">
            <input type="checkbox" :checked="!!field.validation?.exclude_past" @change="ensureValidation(); field.validation.exclude_past = $event.target.checked" />
            Escludi date passate
          </label>
          <label class="flex" style="font-weight:500;font-size:13.5px;cursor:pointer">
            <input type="checkbox" :checked="!!field.validation?.exclude_weekends" @change="ensureValidation(); field.validation.exclude_weekends = $event.target.checked" />
            Escludi sabato e domenica
          </label>
        </div>
        <div v-if="linkableDates.length" class="grid-2" style="margin-top:10px">
          <div>
            <label class="field-label small">Non prima di</label>
            <select :value="field.validation?.min_field || ''" @change="setLinkedDate('min_field', $event.target.value)">
              <option value="">— nessun vincolo —</option>
              <option v-for="d in linkableDates" :key="d.key" :value="d.key">{{ d.label || d.key }}</option>
            </select>
          </div>
          <div>
            <label class="field-label small">Non dopo di</label>
            <select :value="field.validation?.max_field || ''" @change="setLinkedDate('max_field', $event.target.value)">
              <option value="">— nessun vincolo —</option>
              <option v-for="d in linkableDates" :key="d.key" :value="d.key">{{ d.label || d.key }}</option>
            </select>
          </div>
        </div>
        <p v-if="field.validation?.min_field || field.validation?.max_field" class="muted small" style="margin:6px 0 0">
          Il confronto è verificato dal server; se cambi la key del campo collegato, ricollega qui.
        </p>
        <p v-if="field.validation?.exclude_weekends" class="muted small" style="margin:6px 0 0">
          Il blocco weekend agisce lato script embed: verificalo su una pagina reale o su <code>test-embed</code>.
        </p>
      </div>

      <!-- Hidden: compilazione automatica dalla pagina ospite -->
      <div v-if="isHidden" class="sub-section">
        <label class="field-label">Compila automaticamente con</label>
        <select :value="field.validation?.auto || ''" @change="setAuto($event.target.value)">
          <option value="">— nessuno (solo valore predefinito) —</option>
          <option v-for="s in AUTO_SOURCES" :key="s.value" :value="s.value">{{ s.label }}</option>
        </select>
        <p class="muted small" style="margin:6px 0 0">
          Il valore è letto dalla pagina in cui è incorporato il form; se manca (es. nessun parametro UTM) resta il valore predefinito.
        </p>
      </div>

      <!-- Sezione: testo descrittivo in mini-markdown -->
      <div v-if="isSection" class="sub-section">
        <label class="field-label">Testo della sezione (facoltativo)</label>
        <textarea v-model="field.content" rows="4" maxlength="5000" placeholder="Es. Indica l'indirizzo di **partenza** e allega le foto degli ambienti."></textarea>
        <p class="muted small" style="margin:6px 0 0">
          <code>**grassetto**</code> · <code>*corsivo*</code> · <code>[testo](https://…)</code> · righe che iniziano con <code>- </code> = elenco · riga vuota = nuovo paragrafo.
          La sezione raggruppa tutti i campi che la seguono fino alla sezione successiva e non compare nelle submission né nelle email.
        </p>
      </div>

      <!-- Caricamento file: numero massimo e formati -->
      <div v-if="isFile" class="sub-section">
        <span class="field-label">Caricamento file</span>
        <div class="grid-2">
          <div>
            <label class="field-label small">Numero massimo di file</label>
            <select :value="field.validation?.max_files || 1" @change="ensureValidation(); field.validation.max_files = Number($event.target.value)">
              <option v-for="n in FILE_MAX_FILES" :key="n" :value="n">{{ n }}</option>
            </select>
          </div>
        </div>
        <label class="field-label small" style="margin-top:8px">Formati ammessi</label>
        <div class="flex wrap" style="gap:14px">
          <label v-for="f in FILE_FORMATS" :key="f.value" class="flex" style="font-weight:500;font-size:13.5px;cursor:pointer">
            <input type="checkbox" :checked="fileAccept.includes(f.value)" @change="toggleFileFormat(f.value, $event.target.checked)" />
            {{ f.label }}
          </label>
        </div>
        <p class="muted small" style="margin:6px 0 0">
          Max 5 MB per file e 20 MB per invio. Il formato è verificato sul contenuto reale; le immagini sono ridotte a 1920 px e ripulite dai metadati (posizione GPS inclusa).
        </p>
      </div>

      <!-- Opzioni per select/radio/checkbox -->
      <div v-if="hasOptions" class="sub-section">
        <div class="flex between" style="margin-bottom:8px">
          <span class="field-label" style="margin:0">Opzioni</span>
          <button class="btn small secondary" type="button" @click="addOption">+ Opzione</button>
        </div>
        <p v-if="!field.options || !field.options.length" class="muted small" style="margin:0">Nessuna opzione. (Per checkbox singolo lascia vuoto.)</p>
        <div v-for="(opt, i) in field.options" :key="i" class="flex" style="margin-bottom:6px">
          <input v-model="opt.label" placeholder="Etichetta" />
          <input v-model="opt.value" placeholder="Valore" />
          <button class="btn small ghost" type="button" @click="removeOption(i)">✕</button>
        </div>
      </div>

      <!-- Validazione -->
      <div v-if="hasValidation" class="sub-section">
        <span class="field-label">Validazione</span>
        <div class="grid-3">
          <template v-if="isNumber">
            <div>
              <label class="field-label small">Min</label>
              <input type="number" :value="field.validation?.min" @input="ensureValidation(); field.validation.min = $event.target.value" />
            </div>
            <div>
              <label class="field-label small">Max</label>
              <input type="number" :value="field.validation?.max" @input="ensureValidation(); field.validation.max = $event.target.value" />
            </div>
          </template>
          <template v-else>
            <div>
              <label class="field-label small">Lunghezza min</label>
              <input type="number" :value="field.validation?.minLength" @input="ensureValidation(); field.validation.minLength = $event.target.value" />
            </div>
            <div>
              <label class="field-label small">Lunghezza max</label>
              <input type="number" :value="field.validation?.maxLength" @input="ensureValidation(); field.validation.maxLength = $event.target.value" />
            </div>
          </template>
          <div>
            <label class="field-label small">Regex (opzionale)</label>
            <input :value="field.validation?.regex" @input="ensureValidation(); field.validation.regex = $event.target.value" placeholder="es. ^[0-9]{5}$" />
          </div>
        </div>
      </div>
    </div>
  </div>
</template>

<style scoped>
.field-editor {
  background: var(--ed-surface-alt);
  border: 1px solid var(--ed-line);
  border-radius: var(--ed-r-sm);
  margin-bottom: 10px;
  transition: border-color .12s;
}
.field-editor:hover {
  border-color: var(--ed-faint);
}
.field-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  padding: 9px 12px;
  cursor: pointer;
  user-select: none;
}
.field-body {
  padding: 12px 14px 14px;
  border-top: 1px solid var(--ed-line-soft);
  background: var(--ed-surface);
  border-radius: 0 0 var(--ed-r-sm) var(--ed-r-sm);
}
.drag-handle {
  cursor: grab;
  color: var(--ed-muted);
  font-size: 16px;
  line-height: 1;
  padding: 2px 4px;
}
.field-idx {
  font-family: var(--ed-mono);
  font-size: 12px;
  font-weight: 700;
  color: var(--ed-muted);
}
.field-summary-label {
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
  max-width: 210px;
}
.field-summary-key {
  font-size: 11.5px;
}
.sub-section {
  border-top: 1px solid var(--ed-line-soft);
  margin-top: 10px;
  padding-top: 10px;
}
</style>
