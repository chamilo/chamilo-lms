<template>
  <div class="flex flex-col gap-8">
    <SectionHeader :title="t('Session list')">
      <BaseButton
        v-if="viewer.isPlatformAdmin"
        :label="t('Sessions categories list')"
        :route="{ name: 'AdminSessionCategoryList' }"
        icon="folder-generic"
        type="primary-text"
        only-icon
        size="small"
      />
      <BaseButton
        v-if="viewer.isPlatformAdmin"
        :label="t('Subscription sessions in the category')"
        :route="{ name: 'AdminSessionCategoryAssign' }"
        icon="folder-move"
        type="secondary-text"
        only-icon
        size="small"
      />
      <BaseButton
        :label="t('Add a training session')"
        :route="{ name: 'AdminSessionAdd' }"
        icon="plus"
        type="success"
      />
    </SectionHeader>

    <!-- Tabs -->
    <div class="tab-bar">
      <button
        v-for="tab in tabs"
        :key="tab.value"
        :class="['tab-bar__tab', { 'tab-bar__tab--active': listType === tab.value }]"
        @click="switchTab(tab.value)"
      >
        {{ t(tab.label) }}
      </button>
    </div>

    <!-- Search & Filters -->
    <div
      v-if="!hideSearch"
      class="flex flex-col gap-4"
    >
      <form
        class="flex gap-4 items-end"
        @submit.prevent="onSearch"
      >
        <div class="flex flex-col gap-1 flex-1 max-w-md">
          <BaseInputText
            id="session-list-search"
            v-model="keyword"
            name="keyword"
            :label="t('Search sessions')"
            :placeholder="t('Search sessions')"
          />
        </div>
        <div class="w-full max-w-xs">
          <BaseSelect
            id="session-list-category"
            v-model="categoryFilter"
            name="id_category"
            :label="t('Category')"
            :options="categoryOptions"
            filter
            @change="onSearch"
          />
        </div>
        <div
          v-if="viewer.isPlatformAdmin"
          class="w-full max-w-xs"
        >
          <BaseAutocomplete
            id="session-list-course"
            v-model="courseFilter"
            :label="t('Search courses')"
            option-label="title"
            :search="findCourses"
            @item-select="onSearch"
          />
        </div>
        <BaseButton
          :label="t('Search')"
          icon="search"
          is-submit
        />
        <BaseButton
          :label="t('Advanced search')"
          icon="search"
          type="secondary-text"
          @click="isAdvancedSearchVisible = !isAdvancedSearchVisible"
        />
      </form>
      <SessionListConditions
        v-if="isAdvancedSearchVisible"
        v-model="conditions"
        :fields="searchFields"
        @search="onSearch"
      />
    </div>

    <!-- Session table -->
    <BaseTable
      v-model:rows="pageSize"
      v-model:selectedItems="selectedItems"
      :is-loading="isLoading"
      :lazy="true"
      :reorderable-rows="allowOrder && viewer.isPlatformAdmin"
      :text-for-empty="t('No data available')"
      :total-items="total"
      :values="items"
      data-key="id"
      @page="onPage"
      @row-reorder="onRowReorder"
      @sort="onSort"
    >
      <Column
        v-if="allowOrder && viewer.isPlatformAdmin"
        :row-reorder="true"
        header-style="width: 3rem"
      />
      <Column
        header-style="width: 3rem"
        selection-mode="multiple"
      />
      <Column
        :header="t('Title')"
        field="title"
        sortable
      >
        <template #body="{ data }">
          <span
            v-if="data.isChild"
            class="text-gray-90"
          >
            {{ data.title }}
          </span>
          <BaseAppLink
            v-else
            :url="
              data.modernOverview
                ? `/admin/session-overview?id_session=${data.id}`
                : `/main/session/resume_session.php?id_session=${data.id}`
            "
            class="table-link"
          >
            {{ data.title }}
          </BaseAppLink>
        </template>
      </Column>
      <Column
        :header="t('Category')"
        field="categoryName"
        sortable
      />
      <Column
        :header="t('Start date to display')"
        field="displayStartDate"
        sortable
      />
      <Column
        :header="t('End date to display')"
        field="displayEndDate"
        sortable
      />
      <Column
        :header="t('Visibility')"
        field="visibilityLabel"
      />
      <Column
        v-if="showCountUsers"
        :header="t('Users')"
        field="nbrUsers"
        sortable
      >
        <template #body="{ data }">
          <span
            v-if="data.usersLang && Object.keys(data.usersLang).length"
            :title="
              Object.entries(data.usersLang)
                .map(([lang, count]) => `${lang} ${count}`)
                .join(' | ')
            "
            class="cursor-help underline decoration-dotted"
          >
            {{ data.nbrUsers }}
          </span>
          <span v-else>{{ data.nbrUsers }}</span>
        </template>
      </Column>
      <Column
        v-if="showCountUsers"
        :header="t('Tutors')"
        field="tutors"
      >
        <template #body="{ data }">
          <span
            v-if="data.tutors && data.tutors.length"
            class="text-sm"
          >
            {{ data.tutors.join(", ") }}
          </span>
        </template>
      </Column>
      <Column
        :header="t('Session status')"
        field="statusLabel"
      >
        <template #body="{ data }">
          <BaseTag
            :label="t(data.statusLabel)"
            :type="statusType(data.status)"
          />
        </template>
      </Column>
      <Column
        v-for="column in extraFieldColumns"
        :key="column.field"
        :header="column.label"
      >
        <template #body="{ data }">{{ data.extraFields?.[column.field] }}</template>
      </Column>
      <Column
        :header="t('Actions')"
        field="id"
      >
        <template #body="{ data }">
          <div class="flex gap-1 flex-nowrap">
            <BaseButton
              :label="t('Edit')"
              :route="{ name: 'AdminSessionEdit', query: { id_session: String(data.id) } }"
              icon="pencil"
              only-icon
              size="small"
              type="secondary-text"
            />
            <BaseButton
              :label="t('Subscribe users to this session')"
              :to-url="`/admin/session-add-users?id_session=${data.id}`"
              icon="join-group"
              only-icon
              size="small"
              type="primary-text"
            />
            <BaseButton
              :label="t('Add courses to this session')"
              :to-url="`/admin/session-add-courses?id_session=${data.id}`"
              icon="courses"
              only-icon
              size="small"
              type="primary-text"
            />
            <BaseButton
              :label="t('Copy')"
              icon="copy"
              only-icon
              size="small"
              type="primary-text"
              @click="copySession(data.id)"
            />
            <BaseButton
              v-if="allowCopyWithContent"
              :label="t('Copy with session content')"
              icon="copy"
              only-icon
              size="small"
              type="primary-text"
              @click="copySessionWithContent(data.id)"
            />
            <BaseButton
              v-if="viewer.isPlatformAdmin"
              :label="t('Delete')"
              icon="delete"
              only-icon
              size="small"
              type="danger-text"
              @click="confirmDelete([data.id])"
            />
          </div>
        </template>
      </Column>
    </BaseTable>

    <!-- Toolbar below table -->
    <div class="flex items-center gap-4">
      <BaseButton
        :label="t('Refresh')"
        icon="refresh"
        type="tertiary-alternative"
        size="small"
        @click="load"
      />
      <template v-if="selectedItems.length > 0">
        <span class="text-sm text-gray-90">{{ selectedItems.length }} {{ t("selected") }}</span>
        <BaseButton
          v-if="viewer.isPlatformAdmin"
          :label="t('Delete selected')"
          icon="delete"
          type="danger"
          size="small"
          @click="confirmDelete(selectedItems.map((s) => s.id))"
        />
        <BaseButton
          :label="t('Copy selected')"
          icon="copy"
          type="success"
          size="small"
          @click="copyMultiple(selectedItems.map((s) => s.id))"
        />
        <BaseButton
          :label="t('Courses reports')"
          icon="zip-pack"
          type="primary"
          size="small"
          @click="exportCoursesReports(selectedItems.map((s) => s.id))"
        />
        <BaseButton
          :label="t('Export courses reports complete')"
          icon="file-export"
          type="primary"
          size="small"
          @click="exportCoursesReportsComplete(selectedItems.map((s) => s.id))"
        />
      </template>
    </div>
  </div>
