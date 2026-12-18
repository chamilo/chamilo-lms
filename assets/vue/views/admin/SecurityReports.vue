<template>
  <section class="space-y-5">
    <SectionHeader
      :title="t(isIds ? 'Simple IDS' : 'Login attempts')"
      :show-student-view-button="false"
    >
      <BaseButton
        :label="t('Back')"
        :route="{ name: 'AdminSecuritySection' }"
        icon="arrow-left"
        type="tertiary-alternative"
      />
    </SectionHeader>
    <p>{{ t("This report contains installation-wide security records.") }}</p>
    <p
      v-if="isIds && report.idsEnabled === false"
      role="status"
      class="text-sm text-gray-70"
    >
      {{ t("IDS is currently disabled. Set IDS_ENABLED=true in your .env to activate scanning.") }}
    </p>
    <form
      class="grid grid-cols-1 items-end gap-3 md:grid-cols-2"
      :class="hideIp ? 'lg:grid-cols-3' : 'lg:grid-cols-4'"
      @submit.prevent="search"
    >
      <BaseSelect
        v-if="isIds"
        id="security-report-type"
        v-model="filters.type"
        name="type"
        :label="t('Detection type')"
        :options="typeOptions"
      />
      <BaseInputText
        v-else
        id="security-report-username"
        v-model="filters.username"
        name="username"
        :label="t('Username')"
        maxlength="255"
      />
      <BaseInputText
        v-if="!hideIp"
        id="security-report-ip"
        v-model="filters.ip"
        name="ip"
        label="IP"
        maxlength="64"
      />
      <BaseCalendar
        id="security-report-from"
        v-model="filters.from"
        :label="t('From')"
      />
      <BaseCalendar
        id="security-report-to"
        v-model="filters.to"
        :label="t('To')"
      />
      <div class="col-span-full flex flex-wrap gap-2">
        <BaseButton
          id="security-report-search"
          :label="t('Search')"
          icon="search"
          type="primary"
          is-submit
          :is-loading="loading"
        />
        <BaseButton
          id="security-report-reset"
          :label="t('Reset')"
          type="secondary"
          @click="reset"
        />
      </div>
    </form>
    <p
      v-if="error"
      role="alert"
      class="text-red-700"
    >
      {{ t("An error occurred") }}
    </p>
    <p
      v-if="hideIp && !loading && !error"
      class="text-sm text-gray-70"
    >
      {{ t("IP addresses are hidden.") }}
    </p>
    <p
      v-if="isIds"
      class="text-sm text-gray-70"
    >
      {{ t("Request URLs, parameters and payloads are omitted to protect sensitive data.") }}
    </p>
    <div
      v-if="!error"
      class="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-3"
    >
      <div
        v-for="chart in charts"
        :key="chart.title"
        class="rounded-lg border p-4"
      >
        <h2 class="mb-2 text-base font-semibold">{{ t(chart.title) }}</h2>
        <Chart
          v-if="chart.data.labels.length"
          :type="chart.type"
          :data="chart.data"
          :options="chart.options || chartOptions"
        />
        <p
          v-else
          class="text-sm text-gray-70"
        >
          {{ t("No results found") }}
        </p>
      </div>
    </div>
    <h2 class="text-lg font-semibold">{{ t(isIds ? "Events" : "Failed login attempts") }}</h2>
    <div data-testid="security-report-table">
      <BaseTable
        :key="tableKey"
        v-model:rows="size"
        :rows-per-page-options="[10, 25, 50, 100]"
        :first="(page - 1) * size"
        :values="report.items || []"
        :total-items="report.total || 0"
        :is-loading="loading"
        :text-for-empty="t('No results found')"
        lazy
        scrollable
        @page="onPage"
      >
        <Column
          :field="isIds ? 'date' : 'login_date'"
          :header="t('Date')"
        />
        <Column
          v-if="isIds"
          field="type"
          :header="t('Detection type')"
        />
        <Column
          v-else
          field="username"
          :header="t('Username')"
        />
        <Column
          v-if="!hideIp"
          :field="isIds ? 'ip' : 'user_ip'"
          header="IP"
        >
          <template #body="{ data }">
            <BaseButton
              v-if="isIds && data.ip"
              :label="data.ip"
              type="tertiary"
              @click="filterIp(data.ip)"
            />
            <span v-else>{{ (isIds ? data.ip : data.user_ip) || "—" }}</span>
          </template>
        </Column>
      </BaseTable>
    </div>
    <template v-if="!isIds && !error">
      <h2 class="text-lg font-semibold">{{ t("Logins with a temporary password") }}</h2>
      <p class="text-sm text-gray-70">{{ t("Latest 100 records") }}</p>
      <div data-testid="temporary-password-logins">
        <BaseTable
          :values="report.temporaryPasswordLogins || []"
          :text-for-empty="t('No results found')"
          scrollable
        >
          <Column
            field="login_date"
            :header="t('Date')"
          />
          <Column
            field="username"
            :header="t('Username')"
          />
          <Column
            v-if="!hideIp"
            field="user_ip"
            header="IP"
          />
        </BaseTable>
      </div>
    </template>
  </section>
