<template>
  <div class="flex flex-col gap-6">
    <EmptyState
      v-if="error"
      icon="alert"
      :summary="error"
    />
    <Skeleton
      v-else-if="!session"
      height="16rem"
    />
    <template v-else>
      <BaseSelect
        v-if="session.sessions.length > 1"
        id="session-home-session"
        class="max-w-md"
        name="session_id"
        :label="t('Session list')"
        :model-value="session.id"
        :options="session.sessions"
        option-label="title"
        option-value="id"
        @update:model-value="(id) => router.push({ name: 'SessionHome', params: { id } })"
      />

      <SectionHeader
        :title="session.title"
        :show-student-view-button="false"
      >
        <BaseButton
          v-if="session.editUrl"
          :label="t('Edit')"
          :to-url="session.editUrl"
          icon="edit"
          only-icon
          type="secondary-text"
        />
      </SectionHeader>
      <p
        v-if="session.duration > 0 || session.dates"
        class="italic"
      >
        {{ session.duration > 0 ? t("%s days", [session.duration]) : session.dates }}
      </p>
      <!-- The server cleans the description. -->
      <!-- eslint-disable vue/no-v-html -->
      <div
        v-if="session.description"
        class="rounded-xl border border-gray-25 p-4"
        data-testid="session-home-description"
        v-html="session.description"
      />
      <!-- eslint-enable vue/no-v-html -->

      <BaseRouteTabs
        v-if="tabs.length"
        :tabs="tabs"
        :selected-tab="tabs.findIndex((tab) => tab.key === currentTab)"
      />

      <div
        v-if="currentTab === 'pending'"
        data-testid="session-home-pending"
      >
        <BaseTable
          :values="pendingLearningPaths"
          :total-items="pendingLearningPaths.length"
          data-key="id"
          :text-for-empty="t('No data available')"
        >
          <Column
            field="date"
            :header="t('Publication date')"
            sortable
          >
            <template #body="{ data }">{{ formatDay(data.date) }}</template>
          </Column>
          <Column
            field="courseTitle"
            :header="t('Course')"
            sortable
          >
            <template #body="{ data }">
              <BaseAppLink
                class="table-link"
                :url="data.courseUrl"
                >{{ data.courseTitle }}</BaseAppLink
              >
            </template>
          </Column>
          <Column
            field="title"
            :header="t('Learning paths')"
            sortable
          >
            <template #body="{ data }">
              <SessionNewsIcon :news="data.news" />
              <BaseAppLink
                class="table-link"
                :url="data.url"
                >{{ data.title }}</BaseAppLink
              >
            </template>
          </Column>
        </BaseTable>
      </div>

      <div
        v-else-if="currentTab === 'courses'"
        data-testid="session-home-courses"
      >
        <BaseTable
          :values="session.courses"
          :total-items="session.courses.length"
          data-key="id"
        >
          <Column
            field="title"
            :header="t('Title')"
            sortable
          >
            <template #body="{ data }">
              <BaseAppLink
                class="table-link"
                :url="data.url"
                >{{ data.title }}</BaseAppLink
              >
              <SessionNewsIcon :news="data.news" />
            </template>
          </Column>
          <Column
            field="tests"
            :header="t('# of published exercises')"
            sortable
          />
          <Column
            field="learningPaths"
            :header="t('# of published Learning Paths')"
            sortable
          />
        </BaseTable>
      </div>

      <div
        v-else-if="currentTab === 'learning-paths'"
        class="flex flex-col gap-6"
        data-testid="session-home-learning-paths"
      >
        <EmptyState
          v-if="!learningPathsByCourse.length"
          icon="learning-paths"
          :summary="t('No data available')"
        />
        <section
          v-for="course in learningPathsByCourse"
          :key="course.id"
        >
          <h3 class="mb-2 text-lg font-semibold">
            <BaseAppLink
              class="table-link"
              :url="course.url"
              >{{ course.title }}</BaseAppLink
            >
          </h3>
          <BaseTable
            :values="course.items"
            :total-items="course.items.length"
            data-key="id"
          >
            <Column
              field="date"
              :header="t('Publication date')"
              sortable
            >
              <template #body="{ data }">{{ formatDay(data.date) }}</template>
            </Column>
            <Column
              field="title"
              :header="t('Learning paths')"
              sortable
            >
              <template #body="{ data }">
                <SessionNewsIcon :news="data.news" />
                <BaseAppLink
                  class="table-link"
                  :url="data.url"
                  >{{ data.title }}</BaseAppLink
                >
              </template>
            </Column>
          </BaseTable>
        </section>
      </div>

      <div
        v-else-if="currentTab === 'exercises'"
        data-testid="session-home-exercises"
      >
        <BaseTable
          :values="session.exercises"
          :total-items="session.exercises.length"
          data-key="key"
          :text-for-empty="t('No data available')"
        >
          <Column :header="t('Status')">
            <template #body="{ data }">
              <BaseTag
                :label="data.attempted ? t('Attempted') : t('New')"
                :type="data.attempted ? 'success' : 'info'"
              />
            </template>
          </Column>
          <Column
            field="date"
            :header="t('Publication date')"
            sortable
          >
            <template #body="{ data }">{{ formatMoment(data.date) }}</template>
          </Column>
          <Column
            field="courseTitle"
            :header="t('Course')"
            sortable
          />
          <Column :header="t('Test')">
            <template #body="{ data }">
              <BaseAppLink
                class="table-link"
                :url="data.url"
                >{{ data.title }}</BaseAppLink
              >
            </template>
          </Column>
          <Column
            field="attempt"
            :header="t('Attempts')"
            sortable
          >
            <template #body="{ data }">{{ data.attempt ?? "-" }}</template>
          </Column>
          <Column :header="t('Result')">
            <template #body="{ data }">{{ formatScore(data.result) }}</template>
          </Column>
          <Column :header="t('Best result in course')">
            <template #body="{ data }">{{ formatScore(data.best) }}</template>
          </Column>
          <Column :header="t('Ranking')">
            <template #body="{ data }">{{ data.position ?? "-" }}</template>
          </Column>
        </BaseTable>
      </div>

      <div
        v-else-if="currentTab === 'statistics'"
        class="flex flex-col gap-6"
        data-testid="session-home-statistics"
      >
        <EmptyState
          v-if="!session.statistics.length"
          icon="tracking"
          :summary="t('No data available')"
        />
        <template v-else>
          <dl class="grid grid-cols-1 gap-4 sm:grid-cols-3">
            <div
              v-for="total in totals"
              :key="total.label"
              class="rounded-xl border border-gray-25 p-4"
            >
              <dt>{{ t(total.label) }}</dt>
              <dd class="text-2xl font-semibold">{{ total.value }}</dd>
            </div>
          </dl>

          <figure v-if="session.chart.length">
            <figcaption class="mb-2 font-semibold">
              {{ t("Progress of own exercises results over time, against learners average") }}
            </figcaption>
            <BaseChart
              :data="chartData"
              :options="chartOptions"
              type="bar"
            />
          </figure>

          <BaseTable
            :values="session.statistics"
            :total-items="session.statistics.length"
            data-key="id"
          >
            <Column
              v-for="column in statisticsColumns"
              :key="column.key"
              :field="column.field"
              :header="t(column.label)"
            >
              <template #body="{ data }">
                <BaseAppLink
                  v-if="column.key === 'course_title'"
                  class="table-link"
                  :url="data.url"
                  >{{ data.title }}</BaseAppLink
                >
                <BaseButton
                  v-else-if="column.key === 'details'"
                  :label="t('Details')"
                  icon="next"
                  only-icon
                  size="small"
                  type="primary-text"
                  @click="router.push(tabRoute('statistics', data.id))"
                />
                <template v-else>{{ column.format ? column.format(data[column.field]) : data[column.field] }}</template>
              </template>
            </Column>
          </BaseTable>

          <section
            v-for="section in detail"
            :key="section.key"
            :data-testid="`session-home-${section.key}`"
          >
            <h3 class="mb-2 text-lg font-semibold">{{ detailCourse }} - {{ t(section.title) }}</h3>
            <BaseTable
              :values="section.items"
              :total-items="section.items.length"
              data-key="id"
              :text-for-empty="t(section.emptyText)"
            >
              <Column
                v-for="column in section.columns"
                :key="column.key"
                :header="t(column.label)"
              >
                <template #body="{ data }">
                  <BaseAppLink
                    v-if="detailUrl(column, data)"
                    class="table-link"
                    :url="detailUrl(column, data)"
                    >{{ formatDetail(data[column.key], column.type) }}</BaseAppLink
                  >
                  <template v-else>{{ formatDetail(data[column.key], column.type) }}</template>
                </template>
              </Column>
            </BaseTable>
          </section>
        </template>
      </div>
    </template>
  </div>
