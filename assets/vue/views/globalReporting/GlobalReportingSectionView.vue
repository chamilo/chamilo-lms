<template>
  <div class="space-y-5 pb-8">
    <GlobalReportingToolbar
      :title="t(report.title || title)"
      :icon="SECTION_ICONS[section]"
      :show-print="isSessionList ? report.total > 0 : !isMyProgress"
      :show-csv="isSessionList && report.total > 0 && report.meta.canExportCsv"
      :csv-loading="exportFormat === 'csv'"
      @print="printReport"
      @export-csv="downloadExport('csv')"
    />

    <section
      v-if="showAdminReports"
      class="rounded-xl border border-gray-25 bg-white p-4 shadow-sm"
    >
      <h1 class="mb-4 text-xl font-semibold">{{ t("Admin view") }}</h1>
      <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
        <BaseButton
          v-for="action in adminReportActions"
          :key="action.route.name"
          :label="t(action.label)"
          :icon="action.icon"
          type="primary-alternative"
          :route="action.route"
        />
      </div>
    </section>

    <div
      v-if="report.meta.importUsersUrl"
      class="no-print"
    >
      <BaseButton
        :label="t('Import users list')"
        icon="import"
        type="success"
        :to-url="report.meta.importUsersUrl"
      />
    </div>

    <section
      v-if="showFilters"
      class="no-print"
      :class="{ 'rounded-xl border border-gray-25 bg-white p-4 shadow-sm': isFramed }"
    >
      <div :class="filterLayoutClass">
        <div
          v-if="report.meta.supportsKeyword !== false"
          :class="keywordColumnClass"
        >
          <BaseInputText
            id="global-reporting-keyword"
            v-model="filters.keyword"
            :label="t('Keyword')"
            name="keyword"
            @keyup.enter="applyFilters"
          />
        </div>

        <div
          v-if="report.meta.supportsSession"
          :class="keywordColumnClass"
        >
          <BaseSelect
            id="global-reporting-session"
            v-model="filters.sessionId"
            :label="t('Session')"
            :options="sessionOptions"
            allow-clear
            name="sessionId"
          />
        </div>

        <div
          v-if="report.meta.supportsUserStatus"
          class="lg:col-span-2"
        >
          <BaseSelect
            id="global-reporting-user-status"
            v-model="filters.status"
            :label="t('Status')"
            :options="userStatusOptions"
            allow-clear
            name="status"
          />
        </div>

        <div
          v-if="report.meta.supportsActive"
          class="lg:col-span-2"
        >
          <BaseSelect
            id="global-reporting-active"
            v-model="filters.active"
            :label="t('Active')"
            :options="activeOptions"
            allow-clear
            name="active"
          />
        </div>

        <div
          v-if="report.meta.supportsInactiveDays"
          class="lg:col-span-2"
        >
          <BaseSelect
            id="global-reporting-sleeping-days"
            v-model="filters.sleepingDays"
            :label="t('Inactive days')"
            :options="inactiveDayOptions"
            allow-clear
            name="sleepingDays"
          />
        </div>

        <div
          v-if="report.meta.supportsDateRange"
          class="lg:col-span-2"
        >
          <BaseCalendar
            id="global-reporting-start-date"
            v-model="startDateValue"
            :label="t('Start date')"
            name="startDate"
          />
        </div>

        <div
          v-if="report.meta.supportsDateRange"
          class="lg:col-span-2"
        >
          <BaseCalendar
            id="global-reporting-end-date"
            v-model="endDateValue"
            :label="t('End date')"
            name="endDate"
          />
        </div>

        <div
          v-for="field in report.meta.userFieldFilters || []"
          :key="field.key"
          class="lg:col-span-3"
        >
          <BaseInputText
            :id="`global-reporting-${field.key}`"
            v-model="filters.userFields[field.key]"
            :label="t(field.label)"
            :name="field.key"
            @keyup.enter="applyFilters"
          />
        </div>

        <div :class="filterActionsClass">
          <BaseButton
            :label="t('Search')"
            icon="search"
            type="primary"
            @click="applyFilters"
          />
          <BaseButton
            v-if="report.meta.supportsReset !== false"
            :label="t('Reset')"
            icon="refresh"
            type="tertiary-alternative"
            @click="resetFilters"
          />
          <BaseButton
            v-if="showFilterCsv"
            :label="t('Export to CSV')"
            icon="file-delimited-outline"
            only-icon
            type="primary-alternative"
            :is-loading="exportFormat === 'csv'"
            @click="downloadExport('csv')"
          />
          <BaseButton
            v-if="showFilterXlsx"
            :label="t('Export to XLS')"
            icon="file-excel"
            only-icon
            type="primary-alternative"
            :is-loading="exportFormat === 'xlsx'"
            @click="downloadExport('xlsx')"
          />
        </div>
      </div>
    </section>

    <section
      v-if="showSummary"
      class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4"
    >
      <article
        v-for="card in report.summary"
        :key="card.key"
        class="rounded-xl border border-gray-25 bg-white p-4 shadow-sm"
      >
        <div class="text-body-2 text-gray-90">{{ t(card.label) }}</div>
        <div class="mt-2 text-2xl font-semibold text-gray-90">{{ formatSummary(card) }}</div>
      </article>
    </section>

    <section
      v-if="isMyProgress && report.meta.careers?.length"
      id="global-reporting-careers"
      class="rounded-xl border border-gray-25 bg-white shadow-sm"
    >
      <header class="border-b border-gray-25 p-4">
        <h2 class="text-lg font-semibold">{{ t("Careers") }}</h2>
      </header>
      <div class="overflow-x-auto p-4">
        <BaseTable
          :values="report.meta.careers"
          :total-items="report.meta.careers.length"
          data-key="id"
        >
          <Column
            field="title"
            :header="t('Career')"
          />
          <Column :header="t('Diagram')">
            <template #body="{ data }">
              <BaseAppLink
                v-if="data.diagramUrl"
                :to="data.diagramUrl"
                class="table-link"
              >
                {{ t("Diagram") }}
              </BaseAppLink>
              <span v-else>{{ t("No data available") }}</span>
            </template>
          </Column>
        </BaseTable>
      </div>
    </section>

    <EmptyState
      v-if="awaitsSession"
      icon="sessions"
      :summary="t('Please select a session')"
    />

    <section
      v-else
      :class="{ 'rounded-xl border border-gray-25 bg-white shadow-sm': isFramed }"
    >
      <header
        v-if="!isListPage && !isMyProgress"
        class="flex flex-wrap items-center gap-3"
        :class="isFramed ? 'border-b border-gray-25 p-4' : 'pb-2'"
      >
        <p
          v-if="report.meta.user"
          class="text-body-2 text-gray-90"
        >
          {{ report.meta.user.firstname }} {{ report.meta.user.lastname }} · {{ report.meta.user.username }}
        </p>
        <span class="ms-auto text-body-2 text-gray-90"> {{ report.total }} {{ t("Results") }} </span>
      </header>

      <div
        class="overflow-x-auto"
        :class="{ 'p-4': isFramed }"
      >
        <div
          v-if="showTableSkeleton"
          aria-busy="true"
        >
          <Skeleton height="2.5625rem" />
          <div
            v-for="row in SESSION_LIST_SKELETON.rows"
            :key="`row-skeleton-${row}`"
            :style="{ height: `${SESSION_LIST_SKELETON.rowHeight}px` }"
            class="flex items-center border-b border-gray-25"
          >
            <div
              v-for="(width, col) in SESSION_LIST_SKELETON.columns"
              :key="`cell-skeleton-${row}-${col}`"
              :style="{ width: `${width}%` }"
              class="px-2"
            >
              <Skeleton
                height="1rem"
                width="70%"
              />
            </div>
          </div>
          <div
            :style="{ height: `${SESSION_LIST_SKELETON.paginatorHeight}px` }"
            class="flex items-center justify-center"
          >
            <Skeleton
              height="2.5rem"
              width="18.375rem"
            />
          </div>
        </div>
        <BaseTable
          v-else
          v-model:rows="filters.itemsPerPage"
          v-model:sort-field="filters.sort"
          v-model:sort-order="sortOrder"
          :values="report.items"
          :total-items="report.total"
          :is-loading="loading"
          :lazy="true"
          data-key="id"
          :row-class="reportRowClass"
          :text-for-empty="emptyTableText"
          :aria-busy="loading ? 'true' : undefined"
          :style="tableLoadingStyle"
          @page="onPage"
          @sort="onSort"
        >
          <!--
            No v-if here: Vue keys a v-if branch, and the DataTable then registers the body columns a second time.
            Without groups, the type is not "header", so the table keeps its plain header.
          -->
          <ColumnGroup :type="hasColumnGroups ? 'header' : 'none'">
            <Row>
              <Column
                v-for="cell in groupHeaderCells"
                :key="cell.key"
                :rowspan="cell.rowspan"
                :colspan="cell.colspan"
                :header-class="cell.group ? 'border-l border-gray-25 !text-center' : undefined"
              >
                <template #header>
                  <span
                    v-if="cell.group"
                    :title="cell.title"
                    class="w-full whitespace-nowrap text-center"
                  >
                    {{ cell.group }}
                  </span>
                  <span v-else>{{ t(cell.column.label) }}</span>
                </template>
              </Column>
            </Row>
            <Row>
              <Column
                v-for="column in groupedColumns"
                :key="column.key"
                :header="t(column.label)"
                :header-class="groupStartKeys.has(column.key) ? 'border-l border-gray-25' : undefined"
              />
            </Row>
          </ColumnGroup>
          <Column
            v-for="column in report.columns"
            :key="column.key"
            :field="column.key"
            :sortable="Boolean(column.sortable)"
            :body-class="groupStartKeys.has(column.key) ? 'border-l border-gray-25' : undefined"
          >
            <template #header>
              <span class="inline-flex items-center gap-1">
                <span>{{ t(column.label) }}</span>
                <BaseIcon
                  v-if="column.help"
                  icon="information"
                  size="small"
                  :title="t(column.help)"
                />
              </span>
            </template>
            <template #body="{ data }">
              <BaseAppLink
                v-if="column.type === 'session-title'"
                :to="sessionCoursesRoute(data)"
                class="table-link"
              >
                {{ data[column.key] }}
              </BaseAppLink>
              <span v-else-if="column.type === 'session-date-range'">
                {{ formatSessionDateRange(data.startDate, data.endDate) }}
              </span>
              <div
                v-else-if="column.type === 'session-actions'"
                class="flex items-center gap-1"
              >
                <BaseButton
                  :label="t('Certificate of achievement')"
                  icon="file-pdf"
                  only-icon
                  size="small"
                  type="primary-text"
                  :to-url="data.achievementPdfUrl"
                />
                <BaseButton
                  :label="t('Assignments report')"
                  icon="file-text"
                  only-icon
                  size="small"
                  type="primary-text"
                  :route="sessionAssignmentsRoute(data)"
                />
                <BaseButton
                  :label="t('Details')"
                  icon="next"
                  only-icon
                  size="small"
                  type="primary-text"
                  :route="sessionCoursesRoute(data)"
                />
              </div>
              <BaseAppLink
                v-else-if="column.type === 'course-home'"
                :to="{
                  name: 'CourseHome',
                  params: { id: data.id },
                  query: Number(data.sessionId || 0) > 0 ? { sid: data.sessionId } : {},
                }"
                class="text-primary hover:underline"
              >
                {{ data[column.key] }}
              </BaseAppLink>
              <BaseAppLink
                v-else-if="column.type === 'thematic-progress' && data.thematicUrl"
                :url="data.thematicUrl"
                :title="t('Go to thematic advance')"
                class="table-link"
              >
                {{ formatValue(data[column.key], "percent") }}
              </BaseAppLink>
              <span v-else-if="column.type === 'thematic-progress'">-</span>
              <BaseButton
                v-else-if="column.type === 'attendance-link' && data.attendanceUrl"
                :label="t('Logins')"
                icon="tracking"
                only-icon
                size="small"
                type="primary-alternative"
                :to-url="data.attendanceUrl"
              />
              <span v-else-if="column.type === 'attendance-link'">-</span>
              <BaseButton
                v-else-if="column.type === 'course-reporting'"
                :label="t('Details')"
                icon="next"
                only-icon
                size="small"
                type="primary-alternative"
                :route="{
                  name: 'CourseReportingLearners',
                  query: {
                    cid: data.id,
                    sid: data.sessionId || 0,
                    gid: 0,
                    returnTo: 'global-reporting-courses',
                    returnPage: filters.page,
                    returnItemsPerPage: filters.itemsPerPage,
                    returnKeyword: filters.keyword || undefined,
                    returnMode: filters.mode || undefined,
                    returnUserId: filters.userId || undefined,
                    returnParentTo: route.query.returnTo || undefined,
                    returnParentPage: route.query.returnPage || undefined,
                    returnParentItemsPerPage: route.query.returnItemsPerPage || undefined,
                    returnParentKeyword: route.query.returnKeyword || undefined,
                  },
                }"
              />
              <div
                v-else-if="column.type === 'learner-detail'"
                class="flex items-center gap-1"
              >
                <BaseButton
                  v-if="data.editUrl"
                  :label="t('Edit')"
                  icon="edit"
                  only-icon
                  size="small"
                  type="secondary-text"
                  :to-url="data.editUrl"
                />
                <BaseButton
                  :label="t('Details')"
                  icon="eye-on"
                  only-icon
                  size="small"
                  type="primary-alternative"
                  :route="learnerDetailRoute(data)"
                />
              </div>
              <BaseButton
                v-else-if="column.type === 'course-detail'"
                :label="t('Details')"
                icon="next"
                only-icon
                size="small"
                :type="isSelectedCourse(data) ? 'primary' : 'primary-alternative'"
                @click="selectCourse(data)"
              />
              <BaseTag
                v-else-if="column.type === 'certificate'"
                :label="data.certificatePath ? t('Available') : t('Not available')"
                :type="data.certificatePath ? 'success' : 'neutral'"
              />
              <BaseTag
                v-else-if="column.type === 'status'"
                :label="t(String(data[column.key] || ''))"
                :type="statusType(data[column.key])"
              />
              <div
                v-else-if="column.type === 'last-access-status'"
                class="inline-flex items-center gap-2"
              >
                <BaseAppLink
                  v-if="data.lastAccessIsStale && data.inactiveReminderUrl"
                  :url="data.inactiveReminderUrl"
                  :title="t('Remind inactive user')"
                  class="inline-flex items-center"
                >
                  <BaseIcon
                    icon="alert"
                    class="text-warning"
                  />
                </BaseAppLink>
                <BaseIcon
                  v-else-if="data.lastAccessIsStale"
                  icon="alert"
                  class="text-warning"
                />
                <BaseTag
                  v-if="data[column.key] && data.lastAccessIsStale"
                  :label="formatValue(data[column.key], 'date')"
                  type="warning"
                />
                <span v-else-if="data[column.key]">{{ formatValue(data[column.key], "date") }}</span>
                <span v-else>-</span>
              </div>
              <div
                v-else-if="column.bar && null !== data[column.key] && undefined !== data[column.key]"
                class="flex min-w-28 items-center gap-2"
              >
                <ProgressBar
                  :value="Number(data[column.key])"
                  :show-value="false"
                  class="h-1.5 flex-1"
                />
                <span class="whitespace-nowrap text-caption text-gray-90">
                  {{ formatValue(data[column.key], column.type) }}
                </span>
              </div>
              <span
                v-else
                :class="{ 'whitespace-nowrap': hasColumnGroups && 'datetime' !== column.type }"
              >
                {{ formatValue(data[column.key], column.type) }}
              </span>
            </template>
          </Column>
        </BaseTable>
      </div>
    </section>

    <header
      v-if="report.meta.selectedCourse"
      id="global-reporting-course-detail"
      class="scroll-mt-4 border-b border-gray-25 pb-2"
    >
      <h2 class="text-xl font-semibold text-gray-90">{{ report.meta.selectedCourse.title }}</h2>
    </header>

    <section
      v-for="extraSection in report.sections"
      :key="extraSection.key"
      class="rounded-xl border border-gray-25 bg-white shadow-sm"
    >
      <header class="border-b border-gray-25 p-4">
        <h2 class="text-lg font-semibold">{{ t(extraSection.title) }}</h2>
      </header>
      <div class="overflow-x-auto p-4">
        <BaseTable
          :values="extraSection.items || []"
          :total-items="extraSection.items?.length || 0"
          data-key="id"
          :text-for-empty="t(extraSection.emptyText || 'No results found')"
        >
          <Column
            v-for="column in extraSection.columns || []"
            :key="column.key"
            :field="column.key"
            :header="t(column.label)"
          >
            <template #body="{ data }">
              <BaseAppLink
                v-if="column.type === 'link' && data[column.urlKey]"
                :url="data[column.urlKey]"
                class="table-link"
              >
                {{ data[column.key] }}
              </BaseAppLink>
              <BaseAppLink
                v-else-if="column.key === 'bestAttempt' && data.bestAttemptUrl"
                :url="data.bestAttemptUrl"
                class="table-link"
              >
                {{ formatValue(data[column.key], column.type) }}
              </BaseAppLink>
              <span v-else>
                {{ formatValue(data[column.key], column.type) }}
              </span>
            </template>
          </Column>
        </BaseTable>
      </div>
    </section>
  </div>
