<template>
  <section class="space-y-6">
    <SectionHeader :title="t('Invite by email')">
      <BaseButton
        v-if="backRoute"
        :label="t('Back')"
        :route="backRoute"
        icon="back"
        only-icon
        type="tertiary-alternative-text"
      />
    </SectionHeader>

    <BaseMessage
      v-if="isSessionContext"
      type="info"
    >
      {{
        t(
          "This course is opened in a session. Sending an invitation here will subscribe the recipient to the entire session {0}, not just this course.",
          [contextTitle],
        )
      }}
    </BaseMessage>

    <form
      class="flex items-start gap-4"
      @submit.prevent="sendInvitation"
    >
      <div class="max-w-sm grow">
        <BaseInputText
          id="invitation-email"
          v-model="email"
          :label="t('E-mail')"
          name="email"
          type="email"
          required
        />
      </div>
      <BaseButton
        :label="t('Send invitation')"
        icon="email-outline"
        type="success"
        is-submit
        :is-loading="isSending"
      />
    </form>

    <div
      v-if="isLoading"
      class="py-6 text-center text-gray-90"
      role="status"
    >
      {{ t("Loading...") }}
    </div>

    <BaseMessage
      v-else-if="errorMessage"
      type="danger"
    >
      {{ errorMessage }}
    </BaseMessage>

    <BaseTable
      v-else
      :values="invitations"
      :pagination="false"
      data-key="id"
    >
      <Column
        field="email"
        :header="t('E-mail')"
      />
      <Column :header="t('Status')">
        <template #body="{ data }">
          <BaseTag
            v-if="data.acceptedAt"
            :label="t('Accepted')"
            type="success"
          />
          <BaseTag
            v-else-if="data.revokedAt"
            :label="t('Revoked')"
            type="neutral"
          />
          <BaseTag
            v-else
            :label="t('Pending')"
            type="info"
          />
        </template>
      </Column>
      <Column :header="t('Sent on')">
        <template #body="{ data }">
          {{ abbreviatedDatetime(data.createdAt) }}
        </template>
      </Column>
      <Column :header="t('Accepted on')">
        <template #body="{ data }">
          {{ data.acceptedAt ? abbreviatedDatetime(data.acceptedAt) : "-" }}
        </template>
      </Column>
      <Column :header="t('Actions')">
        <template #body="{ data }">
          <BaseButton
            v-if="data.invitationUrl"
            icon="copy"
            :label="t('Copy')"
            only-icon
            size="small"
            type="primary-text"
            @click="copyInvitationLink(data)"
          />
          <BaseButton
            v-if="!data.acceptedAt && !data.revokedAt"
            icon="account-cancel"
            :is-loading="revokingId === data.id"
            :label="t('Revoke')"
            only-icon
            size="small"
            type="danger-text"
            @click="confirmRevoke(data)"
          />
        </template>
      </Column>
    </BaseTable>
  </section>
</template>

<script setup>
import { computed, onMounted, ref, watch } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute } from "vue-router"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import BaseTag from "../../components/basecomponents/BaseTag.vue"
import BaseMessage from "../../components/basecomponents/BaseMessage.vue"
import { useConfirmation } from "../../composables/useConfirmation"
import { useFormatDate } from "../../composables/formatDate"
import courseInvitationService from "../../services/courseInvitationService"
import { useNotification } from "../../composables/notification"

const { t } = useI18n()
const { showErrorNotification, showSuccessNotification } = useNotification()
const route = useRoute()
const { abbreviatedDatetime } = useFormatDate()
const { requireConfirmation } = useConfirmation()

const invitations = ref([])
const isLoading = ref(false)
const isSending = ref(false)
const revokingId = ref(null)
const errorMessage = ref("")
const isSessionContext = ref(false)
const contextTitle = ref("")
const email = ref("")

function getQueryValue(value) {
  return Array.isArray(value) ? value[0] : value
}

function getContextParams() {
  const params = {
    cid: getQueryValue(route.query.cid),
  }
  const sid = Number(getQueryValue(route.query.sid) || 0)

  if (sid > 0) {
    params.sid = sid
  }

  return params
}

const backRoute = computed(() => {
  const fromNode = getQueryValue(route.query.fromNode)
  if (!fromNode) {
    return null
  }

  const query = {
    cid: getQueryValue(route.query.cid),
  }
  const sid = Number(getQueryValue(route.query.sid) || 0)
  if (sid > 0) {
    query.sid = sid
  }
  const type = getQueryValue(route.query.type)
  if (type !== undefined && type !== null && type !== "") {
    query.type = type
  }

  return {
    name: "CourseUserList",
    params: { node: String(fromNode) },
    query,
  }
})

async function loadForm() {
  const form = await courseInvitationService.getForm(getContextParams())
  isSessionContext.value = Boolean(form.isSessionContext)
  contextTitle.value = form.contextTitle || ""
}

async function loadInvitations() {
  isLoading.value = true
  errorMessage.value = ""

  try {
    const response = await courseInvitationService.getList(getContextParams())
    invitations.value = Array.isArray(response.items) ? response.items : []
  } catch (error) {
    console.error("Error loading course invitations", error)
    errorMessage.value =
      error?.response?.data?.detail || error?.response?.data?.["hydra:description"] || t("An error occurred")
  } finally {
    isLoading.value = false
  }
}

async function loadAll() {
  await Promise.all([loadForm(), loadInvitations()])
}

async function sendInvitation() {
  if (isSending.value || !email.value) {
    return
  }

  isSending.value = true

  try {
    await courseInvitationService.create({ email: email.value }, getContextParams())
    email.value = ""
    showSuccessNotification(t("Invitation has been sent"))
    await loadAll()
  } catch (error) {
    console.error("Error sending course invitation", error)
    showErrorNotification(
      error?.response?.data?.detail || error?.response?.data?.["hydra:description"] || t("An error occurred"),
    )
  } finally {
    isSending.value = false
  }
}

async function copyInvitationLink(invitation) {
  try {
    // navigator.clipboard requires a secure context (HTTPS, or the literal
    // "localhost" host) - plain-HTTP installs (e.g. a custom dev hostname
    // that isn't literally "localhost") don't have it, so this throws there.
    await navigator.clipboard.writeText(invitation.invitationUrl)
    showSuccessNotification(t("Copied to clipboard"))
  } catch (error) {
    console.error("Error copying invitation link, falling back to prompt", error)
    window.prompt(t("Copy link"), invitation.invitationUrl)
  }
}

function confirmRevoke(invitation) {
  requireConfirmation({
    message: t("Are you sure you want to revoke the invitation sent to {0}?", [invitation.email]),
    accept: () => revokeInvitation(invitation),
  })
}

async function revokeInvitation(invitation) {
  if (revokingId.value !== null) {
    return
  }

  revokingId.value = invitation.id

  try {
    await courseInvitationService.revoke(invitation.id, getContextParams())
    showSuccessNotification(t("Invitation has been revoked"))
    await loadInvitations()
  } catch (error) {
    console.error("Error revoking course invitation", error)
    showErrorNotification(
      error?.response?.data?.detail || error?.response?.data?.["hydra:description"] || t("An error occurred"),
    )
  } finally {
    revokingId.value = null
  }
}

onMounted(loadAll)

watch(() => [route.query.cid, route.query.sid], loadAll)
</script>
