<script setup>
import { ref, reactive, computed, watch } from 'vue'
import { api } from '../api/client'
import { useToast } from '../composables/useToast'
import { parseImportContent, autoMapColumns, normalizeSlug } from '../utils/importParser'

const props = defineProps({
  open: { type: Boolean, default: false },
  formId: { type: [String, Number], required: true },
  formName: { type: String, default: '' },
  fields: { type: Array, default: () => [] },
})

const emit = defineEmits(['close', 'imported'])
const toast = useToast()

const step = ref(1) // 1 = carica file/testo, 2 = mappa colonne e importa
const pasteMode = ref(false)
const rawText = ref('')
const filename = ref('')
const parseError = ref('')
const parsed = ref(null) // { format, delimiter, columns, rows }
const mapping = reactive({})
const skipDuplicates = ref(true)
const importing = ref(false)
const dragging = ref(false)
const fileInputEl = ref(null)

function resetState() {
  step.value = 1
  pasteMode.value = false
  rawText.value = ''
  filename.value = ''
  parseError.value = ''
  parsed.value = null
  for (const k of Object.keys(mapping)) delete mapping[k]
  skipDuplicates.value = true
  importing.value = false
  dragging.value = false
}

watch(() => props.open, (isOpen) => {
  if (!isOpen) resetState()
})

function handleParsedText(content, name = '') {
  parseError.value = ''
  try {
    const res = parseImportContent(content, name)
    if (res.rows.length > 5000) {
      parseError.value = `Il file contiene ${res.rows.length} righe: il limite per singola importazione è 5.000 righe. Suddividilo in più file.`
      return
    }
    parsed.value = res
    filename.value = name || `incollato.${res.format}`
    for (const k of Object.keys(mapping)) delete mapping[k]
    Object.assign(mapping, autoMapColumns(res.columns, props.fields))
    step.value = 2
  } catch (e) {
    parseError.value = e.message || 'Impossibile leggere il file selezionato.'
  }
}

function readFile(file) {
  if (!file) return
  const reader = new FileReader()
  reader.onload = () => handleParsedText(String(reader.result || ''), file.name)
  reader.onerror = () => { parseError.value = 'Errore nella lettura del file.' }
  reader.readAsText(file, 'UTF-8')
}

function onFileChange(event) {
  const file = event.target.files?.[0]
  if (file) readFile(file)
  if (event.target) event.target.value = ''
}

function onDrop(event) {
  dragging.value = false
  const file = event.dataTransfer?.files?.[0]
  if (file) readFile(file)
}

function sampleValues(col) {
  if (!parsed.value) return []
  const out = []
  for (const r of parsed.value.rows) {
    const v = r[col]
    const str = Array.isArray(v) ? v.join(', ') : String(v ?? '').trim()
    if (str !== '') {
      out.push(str.length > 44 ? str.slice(0, 44) + '…' : str)
      if (out.length >= 2) break
    }
  }
  return out
}

const mappedPayloadCount = computed(() =>
  Object.values(mapping).filter((v) => v && (v.startsWith('field:') || v.startsWith('extra:'))).length
)

const mappedMetaSummary = computed(() => {
  const metas = []
  for (const [col, target] of Object.entries(mapping)) {
    if (target === 'meta:created_at') metas.push(`Data da "${col}"`)
    else if (target === 'meta:source_url') metas.push(`Origine da "${col}"`)
    else if (target === 'meta:ip') metas.push(`IP da "${col}"`)
  }
  return metas
})

function extraOptionValue(col) {
  const slug = normalizeSlug(col)
  return slug ? `extra:${slug}` : 'ignore'
}

async function runImport() {
  if (!parsed.value || mappedPayloadCount.value === 0) return
  importing.value = true
  try {
    const res = await api.post(`/api/forms/${props.formId}/submissions/import`, {
      rows: parsed.value.rows,
      mapping: { ...mapping },
      skip_duplicates: skipDuplicates.value,
      filename: filename.value || null,
      format: parsed.value.format,
    })
    toast.success(res.message || `Importate ${res.data?.imported ?? 0} submission.`, {
      title: 'Importazione completata',
    })
    emit('imported', res.data)
    emit('close')
  } catch (e) {
    toast.error(e.message || 'Errore durante l\'importazione delle submission.')
  } finally {
    importing.value = false
  }
}
</script>

