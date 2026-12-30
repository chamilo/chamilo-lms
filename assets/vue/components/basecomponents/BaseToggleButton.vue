<template>
  <BaseButton
    v-if="modelValue"
    :class="customClass"
    :icon="onIcon"
    :label="onLabel"
    :size="size"
    type="tertiary-alternative"
    @click="$emit('update:modelValue', false)"
  />
  <BaseButton
    v-else
    :class="customClass"
    :icon="offIcon"
    :label="offLabel"
    :size="size"
    type="tertiary-alternative"
    @click="$emit('update:modelValue', true)"
  />
</template>

<script setup>
import { iconValidator, sizeValidator } from "./validators"
import BaseButton from "./BaseButton.vue"
import { computed } from "vue"

const props = defineProps({
  modelValue: {
    type: Boolean,
    required: true,
  },
  onLabel: {
    type: String,
    required: true,
  },
  onIcon: {
    type: String,
    required: true,
    validator: iconValidator,
  },
  offLabel: {
    type: String,
    required: true,
  },
  offIcon: {
    type: String,
    required: true,
    validator: iconValidator,
  },
  size: {
    type: String,
    default: "normal",
    validator: sizeValidator,
  },
  withoutBorders: {
    type: Boolean,
    default: false,
  },
})

defineEmits(["update:modelValue"])

const customClass = computed(() => {
  if (!props.withoutBorders) {
    return ""
  }

  return ["toggle-button", props.modelValue ? "toggle-button--on" : "toggle-button--off"]
})
</script>
