<script setup>
import { ref, computed, watch, onBeforeUnmount } from 'vue'
import { api } from '../api/client'
import { getCachedThumb, setCachedThumb } from '../composables/useFileThumbCache'
import { useToast } from '../composables/useToast'

/**
 * File allegati a una submission: miniature delle immagini, download del
 * singolo file e zip. I file sono privati (servono il JWT): non basta un
 * <a href>, quindi si scaricano come blob e si apre un object URL.
 */
const props = defineProps({
  formId: { type: [Number, String], required: true },
  submissionId: { type: [Number, String], required: true },
  files: { type: Array, default: () => [] },
  // Etichette dei campi (key → label) per raggruppare i file.
  labels: { type: Object, default: () => ({}) },
})

const toast = useToast()
const thumbs = ref({})
const busy = ref(false)
let loadSeq = 0

function basePath() {
  return `/api/forms/${props.formId}/submissions/${props.submissionId}/files`
}

function cacheKey(fileId) {
  return `${props.formId}:${props.submissionId}:${fileId}`
}

async function fetchBlob(path) {
  const res = await api.get(path, { raw: true })
  return res.blob()
}

async function loadThumbs() {
  const seq = ++loadSeq
  const next = {}
  const missing = []

  for (const f of props.files) {
    if (!f.is_image) continue
    const cached = getCachedThumb(cacheKey(f.id))
    if (cached) {
      next[f.id] = cached
    } else {
      missing.push(f)
    }
  }
  thumbs.value = next

  for (const f of missing) {
    if (seq !== loadSeq) return
    try {
      const url = URL.createObjectURL(await fetchBlob(`${basePath()}/${f.id}?inline=1`))
      setCachedThumb(cacheKey(f.id), url)
      if (seq !== loadSeq) return
      thumbs.value = { ...thumbs.value, [f.id]: url }
    } catch {
      // Miniatura non disponibile: resta il nome con il pulsante di download.
    }
  }
}

function saveBlob(blob, name) {
  const url = URL.createObjectURL(blob)
  const a = document.createElement('a')
  a.href = url
  a.download = name
  document.body.appendChild(a)
  a.click()
  a.remove()
  setTimeout(() => URL.revokeObjectURL(url), 1000)
}

async function download(f) {
  try {
    saveBlob(await fetchBlob(`${basePath()}/${f.id}`), f.name)
  } catch (e) {
    toast.error(e.message || 'Download non riuscito.')
  }
}

async function downloadZip() {
  busy.value = true
  try {
    saveBlob(await fetchBlob(`${basePath()}/zip`), `submission-${props.submissionId}-file.zip`)
  } catch (e) {
    toast.error(e.message || 'Download non riuscito.')
  } finally {
    busy.value = false
  }
}

function humanSize(bytes) {
  return bytes >= 1048576 ? `${(bytes / 1048576).toFixed(1).replace('.', ',')} MB` : `${Math.max(1, Math.round(bytes / 1024))} KB`
}

function groups() {
  const out = {}
  for (const f of props.files) {
    ;(out[f.field_key] ||= []).push(f)
  }
  return out
}

// --- Anteprima in modale: riusa il blob già caricato per la miniatura
// (l'immagine salvata, max 1920 px), quindi nessun nuovo download. ---
const previewIndex = ref(-1)
const images = computed(() => props.files.filter((f) => f.is_image && thumbs.value[f.id]))
const previewFile = computed(() => images.value[previewIndex.value] || null)

function open(f) {
  const i = images.value.findIndex((x) => x.id === f.id)
  if (i === -1) return download(f) // documenti o miniatura non disponibile
  previewIndex.value = i
  window.addEventListener('keydown', onKey)
}
function close() {
  previewIndex.value = -1
  window.removeEventListener('keydown', onKey)
}
function step(delta) {
  const n = images.value.length
  if (n) previewIndex.value = (previewIndex.value + delta + n) % n
}
function onKey(e) {
  if (e.key === 'Escape') { e.stopPropagation(); close() }
  else if (e.key === 'ArrowRight') step(1)
  else if (e.key === 'ArrowLeft') step(-1)
}

watch(() => [props.submissionId, props.files], () => { close(); loadThumbs() }, { immediate: true })
onBeforeUnmount(() => { loadSeq++; close() })
</script>

