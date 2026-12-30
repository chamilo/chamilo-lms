<template>
  <div>
    <SectionHeader
      :show-student-view-button="false"
      :title="`${t('Users without submission for assignment')}: ${assignment?.title || `#${id}`}`"
    >
      <BaseButton
        :label="t('Back')"
        icon="back"
        only-icon
        type="tertiary-alternative-text"
        @click="goBack"
      />
    </SectionHeader>

    <div
      v-if="!loadFailed"
      class="mb-4 flex items-center gap-2"
    >
      <BaseButton
        :label="t('Send email to all')"
        icon="email-unread"
        only-icon
        size="small"
        type="tertiary-alternative"
        :disabled="loading || sending || !users.length"
        :is-loading="sending"
        @click="sendEmailToAll"
      />
      <BaseButton
        :label="t('Remind all selected users')"
        icon="email-unread"
        only-icon
        size="small"
        type="primary"
        :disabled="loading || sending || !selectedUsers.length"
        :is-loading="sending"
        @click="confirmSelectedReminder"
      />
      <span
        v-if="selectedUsers.length"
        class="text-body-2 text-gray-90"
      >
        {{ t("{0} users selected", [selectedUsers.length]) }}
      </span>
    </div>

    <div
      v-if="loading"
      class="flex justify-center my-10 m-4"
    >
      <ProgressSpinner />
    </div>

    <BaseTable
      v-else-if="users.length"
      v-model:selected-items="selectedUsers"
      :values="users"
      data-key="id"
    >
      <Column selection-mode="multiple" />

      <Column :header="t('Last name')">
        <template #body="slotProps">
          {{ slotProps.data.lastname }}
        </template>
      </Column>

      <Column :header="t('First name')">
        <template #body="slotProps">
          {{ slotProps.data.firstname }}
        </template>
      </Column>

      <Column :header="t('E-mail')">
        <template #body="slotProps">
          <BaseAppLink
            class="table-link"
            :url="`mailto:${slotProps.data.email}`"
          >
            {{ slotProps.data.email }}
          </BaseAppLink>
        </template>
      </Column>
    </BaseTable>

    <p v-else-if="!loadFailed">
      {{ t("No missing submissions found for this assignment or data is not available") }}
    </p>
  </div>
</template>
<script setup>
import { ref, onMounted } from "vue"
import { useRouter, useRoute } from "vue-router"
import { useI18n } from "vue-i18n"
import assignmentService from "../../services/assignmentService"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import Column from "primevue/column"
import ProgressSpinner from "primevue/progressspinner"
import { getCourseContext } from "../../utils/courseContext"
import { useConfirmation } from "../../composables/useConfirmation"
import { useNotification } from "../../composables/notification"

const props = defineProps({
  id: [String, Number],
})

const users = ref([])
const assignment = ref(null)
const loading = ref(true)
const loadFailed = ref(false)
const sending = ref(false)
const selectedUsers = ref([])

const router = useRouter()
const route = useRoute()
const { t } = useI18n()
const { cid, sid, gid } = getCourseContext()
const notification = useNotification()
const { requireConfirmation } = useConfirmation()

onMounted(async () => {
  loading.value = true
  try {
    users.value = await assignmentService.getUnsubmittedUsers(props.id)
    assignment.value = await assignmentService.getAssignmentMetadata(props.id, cid, sid, gid)
  } catch (error) {
    loadFailed.value = true
    notification.showErrorNotification(error)
  } finally {
    loading.value = false
  }
})

function goBack() {
  router.push({
    name: "AssignmentDetail",
    params: { id: props.id },
    query: route.query,
  })
}

function confirmSelectedReminder() {
  if (!selectedUsers.value.length || sending.value) return

  const selectedIds = selectedUsers.value.map((user) => user.id)
  requireConfirmation({
    title: t("Remind all selected users"),
    message: `${t("Please confirm your choice")} (${t("{0} users selected", [selectedUsers.value.length])})`,
    accept: () => sendReminders(selectedIds),
  })
}

async function sendReminders(userIds = null) {
  if (sending.value || (userIds !== null && !userIds.length)) return

  sending.value = true
  try {
    await assignmentService.sendEmailToUnsubmitted(
      props.id,
      { cid, ...(sid && { sid }), ...(gid && { gid }) },
      userIds,
    )
    notification.showSuccessNotification(t(userIds === null ? "Email sent to all unsubmitted users" : "Email sent"))
  } catch {
    notification.showErrorNotification(t("Failed to send email"))
  } finally {
    selectedUsers.value = []
    try {
      users.value = await assignmentService.getUnsubmittedUsers(props.id)
    } catch (error) {
      notification.showErrorNotification(error)
    }
    sending.value = false
  }
}

function sendEmailToAll() {
  return sendReminders()
}
</script>
