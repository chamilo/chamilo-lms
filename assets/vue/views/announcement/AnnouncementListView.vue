<template>
  <section class="space-y-4">
    <SectionHeader :title="t('Announcements')">
      <BaseButton
        v-if="canManage"
        :label="t('Add an announcement')"
        :route="addRoute"
        icon="announcement"
        type="success"
      />

      <BaseButton
        :icon="isSearchVisible ? 'close' : 'search'"
        :label="isSearchVisible ? t('Cancel') : t('Search')"
        only-icon
        type="primary-text"
        @click="toggleSearch"
      />

      <BaseButton
        v-if="selectedEditableIds.length"
        :disabled="hasRowActionInProgress"
        :is-loading="isManaging"
        :label="t('Delete')"
        icon="delete"
        only-icon
        type="danger-text"
        @click="confirmDeleteSelected"
      />

      <BaseButton
        v-else-if="canDeleteAll"
        :disabled="hasRowActionInProgress"
        :is-loading="isManaging"
        :label="t('Delete all')"
        icon="delete-forever"
        only-icon
        type="danger-text"
        @click="confirmDeleteAll"
      />
    </SectionHeader>

    <form
      v-if="isSearchVisible"
      @submit.prevent="applyFilters"
    >
      <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
        <div class="min-w-0">
          <div class="w-full">
            <BaseInputText
              id="announcement-title-filter"
              v-model="pendingTitleFilter"
              :label="t('Title')"
              name="announcement_title_filter"
            />
          </div>
        </div>

        <div class="min-w-0">
          <BaseSelect
            id="announcement-author-filter"
            v-model="pendingAuthorFilter"
            :allow-clear="true"
            class="w-full"
            :label="t('Users')"
            name="announcement_author_filter"
            option-label="label"
            option-value="id"
            :options="authors"
          />
        </div>
      </div>

      <div class="mt-4 flex flex-wrap justify-end gap-2">
        <BaseButton
          icon="search"
          is-submit
          :label="t('Search')"
          type="primary"
        />

        <BaseButton
          v-if="hasActiveFilters"
          icon="close"
          :label="t('Clear')"
          type="tertiary-alternative"
          @click="clearFilters"
        />

        <BaseButton
          v-else
          icon="close"
          :label="t('Cancel')"
          type="tertiary-alternative"
          @click="toggleSearch"
        />
      </div>
    </form>

    <div
      v-else-if="isLoading"
      class="py-6 text-center text-gray-90"
      role="status"
    >
      {{ t("Loading...") }}
    </div>

    <template v-else-if="announcements.length === 0">
      <EmptyState
        v-if="canManage"
        :summary="t('There are no announcements.')"
        icon="announcement"
      >
        <BaseButton
          icon="announcement"
          :label="t('Add an announcement')"
          :route="addRoute"
          type="success"
        />
      </EmptyState>

      <BaseMessage
        v-else
        type="warning"
      >
        {{ t("There are no announcements.") }}
      </BaseMessage>
    </template>

    <BaseTable
      v-else
      v-model:selected-items="selectedAnnouncements"
      data-key="id"
      :text-for-empty="t('There are no announcements.')"
      :total-items="filteredAnnouncements.length"
      :values="filteredAnnouncements"
    >
      <Column
        v-if="canManage"
        selection-mode="multiple"
      />

      <Column
        field="title"
        :header="t('Title')"
      >
        <template #body="{ data }">
          <div class="flex min-w-0 items-center gap-2">
            <BaseAppLink
              class="table-link min-w-0 break-words"
              :to="getDetailRoute(data)"
            >
              {{ data.title }}
            </BaseAppLink>

            <BaseIcon
              v-if="data.emailSent"
              icon="email-unread"
              size="small"
            />

            <BaseIcon
              v-if="data.hasAttachments"
              icon="attachment"
              size="small"
            />
          </div>
        </template>
      </Column>

      <Column
        field="author.fullName"
        :header="t('By')"
      >
        <template #body="{ data }">
          <span :title="data.author?.username || ''">
            {{ data.author?.fullName || data.author?.username || "-" }}
          </span>
        </template>
      </Column>

      <Column
        field="updatedAt"
        :header="t('Latest update')"
      >
        <template #body="{ data }">
          {{ abbreviatedDatetime(data.updatedAt) ?? "-" }}
        </template>
      </Column>

      <Column :header="t('Actions')">
        <template #body="{ data }">
          <div class="flex items-center gap-1">
            <BaseButton
              v-if="data.canEdit"
              icon="edit"
              :label="t('Edit')"
              only-icon
              :route="getEditRoute(data)"
              size="small"
              type="secondary-text"
            />

            <BaseButton
              v-if="data.canChangeVisibility"
              :icon="Number(data.visibility) === 2 ? 'eye-on' : 'eye-off'"
              :disabled="isManaging || hasRowActionInProgress"
              :is-loading="isActionLoading(data.id)"
              :label="Number(data.visibility) === 2 ? t('Visible') : t('Invisible')"
              only-icon
              size="small"
              type="secondary-text"
              @click="changeVisibility(data)"
            />

            <BaseButton
              v-if="data.canMoveUp"
              icon="arrow-up"
              :disabled="isManaging || hasRowActionInProgress"
              :is-loading="isActionLoading(data.id)"
              :label="t('Move up')"
              only-icon
              size="small"
              type="secondary-text"
              @click="moveAnnouncement(data, 'up')"
            />

            <BaseButton
              v-if="data.canMoveDown"
              icon="arrow-down"
              :disabled="isManaging || hasRowActionInProgress"
              :is-loading="isActionLoading(data.id)"
              :label="t('Move down')"
              only-icon
              size="small"
              type="secondary-text"
              @click="moveAnnouncement(data, 'down')"
            />

            <BaseButton
              v-if="data.canDelete"
              icon="delete"
              :disabled="isManaging || hasRowActionInProgress"
              :is-loading="isActionLoading(data.id)"
              :label="t('Delete')"
              only-icon
              size="small"
              type="danger-text"
              @click="confirmDeleteOne(data)"
            />
          </div>
        </template>
      </Column>
    </BaseTable>
  </section>