</template>

<script setup>
import { computed, nextTick, onMounted, reactive, ref, watch } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute, useRouter } from "vue-router"
import Column from "primevue/column"
import ColumnGroup from "primevue/columngroup"
import ProgressBar from "primevue/progressbar"
import Row from "primevue/row"
import Skeleton from "primevue/skeleton"
import EmptyState from "../../components/EmptyState.vue"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseCalendar from "../../components/basecomponents/BaseCalendar.vue"
import BaseIcon from "../../components/basecomponents/BaseIcon.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseSelect from "../../components/basecomponents/BaseSelect.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import { useNotification } from "../../composables/notification"
import globalReportingService from "../../services/globalReportingService"
import GlobalReportingToolbar from "./GlobalReportingToolbar.vue"
import BaseTag from "../../components/basecomponents/BaseTag.vue"

const props = defineProps({
  section: {
    type: String,
    required: true,
  },
  title: {
    type: String,
    required: true,
  },
  showAdminReports: {
    type: Boolean,
    default: false,
  },
})

// Title icon (ChamiloIcons key) of each section.
const SECTION_ICONS = {
  "my-progress": "progress-star",
  learners: "account",
  teachers: "human-male-board",
  users: "account-group",
  courses: "courses",
  sessions: "sessions",
  "works-in-session": "file-text",
}

