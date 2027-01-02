<template>
  <section class="space-y-6">
    <div
      v-if="isLoading"
      class="py-6 text-center text-gray-90"
      role="status"
    >
      {{ t("Loading") }}
    </div>

    <BaseMessage
      v-else-if="hasLoadError"
      type="danger"
    >
      {{ t("An error occurred") }}
    </BaseMessage>

    <template v-else-if="detail">
      <SectionHeader :title="detail.ticket.subject || t('Ticket details')">
        <BaseButton
          icon="back"
          :label="t('Tickets')"
          only-icon
          :route="{ name: 'TicketList', query: listQuery }"
          type="tertiary-alternative-text"
        />
        <BaseButton
          :icon="detail.isSubscribed ? 'email-unread' : 'email-plus'"
          :is-loading="isActionLoading"
          :label="detail.isSubscribed ? t('Unsubscribe') : t('Subscribe')"
          only-icon
          :type="detail.isSubscribed ? 'secondary-text' : 'primary-text'"
          @click="toggleSubscription"
        />
        <BaseButton
          v-if="detail.canClose && Number(detail.ticket.status?.id) !== 4"
          icon="close"
          :label="t('Close')"
          only-icon
          type="danger-text"
          @click="confirmClose"
        />
        <BaseButton
          v-if="detail.isAdmin"
          icon="tracking"
          :label="t('Assignment history')"
          only-icon
          type="secondary-text"
          @click="historyVisible = true"
        />
      </SectionHeader>

      <article>
        <div class="flex flex-wrap items-center gap-3">
          <BaseTag
            :label="detail.ticket.status?.title || '-'"
            :type="ticketStatusType(detail.ticket.status?.code)"
          />
        </div>

        <dl class="mt-6 grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-3">
          <div>
            <dt class="text-body-2 font-semibold text-gray-90">{{ t("Project") }}</dt>
            <dd class="mt-1 text-body-2 text-gray-90">{{ detail.ticket.project?.title || "-" }}</dd>
          </div>
          <div>
            <dt class="text-body-2 font-semibold text-gray-90">{{ t("Category") }}</dt>
            <dd class="mt-1 text-body-2 text-gray-90">{{ detail.ticket.category?.title || "-" }}</dd>
          </div>
          <div>
            <dt class="text-body-2 font-semibold text-gray-90">{{ t("Priority") }}</dt>
            <dd class="mt-1 text-body-2 text-gray-90">{{ detail.ticket.priority?.title || "-" }}</dd>
          </div>
          <div>
            <dt class="text-body-2 font-semibold text-gray-90">{{ t("Created by") }}</dt>
            <dd class="mt-1 text-body-2 text-gray-90">
              <a
                v-if="detail.ticket.creator?.profileUrl"
                class="text-primary hover:underline"
                :href="detail.ticket.creator.profileUrl"
              >
                {{ creatorLabel }}
              </a>
              <span v-else>{{ creatorLabel }}</span>
            </dd>
          </div>
          <div>
            <dt class="text-body-2 font-semibold text-gray-90">{{ t("Roles") }}</dt>
            <dd class="mt-1 text-body-2 text-gray-90">
              {{ detail.ticket.creator?.roles?.map(formatCreatorRole).join(", ") || "-" }}
            </dd>
          </div>
          <div>
            <dt class="text-body-2 font-semibold text-gray-90">{{ t("Assigned to") }}</dt>
            <dd class="mt-1 text-body-2 text-gray-90">
              <span v-if="detail.ticket.assignee">
                {{ detail.ticket.assignee.fullName || detail.ticket.assignee.username }}
              </span>
              <span v-else>{{ t("Unassigned") }}</span>
            </dd>
          </div>
          <div>
            <dt class="text-body-2 font-semibold text-gray-90">{{ t("Created") }}</dt>
            <dd class="mt-1 text-body-2 text-gray-90">{{ formatDate(detail.ticket.createdAt) }}</dd>
          </div>
          <div>
            <dt class="text-body-2 font-semibold text-gray-90">{{ t("Last update") }}</dt>
            <dd class="mt-1 text-body-2 text-gray-90">{{ formatDate(detail.ticket.updatedAt) }}</dd>
          </div>
          <div v-if="detail.ticket.session">
            <dt class="text-body-2 font-semibold text-gray-90">{{ t("Session") }}</dt>
            <dd class="mt-1 text-body-2 text-gray-90">{{ detail.ticket.session.title || "-" }}</dd>
          </div>
          <div v-if="detail.ticket.course">
            <dt class="text-body-2 font-semibold text-gray-90">{{ t("Course") }}</dt>
            <dd class="mt-1 text-body-2 text-gray-90">
              <router-link
                class="text-primary hover:underline"
                :to="detail.ticket.course.url"
              >
                {{ detail.ticket.course.title || detail.ticket.course.code || "-" }}
              </router-link>
            </dd>
          </div>
        </dl>

        <div
          v-if="detail.showLearningPathInfo && (detail.ticket.exercise || detail.ticket.learningPath)"
          class="mt-6 flex flex-wrap gap-3"
        >
          <a
            v-if="detail.ticket.exercise"
            class="text-body-2 font-semibold text-primary hover:underline"
            :href="detail.ticket.exercise.url"
          >
            {{ t("Test") }} #{{ detail.ticket.exercise.id }}
          </a>
          <a
            v-if="detail.ticket.learningPath"
            class="text-body-2 font-semibold text-primary hover:underline"
            :href="detail.ticket.learningPath.url"
          >
            {{ t("Learning path") }} #{{ detail.ticket.learningPath.id }}
          </a>
        </div>

        <div class="mt-6">
          <SectionHeader
            :show-student-view-button="false"
            :title="t('Description')"
            size="3"
          />
          <div
            class="prose mt-3 max-w-none"
            dir="auto"
            v-html="sanitizeHtml(detail.ticket.messageHtml)"
          />
        </div>
      </article>

      <section class="space-y-4">
        <SectionHeader
          :show-student-view-button="false"
          :title="`${t('Message')} (${detail.messages.length})`"
          size="3"
        />

        <article
          v-for="message in detail.messages"
          :id="`message-${message.number}`"
          :key="message.id"
        >
          <header class="flex flex-col gap-2 sm:flex-row sm:items-start sm:justify-between">
            <div>
              <p class="font-semibold text-gray-90">
                {{ message.author.fullName || message.author.username }}
              </p>
              <p class="text-body-2 text-gray-90">
                {{ formatDate(message.createdAt) }}
              </p>
            </div>
            <a
              class="text-body-2 font-semibold text-primary hover:underline"
              :href="`#message-${message.number}`"
            >
              #{{ message.number }}
            </a>
          </header>

          <p
            v-if="message.subject"
            class="mt-4 text-body-2 font-semibold text-gray-90"
          >
            {{ t("Subject") }}: {{ message.subject }}
          </p>

          <div
            v-if="message.messageHtml"
            class="prose mt-4 max-w-none"
            dir="auto"
            v-html="sanitizeHtml(message.messageHtml)"
          />

          <div
            v-if="message.attachments.length"
            class="mt-4"
          >
            <SectionHeader
              :show-student-view-button="false"
              :title="t('Attachments')"
              size="4"
            />
            <ul class="mt-2 space-y-2">
              <li
                v-for="attachment in message.attachments"
                :key="attachment.id"
              >
                <a
                  class="inline-flex items-center gap-2 text-body-2 text-primary hover:underline"
                  :href="attachment.url"
                >
                  <BaseIcon
                    icon="file-generic"
                    size="small"
                  />
                  <span>{{ attachment.filename }} ({{ formatFileSize(attachment.size) }})</span>
                </a>
              </li>
            </ul>
          </div>
        </article>
      </section>

      <BaseMessage
        v-if="detail.confirmationPending && detail.canConfirm"
        :title="t('Was this answer satisfactory?')"
        type="info"
        variant="card"
      >
        <p>{{ t("If you are certain, the ticket will be closed.") }}</p>
        <div class="mt-3 flex flex-wrap items-center gap-2">
          <BaseButton
            icon="close"
            :disabled="isConfirmationLoading"
            :is-loading="isConfirmationLoading && pendingConfirmationValue === false"
            :label="t('No')"
            size="small"
            type="tertiary-alternative"
            @click="respondToConfirmation(false)"
          />
          <BaseButton
            icon="check"
            :disabled="isConfirmationLoading"
            :is-loading="isConfirmationLoading && pendingConfirmationValue === true"
            :label="t('Yes')"
            size="small"
            type="tertiary"
            @click="respondToConfirmation(true)"
          />
        </div>
      </BaseMessage>

      <BaseMessage
        v-if="Number(detail.ticket.status?.id) === 4"
        type="info"
      >
        {{ t("Ticket closed") }}
      </BaseMessage>

      <form
        v-if="detail.canReply"
        class="space-y-6"
        @submit.prevent="submitReply"
      >
        <SectionHeader
          :show-student-view-button="false"
          :title="t('Reply')"
          size="3"
        />

        <div
          v-if="detail.canManage"
          class="grid grid-cols-1 gap-4 lg:grid-cols-3"
        >
          <BaseSelect
            id="ticket-reply-status"
            v-model="reply.statusId"
            :label="t('Status')"
            name="status_id"
            option-label="label"
            option-value="id"
            :options="detail.statuses"
          />

          <BaseSelect
            id="ticket-reply-priority"
            v-model="reply.priorityId"
            :label="t('Priority')"
            name="priority_id"
            option-label="label"
            option-value="id"
            :options="detail.priorities"
          />

          <BaseAutocomplete
            id="ticket-reply-assignee"
            v-model="selectedAssignee"
            class="w-full"
            :label="t('Assigned to')"
            name="assigned_user"
            option-label="label"
            :search="searchAssignees"
          />
        </div>

        <BaseCheckbox
          v-if="detail.canManage && !detail.confirmationPending"
          id="ticket-reply-request-confirmation"
          v-model="reply.requestConfirmation"
          :label="t('Request confirmation')"
          name="request_confirmation"
        />

        <BaseInputText
          id="ticket-reply-subject"
          v-model="reply.subject"
          :label="t('Subject')"
          name="subject"
        />

        <BaseTinyEditor
          v-model="reply.content"
          editor-id="ticket-reply-content"
          :enable-image-map="false"
          :full-page="false"
          :title="t('Message')"
        />

        <div class="space-y-3">
          <SectionHeader
            :show-student-view-button="false"
            :title="t('Files attachments')"
            size="3"
          >
            <BaseButton
              v-if="uploadSlots.length < detail.maxAttachments"
              icon="plus"
              only-icon
              :label="t('Add one more file')"
              size="small"
              type="success-text"
              @click="addUploadSlot"
            />
          </SectionHeader>
          <small class="mb-4 block text-gray-90">
            {{ t("Size") }}: {{ formatFileSize(detail.maxUploadSize) }} ({{ t("maximum") }})
          </small>

          <div
            v-for="(slot, index) in uploadSlots"
            :key="slot.id"
            class="flex flex-wrap items-center gap-2"
          >
            <div class="min-w-0 flex-1">
              <BaseFileUpload
                :label="t('Select a file')"
                size="small"
                @file-selected="(file) => selectFile(index, file)"
              />
            </div>
            <BaseButton
              v-if="uploadSlots.length > 1"
              icon="delete"
              :label="t('Delete')"
              only-icon
              size="small"
              type="danger-text"
              @click="removeUploadSlot(index)"
            />
          </div>
        </div>

        <div class="flex justify-end">
          <BaseButton
            icon="send"
            :is-loading="isSubmitting"
            is-submit
            :label="t('Send message')"
            type="success"
          />
        </div>
      </form>

      <BaseDialog
        v-model:is-visible="historyVisible"
        :title="t('Assignment history')"
      >
        <div
          v-if="detail.assignmentHistory.length === 0"
          class="text-body-2 text-gray-90"
        >
          {{ t("No results found") }}
        </div>
        <div
          v-else
          class="space-y-3"
        >
          <div
            v-for="item in detail.assignmentHistory"
            :key="item.id"
          >
            <p class="font-semibold text-gray-90">
              {{ item.assignee?.fullName || item.assignee?.username || t("Unassigned") }}
            </p>
            <p class="mt-1 text-body-2 text-gray-90">
              {{ formatDate(item.assignedAt) }} ·
              {{ item.actor?.fullName || item.actor?.username || "-" }}
            </p>
          </div>
        </div>
      </BaseDialog>
    </template>
  </section>
