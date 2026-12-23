<template>
  <BaseDialog
    v-model:is-visible="visible"
    :style="{ width: '450px' }"
    :title="`${t('Move the file')} - ${props.submission?.title}`"
  >
    <BaseSelect
      id="move-submission-assignment"
      v-model="selectedTargetId"
      :disabled="assignments.length === 0"
      :label="t('Assignment')"
      :message-text="isLoading || assignments.length ? null : t('No assignments available')"
      :options="assignments"
      name="assignment"
      option-label="title"
      option-value="iid"
    />

    <template #footer>
      <BaseButton
        :disabled="assignments.length === 0"
        :label="t('Move the file')"
        icon="folder-move"
        type="secondary"
        @click="move"
      />
    </template>
  </BaseDialog>
</template>
<script setup>
import { computed, ref, watch } from "vue"
import { useI18n } from "vue-i18n"
import BaseButton from "../basecomponents/BaseButton.vue"
import BaseDialog from "../basecomponents/BaseDialog.vue"
import BaseSelect from "../basecomponents/BaseSelect.vue"
import assignmentService from "../../services/assignmentService"
import { useNotification } from "../../composables/notification"
import { getCourseContext } from "../../utils/courseContext"

const props = defineProps({
  modelValue: Boolean,
  submission: Object,
  currentAssignmentId: Number,
})

const emit = defineEmits(["update:modelValue", "moved"])
const { cid, sid, gid } = getCourseContext()
const { t } = useI18n()
const notification = useNotification()

const visible = computed({
  get: () => props.modelValue,
  set: (val) => emit("update:modelValue", val),
})

const assignments = ref([])
const isLoading = ref(false)
const selectedTargetId = ref(null)

watch(
  () => visible.value,
  async (newVal) => {
    if (newVal) {
      resetForm()
      await loadAssignments()
    }
  },
)

function resetForm() {
  assignments.value = []
  selectedTargetId.value = null
}

async function loadAssignments() {
  isLoading.value = true
  try {
    const response = await assignmentService.findAll({
      params: {
        cid,
        sid,
        gid,
        filetype: "folder",
      },
    })

    const json = await response.json()
    const member = json["hydra:member"] || []

    assignments.value = member.filter((a) => a.iid !== props.currentAssignmentId)
    selectedTargetId.value = assignments.value.length ? assignments.value[0].iid : null
  } catch (error) {
    notification.showErrorNotification(error)
  } finally {
    isLoading.value = false
  }
}

async function move() {
  if (!selectedTargetId.value) {
    notification.showErrorNotification(t("Please select a target assignment"))
    return
  }

  try {
    await assignmentService.moveSubmission(props.submission.iid, selectedTargetId.value)
    notification.showSuccessNotification(t("Submission moved successfully"))
    emit("moved")
    emit("update:modelValue", false)
  } catch (error) {
    notification.showErrorNotification(error)
  }
}
</script>
