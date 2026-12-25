<template>
  <section class="space-y-6">
    <SectionHeader :title="t('Groups')">
      <BaseButton
        v-if="canManageCourse"
        :label="t('Create new group(s)')"
        :route="childRoute('CourseGroupCreate')"
        icon="plus"
        type="success"
      />
      <BaseButton
        v-if="canCreateCategory"
        :label="t('Add category')"
        :route="childRoute('CourseGroupCategoryCreate')"
        icon="folder-plus"
        only-icon
        type="success-text"
      />
      <BaseButton
        v-if="defaultCategoryId > 0"
        :label="t('Edit settings')"
        :route="categoryRoute(defaultCategoryId)"
        icon="settings"
        only-icon
        type="secondary-text"
      />
      <BaseButton
        v-if="canManageCourse"
        :label="t('Import')"
        :route="childRoute('CourseGroupImport')"
        icon="import"
        only-icon
        type="success-text"
      />
      <BaseButton
        v-if="canManageCourse && categories.length > 0"
        :label="t('Groups overview')"
        :route="childRoute('CourseGroupOverview')"
        icon="view-gallery"
        only-icon
        type="primary-text"
      />
      <BaseButton
        v-if="canManageCourse"
        :label="t('CSV export')"
        icon="file-delimited-outline"
        only-icon
        type="primary-text"
        @click="download(csvExportUrl)"
      />
      <BaseButton
        v-if="canManageCourse"
        :label="t('Excel export')"
        icon="file-excel"
        only-icon
        type="primary-text"
        @click="download(xlsxExportUrl)"
      />
      <BaseButton
        v-if="canManageCourse"
        :label="t('Export to PDF')"
        icon="file-pdf"
        only-icon
        type="primary-text"
        @click="download(pdfExportUrl)"
      />
      <BaseButton
        :label="searchVisible ? t('Hide search') : t('Search')"
        :icon="searchVisible ? 'close' : 'search'"
        only-icon
        type="primary-text"
        @click="searchVisible = !searchVisible"
      />
    </SectionHeader>

    <CourseUserTabs
      v-if="showSubscriptionTabs"
      active="groups"
      :show-classes="showClasses"
    />

    <form
      v-if="searchVisible"
      class="mb-6 flex flex-wrap items-start gap-4"
      @submit.prevent="applySearch"
    >
      <div class="flex-1">
        <BaseInputText
          id="course-group-search"
          v-model="searchDraft"
          :label="t('Search groups')"
          name="search"
        />
      </div>
      <BaseButton
        :is-loading="loading"
        :label="t('Search')"
        icon="search"
        is-submit
        type="primary"
      />
      <BaseButton
        :label="t('Clear search')"
        icon="close"
        type="tertiary-alternative"
        @click="clearSearch"
      />
    </form>

    <div
      v-if="selectedGroupIds.length > 0 && canManageCourse"
      class="flex flex-wrap items-center justify-between gap-3"
    >
      <strong>{{ t("{0} groups selected", [selectedGroupIds.length]) }}</strong>
      <div class="flex flex-wrap gap-2">
        <BaseButton
          :label="t('Fill selected groups')"
          icon="join-group"
          size="small"
          type="success"
          @click="confirmBulk('fill')"
        />
        <BaseButton
          :label="t('Empty selected groups')"
          icon="delete-multiple-user"
          size="small"
          type="secondary"
          @click="confirmBulk('empty')"
        />
        <BaseButton
          :label="t('Delete selected groups')"
          icon="delete"
          size="small"
          type="danger"
          @click="confirmBulk('delete')"
        />
      </div>
    </div>

    <div
      v-if="!loading && categories.length === 0"
      class="py-6 text-center text-gray-90"
    >
      {{ t("No groups found") }}
    </div>

    <article
      v-for="(category, categoryIndex) in categories"
      :key="category.id"
    >
      <SectionHeader
        :show-student-view-button="false"
        :title="t(category.title)"
        size="3"
      >
        <template v-if="category.id > 0 && canManageCourse">
          <BaseButton
            :label="t('Create new group(s)')"
            :route="createGroupInCategoryRoute(category.id)"
            icon="plus"
            only-icon
            size="small"
            type="success-text"
          />
          <BaseButton
            v-if="category.canEdit"
            :label="t('Edit')"
            :route="categoryRoute(category.id)"
            icon="pencil"
            only-icon
            size="small"
            type="secondary-text"
          />
          <BaseButton
            v-if="categoryIndex > 0 && categories[categoryIndex - 1].id > 0"
            :label="t('Move up')"
            icon="arrow-up"
            only-icon
            size="small"
            type="secondary-text"
            @click="moveCategory(category.id, categories[categoryIndex - 1].id)"
          />
          <BaseButton
            v-if="categoryIndex < categories.length - 1 && categories[categoryIndex + 1].id > 0"
            :label="t('Move down')"
            icon="arrow-down"
            only-icon
            size="small"
            type="secondary-text"
            @click="moveCategory(category.id, categories[categoryIndex + 1].id)"
          />
          <BaseButton
            v-if="category.canDelete"
            :label="t('Delete')"
            icon="delete"
            only-icon
            size="small"
            type="danger-text"
            @click="confirmDeleteCategory(category)"
          />
        </template>
      </SectionHeader>
      <p
        v-if="category.description"
        class="mb-4 text-body-2 text-gray-90"
      >
        {{ category.description }}
      </p>

      <BaseTable
        :is-loading="loading"
        :text-for-empty="t('No groups found')"
        :total-items="category.groups.length"
        :values="category.groups"
        data-key="id"
      >
        <Column
          v-if="canManageCourse"
          class="w-12"
        >
          <template #body="{ data }">
            <BaseCheckbox
              :id="`group-${data.id}`"
              v-model="selectedGroupIds"
              :aria-label="t('Select group')"
              :value="data.id"
              label=""
              name="groups"
            />
          </template>
        </Column>
        <Column
          field="title"
          :header="t('Group name')"
        >
          <template #body="{ data }">
            <BaseAppLink
              v-if="data.canBrowse"
              class="table-link"
              :to="groupRoute(data.id)"
            >
              {{ data.title }}
            </BaseAppLink>
            <span
              v-else
              class="font-semibold text-gray-90"
            >
              {{ data.title }}
            </span>
            <p
              v-if="data.description"
              class="mt-1 text-caption text-gray-90"
            >
              {{ data.description }}
            </p>
            <BaseTag
              v-if="data.linkedToClass"
              :label="data.linkedClassTitle"
              class="mt-1"
              type="info"
            />
          </template>
        </Column>
        <Column
          field="membersLabel"
          :header="t('Members')"
        />
        <Column
          field="tutorsLabel"
          :header="t('Tutors')"
        >
          <template #body="{ data }">
            <span v-if="!data.tutors?.length">-</span>
            <template v-else>
              <span
                v-for="(tutor, index) in data.tutors"
                :key="`${data.id}-${tutor.username || index}`"
              >
                <BaseAppLink
                  v-if="tutor.email"
                  class="table-link"
                  :url="`mailto:${tutor.email}`"
                  :title="t('Login: {0}', [tutor.username])"
                >
                  {{ tutor.name }}
                </BaseAppLink>
                <span
                  v-else
                  :title="tutor.username ? t('Login: {0}', [tutor.username]) : ''"
                >
                  {{ tutor.name }}
                </span>
                <span v-if="index < data.tutors.length - 1">, </span>
              </span>
            </template>
          </template>
        </Column>
        <Column :header="t('Status')">
          <template #body="{ data }">
            <BaseTag
              :label="data.status ? t('Visible') : t('Invisible')"
              :type="data.status ? 'success' : 'neutral'"
            />
          </template>
        </Column>
        <Column :header="t('Detail')">
          <template #body="{ data }">
            <div class="flex flex-wrap items-center justify-center gap-1">
              <BaseButton
                :label="t('Group area')"
                :route="groupRoute(data.id)"
                icon="view-gallery"
                only-icon
                size="small"
                type="primary-text"
              />
              <BaseButton
                v-if="canManageCourse"
                :label="t('Excel export')"
                icon="file-excel"
                only-icon
                size="small"
                type="primary-text"
                @click="downloadGroupExport(data.id)"
              />
              <BaseButton
                v-if="data.canManage"
                :label="t('Edit')"
                :route="editGroupRoute(data.id)"
                icon="pencil"
                only-icon
                size="small"
                type="secondary-text"
              />
              <BaseButton
                v-if="data.canManage"
                :label="t('Members')"
                :route="membersRoute(data.id, 'members')"
                icon="join-group"
                only-icon
                size="small"
                type="primary-text"
              />
              <BaseButton
                v-if="data.canManage"
                :label="t('Tutors')"
                :route="membersRoute(data.id, 'tutors')"
                icon="human-male-board"
                only-icon
                size="small"
                type="primary-text"
              />
              <BaseButton
                v-if="data.canManage"
                :label="data.status ? t('Make invisible') : t('Make visible')"
                :icon="data.status ? 'eye-off' : 'eye-on'"
                only-icon
                size="small"
                type="secondary-text"
                @click="toggleVisibility(data)"
              />
              <BaseButton
                v-if="data.canSelfRegister"
                :label="t('Add me to this group')"
                icon="user-add"
                only-icon
                size="small"
                type="success-text"
                @click="selfAction(data, 'self-register')"
              />
              <BaseButton
                v-if="data.canSelfUnregister"
                :label="t('Unsubscribe me from this group.')"
                icon="user-delete"
                only-icon
                size="small"
                type="danger-text"
                @click="selfAction(data, 'self-unregister')"
              />
              <BaseButton
                v-if="data.canManage"
                :label="t('Fill group')"
                icon="join-group"
                only-icon
                size="small"
                type="success-text"
                @click="confirmSingle(data, 'fill')"
              />
              <BaseButton
                v-if="data.canManage"
                :label="t('Empty group')"
                icon="delete-multiple-user"
                only-icon
                size="small"
                type="secondary-text"
                @click="confirmSingle(data, 'empty')"
              />
              <BaseButton
                v-if="data.canManage"
                :label="t('Delete')"
                icon="delete"
                only-icon
                size="small"
                type="danger-text"
                @click="confirmSingle(data, 'delete')"
              />
            </div>
          </template>
        </Column>
      </BaseTable>
    </article>
  </section>
