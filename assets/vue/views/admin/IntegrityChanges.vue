<template>
  <div class="space-y-3">
    <div
      v-for="category in categories"
      :key="category.key"
    >
      <h3 class="font-semibold">{{ t(category.label) }} ({{ report[`${category.key}Count`] }})</h3>
      <ul
        v-if="report[category.key].length"
        class="mt-1 max-h-48 overflow-auto break-all text-sm"
      >
        <li
          v-for="path in report[category.key]"
          :key="path"
        >
          {{ path }}
        </li>
      </ul>
    </div>
    <div>
      <h3 class="font-semibold">{{ t("Permissions changed") }} ({{ report.permissionsChangedCount }})</h3>
      <ul
        v-if="report.permissionsChanged.length"
        class="mt-1 max-h-48 overflow-auto break-all text-sm"
      >
        <li
          v-for="entry in report.permissionsChanged"
          :key="entry.path"
        >
          {{ entry.path }} ({{ entry.old }} → {{ entry.new }})
        </li>
      </ul>
    </div>
  </div>
</template>

<script setup>
import { useI18n } from "vue-i18n"

defineProps({ report: { type: Object, required: true } })
const { t } = useI18n()
const categories = [
  { key: "added", label: "Added" },
  { key: "modified", label: "Modified" },
  { key: "deleted", label: "Deleted" },
]
</script>