</template>

<script setup>
import { computed, onMounted, reactive, ref, watch } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute } from "vue-router"
import BaseAutocomplete from "../../components/basecomponents/BaseAutocomplete.vue"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseCheckbox from "../../components/basecomponents/BaseCheckbox.vue"
import BaseDialog from "../../components/basecomponents/BaseDialog.vue"
import BaseFileUpload from "../../components/basecomponents/BaseFileUpload.vue"
import BaseIcon from "../../components/basecomponents/BaseIcon.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseSelect from "../../components/basecomponents/BaseSelect.vue"
import BaseTinyEditor from "../../components/basecomponents/BaseTinyEditor.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import BaseTag from "../../components/basecomponents/BaseTag.vue"
import BaseMessage from "../../components/basecomponents/BaseMessage.vue"
import { useConfirmation } from "../../composables/useConfirmation"
import { useNotification } from "../../composables/notification"
import ticketService from "../../services/ticketService"
import { sanitizeHtml } from "../../utils/sanitizeHtml"
import { ticketStatusType } from "./ticketStatus"

const { t, locale } = useI18n()
const route = useRoute()
const { requireConfirmation } = useConfirmation()
const { showSuccessNotification, showErrorNotification } = useNotification()

const detail = ref(null)
const creatorLabel = computed(() => {
  const creator = detail.value?.ticket?.creator
  if (!creator) return "-"

  const fullName = creator.fullName || creator.username || "-"
  return creator.username && fullName !== creator.username ? `${fullName} (${creator.username})` : fullName
})

