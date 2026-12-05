<script setup>
import { useToast } from '../composables/useToast'

const { toasts, dismiss, pause, resume } = useToast()
</script>

<template>
  <Teleport to="body">
    <div class="ed-toasts" aria-live="polite" aria-atomic="false">
      <TransitionGroup name="ed-toast">
        <div
          v-for="t in toasts"
          :key="t.id"
          class="ed-toast"
          :class="`ed-toast--${t.type}`"
          :role="t.type === 'error' ? 'alert' : 'status'"
          @mouseenter="pause(t.id)"
          @mouseleave="resume(t.id)"
        >
          <!-- Icona semantica (Edysma: mai il colore da solo) -->
          <span class="ed-toast-icon" aria-hidden="true">
            <svg v-if="t.type === 'success'" class="ed-icon" viewBox="0 0 24 24">
              <circle cx="12" cy="12" r="9.5" />
              <path d="M8.5 12.5l2.3 2.3 4.7-5.3" />
            </svg>
            <svg v-else-if="t.type === 'error'" class="ed-icon" viewBox="0 0 24 24">
              <circle cx="12" cy="12" r="9.5" />
              <path d="M12 7.5v5.5M12 16.5v.01" />
            </svg>
            <svg v-else-if="t.type === 'warning'" class="ed-icon" viewBox="0 0 24 24">
              <path d="M12 4l9 16H3z" />
              <path d="M12 10v4.5M12 17.5v.01" />
            </svg>
            <svg v-else class="ed-icon" viewBox="0 0 24 24">
              <circle cx="12" cy="12" r="9.5" />
              <path d="M12 11v5.5M12 7.5v.01" />
            </svg>
          </span>

          <div class="ed-toast-body">
            <div v-if="t.title" class="ed-toast-title">{{ t.title }}</div>
            <div>{{ t.message }}</div>
            <ul v-if="t.details.length" class="ed-toast-details">
              <li v-for="(d, idx) in t.details" :key="idx">{{ d }}</li>
            </ul>
          </div>

          <button
            type="button"
            class="ed-toast-close"
            aria-label="Chiudi notifica"
            @click="dismiss(t.id)"
          >
            ✕
          </button>
        </div>
      </TransitionGroup>
    </div>
  </Teleport>
</template>
