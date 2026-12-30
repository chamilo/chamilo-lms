<template>
  <section class="space-y-6">
    <SectionHeader :title="t('Classes')">
      <BaseButton
        :label="isRegisteredView ? t('Browse available classes') : t('Back to linked classes')"
        :icon="isRegisteredView ? 'plus' : 'back'"
        only-icon
        :type="isRegisteredView ? 'success' : 'tertiary-alternative-text'"
        @click="toggleView"
      />
    </SectionHeader>

    <CourseUserTabs active="classes" />

    <form
      v-if="!isRegisteredView"
      @submit.prevent="applySearch"
    >
      <div class="flex flex-col gap-3 md:flex-row md:items-start">
        <BaseSelect
          id="course-class-group-filter"
          v-model="groupFilterDraft"
          :label="t('Groups')"
          name="group_filter"
          :options="groupFilterOptions"
        />
        <div class="flex-1">
          <BaseInputText
            id="course-class-search"
            v-model="searchDraft"
            :label="t('Search')"
            name="keyword"
          />
        </div>
        <div class="flex flex-wrap gap-2 md:pt-1">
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
        </div>
      </div>
    </form>

    <BaseMessage
      v-if="informationMessage"
      type="info"
    >
      {{ t(informationMessage) }}
    </BaseMessage>

    <BaseTable
      v-model:rows="itemsPerPage"
      :is-loading="loading"
      lazy
      :text-for-empty="
        isRegisteredView
          ? t('No classes are currently linked to this course.')
          : t('No available classes were found for this course.')
      "
      :total-items="totalItems"
      :values="classes"
      data-key="id"
      @page="onPage"
      @sort="onSort"
    >
      <Column
        field="title"
        :header="t('Name')"
        sortable
      />

      <Column
        field="users"
        :header="t('Users')"
        sortable
      >
        <template #body="{ data }">
          <BaseAppLink
            v-if="data.usersUrl"
            class="table-link"
            :url="data.usersUrl"
          >
            {{ data.users }}
          </BaseAppLink>
          <span v-else>{{ data.users }}</span>
        </template>
      </Column>

      <Column
        field="status"
        :header="t('Status')"
        sortable
      >
        <template #body="{ data }">
          {{ data.status ? t(data.status) : "-" }}
        </template>
      </Column>

      <Column
        field="groupType"
        :header="t('Type')"
        sortable
      >
        <template #body="{ data }">
          <BaseTag
            :label="t(data.groupTypeLabel)"
            :type="data.groupType === SOCIAL_GROUP ? 'success' : 'info'"
          />
        </template>
      </Column>

      <Column :header="t('Detail')">
        <template #body="{ data }">
          <div class="flex items-center justify-center gap-2">
            <BaseButton
              v-if="data.isRegistered"
              :label="t('Overview students subscribed to the class')"
              icon="list"
              only-icon
              size="small"
              :to-url="data.overviewUrl"
              type="primary-text"
            />
            <BaseButton
              v-if="data.statisticsUrl"
              :label="t('Statistics')"
              icon="tracking"
              only-icon
              size="small"
              :to-url="data.statisticsUrl"
              type="primary-text"
            />
            <BaseButton
              v-if="data.canRemoveOnly"
              :label="t('Remove the class without removing students')"
              icon="restore"
              only-icon
              size="small"
              type="secondary-text"
              @click="confirmRemoveOnly(data)"
            />
            <BaseButton
              v-if="data.canRemove"
              :label="t('Remove')"
              icon="delete"
              only-icon
              size="small"
              type="danger-text"
              @click="confirmRemove(data)"
            />
            <BaseButton
              v-if="data.canAdd"
              :label="t('Add')"
              icon="plus"
              only-icon
              size="small"
              type="success-text"
              @click="addClass(data)"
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
import { useRoute, useRouter } from "vue-router"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseSelect from "../../components/basecomponents/BaseSelect.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import { useConfirmation } from "../../composables/useConfirmation"
import courseClassService from "../../services/courseClassService"
import { useRouteCourseContext } from "../../composables/useRouteCourseContext"
import { useStudentViewRefresh } from "../../composables/useStudentViewRefresh"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import CourseUserTabs from "../../components/courseUser/CourseUserTabs.vue"
import BaseTag from "../../components/basecomponents/BaseTag.vue"
import BaseMessage from "../../components/basecomponents/BaseMessage.vue"
import { useNotification } from "../../composables/notification"

