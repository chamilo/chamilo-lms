<template>
  <div class="advanced-settings">
    <button
      type="button"
      class="advanced-settings__toggle"
      @click="$emit('update:modelValue', !modelValue)"
    >
      <span
        class="mdi"
        :class="modelValue ? 'mdi-chevron-down' : 'mdi-chevron-right rtl:rotate-180'"
        aria-hidden="true"
      />
      <span>{{ showAdvancedSettingsLabel }}</span>
    </button>

    <div
      v-if="modelValue && hasDefaultSlot"
      class="advanced-settings__panel"
    >
      <slot />
    </div>
  </div>
</template>

<script setup>
import { computed, useSlots } from "vue"
import { useI18n } from "vue-i18n"

const props = defineProps({
  modelValue: {
    type: Boolean,
    required: true,
  },
  // Names the folded section when it holds something else than advanced settings.
  label: {
    type: String,
    default: "",
  },
})

defineEmits(["update:modelValue"])

const { t } = useI18n()
const slots = useSlots()

const hasDefaultSlot = computed(() => !!slots.default)

const showAdvancedSettingsLabel = computed(() => {
  if (props.label) {
    return props.label
  }

  if (props.modelValue) {
    return t("Hide advanced settings")
  }

  return t("Advanced settings")
})
</script>
