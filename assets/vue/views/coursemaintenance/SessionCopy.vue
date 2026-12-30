<template>
  <div class="space-y-6">
    <p class="text-body-2 text-gray-90">
      {{ t("Copy only session items") }}
    </p>

    <dl
      v-if="origin"
      class="grid grid-cols-1 gap-2 text-body-2 md:grid-cols-2"
    >
      <div>
        <dt class="font-semibold">{{ t("Session") }}</dt>
        <dd>{{ origin.session.title }}</dd>
      </div>
      <div>
        <dt class="font-semibold">{{ t("Course") }}</dt>
        <dd>{{ origin.course.title }} ({{ origin.course.code }})</dd>
      </div>
    </dl>

    <div class="flex items-end gap-4">
      <BaseSelect
        id="session-copy-destination"
        v-model="destinationSessionId"
        :disabled="loading || copying"
        :is-loading="loading"
        :label="t('Destination session')"
        :options="sessions"
        :placeholder="sessions.length ? t('Select a session') : t('No session available')"
        name="destination_session"
        option-label="title"
        option-value="id"
      />

      <BaseButton
        :disabled="!destinationSessionId || copying"
        :is-loading="copying"
        :label="t('Copy course')"
        icon="copy"
        type="success"
        @click="confirmCopy"
      />
    </div>
  </div>
</template>

<script setup>
import { onMounted, ref } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute } from "vue-router"
import svc from "../../services/courseMaintenance"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseSelect from "../../components/basecomponents/BaseSelect.vue"
import { useConfirmation } from "../../composables/useConfirmation"
import { useNotification } from "../../composables/notification"

const { t } = useI18n()
const route = useRoute()
const { requireConfirmation } = useConfirmation()
const { showSuccessNotification, showErrorNotification, showWarningNotification } = useNotification()

const node = Number(route.params.node || 0)

const origin = ref(null)
const sessions = ref([])
const destinationSessionId = ref(null)
const loading = ref(false)
const copying = ref(false)

/**
 * Load the current session course and the sessions it can be copied to.
 * @returns {Promise<void>}
 */
async function loadOptions() {
  loading.value = true
  try {
    const data = await svc.getSessionCopyOptions(node)
    origin.value = data.origin
    sessions.value = data.sessions || []
  } catch (e) {
    showErrorNotification(e)
  } finally {
    loading.value = false
  }
}

/**
 * Ask for confirmation, then copy the course to the selected session.
 */
function confirmCopy() {
  requireConfirmation({
    message: t("Please confirm your choice"),
    accept: copy,
  })
}

/**
 * Copy the content of the current session course to the same course in the selected session.
 * @returns {Promise<void>}
 */
async function copy() {
  copying.value = true
  try {
    const res = await svc.copyToSession(node, destinationSessionId.value)
    if (!res.failedTools?.length && !res.scormImportDisabled) {
      showSuccessNotification(t("Copying is finished"))
    }
    if (res.failedTools?.length) {
      showWarningNotification(t("Copy may be incomplete. Check the destination before retrying."), { persistent: true })
    }
    if (res.scormImportDisabled) {
      showWarningNotification(
        t(
          "SCORM learning paths were not imported. To import them, enable SCORM import within course import in the learning path settings.",
        ),
        { persistent: true },
      )
    }
    if (res.gradebookKept) {
      showWarningNotification(
        t("The assessments were not copied because the destination already has marks or certificates of its learners."),
        { persistent: true },
      )
    }
  } catch (e) {
    showErrorNotification(e?.response?.status === 500 ? t("Copy failed") : e)
  } finally {
    copying.value = false
  }
}

onMounted(loadOptions)
</script>
