<template>
  <section class="space-y-6">
    <SectionHeader
      :title="t('Attendances')"
      :show-student-view-button="false"
    >
      <BaseButton
        :label="t('Back')"
        icon="back"
        only-icon
        type="primary-text"
        :route="backRoute"
      />
    </SectionHeader>

    <p v-if="report">
      {{ t("User") }}: <strong>{{ report.user }}</strong>
    </p>

    <form
      class="grid items-start gap-4 pt-2 md:grid-cols-3"
      @submit.prevent="load"
    >
      <BaseCalendar
        id="attendances-from"
        v-model="from"
        :label="t('Start date')"
        show-time
      />
      <BaseCalendar
        id="attendances-to"
        v-model="to"
        :label="t('End date')"
        show-time
      />
      <div>
        <BaseButton
          :label="t('Search')"
          icon="search"
          type="primary"
          is-submit
          :disabled="!from || !to"
          :is-loading="loading"
        />
      </div>
    </form>

    <BaseMessage
      v-if="errorMessage"
      type="danger"
    >
      {{ errorMessage }}
    </BaseMessage>

    <BaseTable
      v-else-if="report"
      v-model:rows="rows"
      :values="report.items"
      :total-items="report.items.length"
      :is-loading="loading"
      :text-for-empty="t('No results found')"
    >
      <Column :header="t('Date')">
        <template #body="{ data }">{{ numericDatetime(data.date.replace(" ", "T")) }}</template>
      </Column>
      <Column :header="t('Course')">
        <template #body="{ data }">
          <BaseAppLink
            v-if="data.url"
            :url="data.url"
            class="text-primary hover:underline"
          >
            {{ courseTitle(data) }}
          </BaseAppLink>
          <span v-else>{{ courseTitle(data) }}</span>
        </template>
      </Column>
      <Column :header="t('Present')">
        <template #body="{ data }">{{ data.present ? t("Present") : "-" }}</template>
      </Column>
    </BaseTable>
  </section>
</template>

<script setup>
import { computed, onMounted, ref } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute } from "vue-router"
import Column from "primevue/column"
import BaseAppLink from "../../components/basecomponents/BaseAppLink.vue"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseCalendar from "../../components/basecomponents/BaseCalendar.vue"
import BaseMessage from "../../components/basecomponents/BaseMessage.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import { useFormatDate } from "../../composables/formatDate"
import globalReportingService from "../../services/globalReportingService"
import { learnerReportRoute } from "../../utils/sessionReportingNavigation"

const { t } = useI18n()
const route = useRoute()
const { numericDatetime } = useFormatDate()

const report = ref(null)
const from = ref(null)
const to = ref(null)
const rows = ref(20)
const loading = ref(false)
const errorMessage = ref("")

const backRoute = computed(() => learnerReportRoute(route))

function courseTitle(row) {
  return row.session ? `${row.course} (${row.session})` : row.course
}

function toDateTime(date) {
  if (!date) return undefined

  const pad = (value) => String(value).padStart(2, "0")

  return (
    [date.getFullYear(), pad(date.getMonth() + 1), pad(date.getDate())].join("-") +
    ` ${pad(date.getHours())}:${pad(date.getMinutes())}`
  )
}

async function load() {
  loading.value = true
  errorMessage.value = ""

  try {
    report.value = await globalReportingService.getLearnerAttendances(route.params.userId, {
      from: toDateTime(from.value),
      to: toDateTime(to.value),
    })
    from.value = new Date(report.value.from.replace(" ", "T"))
    to.value = new Date(report.value.to.replace(" ", "T"))
  } catch (error) {
    errorMessage.value = t(error?.response?.data?.detail || "An error occurred")
  } finally {
    loading.value = false
  }
}

onMounted(load)
</script>