// Meta the server always sends for a section (GlobalReportingSectionQueryService), known before
// the first response so the filters do not change once it arrives.
const INITIAL_META = {
  sessions: { supportsReset: false },
  "works-in-session": { supportsKeyword: false, supportsReset: false, supportsSession: true, requiresSession: true },
}

// Loaded /reporting/sessions at 1440 px, local portal with 1 session: header 41 px, columns
// 113/124/361/357/147 px of 1102 px, rows of 49 px, paginator 65 px.
const SESSION_LIST_SKELETON = {
  columns: [10.3, 11.3, 32.8, 32.4, 13.2],
  rows: 1,
  rowHeight: 49,
  paginatorHeight: 65,
}

const route = useRoute()
const router = useRouter()
const { locale, t } = useI18n()
const { showErrorNotification } = useNotification()
const loading = ref(false)
const loaded = ref(false)
const exportFormat = ref("")
const startDateValue = ref(null)
const endDateValue = ref(null)
const sortOrder = ref(1)
const routeSyncInProgress = ref(false)
const report = reactive({
  title: props.title,
  total: 0,
  page: 1,
  itemsPerPage: 20,
  summary: [],
  columns: [],
  items: [],
  sections: [],
  meta: { ...(INITIAL_META[props.section] || {}) },
})
const filters = reactive({
  page: 1,
  itemsPerPage: 20,
  keyword: "",
  sort: "",
  direction: "ASC",
  status: 0,
  active: null,
  sleepingDays: null,
  startDate: "",
  endDate: "",
  userId: 0,
  courseId: 0,
  sessionId: 0,
  mode: "",
  userFields: {},
})