</template>

<script setup>
import BaseTag from "../../components/basecomponents/BaseTag.vue"
import { computed, onMounted, reactive, ref } from "vue"
import { onBeforeRouteLeave, useRoute, useRouter } from "vue-router"
import { useI18n } from "vue-i18n"
import { useConfirmation } from "../../composables/useConfirmation"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import baseService from "../../services/baseService"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseSelect from "../../components/basecomponents/BaseSelect.vue"
import BaseAutocomplete from "../../components/basecomponents/BaseAutocomplete.vue"
import SessionListConditions from "../../components/admin/SessionListConditions.vue"
import courseService from "../../services/courseService"

const { t } = useI18n()
const { requireConfirmation } = useConfirmation()
const route = useRoute()
const router = useRouter()

const items = ref([])
const total = ref(0)
const isLoading = ref(false)
const page = ref(1)
const pageSize = ref(20)
const sortField = ref("title")
const sortOrder = ref(1)
const listType = ref("")
const keyword = ref("")
const categoryFilter = ref("")
const courseFilter = ref("")
const isAdvancedSearchVisible = ref(false)
const conditions = ref({ groupOp: "AND", rules: [] })
const searchFields = ref([])
const extraFieldColumns = ref([])
const selectedItems = ref([])
const categories = ref([])
const categoryOptions = computed(() => [
  { value: "", label: t("All categories") },
  ...categories.value.map(({ id, title }) => ({ value: String(id), label: title })),
])
const showCountUsers = ref(false)
const hideSearch = ref(false)
const allowCopyWithContent = ref(false)
const allowOrder = ref(false)
const viewer = reactive({ isPlatformAdmin: false })