const creatorRoleLabels = {
  ROLE_USER: "User",
  ROLE_STUDENT: "Learner",
  ROLE_TEACHER: "Teacher",
  ROLE_HR: "Human Resources Manager",
  ROLE_SESSION_MANAGER: "Session administrator",
  ROLE_STUDENT_BOSS: "Superior (n+1)",
  ROLE_INVITEE: "Invitee",
  ROLE_QUESTION_MANAGER: "Question manager",
  ROLE_PLATFORM_ADMIN: "Administrator",
  ROLE_ADMIN: "Administrator",
  ROLE_GLOBAL_ADMIN: "Administrator",
}

function formatCreatorRole(role) {
  const label = creatorRoleLabels[role]
  if (label) return t(label)

  return role
    .replace(/^ROLE_/, "")
    .replace(/_/g, " ")
    .toLowerCase()
    .replace(/\b\w/g, (character) => character.toUpperCase())
}

const hasLoadError = ref(false)
const isLoading = ref(false)
const isSubmitting = ref(false)
const isActionLoading = ref(false)
const isConfirmationLoading = ref(false)
const pendingConfirmationValue = ref(null)
const statusBeforeConfirmation = ref(null)
const historyVisible = ref(false)
const selectedAssignee = ref(null)
const uploadSlots = ref([{ id: 1, file: null }])
let nextUploadId = 2

