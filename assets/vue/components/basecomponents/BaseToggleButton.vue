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
  if (props.withoutBorders) {
    if (props.modelValue) {
      return "!bg-primary-light text-primary border-none hover:bg-primary-border hover:text-primary "
    } else {
      return "bg-white text-black border-none hover:bg-primary-light hover:text-primary "
    }
  }
  return ""
})
</script>