</template>

<script setup>
import { computed, onMounted, ref, watch } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute } from "vue-router"
import Column from "primevue/column"
import EmptyState from "../../components/EmptyState.vue"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseIcon from "../../components/basecomponents/BaseIcon.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseSelect from "../../components/basecomponents/BaseSelect.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import { useConfirmation } from "../../composables/useConfirmation"
import { useFormatDate } from "../../composables/formatDate"
import announcementService from "../../services/announcementService"
import { useStudentViewRefresh } from "../../composables/useStudentViewRefresh"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import BaseMessage from "../../components/basecomponents/BaseMessage.vue"
import { useNotification } from "../../composables/notification"

const { t } = useI18n()
const { showErrorNotification, showSuccessNotification } = useNotification()
const { abbreviatedDatetime } = useFormatDate()
const route = useRoute()
const { requireConfirmation } = useConfirmation()

const announcements = ref([])
const authors = ref([])
const selectedAnnouncements = ref([])
const canManage = ref(false)
const canDeleteAll = ref(false)
const isLoading = ref(false)
const isManaging = ref(false)
const actionLoadingIds = ref(new Set())
const isSearchVisible = ref(false)
const pendingTitleFilter = ref("")
const pendingAuthorFilter = ref("")
const titleFilter = ref("")
const authorFilter = ref("")

const hasActiveFilters = computed(() => titleFilter.value.trim() !== "" || Number(authorFilter.value || 0) > 0)
const hasRowActionInProgress = computed(() => actionLoadingIds.value.size > 0)

const filteredAnnouncements = computed(() => {
  const normalizedTitle = titleFilter.value.trim().toLocaleLowerCase()
  const selectedAuthorId = Number(authorFilter.value || 0)

  return announcements.value.filter((announcement) => {
    const matchesTitle =
      normalizedTitle === "" ||
      String(announcement.title || "")
        .toLocaleLowerCase()
        .includes(normalizedTitle)
    const matchesAuthor = selectedAuthorId === 0 || Number(announcement.author?.id || 0) === selectedAuthorId

    return matchesTitle && matchesAuthor
  })
})

const selectedEditableIds = computed(() =>
  selectedAnnouncements.value.filter((item) => item?.canDelete).map((item) => Number(item.id)),
)

const addRoute = computed(() => ({
  name: "AnnouncementAdd",
  params: { node: route.params.node },
  query: getContextParams(["remind_inactive", "remindallinactives", "since"]),
}))

function getQueryValue(value) {
  return Array.isArray(value) ? value[0] : value
}

