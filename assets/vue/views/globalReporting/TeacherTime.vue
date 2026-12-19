<template>
  <section class="space-y-5">
    <SectionHeader
      :title="bySession ? t('Teachers time report by session') : t('Teachers time report')"
      :show-student-view-button="false"
    >
      <BaseButton
        v-if="!bySession"
        :route="{ name: 'GlobalReportingTeacherTime' }"
        :label="t('Teachers time report by session')"
        icon="sessions"
        type="tertiary-alternative"
      />
      <template v-if="report && !loading && !error && (!bySession || report.rows.length)">
        <BaseButton
          :label="bySession ? t('Export as CSV') : t('Export to PDF')"
          :icon="bySession ? 'file-delimited-outline' : 'file-pdf'"
          :to-url="download(bySession ? 'csv' : 'pdf')"
          type="primary-text"
          only-icon
        />
        <BaseButton
          :label="t('Excel export')"
          :to-url="download('xls')"
          icon="file-excel"
          type="primary-text"
          only-icon
        />
      </template>
    </SectionHeader>

    <p v-if="loading" role="status">{{ t("Loading") }}</p>
    <div v-else-if="error" role="alert" class="space-y-3">
      <p>{{ error }}</p>
      <BaseButton v-if="!report" :label="t('Reset')" icon="refresh" type="secondary" @click="reset" />
    </div>
    <template v-if="report">
      <form class="grid items-start gap-4 pt-2 md:grid-cols-2 xl:grid-cols-4" @submit.prevent="apply">
        <BaseSelect
          v-for="key in fields"
          :id="'teacher-time-' + key"
          :key="key"
          v-model="filters[key]"
          :name="key"
          :label="t(labels[key])"
          :options="report.options[key]"
          allow-clear
          filter
          @change="exclusive(key)"
        />
        <BaseCalendar
          v-if="!bySession"
          id="teacher-time-range"
          v-model="range"
          :label="t('Date')"
          type="range"
          :show-time="false"
        />
        <div class="col-span-full flex flex-wrap gap-2">
          <BaseButton :label="t('Filter')" icon="search" type="primary" is-submit :disabled="loading || !valid" />
          <BaseButton :label="t('Reset')" icon="refresh" type="tertiary-alternative" @click="reset" />
        </div>
      </form>
      <template v-if="!error && !loading && (!bySession || report.filters.session)">
        <div>
          <h2 v-if="!bySession" class="text-lg font-semibold">{{ report.title }}</h2>
          <p>{{ report.subtitle }}</p>
        </div>
        <BaseTable
          v-if="report.rows.length"
          :values="report.rows"
          :total-items="report.rows.length"
          scrollable
        >
          <Column
            v-for="(heading, index) in report.headers"
            :key="index"
            :field="String(index)"
            :header="heading"
            class="whitespace-nowrap"
          >
            <template #body="{ data }">{{ data[index] }}</template>
          </Column>
        </BaseTable>
        <p v-else>{{ t("No results available") }}</p>
      </template>
      <p v-else-if="!error && !loading && !report.options.session.length">{{ t("No results available") }}</p>
    </template>
  </section>
</template>

<script setup>
import { computed, reactive, ref, watch } from "vue"
import { useRoute, useRouter } from "vue-router"
import { useI18n } from "vue-i18n"
import Column from "primevue/column"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseCalendar from "../../components/basecomponents/BaseCalendar.vue"
import BaseSelect from "../../components/basecomponents/BaseSelect.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"

const props = defineProps({ bySession: Boolean })
const { t } = useI18n()
const router = useRouter()
const route = useRoute()
const labels = { course: "Course", session: "Session", teacher: "Teacher" }
const fields = computed(() => (props.bySession ? ["session"] : ["course", "session", "teacher"]))
const filters = reactive({})
const report = ref(null)
const error = ref("")
const loading = ref(false)
const range = ref([])
const refresh = ref(0)
const valid = computed(() => props.bySession || (range.value?.length === 2 && range.value.every((d) => d instanceof Date)))

function exclusive(selected) {
  for (const key of fields.value) {
    if (key !== selected) filters[key] = ""
  }
}

function dateString(date) {
  return [date.getFullYear(), String(date.getMonth() + 1).padStart(2, "0"), String(date.getDate()).padStart(2, "0")].join("-")
}

function apply() {
  if (!valid.value) return
  const query = {}
  for (const key of fields.value) {
    if (filters[key]) query[key] = filters[key]
  }
  if (!props.bySession) [query.from, query.until] = range.value.map(dateString)
  const target = { name: route.name, query }
  if (router.resolve(target).fullPath === route.fullPath) refresh.value++
  else router.push(target)
}

function reset() {
  if (Object.keys(route.query).length) router.replace({ name: route.name, query: {} })
  else refresh.value++
}

function download(format) {
  const scope = props.bySession ? "session" : "general"
  return "/reports/teacher-time/" + scope + "/" + format + "?" + new URLSearchParams(report.value.filters)
}

function reportError(status, detail) {
  if (status === 403 || status === 401) return t("Not allowed")
  if (status === 400 && ["Invalid date range.", "Invalid date."].includes(detail)) {
    return t("Invalid date range.")
  }
  return t("An error occurred.") + " (HTTP " + status + ")"
}

watch(
  [() => route.fullPath, () => props.bySession, refresh],
  async (_, previous, onCleanup) => {
    const controller = new AbortController()
    onCleanup(() => controller.abort())
    loading.value = true
    if (previous?.[1] !== props.bySession) report.value = null
    error.value = ""
    const path = props.bySession ? "/api/global-reporting/teacher-time" : "/api/admin/teacher-time"
    const query = new URLSearchParams()
    for (const key of [...fields.value, "from", "until"]) {
      if (typeof route.query[key] === "string") query.set(key, route.query[key])
    }
    try {
      const response = await fetch(path + "?" + query, {
        headers: { Accept: "application/json" },
        cache: "no-store",
        signal: controller.signal,
      })
      if (controller.signal.aborted) return
      if (!response.ok) {
        const problem = await response.json().catch(() => null)
        if (controller.signal.aborted) return
        if ([401, 403].includes(response.status)) report.value = null
        error.value = reportError(response.status, problem?.detail ?? problem?.["hydra:description"])
        return
      }
      const data = await response.json()
      if (controller.signal.aborted) return
      Object.assign(filters, data.filters)
      if (!props.bySession) range.value = [data.filters.from, data.filters.until].map((day) => new Date(day + "T00:00:00"))
      report.value = data
    } catch {
      if (!controller.signal.aborted) error.value = t("An error occurred.")
    } finally {
      if (!controller.signal.aborted) loading.value = false
    }
  },
  { immediate: true },
)
</script>
