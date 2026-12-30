<template>
  <section class="space-y-6">
    <SectionHeader
      :title="t('Access details')"
      :show-student-view-button="false"
    >
      <BaseButton
        :label="t('Back')"
        icon="back"
        only-icon
        type="primary-text"
        :route="backRoute"
      />
      <BaseButton
        v-if="report?.total"
        :label="t('Export to XLS')"
        icon="file-excel"
        only-icon
        type="primary-text"
        :to-url="exportUrl"
      />
    </SectionHeader>

    <p v-if="report">
      {{ t("User") }}: <strong>{{ report.meta.user }}</strong> - {{ t("Course") }}:
      <strong>{{ report.meta.course }}</strong>
    </p>

    <form
      class="grid items-start gap-4 pt-2 md:grid-cols-3"
      @submit.prevent="apply"
    >
      <BaseCalendar
        id="access-details-range"
        v-model="range"
        :label="t('Date')"
        type="range"
        :show-time="false"
      />
      <BaseSelect
        id="access-details-mode"
        v-model="mode"
        name="mode"
        :label="t('Type')"
        :options="[
          { value: 'day', label: t('Day') },
          { value: 'month', label: t('Month') },
        ]"
      />
      <div>
        <BaseButton
          :label="t('Search')"
          icon="search"
          type="primary"
          is-submit
          :disabled="loading || !validRange"
        />
      </div>
    </form>

    <BaseMessage
      v-if="errorMessage"
      type="danger"
    >
      {{ errorMessage }}
    </BaseMessage>

    <template v-else-if="report">
      <dl class="grid grid-cols-1 gap-4 sm:grid-cols-3">
        <div
          v-for="figure in figures"
          :key="figure.label"
          class="rounded-xl bg-gray-20 p-4"
        >
          <dt class="text-sm font-medium text-gray-90">{{ figure.label }}</dt>
          <dd class="mt-2 text-xl font-semibold text-gray-90">{{ figure.value }}</dd>
        </div>
      </dl>

      <Chart
        v-if="report.total"
        type="bar"
        class="h-80"
        :data="chartData"
        :options="chartOptions"
      />

      <BaseTable
        v-model:rows="rows"
        :values="report.items"
        :total-items="report.total"
        :is-loading="loading"
        lazy
        @page="load($event.page + 1)"
      >
        <Column
          v-for="column in report.columns"
          :key="column.key"
          :field="column.key"
          :header="t(column.label)"
        >
          <template #body="{ data }">{{ format(data[column.key], column.type) }}</template>
        </Column>
      </BaseTable>
    </template>
  </section>
</template>

<script setup>
import { computed, ref, watch } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute, useRouter } from "vue-router"
import Chart from "primevue/chart"
import Column from "primevue/column"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseCalendar from "../../components/basecomponents/BaseCalendar.vue"
import BaseMessage from "../../components/basecomponents/BaseMessage.vue"
import BaseSelect from "../../components/basecomponents/BaseSelect.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import { useFormatDate } from "../../composables/formatDate"
import { useTheme } from "../../composables/theme"
import globalReportingService from "../../services/globalReportingService"

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const { numericDatetime } = useFormatDate()
const { getColorTheme } = useTheme()

const report = ref(null)
const loading = ref(false)
const errorMessage = ref("")
const range = ref([])
const mode = ref("day")
const rows = ref(20)
let lastRequest = 0

// Also mounted inside the course reporting tool, as the page that links here.
const isCourseContext = computed(() => route.name === "CourseReportingLearnerAccessDetails")
const backRoute = computed(() => {
  // eslint-disable-next-line no-unused-vars
  const { startDate, endDate, mode: grouping, ...query } = route.query

  return {
    name: isCourseContext.value ? "CourseReportingLearnerCourseDetail" : "GlobalReportingLearnerCourseDetail",
    params: route.params,
    query,
  }
})
const params = computed(() => ({
  userId: Number(route.params.userId),
  courseId: Number(isCourseContext.value ? route.query.cid : route.params.courseId),
  sessionId: Number(route.query.sid || 0),
  startDate: route.query.startDate,
  endDate: route.query.endDate,
  mode: route.query.mode,
}))
const exportUrl = computed(() => {
  const query = new URLSearchParams({
    userId: params.value.userId,
    courseId: params.value.courseId,
    sessionId: params.value.sessionId,
    startDate: report.value.meta.startDate,
    endDate: report.value.meta.endDate,
  })

  return `/api/global-reporting/export/learner-access-details.xlsx?${query}`
})
const validRange = computed(() => range.value?.length === 2 && range.value.every((date) => date instanceof Date))

const figures = computed(() => [
  { label: t("Total"), value: format(report.value.meta.totals.totalSeconds, "duration") },
  { label: t("Average"), value: format(report.value.meta.totals.averageSeconds, "duration") },
  { label: t("Number of visits"), value: report.value.meta.totals.connections },
])
const chartData = computed(() => ({
  labels: Object.keys(report.value.meta.chart),
  datasets: [
    {
      label: t("Minutes"),
      data: Object.values(report.value.meta.chart).map((seconds) => Math.round(seconds / 6) / 10),
      backgroundColor: getColorTheme("--color-primary-base").value.to("srgb").toString({ format: "hex" }),
      borderRadius: 4,
    },
  ],
}))
const chartOptions = computed(() => ({
  maintainAspectRatio: false,
  plugins: { legend: { display: false } },
  scales: { y: { beginAtZero: true, title: { display: true, text: t("Minutes") } } },
}))

function format(value, type) {
  if (type === "duration") {
    const seconds = Number(value || 0)

    return [Math.floor(seconds / 3600), Math.floor((seconds % 3600) / 60), seconds % 60]
      .map((part) => String(part).padStart(2, "0"))
      .join(":")
  }

  return type === "datetime" ? numericDatetime(String(value).replace(" ", "T")) : value
}

function toDay(date) {
  return [
    date.getFullYear(),
    String(date.getMonth() + 1).padStart(2, "0"),
    String(date.getDate()).padStart(2, "0"),
  ].join("-")
}

function apply() {
  const [startDate, endDate] = range.value.map(toDay)
  router.replace({ query: { ...route.query, startDate, endDate, mode: mode.value } })
}

async function load(page = 1) {
  const request = ++lastRequest
  loading.value = true
  errorMessage.value = ""

  try {
    const response = await globalReportingService.getSection("learner-access-details", {
      ...params.value,
      page,
      itemsPerPage: rows.value,
    })
    if (request !== lastRequest) return

    report.value = response
    range.value = [response.meta.startDate, response.meta.endDate].map((day) => new Date(`${day}T00:00:00`))
    mode.value = response.meta.mode
  } catch (error) {
    if (request !== lastRequest) return

    errorMessage.value = t(error?.response?.data?.detail || "An error occurred")
  } finally {
    if (request === lastRequest) loading.value = false
  }
}

watch(params, () => load(), { immediate: true })
</script>