const userStatusOptions = computed(() => [
  { label: t("Learner"), value: 5 },
  { label: t("Teacher"), value: 1 },
  { label: t("Human Resources Manager"), value: 4 },
])
const activeOptions = computed(() => [
  { label: t("Active"), value: 1 },
  { label: t("Inactive"), value: 0 },
])
const inactiveDayOptions = [1, 5, 7, 15, 30, 60, 90, 120].map((value) => ({ label: String(value), value }))
const sessionOptions = computed(() =>
  (report.meta.sessionOptions || []).map((option) => ({ label: option.label, value: Number(option.id) })),
)
// While the works in session report loads, the table loader replaces the rows: the empty text would flash under it.
const emptyTableText = computed(() => (loading.value && report.meta.requiresSession ? "" : t("No results found")))
const showFilters = computed(
  () =>
    report.meta.supportsKeyword !== false ||
    report.meta.supportsSession ||
    report.meta.supportsUserStatus ||
    report.meta.supportsActive ||
    report.meta.supportsInactiveDays ||
    report.meta.supportsDateRange ||
    report.meta.canExportCsv ||
    report.meta.canExportXlsx,
)
const isMyProgress = computed(() => props.section === "my-progress")
const isLearnerList = computed(() => props.section === "learners")
const isUserList = computed(() => props.section === "users")
const isCourseList = computed(() => props.section === "courses")
const isSessionList = computed(() => props.section === "sessions")
// The works in session report shows its filter and table on the page itself, without the framing cards.
const isFramed = computed(() => props.section !== "works-in-session")
const isListPage = computed(() => isUserList.value || isCourseList.value || isSessionList.value)
const showTableSkeleton = computed(() => isSessionList.value && loading.value && !loaded.value)
// A report that requires a session has nothing to export until one is selected.
const awaitsSession = computed(() => Boolean(report.meta.requiresSession) && !filters.sessionId)
// Columns that carry a `group` (the works in session report: three per course) are shown under a shared header.
const hasColumnGroups = computed(() => report.columns.some((column) => column.group))
const groupHeaderCells = computed(() =>
  report.columns.reduce((cells, column) => {
    const last = cells[cells.length - 1]
    if (column.group && last?.group === column.group) {
      last.colspan++
    } else if (column.group) {
      cells.push({ key: `group-${column.key}`, group: column.group, title: column.groupTitle, colspan: 1 })
    } else {
      cells.push({ key: column.key, column, rowspan: 2 })
    }

    return cells
  }, []),
)
const groupedColumns = computed(() => report.columns.filter((column) => column.group))
const groupStartKeys = computed(
  () =>
    new Set(
      report.columns
        .filter((column, index) => column.group && column.group !== report.columns[index - 1]?.group)
        .map((column) => column.key),
    ),
)
// Loaded works in session report of the local portal (1440 px, 4 learners, 2 courses): 447 px. The table keeps
// that height while it loads, so the page does not jump.
const GROUPED_TABLE_LOADING_HEIGHT = 447
const tableLoadingStyle = computed(() =>
  loading.value && report.meta.requiresSession ? { minHeight: `${GROUPED_TABLE_LOADING_HEIGHT}px` } : undefined,
)
const showFilterCsv = computed(() => report.meta.canExportCsv && !isSessionList.value && !awaitsSession.value)
const showFilterXlsx = computed(() => report.meta.canExportXlsx && !isSessionList.value && !awaitsSession.value)
const compactFilters = computed(
  () =>
    (report.meta.supportsKeyword !== false || report.meta.supportsSession) &&
    !report.meta.supportsUserStatus &&
    !report.meta.supportsActive &&
    !report.meta.supportsInactiveDays &&
    !report.meta.supportsDateRange,
)
const filterLayoutClass = computed(() =>
  compactFilters.value ? "flex flex-col gap-3 md:flex-row md:items-end" : "grid gap-4 lg:grid-cols-12 lg:items-end",
)
const keywordColumnClass = computed(() => {
  if (compactFilters.value) {
    return "min-w-0 flex-1 md:max-w-xl"
  }

  return isUserList.value ? "lg:col-span-3" : "lg:col-span-4"
})
const filterActionsClass = computed(() => {
  if (compactFilters.value) {
    return "flex flex-wrap items-center gap-2 md:shrink-0"
  }

  if (isUserList.value) {
    return "flex flex-wrap items-center gap-2 lg:col-span-3 lg:justify-end"
  }

  return isLearnerList.value
    ? "flex flex-wrap items-center gap-2 lg:col-span-4 lg:justify-end"
    : "flex flex-wrap items-center gap-2 lg:col-span-12 lg:justify-end"
})
const showSummary = computed(
  () =>
    !isMyProgress.value &&
    !isLearnerList.value &&
    !isUserList.value &&
    !isCourseList.value &&
    !isSessionList.value &&
    report.summary.length > 0,
)
const adminReportActions = [
  { label: "Trainers Overview", icon: "human-male-board", route: { name: "GlobalReportingAdminCoaches" } },
  { label: "User overview", icon: "account", route: { name: "GlobalReportingAdminUsers" } },
  { label: "Sessions overview", icon: "sessions", route: { name: "GlobalReportingAdminSessions" } },
  { label: "Courses overview", icon: "courses", route: { name: "GlobalReportingAdminCourses" } },
  {
    label: "Learning paths exercises results list",
    icon: "learning-paths",
    route: { name: "GlobalReportingLearningResults" },
  },
  {
    label: "Results of learning paths exercises by session",
    icon: "graph",
    route: { name: "GlobalReportingSessionResults" },
  },
  { label: "Accesses by user overview", icon: "tracking", route: { name: "GlobalReportingAccessOverview" } },
  {
    label: "Exercise report by category for all sessions",
    icon: "order-bool-ascending-variant",
    route: { name: "GlobalReportingExerciseCategories" },
  },
  { label: "Surveys report", icon: "list", route: { name: "GlobalReportingSurveys" } },
  { label: "Student's superior follow up", icon: "account", route: { name: "GlobalReportingStudentBosses" } },
  { label: "General tutor planning", icon: "agenda-plan", route: { name: "GlobalReportingTutorPlanning" } },
  { label: "Question stats", icon: "help", route: { name: "GlobalReportingQuestionStats" } },
  {
    label: "Detailed questions stats",
    icon: "format-list-bulleted",
    route: { name: "GlobalReportingQuestionStatsDetail" },
  },
  { label: "User by organization", icon: "courses", route: { name: "GlobalReportingOrganization" } },
  { label: "Learning path by author", icon: "edit", route: { name: "GlobalReportingLearningPathAuthors" } },
  { label: "LP item by author", icon: "file-text", route: { name: "GlobalReportingLearningPathItemAuthors" } },
  { label: "Works in session report", icon: "file-text", route: { name: "GlobalReportingWorksInSession" } },
]