</template>

<script setup>
import { onMounted, ref } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute } from "vue-router"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import { useConfirmation } from "../../composables/useConfirmation"
import courseGroupService from "../../services/courseGroupService"
import { useRouteCourseContext } from "../../composables/useRouteCourseContext"
import { useStudentViewRefresh } from "../../composables/useStudentViewRefresh"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import BaseTag from "../../components/basecomponents/BaseTag.vue"
import BaseCheckbox from "../../components/basecomponents/BaseCheckbox.vue"
import CourseUserTabs from "../../components/courseUser/CourseUserTabs.vue"
import { useNotification } from "../../composables/notification"

const { t } = useI18n()
const { showErrorNotification, showSuccessNotification } = useNotification()
const route = useRoute()
const { requireConfirmation } = useConfirmation()
const { cid, sid, contextQuery } = useRouteCourseContext()

const categories = ref([])
const loading = ref(false)
const saving = ref(false)
const canManageCourse = ref(false)
const canCreateCategory = ref(false)
const defaultCategoryId = ref(0)
const showSubscriptionTabs = ref(false)
const showClasses = ref(false)
const csvExportUrl = ref("")
const xlsxExportUrl = ref("")
const pdfExportUrl = ref("")
const searchVisible = ref(false)
const searchDraft = ref("")
const activeSearch = ref("")
const selectedGroupIds = ref([])