</template>

<script setup>
import { computed, onBeforeUnmount, ref, watch } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute } from "vue-router"
import Chart from "primevue/chart"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseCalendar from "../../components/basecomponents/BaseCalendar.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseSelect from "../../components/basecomponents/BaseSelect.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import baseService from "../../services/baseService"

const props = defineProps({ mode: { type: String, required: true } })
const { t } = useI18n()
const route = useRoute()
const isIds = computed(() => props.mode === "ids")
const hideIp = ref(true)
const report = ref({})
const filters = ref({})
const applied = ref({})
const size = ref(25)
const page = ref(1)
const tableKey = ref(0)
const loading = ref(false)
const error = ref(false)
let sequence = 0
let active = true
const scalar = (value) => (typeof value === "string" ? value : "")
const emptyFilters = () => ({ username: "", ip: "", type: "", from: null, to: null })

function formatCalendarDate(value) {
  if (value == null) return ""
  if (typeof value === "string") return value
  if (!(value instanceof Date) || !Number.isFinite(value.getTime())) return "Invalid date"
  // These are calendar-day filters, not UTC timestamps.
  const year = String(value.getFullYear()).padStart(4, "0")
  const month = String(value.getMonth() + 1).padStart(2, "0")
  const day = String(value.getDate()).padStart(2, "0")
  return `${year}-${month}-${day}`
}

function parseCalendarDate(value) {
  if (!/^\d{4}-\d{2}-\d{2}$/.test(value)) return null
  const [year, month, day] = value.split("-").map(Number)
  const date = new Date(0)
  date.setHours(0, 0, 0, 0)
  date.setFullYear(year, month - 1, day)
  return formatCalendarDate(date) === value ? date : null
}