</template>

<script setup>
import { computed, ref, watch } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute, useRouter } from "vue-router"
import Column from "primevue/column"
import Skeleton from "primevue/skeleton"
import BaseAppLink from "../../../components/basecomponents/BaseAppLink.vue"
import BaseButton from "../../../components/basecomponents/BaseButton.vue"
import BaseChart from "../../../components/basecomponents/BaseChart.vue"
import BaseRouteTabs from "../../../components/basecomponents/BaseRouteTabs.vue"
import BaseSelect from "../../../components/basecomponents/BaseSelect.vue"
import BaseTable from "../../../components/basecomponents/BaseTable.vue"
import BaseTag from "../../../components/basecomponents/BaseTag.vue"
import EmptyState from "../../../components/EmptyState.vue"
import SectionHeader from "../../../components/layout/SectionHeader.vue"
import SessionNewsIcon from "../../../components/session/SessionNewsIcon.vue"
import { useFormatDate } from "../../../composables/formatDate"
import baseService from "../../../services/baseService"

// In the order of the setting that hides them (session.hide_tab_list).
const TABS = [
  { key: "pending", label: "", icon: "mdi-star" },
  { key: "courses", label: "Courses" },
  { key: "learning-paths", label: "Learning paths" },
  { key: "exercises", label: "My MCQ" },
  { key: "statistics", label: "My statistics" },
]

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const { abbreviatedDate, abbreviatedDatetime } = useFormatDate()

