<template>
  <form
    class="flex flex-col gap-4 rounded-lg border border-gray-20 p-4"
    data-testid="session-list-conditions"
    @submit.prevent="emit('search')"
  >
    <BaseSelect
      id="session-list-conditions-group"
      v-model="search.groupOp"
      class="max-w-xs"
      :label="t('Condition')"
      :options="[
        { value: 'AND', label: t('All the conditions') },
        { value: 'OR', label: t('Any of the conditions') },
      ]"
    />

    <div
      v-for="(rule, index) in search.rules"
      :key="rule.key"
      class="grid items-start gap-4 md:grid-cols-[1fr_12rem_1fr_auto]"
    >
      <BaseSelect
        :id="`session-list-condition-field-${index}`"
        v-model="rule.field"
        :label="t('Search in')"
        :options="fieldOptions"
        @change="resetRule(rule)"
      />
      <BaseSelect
        :id="`session-list-condition-operator-${index}`"
        v-model="rule.op"
        :label="t('Condition')"
        :options="operatorsOf(rule)"
      />
      <BaseCalendar
        v-if="'date' === typeOf(rule)"
        :id="`session-list-condition-value-${index}`"
        :label="t('Value')"
        :model-value="rule.date"
        show-time
        @update:model-value="setDate(rule, $event)"
      />
      <BaseSelect
        v-else-if="'choice' === typeOf(rule)"
        :id="`session-list-condition-value-${index}`"
        v-model="rule.data"
        :label="t('Value')"
        :options="fieldOf(rule).choices"
      />
      <BaseInputText
        v-else
        :id="`session-list-condition-value-${index}`"
        v-model="rule.data"
        :label="t('Value')"
      />
      <BaseButton
        :label="t('Delete')"
        icon="delete"
        only-icon
        type="danger-text"
        @click="removeRule(index)"
      />
    </div>

    <div class="flex flex-wrap gap-4">
      <BaseButton
        :label="t('Add a condition')"
        icon="plus"
        size="small"
        type="success"
        @click="addRule"
      />
      <BaseButton
        :label="t('Search')"
        icon="search"
        is-submit
        size="small"
      />
      <BaseButton
        :label="t('Reset')"
        icon="refresh"
        size="small"
        type="tertiary-alternative"
        @click="reset"
      />
    </div>
  </form>
</template>

<script setup>
import { computed, watch } from "vue"
import { useI18n } from "vue-i18n"
import BaseButton from "../basecomponents/BaseButton.vue"
import BaseCalendar from "../basecomponents/BaseCalendar.vue"
import BaseInputText from "../basecomponents/BaseInputText.vue"
import BaseSelect from "../basecomponents/BaseSelect.vue"

// { groupOp: "AND" | "OR", rules: [{ field, op, data }] }
const search = defineModel({ type: Object, required: true })

const props = defineProps({
  // The extra fields of the sessions that can be searched
  fields: {
    type: Array,
    required: true,
  },
})

const emit = defineEmits(["search"])
const { t } = useI18n()

const STATUSES = { 1: "Planned", 2: "In progress", 3: "Finished", 4: "Cancelled" }
let lastKey = 0

const allFields = computed(() => [
  { field: "title", label: t("Title") },
  { field: "category_name", label: t("Category") },
  { field: "display_start_date", label: t("Start date to display"), isDate: true },
  { field: "display_end_date", label: t("End date to display"), isDate: true },
  {
    field: "status",
    label: t("Session status"),
    choices: Object.entries(STATUSES).map(([value, label]) => ({ value, label: t(label) })),
  },
  ...props.fields,
])
const fieldOptions = computed(() => allFields.value.map(({ field, label }) => ({ value: field, label })))

function fieldOf(rule) {
  return allFields.value.find(({ field }) => field === rule.field)
}

function typeOf(rule) {
  const field = fieldOf(rule)

  return field?.isDate ? "date" : field?.choices ? "choice" : "text"
}

function operatorsOf(rule) {
  switch (typeOf(rule)) {
    case "date":
      return [
        { value: "gt", label: ">" },
        { value: "ge", label: "≥" },
        { value: "lt", label: "<" },
        { value: "le", label: "≤" },
      ]
    case "choice":
      return [
        { value: "eq", label: "=" },
        { value: "ne", label: "≠" },
      ]
    default:
      return [
        { value: "cn", label: t("Contains") },
        { value: "nc", label: t("Does not contain") },
      ]
  }
}

function resetRule(rule) {
  rule.op = operatorsOf(rule)[0].value
  rule.data = ""
  rule.date = null
}

function setDate(rule, date) {
  const pad = (number) => String(number).padStart(2, "0")

  rule.date = date
  rule.data = date
    ? `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())} ${pad(date.getHours())}:${pad(date.getMinutes())}`
    : ""
}

function addRule() {
  search.value.rules.push({ key: ++lastKey, field: "title", op: "cn", data: "", date: null })
}

function removeRule(index) {
  search.value.rules.splice(index, 1)
}

function reset() {
  search.value.groupOp = "AND"
  search.value.rules = []
  emit("search")
}

// An empty form always offers a first condition
watch(
  () => search.value.rules.length,
  (count) => {
    if (0 === count) {
      addRule()
    }
  },
  { immediate: true },
)
</script>