function getContextParams(extraKeys = []) {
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

  for (const key of ["origin", "page", "lp_id", "lp_item_id", "lp_view_id", "returnToLp", "embedded", ...extraKeys]) {
    if (Object.prototype.hasOwnProperty.call(route.query, key)) {
      params[key] = getQueryValue(route.query[key])
    }
  }

  return params
}

function getDetailRoute(announcement) {
  return {
    name: "AnnouncementDetail",
    params: {
      node: route.params.node,
      id: announcement.id,
    },
    query: getContextParams(),
  }
}

function getEditRoute(announcement) {
  return {
    name: "AnnouncementEdit",
    params: {
      node: route.params.node,
      id: announcement.id,
    },
    query: getContextParams(),
  }
}

function toggleSearch() {
  isSearchVisible.value = !isSearchVisible.value
}

function applyFilters() {
  titleFilter.value = pendingTitleFilter.value
  authorFilter.value = pendingAuthorFilter.value
  isSearchVisible.value = false
}

function clearFilters() {
  pendingTitleFilter.value = ""
  pendingAuthorFilter.value = ""
  titleFilter.value = ""
  authorFilter.value = ""
}

function getErrorMessage(error) {
  return error?.response?.data?.detail || error?.response?.data?.["hydra:description"] || t("An error occurred")
}

function isActionLoading(id) {
  return actionLoadingIds.value.has(Number(id))
}

async function runRowAction(id, callback, message = "") {
  const next = new Set(actionLoadingIds.value)
  next.add(Number(id))
  actionLoadingIds.value = next

  try {
    await callback()
    showSuccessNotification(message)
    await loadAnnouncements()
  } catch (error) {
    console.error("Error managing announcement", error)
    showErrorNotification(getErrorMessage(error))
  } finally {
    const updated = new Set(actionLoadingIds.value)
    updated.delete(Number(id))
    actionLoadingIds.value = updated
  }
}

async function changeVisibility(announcement) {
  const visibility = Number(announcement.visibility) === 2 ? 0 : 2
  await runRowAction(
    announcement.id,
    () => announcementService.changeVisibility(announcement.id, visibility, getContextParams()),
    t("The visibility has been changed."),
  )
}

async function moveAnnouncement(announcement, direction) {
  await runRowAction(announcement.id, () => announcementService.move(announcement.id, direction, getContextParams()))
}

function confirmDeleteOne(announcement) {
  requireConfirmation({
    message: t("Are you sure you want to delete this item?"),
    accept: () =>
      runRowAction(
        announcement.id,
        () => announcementService.deleteOne(announcement.id, getContextParams()),
        t("Announcement has been deleted"),
      ),
  })
}

function confirmDeleteSelected() {
  requireConfirmation({
    message: t("Are you sure you want to delete the selected items?"),
    accept: deleteSelected,
  })
}

async function deleteSelected() {
  isManaging.value = true

  try {
    await announcementService.deleteSelected(selectedEditableIds.value, getContextParams())
    showSuccessNotification(t("Announcement has been deleted"))
    await loadAnnouncements()
  } catch (error) {
    console.error("Error deleting selected announcements", error)
    showErrorNotification(getErrorMessage(error))
  } finally {
    isManaging.value = false
  }
}

function confirmDeleteAll() {
  requireConfirmation({
    message: t("Are you sure you want to delete all items?"),
    accept: deleteAll,
  })
}

async function deleteAll() {
  isManaging.value = true

  try {
    await announcementService.deleteAll(getContextParams())
    showSuccessNotification(t("Announcement has been deleted"))
    await loadAnnouncements()
  } catch (error) {
    console.error("Error deleting all announcements", error)
    showErrorNotification(getErrorMessage(error))
  } finally {
    isManaging.value = false
  }
}

async function loadAnnouncements() {
  isLoading.value = true
  announcements.value = []
  authors.value = []
  selectedAnnouncements.value = []
  canManage.value = false
  canDeleteAll.value = false

  try {
    const response = await announcementService.getList(getContextParams())
    announcements.value = Array.isArray(response.items) ? response.items : []
    authors.value = Array.isArray(response.authors) ? response.authors : []
    canManage.value = Boolean(response.canManage)
    canDeleteAll.value = Boolean(response.canDeleteAll)
  } catch (error) {
    console.error("Error loading announcements", error)
    showErrorNotification(getErrorMessage(error))
  } finally {
    isLoading.value = false
  }
}

onMounted(loadAnnouncements)

useStudentViewRefresh(loadAnnouncements)

watch(() => [route.query.cid, route.query.sid, route.query.gid], loadAnnouncements)
</script>
