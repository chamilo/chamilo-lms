<template>
  <section class="space-y-6">
    <SectionHeader :title="t('Announcements')">
      <BaseButton
        :label="t('Back')"
        :route="listRoute"
        icon="back"
        only-icon
        type="tertiary-alternative-text"
      />

      <BaseButton
        v-if="announcement?.canEdit"
        :label="t('Edit')"
        :route="editRoute"
        icon="edit"
        only-icon
        type="secondary-text"
      />

      <BaseButton
        v-if="announcement?.canChangeVisibility"
        :icon="Number(announcement.visibility) === 2 ? 'eye-on' : 'eye-off'"
        :is-loading="isManaging"
        :label="Number(announcement.visibility) === 2 ? t('Visible') : t('Invisible')"
        only-icon
        type="secondary-text"
        @click="changeVisibility"
      />

      <BaseButton
        v-if="announcement?.canDelete"
        :is-loading="isManaging"
        :label="t('Delete')"
        icon="delete"
        only-icon
        type="danger-text"
        @click="confirmDeleteAnnouncement"
      />
    </SectionHeader>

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

    <BaseCard v-else-if="announcement">
      <template #title>
        <div class="flex min-w-0 flex-wrap items-center gap-2">
          <SectionHeader
            :show-student-view-button="false"
            :title="announcement.title"
            size="3"
          />

          <BaseIcon
            v-if="announcement.emailSent"
            icon="email-unread"
            size="small"
          />

          <BaseTag
            v-if="canManage && Number(announcement.visibility) !== 2"
            :label="t('Invisible')"
            type="neutral"
          />
        </div>
      </template>

      <template #subtitle>
        <div class="flex flex-wrap gap-x-6 gap-y-1 text-body-2 text-gray-90">
          <span v-if="announcement.author">
            {{ t("Created by") }}:
            {{ announcement.author.fullName || announcement.author.username }}
          </span>
          <span>
            {{ t("Latest update") }}:
            {{ abbreviatedDatetime(announcement.updatedAt) ?? "-" }}
          </span>
        </div>
      </template>

      <div
        v-if="announcement.content"
        class="break-words"
        dir="auto"
        v-html="announcement.content"
      ></div>
      <p
        v-else
        class="text-body-2 italic text-gray-90"
      >
        {{ t("No content") }}
      </p>

      <div
        v-if="announcement.attachments?.length"
        class="mt-6"
      >
        <SectionHeader
          :show-student-view-button="false"
          :title="t('Attachments')"
          size="4"
        />

        <ul class="space-y-2">
          <li
            v-for="attachment in announcement.attachments"
            :key="attachment.id"
            class="flex flex-wrap items-center gap-2"
          >
            <BaseIcon
              icon="attachment"
              size="small"
            />
            <a
              class="font-semibold text-primary hover:underline"
              :href="attachment.downloadUrl"
            >
              {{ attachment.filename }}
            </a>
            <span class="text-caption text-gray-90">
              {{ formatFileSize(attachment.size) }}
            </span>
            <span
              v-if="attachment.comment"
              class="min-w-0 flex-1 text-body-2 text-gray-90"
            >
              {{ attachment.comment }}
            </span>

            <BaseButton
              v-if="attachment.canDelete && attachmentsEnabled"
              icon="delete"
              :is-loading="deletingAttachmentId === Number(attachment.id)"
              :label="t('Delete')"
              only-icon
              size="small"
              type="danger-text"
              @click="confirmDeleteAttachment(attachment)"
            />
          </li>
        </ul>
      </div>

      <div
        v-if="canViewRecipients && announcement.recipients"
        class="mt-6"
      >
        <SectionHeader
          :show-student-view-button="false"
          :title="t('Visible to')"
          size="4"
        />

        <p
          v-if="announcement.recipients.everyone"
          class="text-body-2 text-gray-90"
        >
          {{ t("All") }}
        </p>

        <div
          v-if="announcement.recipients.groups?.length"
          class="mb-3"
        >
          <p class="mb-1 text-body-2 font-semibold text-gray-90">
            {{ t("Groups") }}
          </p>
          <div class="flex flex-wrap gap-2">
            <BaseTag
              v-for="group in announcement.recipients.groups"
              :key="group.id"
              :label="group.title"
              type="neutral"
            />
          </div>
        </div>

        <div v-if="announcement.recipients.users?.length">
          <p class="mb-1 text-body-2 font-semibold text-gray-90">
            {{ t("Users") }}
          </p>
          <div class="flex flex-wrap gap-2">
            <BaseTag
              v-for="user in announcement.recipients.users"
              :key="user.id"
              :label="user.fullName || user.username"
              :title="user.username"
              type="neutral"
            />
          </div>
        </div>
      </div>
    </BaseCard>
  </section>
</template>

<script setup>
import { computed, onMounted, ref, watch } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute, useRouter } from "vue-router"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseCard from "../../components/basecomponents/BaseCard.vue"
import BaseIcon from "../../components/basecomponents/BaseIcon.vue"
import { useConfirmation } from "../../composables/useConfirmation"
import { useFormatDate } from "../../composables/formatDate"
import announcementService from "../../services/announcementService"
import { useStudentViewRefresh } from "../../composables/useStudentViewRefresh"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import BaseTag from "../../components/basecomponents/BaseTag.vue"
import BaseMessage from "../../components/basecomponents/BaseMessage.vue"
import { useNotification } from "../../composables/notification"