const reply = reactive({
  subject: "",
  content: "",
  statusId: null,
  priorityId: null,
  requestConfirmation: false,
})

const unconfirmedStatusId = computed(() => {
  const status = detail.value?.statuses?.find((item) => String(item.code) === "3" || Number(item.id) === 3)

  return Number(status?.id || 0) || null
})

const listQuery = computed(() => {
  const query = { ...route.query }
  const projectId = detail.value?.ticket?.project?.id

  if (projectId && !query.project_id) {
    query.project_id = String(projectId)
  }

  return query
})

watch(
  () => reply.requestConfirmation,
  (requestConfirmation) => {
    if (requestConfirmation && unconfirmedStatusId.value) {
      statusBeforeConfirmation.value = reply.statusId
      reply.statusId = unconfirmedStatusId.value

      return
    }

    if (!requestConfirmation && statusBeforeConfirmation.value && reply.statusId === unconfirmedStatusId.value) {
      reply.statusId = statusBeforeConfirmation.value
    }
    statusBeforeConfirmation.value = null
  },
)

onMounted(loadDetail)

async function loadDetail() {
  const ticketId = Number(route.params.id || 0)
  hasLoadError.value = false

  if (!ticketId) {
    hasLoadError.value = true
    return
  }

  isLoading.value = true

  try {
    detail.value = await ticketService.getDetail(ticketId)
    reply.subject = `${t("Re:")} ${detail.value.ticket.subject}`
    reply.content = ""
    reply.statusId = Number(detail.value.ticket.status?.id || 0) || null
    reply.priorityId = Number(detail.value.ticket.priority?.id || 0) || null
    statusBeforeConfirmation.value = null
    reply.requestConfirmation = false
    selectedAssignee.value = detail.value.ticket.assignee
      ? {
          id: detail.value.ticket.assignee.id,
          label: detail.value.ticket.assignee.fullName || detail.value.ticket.assignee.username,
          username: detail.value.ticket.assignee.username,
        }
      : null
    uploadSlots.value = [{ id: nextUploadId++, file: null }]
  } catch (error) {
    console.error("[TicketDetail] Failed to load ticket", error)
    hasLoadError.value = true
    detail.value = null
  } finally {
    isLoading.value = false
  }
}

