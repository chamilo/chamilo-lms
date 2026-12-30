<template>
  <BaseAppLink
    v-if="url.startsWith('/')"
    :to="url"
    class="text-primary hover:underline"
  >
    {{ text }}
  </BaseAppLink>
  <BaseAppLink
    v-else-if="url"
    :url="url"
    class="text-primary hover:underline"
    rel="noopener noreferrer"
    target="_blank"
  >
    {{ text }}
  </BaseAppLink>
  <span v-else>{{ text }}</span>
  <div
    v-if="note"
    class="text-body-2 text-gray-90"
  >
    {{ note }}
  </div>
</template>

<script setup>
import { computed } from "vue"
import { useI18n } from "vue-i18n"
import BaseAppLink from "../../components/basecomponents/BaseAppLink.vue"
import { useReportingCellFormat } from "../../composables/courseReporting/reportingCellFormat"

const props = defineProps({
  column: {
    type: Object,
    required: true,
  },
  row: {
    type: Object,
    required: true,
  },
})

const { t } = useI18n()
const { formatValue } = useReportingCellFormat()

const text = computed(() => {
  const value = props.row[props.column.key]
  if (props.column.type !== "label" || !value) {
    return formatValue(value, props.column.type)
  }

  // The API sends the English term, with "%s" where the translations of Vue have "{0}".
  const label = String(value).replace("%s", "{0}")
  return t(label.charAt(0).toUpperCase() + label.slice(1), props.row[`${props.column.key}Parameters`] || [])
})

// Links written by users are opened only when they are web addresses.
const url = computed(() => {
  const value = String(props.row[props.column.urlKey] || "")
  return /^(https?:\/\/|\/(?!\/))/i.test(value) ? value : ""
})

const note = computed(() => {
  const value = props.row[props.column.noteKey]
  return value ? `${t(props.column.noteLabel)}: ${value}` : ""
})
</script>