<template>
  <div v-if="open" class="modal-backdrop" @click.self="!importing && emit('close')">
    <div class="modal card import-modal">
      <div class="flex between" style="margin-bottom:14px;align-items:flex-start">
        <div>
          <h3 style="margin:0">Importa storico submission</h3>
          <p class="muted small" style="margin:3px 0 0">
            Migra dati raccolti da vecchi form (es. Joomla! / phpMyAdmin) dentro
            <strong>{{ formName || `Form #${formId}` }}</strong>.
          </p>
        </div>
        <button class="btn small ghost" type="button" :disabled="importing" aria-label="Chiudi" @click="emit('close')">✕</button>
      </div>

      <!-- STEP 1: Caricamento file o incolla -->
      <div v-if="step === 1">
        <div class="alert info small" style="margin-bottom:14px">
          Formati supportati: <strong>CSV</strong> (separatore <code>,</code>, <code>;</code> o tab, anche export Excel) e
          <strong>JSON</strong> (array di oggetti oppure export JSON diretto da phpMyAdmin).
          L'importazione è <strong>puramente storica</strong>: non invia email né sincronizza Brevo.
        </div>

        <div v-if="parseError" class="alert error small" style="margin-bottom:12px">{{ parseError }}</div>

        <div v-if="!pasteMode">
          <div
            class="dropzone"
            :class="{ 'is-drag': dragging }"
            @dragover.prevent="dragging = true"
            @dragleave.prevent="dragging = false"
            @drop.prevent="onDrop"
            @click="fileInputEl?.click()"
          >
            <input
              ref="fileInputEl"
              type="file"
              accept=".csv,.txt,.json,text/csv,application/json"
              style="display:none"
              @change="onFileChange"
            />
            <strong>Trascina qui il file CSV o JSON</strong>
            <p class="muted small" style="margin:4px 0 12px">oppure clicca per selezionarlo dal computer (max 5.000 righe)</p>
            <button type="button" class="btn small secondary" @click.stop="fileInputEl?.click()">
              Scegli file
            </button>
          </div>

          <div style="margin-top:12px;text-align:center">
            <button type="button" class="btn small ghost" @click="pasteMode = true">
              Oppure incolla direttamente testo CSV / JSON
            </button>
          </div>
        </div>

        <div v-else>
          <div class="form-row">
            <label class="field-label" for="imp-paste">Incolla contenuto CSV o JSON</label>
            <textarea
              id="imp-paste"
              v-model="rawText"
              rows="8"
              placeholder="nome;email;messaggio;data_invio&#10;Mario Rossi;mario@esempio.it;Richiesta informazioni;2024-05-12 10:30:00"
              style="font-family:var(--ed-mono);font-size:12.5px"
            ></textarea>
          </div>
          <div class="flex between">
            <button type="button" class="btn small ghost" @click="pasteMode = false; parseError = ''">
              ← Torna al caricamento file
            </button>
            <button type="button" class="btn" :disabled="!rawText.trim()" @click="handleParsedText(rawText)">
              Analizza dati →
            </button>
          </div>
        </div>
      </div>

      <!-- STEP 2: Mappatura colonne -->
      <div v-else-if="parsed">
        <div class="summary-bar">
          <div>
            <strong>{{ filename }}</strong>
            <span class="muted small">
              · {{ parsed.format.toUpperCase() }}
              <span v-if="parsed.delimiter"> (delimitatore <code>{{ parsed.delimiter === '\t' ? 'TAB' : parsed.delimiter }}</code>)</span>
              · <strong>{{ parsed.rows.length }}</strong> righe · <strong>{{ parsed.columns.length }}</strong> colonne
            </span>
          </div>
          <button type="button" class="btn small ghost" :disabled="importing" @click="step = 1">
            Cambia file
          </button>
        </div>

        <p class="muted small" style="margin:0 0 10px">
          Verifica come mappare ciascuna colonna sui campi del nuovo form. Le colonne extra del vecchio form vengono conservate nel payload per non perdere dati storici.
        </p>

        <div class="table-wrap map-table-wrap">
          <table class="map-table">
            <thead>
              <tr>
                <th style="width:24%">Colonna sorgente</th>
                <th style="width:34%">Esempio valori</th>
                <th style="width:42%">Destinazione in ECF</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="col in parsed.columns" :key="col" :class="{ 'is-ignored': mapping[col] === 'ignore' }">
                <td><code>{{ col }}</code></td>
                <td class="small muted">
                  <div v-for="(val, idx) in sampleValues(col)" :key="idx" class="sample-line">{{ val }}</div>
                  <span v-if="!sampleValues(col).length" class="muted">(vuoto)</span>
                </td>
                <td>
                  <select v-model="mapping[col]" :disabled="importing">
                    <option value="ignore">— Ignora colonna —</option>
                    <optgroup v-if="fields.length" label="Campi del form ECF">
                      <option v-for="f in fields" :key="f.key" :value="`field:${f.key}`">
                        {{ f.label || f.key }} ({{ f.key }})
                      </option>
                    </optgroup>
                    <optgroup label="Metadati submission">
                      <option value="meta:created_at">Data / ora originale (created_at)</option>
                      <option value="meta:source_url">Pagina origine (source_url)</option>
                      <option value="meta:ip">Indirizzo IP</option>
                      <option value="meta:user_agent">User Agent</option>
                    </optgroup>
                    <optgroup label="Storico extra">
                      <option :value="extraOptionValue(col)">
                        Salva nel payload come "{{ normalizeSlug(col) || col }}"
                      </option>
                    </optgroup>
                  </select>
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <div class="import-options">
          <label class="checkbox-row small">
            <input type="checkbox" v-model="skipDuplicates" :disabled="importing" />
            Salta righe duplicate già presenti in questo form
          </label>
          <div v-if="mappedMetaSummary.length" class="muted small" style="margin-top:4px">
            Metadati rilevati: {{ mappedMetaSummary.join(' · ') }}
          </div>
          <div class="muted small" style="margin-top:4px">
            Nessuna email (notifica/autoresponder) e nessuna sincronizzazione Brevo verranno inviate.
          </div>
        </div>

        <div v-if="mappedPayloadCount === 0" class="alert error small" style="margin-top:10px">
          Seleziona almeno una colonna da mappare su un campo del form o come campo extra del payload.
        </div>

        <div class="flex between" style="margin-top:14px">
          <button type="button" class="btn secondary" :disabled="importing" @click="step = 1">
            ← Indietro
          </button>
          <button
            type="button"
            class="btn"
            :disabled="importing || mappedPayloadCount === 0"
            @click="runImport"
          >
            {{ importing ? 'Importazione in corso...' : `Importa ${parsed.rows.length} righe` }}
          </button>
        </div>
      </div>
    </div>
  </div>
