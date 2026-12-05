<script setup>
import { ref } from 'vue'
import { FIELD_ICONS } from '../fieldIcons'

// Selettore a griglia per l'icona di un campo: a differenza dei font Google
// (ricerca testuale su ~100 nomi) qui le opzioni sono poche e visive, quindi
// si mostrano tutte insieme invece di cercarle.
const props = defineProps({
  modelValue: { type: String, default: '' },
})
const emit = defineEmits(['update:modelValue'])

const names = Object.keys(FIELD_ICONS)
const open = ref(false)

function select(name) {
  open.value = false
  emit('update:modelValue', name)
}

function onBlur() {
  setTimeout(() => { open.value = false }, 150)
}
</script>

<template>
  <div class="icon-picker">
    <button type="button" class="icon-picker-trigger" @click="open = !open" @blur="onBlur">
      <svg v-if="modelValue && FIELD_ICONS[modelValue]" class="icon-preview" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" v-html="FIELD_ICONS[modelValue].svg"></svg>
      <span>{{ modelValue && FIELD_ICONS[modelValue] ? FIELD_ICONS[modelValue].label : 'Nessuna icona' }}</span>
      <span class="muted small" style="margin-left:auto">▾</span>
    </button>
    <div v-if="open" class="icon-picker-grid">
      <button type="button" class="icon-picker-item" :class="{ active: !modelValue }" @mousedown.prevent="select('')" title="Nessuna icona">
        <span class="icon-none">✕</span>
      </button>
      <button
        v-for="name in names"
        :key="name"
        type="button"
        class="icon-picker-item"
        :class="{ active: name === modelValue }"
        :title="FIELD_ICONS[name].label"
        @mousedown.prevent="select(name)"
      >
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" v-html="FIELD_ICONS[name].svg"></svg>
      </button>
    </div>
  </div>
</template>

<style scoped>
.icon-picker { position: relative; }
.icon-picker-trigger {
  display: flex; align-items: center; gap: 8px; width: 100%; min-height: 35px;
  padding: 6px 11px; border: 1px solid var(--ed-faint); border-radius: var(--ed-r-md);
  background: var(--ed-surface); cursor: pointer; font-size: 13.5px; color: var(--ed-fg);
  font-family: var(--ed-font);
}
.icon-picker-trigger:hover { border-color: var(--ed-muted); }
.icon-preview { width: 17px; height: 17px; flex-shrink: 0; }
.icon-picker-grid {
  position: absolute; z-index: 40; top: calc(100% + 4px); left: 0;
  display: grid; grid-template-columns: repeat(6, 1fr); gap: 4px;
  width: 276px; max-height: 220px; overflow-y: auto;
  background: var(--ed-surface); border: 1px solid var(--ed-line); border-radius: var(--ed-r-md);
  box-shadow: var(--ed-shadow-pop); padding: 8px;
}
.icon-picker-item {
  display: flex; align-items: center; justify-content: center;
  width: 38px; height: 38px; border: 1px solid transparent; border-radius: var(--ed-r-md);
  background: none; cursor: pointer; color: var(--ed-fg);
}
.icon-picker-item svg { width: 18px; height: 18px; }
.icon-picker-item:hover { background: var(--ed-line-soft); }
.icon-picker-item.active { border-color: var(--ed-brand); background: var(--ed-brand-soft); color: var(--ed-brand); }
.icon-none { font-size: 13px; color: var(--ed-muted); }
</style>
