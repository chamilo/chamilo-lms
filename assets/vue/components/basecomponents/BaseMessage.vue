<template>
  <Message
    :class="{ 'p-message-card': 'card' === variant }"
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
  // "filled": solid theme colour, for notices inside a page;
  // "card": white card with a border of the type colour and a shadow (Figma "Alerts"), for a notice that holds a question, buttons or a field.
  variant: {
    type: String,
    default: "filled",
    validator: (value) => ["filled", "card"].includes(value),
  },
  title: {
    type: String,
    default: "",
  },
})

const severity = computed(() => ({ warning: "warn", danger: "error" })[props.type] ?? props.type)
</script>
