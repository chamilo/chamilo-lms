<template>
  <div class="space-y-6">
    <BaseMessage type="danger">
      {{ t("Danger zone: deleting a course is permanent.") }}
    </BaseMessage>

    <div>
      <SectionHeader
        :show-student-view-button="false"
        :title="t('Confirm deletion')"
        size="3"
      />
      <p class="mb-4">
        {{ t("Type the course code to confirm. All data will be permanently removed.") }}
      </p>
      <div class="mb-5 max-w-md">
        <BaseInputText
          id="delete-course-code"
          v-model="confirmText"
          :error-text="t('The code must match \'{0}\' exactly.', [courseCode])"
          :form-submitted="Boolean(confirmText)"
          :is-invalid="Boolean(confirmText) && !canDelete"
          :label="t('Course code')"
          :placeholder="courseCode || 'ABC101'"
          name="course_code"
        />
      </div>
      <BaseCheckbox
        id="delete-docs"
        v-model="deleteDocs"
        :label="t('Also delete documents that are only used in this course (if any).')"
        name="delete_docs"
      />
      <small class="mb-4 block">
        {{
          t(
            "If unchecked, those files will remain available to the platform administrator through the 'File information' tool.",
          )
        }}
      </small>
      <BaseButton
        :disabled="loading || !canDelete"
        :label="t('Delete course')"
        icon="delete-forever"
        type="danger"
        @click="confirmDeletion"
      />
    </div>

    <BaseMessage
      v-if="error"
      type="danger"
    >
      {{ error }}
    </BaseMessage>
    <BaseMessage
      v-if="notice"
      type="success"
    >
      {{ notice }}
    </BaseMessage>
    <MaintenanceLoader v-if="loading" />
  </div>
</template>

<script setup>
import { ref, computed } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute } from "vue-router"
import { storeToRefs } from "pinia"
import { useCidReqStore } from "../../store/cidReq"
import { useConfirmation } from "../../composables/useConfirmation"
import svc from "../../services/courseMaintenance"
import MaintenanceLoader from "../../components/coursemaintenance/MaintenanceLoader.vue"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseCheckbox from "../../components/basecomponents/BaseCheckbox.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import BaseMessage from "../../components/basecomponents/BaseMessage.vue"

const { t } = useI18n()
const { requireConfirmation } = useConfirmation()
const route = useRoute()
const node = ref(Number(route.params.node || 0))

const confirmText = ref("")
const deleteDocs = ref(false)
const loading = ref(false)
const error = ref("")
const notice = ref("")

const cidReq = useCidReqStore()
const { course } = storeToRefs(cidReq)
const courseCode = computed(() => String(course?.value?.code || ""))

// Optional strict guard: require exact match
const canDelete = computed(() => !!confirmText.value && confirmText.value === courseCode.value)

/**
 * Ask for confirmation before the course is deleted.
 */
function confirmDeletion() {
  requireConfirmation({
    message: t("This action cannot be undone. Continue?"),
    accept: submit,
  })
}

async function submit() {
  error.value = ""
  notice.value = ""

  try {
    loading.value = true

    const payload = {
      confirm: confirmText.value,
      delete_docs: deleteDocs.value ? 1 : 0,
    }

    const res = await svc.deleteCourse(node.value, payload)
    if (res.ok === false) {
      error.value = res.message || t("Failed to delete course.")
      return
    }
    notice.value = res.message || t("Course deleted successfully.")
    if (res.redirectUrl) {
      window.location.href = res.redirectUrl
    }
  } catch (e) {
    error.value = e?.response?.data?.error || t("Failed to delete course.")
  } finally {
    loading.value = false
  }
}
</script>
