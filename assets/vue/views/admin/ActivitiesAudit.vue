<template>
  <section class="space-y-5">
    <SectionHeader
      :title="t('Activities audit')"
      :show-student-view-button="false"
    >
      <BaseButton
        :label="t('Reports catalog')"
        icon="format-list-bulleted"
        :route="{ name: 'AdminReportsCatalog' }"
        type="tertiary-alternative"
      />
      <BaseButton
        :label="t('Back')"
        :route="{ name: 'AdminSecuritySection' }"
        icon="arrow-left"
        type="tertiary-alternative"
      />
    </SectionHeader>
    <p>{{ t("Important activities") }}</p>
    <form
      class="grid grid-cols-1 items-start gap-3 lg:grid-cols-3"
      @submit.prevent="search"
    >
      <BaseInputText
        id="activities-audit-keyword"
        v-model="keyword"
        :label="t('Keyword')"
        name="keyword"
        maxlength="255"
      />
      <BaseSelect
        id="activities-audit-group"
        v-model="group"
        :label="t('Category')"
        :options="groups"
        name="group"
        @change="changeGroup"
      />
      <BaseSelect
        id="activities-audit-event"
        v-model="eventType"
        :label="t('Event type')"
        :options="eventOptions"
        :is-loading="catalogLoading"
        name="event"
        filter
        @change="search"
      />
      <div class="flex flex-wrap gap-2 lg:col-span-3">
        <BaseButton
          id="activities-audit-search"
          :label="t('Search')"
          icon="search"
          type="primary"
          is-submit
          :is-loading="loading"
        />
        <BaseButton
          :label="t('Clear')"
          type="secondary"
          @click="clear"
        />
      </div>
    </form>
    <p
      v-if="catalogError || error"
      role="alert"
      class="text-red-700"
    >
      {{ t("An error occurred") }}
    </p>
    <p
      v-if="restricted"
      class="text-sm text-gray-70"
    >
      {{ t("Ambiguous cross-portal events are excluded from this report.") }}
    </p>
    <p class="text-sm text-gray-70">
      {{ t("Protected event values are omitted. Keyword search does not include protected or structured values.") }}
      {{ hideIp ? t("IP addresses are hidden; keyword search excludes event values.") : "" }}
    </p>
    <p
      v-if="timezone"
      class="text-sm text-gray-70"
    >
      {{ t("Date") }}: {{ timezone }}
    </p>
    <div data-testid="activities-audit-table">
      <BaseTable
        :key="tableKey"
        v-model:rows="size"
        v-model:sort-field="sortField"
        v-model:sort-order="sortOrder"
        :values="items"
        :total-items="total"
        :is-loading="loading"
        :text-for-empty="t('No results found')"
        data-key="id"
        lazy
        scrollable
        @page="onPage"
        @sort="onSort"
      >
        <Column
          field="eventType"
          :header="t('Event type')"
          sortable
        />
        <Column
          field="dataType"
          :header="t('Data type')"
          sortable
        />
        <Column
          field="value"
          :header="t('Value')"
          :sortable="searchValues"
        >
          <template #body="{ data }">
            <span
              v-if="data.value === null"
              class="text-gray-50"
              >{{ t("Hidden") }}</span
            >
            <span
              v-else
              class="whitespace-pre-wrap break-all"
              >{{ data.value || "—" }}</span
            >
          </template>
        </Column>
        <Column
          field="courseId"
          :header="t('Course')"
          sortable
        >
          <template #body="{ data }">
            <BaseAppLink
              v-if="data.courseId > 0"
              :url="`/admin/course-edit/${data.courseId}`"
              class="text-primary underline"
              >{{ data.courseId }}</BaseAppLink
            >
            <span v-else>—</span>
          </template>
        </Column>
        <Column
          field="sessionId"
          :header="t('Session')"
          sortable
        >
          <template #body="{ data }">
            <BaseAppLink
              v-if="data.sessionId > 0"
              :url="
                data.modernOverview
                  ? `/admin/session-overview?id_session=${data.sessionId}`
                  : `/main/session/resume_session.php?id_session=${data.sessionId}`
              "
              class="text-primary underline"
              >{{ data.sessionId }}</BaseAppLink
            >
            <span v-else>—</span>
          </template>
        </Column>
        <Column
          field="username"
          :header="t('Username')"
          sortable
        >
          <template #body="{ data }">
            <BaseAppLink
              :url="`/admin/user-information/${data.userId}`"
              class="text-primary underline"
              >{{ data.username }}</BaseAppLink
            >
          </template>
        </Column>
        <Column
          v-if="!hideIp"
          field="userIp"
          :header="t('IP address')"
        >
          <template #body="{ data }">{{ data.userIp || t("Unknown") }}</template>
        </Column>
        <Column
          field="date"
          :header="t('Date')"
          sortable
        >
          <template #body="{ data }">
            <span class="whitespace-nowrap tabular-nums">{{ data.date || "—" }}</span>
          </template>
        </Column>
      </BaseTable>
    </div>
  </section>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute } from "vue-router"