const tabs = [
  { label: "All sessions", value: "all" },
  { label: "Active sessions", value: "active" },
  { label: "Closed sessions", value: "close" },
  { label: "Custom list", value: "custom" },
  { label: "Replication", value: "replication" },
]

function isValidTab(value) {
  return tabs.some((tab) => tab.value === value)
}

function statusType(status) {
  switch (status) {
    case 1:
      return "info"
    case 2:
      return "success"
    case 3:
      return "neutral"
    case 4:
      return "danger"
    default:
      return "neutral"
  }
}

// Updating the query once the user has clicked a link would cancel that navigation
let isLeaving = false

onBeforeRouteLeave(() => {
  isLeaving = true
})

async function syncRouteState() {
  if (isLeaving) {
    return
  }

  const nextQuery = {
    ...route.query,
  }

  if (listType.value) {
    nextQuery.list_type = listType.value
  } else {
    delete nextQuery.list_type
  }

  if (categoryFilter.value) {
    nextQuery.id_category = String(categoryFilter.value)
  } else {
    delete nextQuery.id_category
  }

  if (keyword.value) {
    nextQuery.keyword = String(keyword.value)
  } else {
    delete nextQuery.keyword
  }

  await router.replace({
    query: nextQuery,
  })
}

async function load() {
  isLoading.value = true
  try {
    const params = new URLSearchParams({
      page: String(page.value),
      limit: String(pageSize.value),
    })

    if (listType.value) {
      params.set("listType", listType.value)
      params.set("sortField", sortField.value)
      params.set("sortOrder", sortOrder.value === 1 ? "ASC" : "DESC")
    }

    if (keyword.value) {
      params.set("keyword", keyword.value)
    }
    if (categoryFilter.value) {
      params.set("category", categoryFilter.value)
    }
    if (courseFilter.value?.id) {
      params.set("course", String(courseFilter.value.id))
    }
    const rules = conditions.value.rules.filter(({ data }) => data).map(({ field, op, data }) => ({ field, op, data }))
    if (rules.length) {
      params.set("filters", JSON.stringify({ groupOp: conditions.value.groupOp, rules }))
    }

    const data = await baseService.get(`/admin/session-list-data?${params.toString()}`)

    if (data.currentListType && isValidTab(data.currentListType)) {
      if (!listType.value) {
        const defaults = defaultSortForTab(data.currentListType)
        sortField.value = defaults.field
        sortOrder.value = defaults.order
      }
      listType.value = data.currentListType
    }

    items.value = data.items
    total.value = data.total
    showCountUsers.value = data.showCountUsers || false
    hideSearch.value = data.hideSearch || false
    searchFields.value = data.searchFields || []
    extraFieldColumns.value = data.extraFieldColumns || []
    allowCopyWithContent.value = data.allowCopyWithContent || false
    allowOrder.value = data.allowOrder || false
    if (allowOrder.value && sortField.value === "title") {
      sortField.value = "position"
    }
    if (data.viewer) {
      viewer.isPlatformAdmin = data.viewer.isPlatformAdmin
    }
  } catch (e) {
    console.error("Error loading sessions:", e)
  } finally {
    isLoading.value = false
  }
}

