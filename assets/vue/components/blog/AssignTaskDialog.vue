<template>
  <BaseDialog
    v-model:isVisible="visible"
    :style="{ width: '560px' }"
    :title="t('Assign task')"
    header-icon="user-add"
    @update:isVisible="(v) => !v && $emit('close')"
  >
    <div>
      <BaseSelect
        id="assign-task"
        v-model="taskId"
        :label="t('Select a task')"
        :options="tasks"
        name="task"
        option-label="title"
        option-value="id"
      />
      <BaseSelect
        id="assign-user"
        v-model="userId"
        :label="t('Select a user')"
        :options="members"
        name="user"
        option-label="name"
        option-value="id"
      />
      <BaseCalendar
        id="target-date"
        v-model="date"
        :label="t('Target date')"
      />
    </div>
    <template #footer>
      <BaseButton
        :disabled="!canSubmit"
        :isLoading="saving"
        :label="t('Assign')"
        icon="save"
        type="success"
        @click="submit"
      />
    </template>
  </BaseDialog>
</template>

<script setup>
import { computed, ref } from "vue"
import { useI18n } from "vue-i18n"

import service from "../../services/blogs"
import BaseButton from "../basecomponents/BaseButton.vue"
import BaseSelect from "../basecomponents/BaseSelect.vue"
import BaseDialog from "../basecomponents/BaseDialog.vue"
import BaseCalendar from "../basecomponents/BaseCalendar.vue"

const { t } = useI18n()
defineProps({
  tasks: { type: Array, default: () => [] },
  members: { type: Array, default: () => [] },
})
const emit = defineEmits(["close", "assigned"])
const visible = ref(true)
const taskId = ref(null)
const userId = ref(null)
const date = ref(new Date())
const saving = ref(false)
const canSubmit = computed(() => !!taskId.value && !!userId.value && !!date.value)

function close() {
  visible.value = false
  emit("close")
}
async function submit() {
  if (!canSubmit.value) return
  saving.value = true
  try {
    await service.assignTask({
      taskId: taskId.value,
      userId: userId.value,
      targetDate: date.value instanceof Date ? date.value.toISOString().slice(0, 10) : date.value,
    })
    emit("assigned")
    close()
  } finally {
    saving.value = false
  }
}
</script>