const { t, locale } = useI18n()
const { showSuccessNotification } = useNotification()
const route = useRoute()
const router = useRouter()
const { requireConfirmation } = useConfirmation()
const { abbreviatedDatetime } = useFormatDate()

const announcement = ref(null)
const canManage = ref(false)
const canViewRecipients = ref(false)
const attachmentsEnabled = ref(false)
const isLoading = ref(false)
const isManaging = ref(false)
const deletingAttachmentId = ref(0)
const errorMessage = ref("")

function getQueryValue(value) {
  return Array.isArray(value) ? value[0] : value
}

function getContextParams() {
  const params = {
    cid: getQueryValue(route.query.cid),
  }
  const sid = Number(getQueryValue(route.query.sid) || 0)
  const gid = Number(getQueryValue(route.query.gid) || 0)

  if (sid > 0) {
    params.sid = sid
  }

  if (gid > 0) {
    params.gid = gid
  }

  for (const key of ["origin", "page", "lp_id", "lp_item_id", "lp_view_id", "returnToLp", "embedded"]) {
    if (Object.prototype.hasOwnProperty.call(route.query, key)) {
      params[key] = getQueryValue(route.query[key])
    }
  }

  return params
}

const listRoute = computed(() => ({
  name: "AnnouncementList",
  params: { node: route.params.node },
  query: getContextParams(),
}))

const editRoute = computed(() => ({
  name: "AnnouncementEdit",
  params: {
    node: route.params.node,
    id: route.params.id,
  },
  query: getContextParams(),
}))

function formatFileSize(value) {
  const size = Number(value || 0)
  if (size <= 0) {
    return "0 B"
  }

  const units = ["B", "KB", "MB", "GB"]
  const unitIndex = Math.min(Math.floor(Math.log(size) / Math.log(1024)), units.length - 1)
  const normalized = size / 1024 ** unitIndex

  // Only the first segment is a real BCP-47 primary language subtag (e.g.
  // "fr" out of "fr_61"). Some accounts carry a Chamilo sub-language isocode
  // (e.g. "fr_61" instead of "fr_FR"), and passing that whole string to
  // Intl.NumberFormat throws a RangeError that would otherwise crash this
  // component's render with no visible error.
  const intlLocale = String(locale.value || "en_US").split(/[_-]/)[0] || "en"

  return `${new Intl.NumberFormat(intlLocale, { maximumFractionDigits: 1 }).format(normalized)} ${units[unitIndex]}`
}

function getErrorMessage(error) {
  return error?.response?.data?.detail || error?.response?.data?.["hydra:description"] || t("An error occurred")
}

async function changeVisibility() {
  if (!announcement.value) return

  isManaging.value = true
  errorMessage.value = ""

  try {
    const visibility = Number(announcement.value.visibility) === 2 ? 0 : 2
    await announcementService.changeVisibility(announcement.value.id, visibility, getContextParams())
    showSuccessNotification(t("The visibility has been changed."))
    await loadAnnouncement()
  } catch (error) {
    console.error("Error changing announcement visibility", error)
    errorMessage.value = getErrorMessage(error)
  } finally {
    isManaging.value = false
  }
}

function confirmDeleteAnnouncement() {
  requireConfirmation({
    message: t("Are you sure you want to delete this item?"),
    accept: deleteAnnouncement,
  })
}

async function deleteAnnouncement() {
  if (!announcement.value) return

  isManaging.value = true
  errorMessage.value = ""

  try {
    await announcementService.deleteOne(announcement.value.id, getContextParams())
    await router.push(listRoute.value)
  } catch (error) {
    console.error("Error deleting announcement", error)
    errorMessage.value = getErrorMessage(error)
  } finally {
    isManaging.value = false
  }
}

function confirmDeleteAttachment(attachment) {
  requireConfirmation({
    message: t("Are you sure you want to delete this item?"),
    accept: () => deleteAttachment(attachment),
  })
}

async function deleteAttachment(attachment) {
  if (!announcement.value) return

  deletingAttachmentId.value = Number(attachment.id)
  errorMessage.value = ""

  try {
    await announcementService.deleteAttachment(announcement.value.id, attachment.id, getContextParams())
    showSuccessNotification(t("Attachment has been deleted"))
    await loadAnnouncement()
  } catch (error) {
    console.error("Error deleting announcement attachment", error)
    errorMessage.value = getErrorMessage(error)
  } finally {
    deletingAttachmentId.value = 0
  }
}

async function loadAnnouncement() {
  const id = Number(route.params.id || 0)
  if (id <= 0) {
    errorMessage.value = t("An error occurred")
    announcement.value = null

    return
  }

  isLoading.value = true
  errorMessage.value = ""

  try {
    const response = await announcementService.getItem(id, getContextParams())
    announcement.value = response.item || null
    canManage.value = Boolean(response.canManage)
    canViewRecipients.value = Boolean(response.canViewRecipients)
    attachmentsEnabled.value = Boolean(response.attachmentsEnabled)
  } catch (error) {
    console.error("Error loading announcement", error)
    announcement.value = null
    errorMessage.value = getErrorMessage(error)
  } finally {
    isLoading.value = false
  }
}

onMounted(loadAnnouncement)

useStudentViewRefresh(loadAnnouncement)

watch(() => [route.params.id, route.query.cid, route.query.sid, route.query.gid], loadAnnouncement)
</script>