function onPage(event) {
  page.value = event.page + 1
  pageSize.value = event.rows
  load()
}

function onSort(event) {
  sortField.value = event.sortField ?? "title"
  sortOrder.value = event.sortOrder ?? 1
  page.value = 1
  load()
}

async function onRowReorder(event) {
  // Reorder the local array using dragIndex/dropIndex
  const reordered = [...items.value]
  const [moved] = reordered.splice(event.dragIndex, 1)
  reordered.splice(event.dropIndex, 0, moved)
  items.value = reordered

  // Compute position offset based on current page
  const start = (page.value - 1) * pageSize.value
  const orderData = reordered.map((item, index) => ({
    id: item.id,
    position: start + index,
  }))

  try {
    const formData = new URLSearchParams()
    formData.set("action", "reorder")
    orderData.forEach((entry, i) => {
      formData.append(`order[${i}][id]`, String(entry.id))
      formData.append(`order[${i}][position]`, String(entry.position))
    })

    // URLSearchParams body makes axios send application/x-www-form-urlencoded.
    await baseService.post("/admin/session-list-data-action", formData)
  } catch (e) {
    console.error("Error saving session order:", e)
  }

  // Reload to get server-confirmed order
  load()
}

async function findCourses(title) {
  const { items } = await baseService.getCollection("/api/courses", { title })

  return items
}

async function onSearch() {
  page.value = 1
  selectedItems.value = []
  await syncRouteState()
  await load()
}

function defaultSortForTab(tab) {
  return tab === "custom" ? { field: "displayStartDate", order: -1 } : { field: "title", order: 1 }
}

async function switchTab(tab) {
  if (!isValidTab(tab) || listType.value === tab) {
    return
  }

  listType.value = tab
  page.value = 1
  keyword.value = ""
  categoryFilter.value = ""
  courseFilter.value = ""
  conditions.value = { groupOp: "AND", rules: [] }
  selectedItems.value = []

  const defaults = defaultSortForTab(tab)
  sortField.value = defaults.field
  sortOrder.value = defaults.order

  await syncRouteState()
  await load()
}

function confirmDelete(ids) {
  requireConfirmation({
    async accept() {
      try {
        const formData = new URLSearchParams()
        formData.set("action", "delete")
        ids.forEach((id) => formData.append("sessionIds[]", String(id)))

        // URLSearchParams body makes axios send application/x-www-form-urlencoded.
        await baseService.post("/admin/session-list-data-action", formData)

        selectedItems.value = []
        await load()
      } catch (e) {
        console.error("Error deleting sessions:", e)
      }
    },
  })
}

function copySession(id) {
  requireConfirmation({ accept: () => performCopy([id]) })
}

function copySessionWithContent(id) {
  requireConfirmation({ accept: () => performCopy([id], "copy_with_content") })
}

function copyMultiple(ids) {
  requireConfirmation({ accept: () => performCopy(ids) })
}