<template>
  <div class="sub-files">
    <div class="flex between" style="margin-bottom:8px">
      <strong>File allegati ({{ files.length }})</strong>
      <button class="btn small secondary" type="button" :disabled="busy" @click="downloadZip">
        {{ busy ? 'Preparazione…' : 'Scarica tutti (zip)' }}
      </button>
    </div>
    <div v-for="(list, key) in groups()" :key="key" class="sub-files-group">
      <div class="muted small" style="margin-bottom:6px">{{ labels[key] || key }}</div>
      <div class="sub-files-grid">
        <button v-for="f in list" :key="f.id" type="button" class="sub-file" :title="thumbs[f.id] ? `Anteprima di ${f.name}` : `Scarica ${f.name}`" @click="open(f)">
          <img v-if="thumbs[f.id]" :src="thumbs[f.id]" :alt="f.name" />
          <span v-else class="sub-file-icon">📄</span>
          <span class="sub-file-name">{{ f.name }}</span>
          <span class="muted small">{{ humanSize(f.size) }}</span>
        </button>
      </div>
    </div>

    <!-- Teleport su body: il dettaglio submission è già una modale e la taglierebbe. -->
    <Teleport to="body">
      <div v-if="previewFile" class="sub-preview" role="dialog" aria-modal="true" :aria-label="`Anteprima ${previewFile.name}`" @click.self="close">
        <div class="sub-preview-bar">
          <span class="sub-preview-title">{{ previewFile.name }} · {{ labels[previewFile.field_key] || previewFile.field_key }} · {{ previewIndex + 1 }}/{{ images.length }}</span>
          <button class="btn small secondary" type="button" @click="download(previewFile)">Scarica</button>
          <button class="sub-preview-btn" type="button" aria-label="Chiudi" @click="close">×</button>
        </div>
        <button v-if="images.length > 1" class="sub-preview-btn sub-preview-nav prev" type="button" aria-label="Foto precedente" @click="step(-1)">‹</button>
        <img :src="thumbs[previewFile.id]" :alt="previewFile.name" @click.self="close" />
        <button v-if="images.length > 1" class="sub-preview-btn sub-preview-nav next" type="button" aria-label="Foto successiva" @click="step(1)">›</button>
      </div>
    </Teleport>
  </div>
</template>

<style scoped>
.sub-files {
  border-top: 1px solid var(--ed-line-soft);
  margin-top: 12px;
  padding-top: 12px;
}
.sub-files-group + .sub-files-group {
  margin-top: 10px;
}
.sub-files-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(120px, 1fr));
  gap: 8px;
}
.sub-file {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 4px;
  padding: 6px;
  border: 1px solid var(--ed-line);
  border-radius: var(--ed-r-sm);
  background: var(--ed-surface);
  cursor: pointer;
  text-align: center;
  font: inherit;
  color: inherit;
}
.sub-file:hover {
  border-color: var(--ed-faint);
}
.sub-file img {
  width: 100%;
  height: 84px;
  object-fit: cover;
  border-radius: 4px;
}
.sub-file-icon {
  font-size: 34px;
  line-height: 84px;
  height: 84px;
}
.sub-file-name {
  font-size: 12px;
  max-width: 100%;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.sub-preview {
  position: fixed;
  inset: 0;
  z-index: 2000;
  background: rgba(15, 23, 42, 0.88);
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 56px 64px 24px;
}
.sub-preview img {
  max-width: 100%;
  max-height: 100%;
  object-fit: contain;
  border-radius: 4px;
  box-shadow: 0 10px 40px rgba(0, 0, 0, 0.5);
}
.sub-preview-bar {
  position: absolute;
  top: 0;
  left: 0;
  right: 0;
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 10px 16px;
  color: #fff;
}
.sub-preview-title {
  flex: 1;
  font-size: 14px;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.sub-preview-btn {
  border: 0;
  background: rgba(255, 255, 255, 0.12);
  color: #fff;
  width: 36px;
  height: 36px;
  border-radius: 50%;
  font-size: 22px;
  line-height: 1;
  cursor: pointer;
}
.sub-preview-btn:hover {
  background: rgba(255, 255, 255, 0.25);
}
.sub-preview-nav {
  position: absolute;
  top: 50%;
  transform: translateY(-50%);
  width: 44px;
  height: 44px;
  font-size: 30px;
}
.sub-preview-nav.prev { left: 12px; }
.sub-preview-nav.next { right: 12px; }
</style>