function serializeFilters(values) {
  return { ...values, from: formatCalendarDate(values.from), to: formatCalendarDate(values.to) }
}
const typeOptions = computed(() => [
  { label: t("All event types"), value: "" },
  ...[...new Set([...(report.value.knownTypes || []), ...(filters.value.type ? [filters.value.type] : [])])].map(
    (value) => ({ label: value, value }),
  ),
])
const chartOptions = { responsive: true, scales: { y: { beginAtZero: true, ticks: { precision: 0 } } } }
const red = "#fda4af"
const green = "#16a34a"
const blue = "#93c5fd"
function dataset(label, values, color) {
  return { label: t(label), data: values.map(Number), backgroundColor: color, borderColor: color, tension: 0.3 }
}
function series(title, type, rows, key, value, label, color, format = String) {
  return {
    title,
    type,
    data: {
      labels: rows.map((row) => format(row[key])),
      datasets: [
        dataset(
          label,
          rows.map((row) => row[value]),
          color,
        ),
      ],
    },
  }
}
const charts = computed(() => {
  const stats = report.value.stats
  if (!stats) return []
  if (isIds.value) {
    const result = [
      series(
        "Events by day (last 7 days)",
        "bar",
        Object.entries(stats.byDay || {}).map(([day, count]) => ({ day, count })),
        "day",
        "count",
        "Events",
        blue,
      ),
      {
        title: "Events by type (last 30 days)",
        type: "doughnut",
        options: { responsive: true, plugins: { legend: { position: "bottom" } } },
        data: {
          labels: Object.keys(stats.byType || {}),
          datasets: [
            {
              data: Object.values(stats.byType || {}).map(Number),
              backgroundColor: [red, "#fdba74", "#c4b5fd", "#f9a8d4", blue],
            },
          ],
        },
      },
    ]
    if (!hideIp.value)
      result.push(series("Top attacking IPs (last 30 days)", "bar", stats.topIps || [], "ip", "count", "Events", red))
    return result
  }
  const result = [
    series("Attempts by day (last 7 days)", "line", stats.byDay || [], "day", "failed", "Failed attempts", red),
    series(
      "Failed attempts by month (last 12 months)",
      "line",
      stats.byMonth || [],
      "month",
      "failed",
      "Failed attempts",
      red,
      (value) => String(value).slice(0, 7),
    ),
    {
      title: "Success vs failed (last 30 days)",
      type: "bar",
      options: { ...chartOptions, scales: { x: { stacked: true }, y: { ...chartOptions.scales.y, stacked: true } } },
      data: {
        labels: (stats.successVsFailed || []).map((row) => row.day),
        datasets: [
          dataset(
            "Failed",
            (stats.successVsFailed || []).map((row) => row.failed_cnt),
            red,
          ),
          dataset(
            "Success",
            (stats.successVsFailed || []).map((row) => row.success_cnt),
            green,
          ),
        ],
      },
    },
    series(
      "Attempts by hour (last 7 days)",
      "bar",
      stats.byHour || [],
      "hour",
      "failed",
      "Failed attempts",
      red,
      (value) => `${String(value).padStart(2, "0")}:00`,
    ),
  ]
  if (!hideIp.value) {
    result.splice(1, 0, series("Top IPs (last 30 days)", "bar", stats.topIps || [], "ip", "failed", "Attempts", red))
    result.push(
      series(
        "Unique IPs per day (last 30 days)",
        "line",
        stats.uniqueIps || [],
        "day",
        "unique_ips",
        "Unique IPs",
        blue,
      ),
    )
  }
  return result
})
async function load() {
  const current = ++sequence
  loading.value = true
  error.value = false
  try {
    const endpoint = isIds.value ? "/admin/security/simple-ids-data" : "/admin/security/login-attempts-data"
    const data = await baseService.get(
      endpoint,
      { ...applied.value, page: page.value, pageSize: size.value },
      { skipCourseContext: true },
    )
    if (!active || current !== sequence) return
    if (!Array.isArray(data.items)) throw new Error("Invalid security report response")
    report.value = data
    hideIp.value = data.hideIp
    if (data.hideIp) {
      filters.value.ip = ""
      applied.value.ip = ""
    }
  } catch {
    if (active && current === sequence) {
      report.value = {}
      hideIp.value = true
      error.value = true
    }
  } finally {
    if (active && current === sequence) loading.value = false
  }
}
function search() {
  applied.value = serializeFilters(filters.value)
  page.value = 1
  tableKey.value++
  load()
}
function reset() {
  filters.value = emptyFilters()
  search()
}
function filterIp(ip) {
  filters.value.ip = ip
  search()
}
function onPage(event) {
  const nextSize = Math.min(100, Math.max(1, event.rows))
  page.value = nextSize === event.rows ? event.page + 1 : 1
  size.value = nextSize
  if (nextSize !== event.rows) tableKey.value++
  load()
}
watch(
  [() => props.mode, () => route.fullPath],
  () => {
    report.value = {}
    hideIp.value = true
    const queryFilters = Object.fromEntries(Object.keys(emptyFilters()).map((key) => [key, scalar(route.query[key])]))
    filters.value = {
      ...queryFilters,
      from: parseCalendarDate(queryFilters.from),
      to: parseCalendarDate(queryFilters.to),
    }
    applied.value = queryFilters
    page.value = Math.min(1000000, Math.max(1, Number.parseInt(scalar(route.query.page), 10) || 1))
    size.value = Math.min(100, Math.max(1, Number.parseInt(scalar(route.query.pageSize), 10) || 25))
    tableKey.value++
    load()
  },
  { immediate: true },
)
onBeforeUnmount(() => {
  active = false
  sequence++
})
</script>
