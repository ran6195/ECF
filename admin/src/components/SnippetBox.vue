<script setup>
import { ref, computed } from 'vue'
import { api } from '../api/client'
import { useToast } from '../composables/useToast'

const props = defineProps({
  uuid: { type: String, required: true },
})

const toast = useToast()
const copied = ref(false)

const baseUrl = computed(() => {
  if (api.base && /^https?:\/\//i.test(api.base)) return api.base
  return window.location.origin
})

const snippet = computed(() =>
  `<div data-ecf-form="${props.uuid}"></div>\n` +
  `<script src="${baseUrl.value}/embed.js" data-api="${baseUrl.value}" async><\/script>`
)

async function copy() {
  try {
    await navigator.clipboard.writeText(snippet.value)
    copied.value = true
    toast.success('Snippet copiato negli appunti.')
    setTimeout(() => (copied.value = false), 1800)
  } catch {
    copied.value = false
    toast.error('Impossibile copiare negli appunti.')
  }
}
</script>

<template>
  <div>
    <div class="flex between" style="margin-bottom:8px">
      <span class="field-label" style="margin:0">Snippet da incollare sul sito</span>
      <button class="btn small secondary" type="button" @click="copy">{{ copied ? 'Copiato!' : 'Copia' }}</button>
    </div>
    <code class="snippet">{{ snippet }}</code>
  </div>
</template>