</template>

<style scoped>
.modal-backdrop {
  position: fixed;
  inset: 0;
  background: rgba(10, 16, 22, .55);
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 20px;
  z-index: 90;
}
.import-modal {
  width: 100%;
  max-width: 780px;
  max-height: 88vh;
  overflow: auto;
  margin: 0;
  box-shadow: var(--ed-shadow-pop);
}
.dropzone {
  border: 2px dashed var(--ed-line);
  border-radius: var(--ed-r-md);
  background: var(--ed-surface-alt);
  padding: 32px 20px;
  text-align: center;
  cursor: pointer;
  transition: border-color .15s, background .15s;
}
.dropzone:hover,
.dropzone.is-drag {
  border-color: var(--ed-brand);
  background: var(--ed-brand-soft);
}
.summary-bar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 8px;
  padding: 9px 12px;
  margin-bottom: 12px;
  border-radius: var(--ed-r-sm);
  background: var(--ed-surface-alt);
  border: 1px solid var(--ed-line);
}
.map-table-wrap {
  max-height: 340px;
  overflow: auto;
  border: 1px solid var(--ed-line);
  border-radius: var(--ed-r-sm);
}
.map-table td {
  vertical-align: top;
}
.map-table tr.is-ignored td {
  opacity: .55;
}
.sample-line {
  line-height: 1.35;
  word-break: break-word;
}
.import-options {
  margin-top: 12px;
  padding: 10px 12px;
  border-radius: var(--ed-r-sm);
  background: var(--ed-surface-alt);
  border: 1px solid var(--ed-line-soft);
}
.checkbox-row {
  display: flex;
  align-items: center;
  gap: 8px;
  font-weight: 600;
  cursor: pointer;
}
.checkbox-row input { margin: 0; }
</style>
