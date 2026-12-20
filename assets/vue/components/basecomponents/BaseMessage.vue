<template>
  <Message
    :class="{ 'p-message-light': 'light' === variant }"
    :closable="false"
    :severity="severity"
  >
    <p
      v-if="title"
      class="p-message-title"
    >
      {{ title }}
    </p>
    <slot />
  </Message>
</template>

<script setup>
import Message from "primevue/message"
import { computed } from "vue"

const props = defineProps({
  type: {
    type: String,
    required: true,
    validator: (value) => ["success", "info", "warning", "danger"].includes(value),
  },
  // "filled": solid theme colour; "light": light tint of the theme colour, for notices inside a page.
  variant: {
    type: String,
    default: "filled",
    validator: (value) => ["filled", "light"].includes(value),
  },
  title: {
    type: String,
    default: "",
  },
})

const severity = computed(() => ({ warning: "warn", danger: "error" })[props.type] ?? props.type)
</script>