async function toggleSubscription() {
  if (!detail.value || isActionLoading.value) {
    return
  }

  isActionLoading.value = true
  try {
    const response = detail.value.isSubscribed
      ? await ticketService.unsubscribe(detail.value.id)
      : await ticketService.subscribe(detail.value.id)
    detail.value.isSubscribed = Boolean(response.subscribed)
    showSuccessNotification(response.message)
  } catch (error) {
    console.error("[TicketDetail] Failed to update subscription", error)
    showErrorNotification(error?.response?.data?.detail || t("An error occurred"))
  } finally {
    isActionLoading.value = false
  }
}

function confirmClose() {
  requireConfirmation({
    message: t("Are you sure"),
    accept: closeTicket,
  })
}

async function closeTicket() {
  if (!detail.value || isActionLoading.value) {
    return
  }

  isActionLoading.value = true
  try {
    const response = await ticketService.close(detail.value.id)
    showSuccessNotification(response.message)
    await loadDetail()
  } catch (error) {
    console.error("[TicketDetail] Failed to close ticket", error)
    showErrorNotification(error?.response?.data?.detail || t("An error occurred"))
  } finally {
    isActionLoading.value = false
  }
}

async function respondToConfirmation(confirmed) {
  if (!detail.value || isConfirmationLoading.value) {
    return
  }

  isConfirmationLoading.value = true
  pendingConfirmationValue.value = confirmed

  try {
    const response = await ticketService.respondToConfirmation(detail.value.id, confirmed)
    showSuccessNotification(response.message || t("Saved."))
    await loadDetail()
  } catch (error) {
    console.error("[TicketDetail] Failed to answer confirmation request", error)
    showErrorNotification(error)
  } finally {
    isConfirmationLoading.value = false
    pendingConfirmationValue.value = null
  }
}

async function searchAssignees(query) {
  try {
    const response = await ticketService.searchUsers(query || "")
    return Array.isArray(response.items) ? response.items : []
  } catch (error) {
    console.error("[TicketDetail] Failed to search assignees", error)
    return []
  }
}

function addUploadSlot() {
  if (!detail.value || uploadSlots.value.length >= detail.value.maxAttachments) {
    return
  }
  uploadSlots.value.push({ id: nextUploadId++, file: null })
}

function removeUploadSlot(index) {
  uploadSlots.value.splice(index, 1)
}

function selectFile(index, file) {
  uploadSlots.value[index].file = file
}

async function submitReply() {
  if (!detail.value || isSubmitting.value) {
    return
  }

  isSubmitting.value = true
  try {
    const payload = new FormData()
    payload.append("subject", reply.subject || "")
    payload.append("content", reply.content || "")
    payload.append("statusId", String(reply.statusId || 0))
    payload.append("priorityId", String(reply.priorityId || 0))
    payload.append("assignedUserId", String(selectedAssignee.value?.id || 0))
    payload.append("requestConfirmation", reply.requestConfirmation ? "1" : "0")
    uploadSlots.value.forEach((slot) => {
      if (slot.file) {
        payload.append("attachments[]", slot.file)
      }
    })

    const response = await ticketService.reply(detail.value.id, payload)
    showSuccessNotification(response.message || t("Saved."))
    await loadDetail()
  } catch (error) {
    console.error("[TicketDetail] Failed to reply", error)
    showErrorNotification(error?.response?.data?.detail || t("An error occurred"))
  } finally {
    isSubmitting.value = false
  }
}

function formatDate(value) {
  if (!value) {
    return "-"
  }

  const date = new Date(value)
  if (Number.isNaN(date.getTime())) {
    return "-"
  }

  // Only the first segment is a real BCP-47 primary language subtag (e.g.
  // "fr" out of "fr_FR"). Some accounts carry a corrupted locale value (e.g.
  // legacy "fr_69" instead of "fr_FR"), and passing that whole string to
  // Intl.DateTimeFormat throws a RangeError that would otherwise crash this
  // component's render with no visible error.
  const intlLocale = String(locale.value || "en-US").split(/[_-]/)[0] || "en"

  try {
    return new Intl.DateTimeFormat(intlLocale, {
      dateStyle: "medium",
      timeStyle: "short",
    }).format(date)
  } catch {
    return new Intl.DateTimeFormat("en", {
      dateStyle: "medium",
      timeStyle: "short",
    }).format(date)
  }
}

function formatFileSize(bytes) {
  const value = Number(bytes || 0)
  if (value <= 0) {
    return "0 B"
  }

  const units = ["B", "KB", "MB", "GB"]
  const index = Math.min(Math.floor(Math.log(value) / Math.log(1024)), units.length - 1)
  const normalized = value / 1024 ** index
  return `${normalized.toFixed(index === 0 ? 0 : 1)} ${units[index]}`
}
</script>
