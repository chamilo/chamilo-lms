<template>
  <Tag
    :class="{ 'p-tag-light': 'light' === variant }"
    :severity="normalizedType"
    :value="label"
    :icon="icon"
  />
</template>

<script setup>
import Tag from "primevue/tag"
import { computed } from "vue"

const props = defineProps({
  type: {
    type: String,
    required: true,
  },
  label: {
    type: String,
    required: true,
  },
  icon: {
    type: String,
    required: false,
    default: undefined,
  },
  // "filled": solid theme colour; "light": light tint of the theme colour, for statuses in lists.
  variant: {
    type: String,
    default: "filled",
    validator: (value) => ["filled", "light"].includes(value),
  },
})

const normalizedType = computed(() => {
  if ("warning" === props.type) {
    return "warn"
  }

  if ("neutral" === props.type) {
    return "contrast"
  }

  return props.type
})
</script>
