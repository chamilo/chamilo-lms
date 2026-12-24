<template>
  <div class="space-y-2">
    <div
      v-if="!items.length"
      class="text-body-2 text-gray-90"
    >
      {{ t("No tasks") }}
    </div>
    <div
      v-for="it in items"
      :key="it.id"
      class="flex items-center justify-between gap-2 text-body-2"
    >
      <div class="min-w-0">
        <div class="truncate font-semibold">{{ it.title }}</div>
        <div class="text-caption text-gray-90">{{ it.targetDate }}</div>
      </div>
      <BaseTag
        :label="it.statusText"
        :type="taskStatusType(it.status)"
      />
    </div>
  </div>
</template>

<script setup>
import { computed } from "vue"
import { useI18n } from "vue-i18n"
import BaseTag from "../basecomponents/BaseTag.vue"
import { taskStatusType } from "./taskStatus"

const props = defineProps({
  assignments: { type: Array, default: () => [] },
  tasks: { type: Array, default: () => [] },
})

const { t } = useI18n()

function statusLabel(s) {
  switch (Number(s)) {
    case 1: return t("In progress")
    case 2: return t("Pending validation")
    case 3: return t("Done")
    default: return t("Open")
  }
}

const items = computed(() => {
  return props.assignments.map(a => {
    const tRow = props.tasks.find(tk => tk.id === a.taskId)
    return {
      id: a.id,
      taskId: a.taskId,
      title: tRow?.title || `#${a.taskId}`,
      targetDate: a.targetDate,
      status: a.status,
      statusText: statusLabel(a.status),
    }
  })
})
</script>
