<template>
  <span
    v-if="result?.scoreLevel"
    :aria-label="result.scoreLevel.label"
    :class="levelClass"
    :title="result.scoreLevel.label"
    class="inline-block min-w-8 rounded px-2 py-1"
  >
    <template v-if="result.scoreLevel.showLabel">{{ result.scoreLevel.label }}</template>
    <template v-else>&nbsp;</template>
  </span>
  <span
    v-else
    :class="{ 'text-danger': result?.belowColorSplit }"
    :title="title"
    >{{ text }}</span
  >
</template>

<script setup>
import { computed } from "vue"

const props = defineProps({
  // A score of the Gradebook report
  result: {
    type: Object,
    default: null,
  },
  // The score as text, shown when the course has no score model
  text: {
    type: String,
    required: true,
  },
  title: {
    type: String,
    default: undefined,
  },
})

const LEVEL_CLASSES = {
  success: "bg-success text-success-button-text",
  warning: "bg-warning text-warning-button-text",
  danger: "bg-danger text-danger-button-text",
  info: "bg-info text-info-button-text",
}

const levelClass = computed(
  () =>
    LEVEL_CLASSES[String(props.result?.scoreLevel?.cssClass || "").replace(/^btn-/, "")] || "bg-gray-20 text-gray-90",
)
</script>
