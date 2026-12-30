<template>
  <BaseTextArea
    :id="id"
    :is-invalid="vuelidateProperty.$error"
    :label="labelWithRequiredIfNeeded"
    :model-value="modelValue"
    @update:model-value="emit('update:modelValue', $event)"
  >
    <template #errors>
      <small
        v-for="error in vuelidateProperty.$errors"
        :key="error.$uid"
        class="p-error block"
      >
        {{ error.$message }}
      </small>
    </template>
  </BaseTextArea>
</template>

<script setup>
import BaseTextArea from "./BaseTextArea.vue"
import { computed } from "vue"

const props = defineProps({
  id: {
    type: String,
    require: true,
    default: "",
  },
  label: {
    type: String,
    required: true,
    default: "",
  },
  modelValue: {
    type: String,
    required: true,
  },
  vuelidateProperty: {
    type: Object,
    required: true,
  },
})

const emit = defineEmits(["update:modelValue"])

const labelWithRequiredIfNeeded = computed(() => {
  if (Object.hasOwn(props.vuelidateProperty, "required")) {
    return `* ${props.label}`
  }
  return props.label
})
</script>
