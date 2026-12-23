<template>
  <div class="field-radiobutton last:mb-0">
    <RadioButton
      v-model="modelValue"
      :aria-label="ariaLabel"
      :disabled="disabled"
      :input-id="id"
      :name="name"
      :value="value"
    />
    <label
      v-if="label"
      :for="id"
      :class="[disabled ? 'cursor-not-allowed text-gray-50' : 'cursor-pointer']"
      >{{ label }}</label
    >
  </div>
</template>

<script setup>
import RadioButton from "primevue/radiobutton"

// One radio of a group whose options cannot be laid out by BaseRadioButtons (e.g. one per table row).
const modelValue = defineModel({
  type: [String, Number, Boolean],
  default: null,
})

defineProps({
  id: {
    type: String,
    required: true,
  },
  name: {
    type: String,
    required: true,
  },
  value: {
    type: [String, Number, Boolean],
    required: true,
  },
  // Empty when the radio has no visible label: then pass ariaLabel.
  label: {
    type: String,
    default: "",
  },
  ariaLabel: {
    type: String,
    default: undefined,
  },
  disabled: {
    type: Boolean,
    default: false,
  },
})
</script>