const session = ref(null)
const detail = ref([])
const error = ref("")

const courseId = computed(() => Number(route.query.course_id) || 0)
const visibleTabs = computed(() => TABS.filter((tab, index) => !session.value?.hiddenTabs?.includes(index)))
const currentTab = computed(
  () => (visibleTabs.value.find(({ key }) => key === route.query.tab) || visibleTabs.value[0])?.key,
)
const tabs = computed(() =>
  visibleTabs.value.map((tab) => ({
    ...tab,
    title: tab.label ? t(tab.label) : t("Pending"),
    to: tabRoute(tab.key, courseId.value),
  })),
)
const pendingLearningPaths = computed(() => session.value.learningPaths.filter(({ progress }) => progress < 100))
const learningPathsByCourse = computed(() =>
  session.value.courses
    .filter(({ id }) => !courseId.value || id === courseId.value)
    .map((course) => ({ ...course, items: session.value.learningPaths.filter((item) => item.courseId === course.id) }))
    .filter(({ items }) => items.length),
)
const totals = computed(() => {
  const rows = session.value.statistics
  const sum = (field) => rows.reduce((total, row) => total + (row[field] || 0), 0)

  return [
    { label: "Tests available", value: sum("tests") },
    { label: "New tests", value: sum("newTests") },
    { label: "Average test result", value: formatPercent(sum("average") / rows.length) },
  ]
})
const statisticsColumns = computed(() =>
  [
    { key: "course_title", field: "title", label: "Course" },
    { key: "published_exercises", field: "tests", label: "Tests available" },
    { key: "new_exercises", field: "newTests", label: "New tests" },
    { key: "my_average", field: "myAverage", label: "My average", format: formatPercentOrZero },
    { key: "average_exercise_result", field: "average", label: "Average test result", format: formatPercentOrZero },
    { key: "time_spent", field: "time", label: "Time spent in the course", format: formatDuration },
    { key: "lp_progress", field: "progress", label: "Learning path progress", format: formatPercentOrZero },
    { key: "score", field: "score", label: "Score", format: formatPercentOrZero },
    { key: "best_score", field: "score", label: "Best score", format: formatPercent },
    { key: "last_connection", field: "lastVisit", label: "Latest login", format: formatMoment },
    { key: "details", field: "id", label: "Details" },
  ].filter(({ key }) => !session.value.hiddenColumns.includes(key)),
)
const detailCourse = computed(() => session.value.statistics.find(({ id }) => id === courseId.value)?.title || "")
const chartData = computed(() => ({
  labels: session.value.chart.map(({ label, date }) => (date ? `${label} ${formatDay(date)}` : label)),
  datasets: [
    { label: t("My results"), backgroundColor: "rgb(255, 99, 132)", data: session.value.chart.map(({ mine }) => mine) },
    {
      label: t("Average score"),
      backgroundColor: "rgb(75, 192, 192)",
      data: session.value.chart.map(({ average }) => average),
    },
  ],
}))
const chartOptions = {
  scales: { y: { beginAtZero: true, max: 100, ticks: { callback: (value) => `${value}%` } } },
}