async function performCopy(ids, action = "copy") {
  try {
    const formData = new URLSearchParams()
    formData.set("action", action)
    ids.forEach((id) => formData.append("sessionIds[]", String(id)))

    // URLSearchParams body makes axios send application/x-www-form-urlencoded.
    await baseService.post("/admin/session-list-data-action", formData)

    selectedItems.value = []
    await load()
  } catch (e) {
    console.error("Error copying sessions:", e)
  }
}

async function exportCoursesReports(ids) {
  await submitExportForm(ids, "export_zip")
}

async function exportCoursesReportsComplete(ids) {
  await submitExportForm(ids, "export_csv")
}

async function submitExportForm(ids, action) {
  try {
    const formData = new URLSearchParams()
    formData.set("action", action)
    ids.forEach((id) => formData.append("sessionIds[]", String(id)))

    // URLSearchParams body makes axios send application/x-www-form-urlencoded.
    // validateStatus lets us inspect error bodies (JSON) without axios throwing.
    const response = await baseService.postRaw("/admin/session-list-data-action", formData, {
      responseType: "blob",
      validateStatus: () => true,
    })

    if (response.status < 200 || response.status >= 300) {
      let errorMessage = ""
      try {
        errorMessage = JSON.parse(await response.data.text())?.error
      } catch {
        errorMessage = ""
      }
      alert(errorMessage || t("No data to export"))
      return
    }

    // File download — extract filename from Content-Disposition header
    const disposition = response.headers["content-disposition"] || ""
    const match = disposition.match(/filename="?([^";\n]+)"?/)
    const filename = match ? match[1] : "export"

    const blob = response.data
    const url = URL.createObjectURL(blob)
    const a = document.createElement("a")
    a.href = url
    a.download = filename
    document.body.appendChild(a)
    a.click()
    document.body.removeChild(a)
    URL.revokeObjectURL(url)
  } catch (e) {
    console.error("Export error:", e)
    alert(t("No data to export"))
  }
}

async function handleLegacyAction() {
  const query = route.query
  const action = query.action
  const idChecked = query.idChecked || query.id

  if (!action || !idChecked) {
    return false
  }

  await load()

  const ids = String(idChecked)
    .split(",")
    .map((s) => s.trim())
    .filter(Boolean)

  if (ids.length === 0) {
    return false
  }

  if (action === "copy" || action === "copy_multiple") {
    requireConfirmation({ accept: () => performCopy(ids) })
  } else if (action === "delete" || action === "delete_multiple") {
    requireConfirmation({ accept: () => confirmDeleteDirect(ids) })
  }

  return true
}

async function confirmDeleteDirect(ids) {
  try {
    const formData = new URLSearchParams()
    formData.set("action", "delete")
    ids.forEach((id) => formData.append("sessionIds[]", String(id)))

    // URLSearchParams body makes axios send application/x-www-form-urlencoded.
    await baseService.post("/admin/session-list-data-action", formData)

    selectedItems.value = []
    await load()
  } catch (e) {
    console.error("Error deleting sessions:", e)
  }
}

onMounted(async () => {
  // Read URL query params for backward compatibility with legacy links
  const query = route.query

  if (query.list_type && isValidTab(String(query.list_type))) {
    listType.value = String(query.list_type)
    const defaults = defaultSortForTab(listType.value)
    sortField.value = defaults.field
    sortOrder.value = defaults.order
  }
  if (query.id_category) {
    categoryFilter.value = String(query.id_category)
  }
  if (query.keyword) {
    keyword.value = String(query.keyword)
  }

  if (Number(query.course_id) > 0) {
    try {
      courseFilter.value = await courseService.findById(Number(query.course_id))
    } catch (e) {
      console.error("Error loading the course:", e)
    }
  }

  // Load session categories for the filter dropdown
  try {
    const catData = await baseService.get(
      "/admin/session-category-data/assignment/0",
      { cid: 0, sid: 0, gid: 0 },
      { skipCourseContext: true },
    )
    categories.value = catData.categories || []
  } catch (e) {
    console.error("Error loading categories:", e)
  }

  // Handle legacy action params (?action=copy&idChecked=X or ?action=delete&idChecked=X)
  const handled = await handleLegacyAction()
  if (!handled) {
    await load()
    await syncRouteState()
  }
})
</script>
