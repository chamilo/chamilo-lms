<template>
  <div class="field">
    <FloatLabel variant="on">
      <MultiSelect
        v-model="selectedValues"
        :options="normalizedOptions"
        display="chip"
        fluid
        :filter="filter"
        :input-id="inputId"
        :name="name"
        :option-label="optionLabel"
        :option-value="optionValue"
        :placeholder="placeholder"
        :required="required"
        :show-toggle-all="showToggleAll"
        @blur="isFocused = false"
        @filter="emit('filter', $event)"
        @focus="isFocused = true"
        @update:model-value="updateModelValue"
        :loading="isLoading"
      >
        <template
          v-if="showToggleAll && toggleAllLabel"
          #header
        >
          <div class="px-3 pt-2 text-body-2 text-gray-90">{{ toggleAllLabel }}</div>
        </template>
      </MultiSelect>
      <label :for="inputId">
        {{ label }}
        <span
          v-if="showRequiredMarker"
          aria-hidden="true"
          class="form_required"
        >
          *
        </span>
      </label>
    </FloatLabel>
    <small
      v-if="isInvalid"
      :class="{ 'p-error': isInvalid }"
      v-text="errorText"
    />
    <small v-if="helpText">
      {{ helpText }}
    </small>
  </div>
</template>

<script setup>
import { computed, ref, watch } from "vue"
import FloatLabel from "primevue/floatlabel"
import MultiSelect from "primevue/multiselect"

const props = defineProps({
  modelValue: {
    type: [Array, Object],
    default: () => [],
  },
  options: {
    type: [Array, Object],
    default: () => [],
  },
  placeholder: String,
  inputId: {
    type: String,
    required: true,
    default: "",
  },
  label: {
    type: String,
    required: true,
    default: "",
  },
  errorText: {
    type: String,
    required: false,
    default: null,
  },
  isInvalid: {
    type: Boolean,
    required: false,
    default: false,
  },
  isLoading: {
    type: Boolean,
    required: false,
    default: false,
  },
  optionLabel: {
    type: String,
    required: false,
    default: "name",
  },
  optionValue: {
    type: String,
    required: false,
    default: "id",
  },
  filter: {
    type: Boolean,
    required: false,
    default: false,
  },
  showToggleAll: {
    type: Boolean,
    required: false,
    default: true,
  },
  toggleAllLabel: {
    type: String,
    required: false,
    default: null,
  },
  required: {
    type: Boolean,
    required: false,
    default: false,
  },
  showRequiredMarker: {
    type: Boolean,
    required: false,
    default: false,
  },
  helpText: {
    type: String,
    default: "",
  },
  name: {
    type: String,
    default: undefined,
  },
})
// "filter": the search text changed, for an options list loaded from the server.
const emit = defineEmits(["update:modelValue", "filter"])

function normalizeValues(value) {
  if (Array.isArray(value)) {
    return [...value]
  }

  if (value && typeof value === "object") {
    return Object.values(value)
  }

  return []
}

const normalizedOptions = computed(() => normalizeValues(props.options))
const selectedValues = ref(normalizeValues(props.modelValue))
const isFocused = ref(false)

watch(
  () => props.modelValue,
  (newValue) => {
    selectedValues.value = normalizeValues(newValue)
  },
)

const updateModelValue = (newValue) => {
  emit("update:modelValue", normalizeValues(newValue))
}
</script>