function tabRoute(tab, course) {
  return {
    name: "SessionHome",
    params: { id: route.params.id },
    query: { tab, ...(course ? { course_id: course } : {}) },
  }
}

function formatDay(date) {
  return abbreviatedDate(date) || "-"
}

function formatMoment(date) {
  return abbreviatedDatetime(date) || "-"
}

function formatPercent(value) {
  return null === value || undefined === value ? "-" : `${Number(Number(value).toFixed(2))}%`
}

function formatPercentOrZero(value) {
  return formatPercent(value || 0)
}

function formatScore(result) {
  if (!result) {
    return "-"
  }
  const round = (value) => Number(Number(value).toFixed(2))
  const percentage = result.maxScore > 0 ? (100 * result.score) / result.maxScore : 0

  return `${round(percentage)}% (${round(result.score)} / ${round(result.maxScore)})`
}

function formatDuration(seconds) {
  return [Math.floor(seconds / 3600), Math.floor((seconds % 3600) / 60), Math.floor(seconds % 60)]
    .map((part) => String(part).padStart(2, "0"))
    .join(":")
}

function formatDetail(value, type) {
  if (null === value || undefined === value || "" === value) {
    return "-"
  }
  if ("duration" === type) {
    return formatDuration(value)
  }
  if (["percent", "nullable-percent"].includes(type)) {
    return formatPercent(value)
  }

  return "datetime" === type ? formatMoment(String(value).replace(" ", "T")) : value
}

function detailUrl(column, data) {
  return "link" === column.type ? data[column.urlKey] : "bestAttempt" === column.key ? data.bestAttemptUrl : null
}

async function load(id) {
  session.value = null
  error.value = ""
  try {
    const data = await baseService.get(`/session-home-data/${id}`)
    if (String(id) !== String(route.params.id)) {
      return
    }
    if (data.redirectUrl) {
      await router.replace(data.redirectUrl)
      return
    }
    session.value = data
  } catch (exception) {
    error.value =
      403 === exception?.response?.status
        ? t("You are not allowed to see this page.")
        : t("An error occurred. Please try again.")
  }
}

async function loadDetail() {
  detail.value = []
  const course = courseId.value
  if ("statistics" !== currentTab.value || !session.value?.statistics.some(({ id }) => id === course)) {
    return
  }
  try {
    const data = await baseService.get(`/session-home-data/${session.value.id}/course/${course}`)
    if (course === courseId.value) {
      detail.value = data.sections
    }
  } catch {
    error.value = t("An error occurred. Please try again.")
  }
}

watch(() => route.params.id, load, { immediate: true })
watch([session, courseId, currentTab], loadDetail)
</script>