// The list of learners follows profile.my_space_users_items_per_page until the user picks another size.
const hasChosenPageSize = ref(true)

function hydrateFromRoute() {
  filters.page = Math.max(1, Number(route.query.page || 1))
  hasChosenPageSize.value = props.section !== "learners" || Boolean(route.query.itemsPerPage)
  filters.itemsPerPage = Math.min(100, Math.max(10, Number(route.query.itemsPerPage || 20)))
  filters.keyword = String(route.query.keyword || "")
  filters.status = route.query.status ? Number(route.query.status) : 0
  const defaultActive = ["learners", "teachers", "users"].includes(props.section) ? 1 : null
  filters.active = route.query.active === undefined ? defaultActive : Number(route.query.active)
  filters.sleepingDays = route.query.sleepingDays ? Number(route.query.sleepingDays) : null
  filters.sort = String(route.query.sort || "")
  filters.direction = String(route.query.direction || "ASC")
  filters.userId = Number(route.params.userId || route.query.userId || 0)
  filters.courseId = Number(route.query.courseId || 0)
  filters.sessionId = Number(route.query.sessionId || 0)
  filters.mode = String(route.query.mode || "")
  // The filters on user fields are extra_<variable>, as in the API.
  filters.userFields = Object.fromEntries(
    Object.entries(route.query)
      .filter(([key]) => key.startsWith("extra_"))
      .map(([key, value]) => [key, String(value || "")]),
  )
  filters.startDate = String(route.query.startDate || "")
  filters.endDate = String(route.query.endDate || "")
  startDateValue.value = parseDate(filters.startDate)
  endDateValue.value = parseDate(filters.endDate)
  sortOrder.value = filters.direction === "DESC" ? -1 : 1
}