function requestParams() {
  return { cid: cid.value, sid: sid.value, search: activeSearch.value }
}

function childRoute(name, params = {}) {
  return { name, params: { ...route.params, ...params }, query: contextQuery.value }
}

function groupRoute(groupId) {
  return { ...childRoute("CourseGroupDetail", { groupId }), query: { ...contextQuery.value, gid: groupId } }
}

function editGroupRoute(groupId) {
  return { ...childRoute("CourseGroupEdit", { groupId }), query: { ...contextQuery.value, gid: groupId } }
}

function membersRoute(groupId, mode) {
  return {
    ...childRoute(mode === "tutors" ? "CourseGroupTutors" : "CourseGroupMembers", { groupId }),
    query: { ...contextQuery.value, gid: groupId },
  }
}

function categoryRoute(categoryId) {
  return childRoute("CourseGroupCategoryEdit", { categoryId })
}

function createGroupInCategoryRoute(categoryId) {
  return {
    ...childRoute("CourseGroupCreate"),
    query: { ...contextQuery.value, categoryId },
  }
}

async function loadGroups() {
  loading.value = true
  try {
    const response = await courseGroupService.getList(requestParams())
    categories.value = response.categories || []
    canManageCourse.value = Boolean(response.canManageCourse)
    canCreateCategory.value = Boolean(response.canCreateCategory)
    defaultCategoryId.value = Number(response.defaultCategoryId || 0)
    showSubscriptionTabs.value = Boolean(response.showSubscriptionTabs)
    showClasses.value = Boolean(response.showClasses)
    csvExportUrl.value = response.csvExportUrl || ""
    xlsxExportUrl.value = response.xlsxExportUrl || ""
    pdfExportUrl.value = response.pdfExportUrl || ""
    selectedGroupIds.value = []
  } catch (error) {
    console.error("[CourseGroup] Failed to load groups", error)
    showErrorNotification(error?.response?.data?.detail || error?.message || t("An error occurred"))
  } finally {
    loading.value = false
  }
}