const REGISTERED = "registered"
const AVAILABLE = "not_registered"
const CLASS_GROUP = 0
const SOCIAL_GROUP = 1

const { t } = useI18n()
const { showErrorNotification, showSuccessNotification } = useNotification()
const route = useRoute()
const router = useRouter()
const { requireConfirmation } = useConfirmation()
const { cid, sid, gid, contextQuery } = useRouteCourseContext()

const classes = ref([])
const totalItems = ref(0)
const loading = ref(false)
const saving = ref(false)
const informationMessage = ref("")
const groupsUrl = ref("")
const page = ref(1)
const itemsPerPage = ref(20)
const sortField = ref("title")
const sortOrder = ref("asc")
const searchDraft = ref("")
const activeSearch = ref("")
const groupFilterDraft = ref(CLASS_GROUP)
const activeGroupFilter = ref(CLASS_GROUP)

const currentView = computed(() => (route.query.view === AVAILABLE ? AVAILABLE : REGISTERED))
const isRegisteredView = computed(() => currentView.value === REGISTERED)
const groupFilterOptions = computed(() => [
  { label: t("All"), value: -1 },
  { label: t("Social groups"), value: SOCIAL_GROUP },
  { label: t("Classes"), value: CLASS_GROUP },
])

function requestParams() {
  return {
    cid: cid.value,
    sid: sid.value,
    gid: gid.value,
    view: currentView.value,
    groupFilter: activeGroupFilter.value,
    search: activeSearch.value,
    page: page.value,
    itemsPerPage: itemsPerPage.value,
    sort: sortField.value,
    order: sortOrder.value,
  }
}

async function loadClasses() {
  loading.value = true

  try {
    const response = await courseClassService.getList(requestParams())
    classes.value = response.items || []
    totalItems.value = Number(response.totalItems || 0)
    groupsUrl.value = response.groupsUrl || ""
    informationMessage.value = response.information || ""
  } catch (error) {
    console.error("[CourseClass] Failed to load classes", error)
    showErrorNotification(error?.response?.data?.detail || error?.message || t("An error occurred"))
  } finally {
    loading.value = false
  }
}

function toggleView() {
  page.value = 1
  activeSearch.value = ""
  searchDraft.value = ""
  router.push({
    name: "CourseUserClasses",
    params: route.params,
    query: { ...contextQuery.value, view: isRegisteredView.value ? AVAILABLE : REGISTERED },
  })
}

function applySearch() {
  activeSearch.value = searchDraft.value.trim()
  activeGroupFilter.value = Number(groupFilterDraft.value)
  page.value = 1
  loadClasses()
}

function clearSearch() {
  searchDraft.value = ""
  activeSearch.value = ""
  groupFilterDraft.value = CLASS_GROUP
  activeGroupFilter.value = CLASS_GROUP
  page.value = 1
  loadClasses()
}

function onPage(event) {
  page.value = Number(event.page || 0) + 1
  itemsPerPage.value = Number(event.rows || itemsPerPage.value)
  loadClasses()
}

function onSort(event) {
  sortField.value = event.sortField || "title"
  sortOrder.value = Number(event.sortOrder) < 0 ? "desc" : "asc"
  loadClasses()
}

async function runAction(action, usergroup) {
  if (saving.value) {
    return
  }

  saving.value = true

  try {
    const response = await action(usergroup.id, requestParams())
    showSuccessNotification(response.message ? t(response.message) : t("Updated"))
    await loadClasses()
  } catch (error) {
    console.error("[CourseClass] Failed to update class relation", error)
    showErrorNotification(error?.response?.data?.detail || error?.message || t("An error occurred"))
  } finally {
    saving.value = false
  }
}

function addClass(usergroup) {
  runAction(courseClassService.add, usergroup)
}

function confirmRemove(usergroup) {
  requireConfirmation({
    message: t("Are you sure you want to remove the class?"),
    accept: () => runAction(courseClassService.remove, usergroup),
  })
}

function confirmRemoveOnly(usergroup) {
  requireConfirmation({
    message: t("Are you sure you want to remove the class without removing users?"),
    accept: () => runAction(courseClassService.removeOnly, usergroup),
  })
}

watch(currentView, () => {
  page.value = 1
  loadClasses()
})

onMounted(loadClasses)

useStudentViewRefresh(loadClasses)
</script>