function requestParams() {
  return {
    page: filters.page,
    itemsPerPage: hasChosenPageSize.value ? filters.itemsPerPage : undefined,
    keyword: filters.keyword.trim(),
    sort: filters.sort,
    direction: filters.direction,
    status: filters.status || undefined,
    active: filters.active,
    sleepingDays: filters.sleepingDays,
    startDate: filters.startDate,
    endDate: filters.endDate,
    userId: filters.userId || undefined,
    courseId: filters.courseId || undefined,
    sessionId: filters.sessionId || undefined,
    mode: filters.mode || undefined,
    ...filters.userFields,
  }
}

async function loadReport() {
  loading.value = true

  try {
    const response = await globalReportingService.getSection(props.section, requestParams())
    Object.assign(report, {
      title: response.title || props.title,
      total: Number(response.total || 0),
      page: Number(response.page || 1),
      itemsPerPage: Number(response.itemsPerPage || filters.itemsPerPage),
      summary: response.summary || [],
      columns: response.columns || [],
      items: response.items || [],
      sections: response.sections || [],
      meta: response.meta || {},
    })
    filters.itemsPerPage = report.itemsPerPage
  } catch (error) {
    showErrorNotification(error)
  } finally {
    loading.value = false
    loaded.value = true
  }
}

async function syncRouteAndLoad() {
  const query = Object.fromEntries(
    Object.entries(requestParams()).filter(
      ([, value]) => value !== undefined && value !== null && String(value) !== "",
    ),
  )
  delete query.userId

  for (const key of ["returnTo", "returnPage", "returnItemsPerPage", "returnKeyword"]) {
    if (route.query[key]) {
      query[key] = route.query[key]
    }
  }

  routeSyncInProgress.value = true
  await router.replace({ query })
  routeSyncInProgress.value = false
  await loadReport()
}