async function runAction(name, payload = {}) {
  if (saving.value) return
  saving.value = true
  try {
    const response = await courseGroupService.action(name, payload, requestParams())
    showSuccessNotification(response.message ? t(response.message) : t("Updated"))
    await loadGroups()
  } catch (error) {
    console.error(`[CourseGroup] Action ${name} failed`, error)
    showErrorNotification(error?.response?.data?.detail || error?.message || t("An error occurred"))
  } finally {
    saving.value = false
  }
}

function confirmBulk(action) {
  requireConfirmation({
    message: t("Please confirm your choice"),
    accept: () => runAction(action, { groupIds: selectedGroupIds.value }),
  })
}

function confirmSingle(group, action) {
  requireConfirmation({
    message: t("Please confirm your choice"),
    accept: () => runAction(action, { groupIds: [group.id] }),
  })
}

function confirmDeleteCategory(category) {
  requireConfirmation({
    message: t("Please confirm your choice"),
    accept: () => runAction("delete-category", { categoryId: category.id }),
  })
}

function moveCategory(categoryId, otherCategoryId) {
  if (otherCategoryId <= 0) return
  runAction("move-category", { categoryId, otherCategoryId })
}

function toggleVisibility(group) {
  runAction("toggle-visibility", { groupId: group.id, visible: !group.status })
}

function selfAction(group, action) {
  runAction(action, { groupId: group.id })
}

function applySearch() {
  activeSearch.value = searchDraft.value.trim()
  loadGroups()
}

function clearSearch() {
  searchDraft.value = ""
  activeSearch.value = ""
  loadGroups()
}

function download(url) {
  if (url) window.location.assign(url)
}

function downloadGroupExport(groupId) {
  if (!xlsxExportUrl.value) return
  const separator = xlsxExportUrl.value.includes("?") ? "&" : "?"
  window.location.assign(`${xlsxExportUrl.value}${separator}groupId=${groupId}`)
}

onMounted(loadGroups)

useStudentViewRefresh(loadGroups)
</script>