import BaseAppLink from "../../components/basecomponents/BaseAppLink.vue"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseSelect from "../../components/basecomponents/BaseSelect.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import baseService from "../../services/baseService"

const { t } = useI18n()
const route = useRoute()
const scalar = (value) => (typeof value === "string" ? value : "")
const keyword = ref(scalar(route.query.keyword).slice(0, 255))
const appliedKeyword = ref(keyword.value)
const eventType = ref(scalar(route.query.event).slice(0, 255))
const group = ref("all")
const allTypes = ref([])
const items = ref([])
const total = ref(0)
const page = ref(1)
const size = ref(50)
const sortColumns = ["eventType", "dataType", "value", "courseId", "sessionId", "username", "", "date"]
const initialSort = scalar(route.query.sort) || sortColumns[Number(route.query.activities_column)]
const sortField = ref(sortColumns.includes(initialSort) && initialSort ? initialSort : "date")
const sortOrder = ref(
  (scalar(route.query.direction) || scalar(route.query.activities_direction)).toLowerCase() === "asc" ? 1 : -1,
)
const hideIp = ref(true)
const searchValues = ref(false)
const restricted = ref(false)
const timezone = ref("")
const loading = ref(false)
const error = ref(false)
const catalogLoading = ref(false)
const catalogError = ref(false)
const tableKey = ref(0)
let sequence = 0
let active = true

const groupLabels = {
  course: "Course",
  session: "Session",
  user: "User",
  soc: "Social",
  msg: "Message",
  message: "Message",
  wiki: "Wiki",
  resource: "Resource",
  ws: "Webservice",
}
function eventGroup(type) {
  const prefix = type.toLowerCase().split("_", 1)[0]
  return Object.hasOwn(groupLabels, prefix) ? groupLabels[prefix] : "Other"
}
const groups = computed(() => [
  { label: t("All"), value: "all" },
  ...[...new Set(allTypes.value.map(eventGroup))].map((value) => ({ label: t(value), value })),
])
const eventOptions = computed(() => [
  { label: t("All"), value: "" },
  ...[...new Set([...allTypes.value, ...(eventType.value ? [eventType.value] : [])])]
    .filter((type) => group.value === "all" || eventGroup(type) === group.value)
    .map((value) => ({ label: value, value })),
])

async function loadCatalog() {
  catalogLoading.value = true
  catalogError.value = false
  try {
    const data = await baseService.get("/admin/activities-audit-data/event-types", {}, { skipCourseContext: true })
    if (active) allTypes.value = data.items
  } catch {
    if (active) catalogError.value = true
  } finally {
    if (active) catalogLoading.value = false
  }
}

async function load() {
  const current = ++sequence
  loading.value = true
  error.value = false
  try {
    const data = await baseService.get(
      "/admin/activities-audit-data",
      {
        keyword: appliedKeyword.value,
        event: eventType.value,
        group: group.value,
        page: page.value,
        size: size.value,
        sort: sortField.value,
        direction: sortOrder.value === 1 ? "asc" : "desc",
      },
      { skipCourseContext: true },
    )
    if (active && current === sequence) {
      items.value = data.items
      total.value = data.total
      hideIp.value = data.hideIp
      searchValues.value = data.searchValues
      restricted.value = data.restricted
      timezone.value = data.timezone
      if (!searchValues.value && sortField.value === "value") sortField.value = "date"
    }
  } catch {
    if (active && current === sequence) {
      items.value = []
      total.value = 0
      error.value = true
    }
  } finally {
    if (active && current === sequence) loading.value = false
  }
}

function search() {
  appliedKeyword.value = keyword.value.trim()
  page.value = 1
  tableKey.value++
  load()
}

function clear() {
  keyword.value = ""
  eventType.value = ""
  group.value = "all"
  search()
}

function changeGroup() {
  if (eventType.value && group.value !== "all" && eventGroup(eventType.value) !== group.value) {
    eventType.value = ""
  }
  search()
}

function onPage(event) {
  page.value = event.page + 1
  size.value = event.rows
  load()
}

function onSort(event) {
  sortField.value = event.sortField || "date"
  sortOrder.value = event.sortOrder || -1
  page.value = 1
  tableKey.value++
  load()
}

onMounted(() => {
  loadCatalog()
  load()
})
onBeforeUnmount(() => {
  active = false
  sequence++
})
</script>