async function applyFilters() {
  filters.page = 1
  filters.courseId = 0
  await syncRouteAndLoad()
}

async function resetFilters() {
  filters.page = 1
  filters.keyword = ""
  filters.status = 0
  filters.active = ["learners", "teachers", "users"].includes(props.section) ? 1 : null
  filters.sleepingDays = null
  filters.userFields = {}
  filters.sort = ""
  filters.direction = "ASC"
  filters.startDate = ""
  filters.endDate = ""
  filters.courseId = 0
  startDateValue.value = null
  endDateValue.value = null
  await syncRouteAndLoad()
}

async function onPage(event) {
  filters.page = Number(event.page || 0) + 1
  hasChosenPageSize.value ||= Number(event.rows) !== report.itemsPerPage
  filters.itemsPerPage = Number(event.rows || filters.itemsPerPage)
  await syncRouteAndLoad()
}

async function onSort(event) {
  filters.sort = String(event.sortField || "")
  filters.direction = Number(event.sortOrder || 1) < 0 ? "DESC" : "ASC"
  filters.page = 1
  await syncRouteAndLoad()
}

function learnerDetailRoute(data) {
  return {
    name: "GlobalReportingLearnerDetail",
    params: { userId: data.id },
    query: {
      returnPage: filters.page,
      returnItemsPerPage: filters.itemsPerPage,
      returnKeyword: filters.keyword || undefined,
      returnActive: filters.active ?? undefined,
      returnSleepingDays: filters.sleepingDays ?? undefined,
      returnTo: route.query.returnTo || undefined,
      returnList: props.section,
      returnStatus: filters.status || undefined,
    },
  }
}

function sessionCoursesRoute(data) {
  return {
    name: "GlobalReportingCourses",
    query: {
      sessionId: data.id,
      returnTo: "global-reporting-sessions",
      returnPage: filters.page,
      returnItemsPerPage: filters.itemsPerPage,
      returnKeyword: filters.keyword || undefined,
    },
  }
}

function sessionAssignmentsRoute(data) {
  return {
    name: "GlobalReportingWorksInSession",
    query: {
      sessionId: data.id,
      returnTo: "global-reporting-sessions",
      returnPage: filters.page,
      returnItemsPerPage: filters.itemsPerPage,
      returnKeyword: filters.keyword || undefined,
    },
  }
}

function isSelectedCourse(data) {
  return Number(report.meta.selectedCourse?.id || 0) === Number(data.id || 0)
}

function reportRowClass(data) {
  return isSelectedCourse(data) ? "!bg-support-1" : ""
}

async function selectCourse(data) {
  filters.courseId = Number(data.id || 0)
  filters.sessionId = Number(data.sessionId || 0)
  await syncRouteAndLoad()
  await nextTick()
  document.getElementById("global-reporting-course-detail")?.scrollIntoView({ behavior: "smooth", block: "start" })
}

function formatSummary(card) {
  return formatValue(card.value, card.type)
}

function formatValue(value, type) {
  if (value === null || value === undefined || value === "") {
    return "-"
  }
  if (type === "duration") {
    return formatDuration(value)
  }
  if (type === "percent" || type === "nullable-percent") {
    return `${Number(value || 0)
      .toFixed(2)
      .replace(/\.00$/u, "")}%`
  }
  if (type === "date") {
    const date = new Date(value)
    return Number.isNaN(date.getTime())
      ? String(value)
      : new Intl.DateTimeFormat(formatLocale(), { dateStyle: "medium" }).format(date)
  }
  if (type === "datetime") {
    const date = new Date(value)
    return Number.isNaN(date.getTime())
      ? String(value)
      : new Intl.DateTimeFormat(formatLocale(), { dateStyle: "medium", timeStyle: "short" }).format(date)
  }
  if (type === "html") {
    return String(value)
      .replace(/<[^>]*>/gu, " ")
      .replace(/\s+/gu, " ")
      .trim()
  }
  return String(value)
}

function formatSessionDateRange(startDate, endDate) {
  const formattedStart = startDate ? formatValue(startDate, "date") : ""
  const formattedEnd = endDate ? formatValue(endDate, "date") : ""

  if (formattedStart && formattedEnd) {
    return `${formattedStart} - ${formattedEnd}`
  }

  return formattedStart || formattedEnd || "-"
}

function formatLocale() {
  // Only the first segment is a real BCP-47 primary language subtag (e.g.
  // "fr" out of "fr_61"). Some accounts carry a Chamilo sub-language isocode
  // (e.g. "fr_61" instead of "fr_FR"), and passing that whole string to
  // Intl.DateTimeFormat throws a RangeError that would otherwise crash this
  // component's render with no visible error.
  return String(locale.value || "en-US").split(/[_-]/)[0] || "en"
}

function formatDuration(value) {
  const seconds = Math.max(0, Number(value || 0))
  return [Math.floor(seconds / 3600), Math.floor((seconds % 3600) / 60), Math.floor(seconds % 60)]
    .map((part) => String(part).padStart(2, "0"))
    .join(":")
}

function statusType(value) {
  const normalized = String(value || "").toLowerCase()
  if (["active", "yes", "pass", "teacher", "learner"].includes(normalized)) {
    return "success"
  }
  if (["inactive", "no", "fail"].includes(normalized)) {
    return "danger"
  }
  return "neutral"
}

function parseDate(value) {
  if (!value) {
    return null
  }
  const date = new Date(`${value}T00:00:00`)
  return Number.isNaN(date.getTime()) ? null : date
}

function toDateString(value) {
  if (!(value instanceof Date) || Number.isNaN(value.getTime())) {
    return ""
  }
  return [
    value.getFullYear(),
    String(value.getMonth() + 1).padStart(2, "0"),
    String(value.getDate()).padStart(2, "0"),
  ].join("-")
}

function printReport() {
  window.print()
}

async function downloadExport(format) {
  exportFormat.value = format
  try {
    const response = await globalReportingService.downloadSection(props.section, format, requestParams())
    const disposition = String(response.headers?.["content-disposition"] || "")
    const match = disposition.match(/filename\*?=(?:UTF-8''|")?([^";]+)/iu)
    const filename = match
      ? decodeURIComponent(match[1].replace(/"/gu, ""))
      : `global-reporting-${props.section}.${format}`
    const url = window.URL.createObjectURL(response.data)
    const anchor = document.createElement("a")
    anchor.href = url
    anchor.download = filename
    document.body.appendChild(anchor)
    anchor.click()
    anchor.remove()
    window.URL.revokeObjectURL(url)
  } catch (error) {
    showErrorNotification(error)
  } finally {
    exportFormat.value = ""
  }
}

watch(startDateValue, (value) => {
  filters.startDate = toDateString(value)
})
watch(endDateValue, (value) => {
  filters.endDate = toDateString(value)
})
watch(
  () => [props.section, route.params.userId, route.query.courseId, route.query.sessionId],
  async () => {
    if (routeSyncInProgress.value) {
      return
    }
    hydrateFromRoute()
    await loadReport()
  },
)

onMounted(async () => {
  hydrateFromRoute()
  await loadReport()
})
</script>
