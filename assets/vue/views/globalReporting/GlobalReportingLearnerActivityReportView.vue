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
        :route="{
          name: 'GlobalReportingLearnerDetail',
          params: route.params,
          query: { ...route.query, mode: undefined },
        }"
      />
    </SectionHeader>

    <BaseMessage
      v-if="errorMessage"
      type="danger"
    >
      {{ errorMessage }}
    </BaseMessage>

    <template v-else-if="user">
      <p>
        {{ t("User") }}: <strong>{{ user }}</strong>
      </p>

      <BaseRouteTabs
        :selected-tab="byDay ? 1 : 0"
        :tabs="tabs"
      />

      <form
        class="grid items-start gap-4 pt-2 md:grid-cols-3"
        @submit.prevent="download"
      >
        <BaseCalendar
          id="activity-report-range"
          v-model="range"
          :label="`${t('From')} - ${t('Until')}`"
          type="range"
          :show-time="false"
        />
        <BaseCheckbox
          v-if="byDay"
          id="activity-report-reduced"
          v-model="reduced"
          name="reduced"
          :label="t('Reduced report')"
        />
        <div :class="{ 'md:col-start-1': byDay }">
          <BaseButton
            :label="t('Generate report')"
            icon="file-pdf"
            type="primary"
            is-submit
            :disabled="!validRange"
          />
        </div>
      </form>
    </template>
  </section>
</template>

<script setup>
import { computed, onMounted, ref } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute } from "vue-router"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseCalendar from "../../components/basecomponents/BaseCalendar.vue"
import BaseCheckbox from "../../components/basecomponents/BaseCheckbox.vue"
import BaseMessage from "../../components/basecomponents/BaseMessage.vue"
import BaseRouteTabs from "../../components/basecomponents/BaseRouteTabs.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import globalReportingService from "../../services/globalReportingService"

const { t } = useI18n()
const route = useRoute()

const user = ref("")
const errorMessage = ref("")
const range = ref([])
const reduced = ref(false)

const byDay = computed(() => "day" === route.query.mode)
const tabs = computed(() => [
  { title: t("Certificate of achievement"), to: { query: { ...route.query, mode: undefined } } },
  { title: t("Certificate of achievement by day"), to: { query: { ...route.query, mode: "day" } } },
])
// A course tutor only opens the report of a learner from the course.
const scope = { cid: route.query.cid, sid: route.query.sid }
const validRange = computed(() => range.value?.length === 2 && range.value.every((date) => date instanceof Date))

function toDay(date) {
  return [
    date.getFullYear(),
    String(date.getMonth() + 1).padStart(2, "0"),
    String(date.getDate()).padStart(2, "0"),
  ].join("-")
}

function download() {
  const [from, to] = range.value.map(toDay)

  window.location.href = globalReportingService.getLearnerActivityReportUrl(route.params.userId, {
    ...scope,
    mode: byDay.value ? "day" : undefined,
    from,
    to,
    reduced: byDay.value && reduced.value ? 1 : undefined,
  })
}

onMounted(async () => {
  try {
    const report = await globalReportingService.getLearnerActivityReport(route.params.userId, scope)
    user.value = report.user
    range.value = [report.from, report.to].map((day) => new Date(`${day}T00:00:00`))
  } catch (error) {
    errorMessage.value = t(error?.response?.data?.detail || "An error occurred")
  }
})
</script>
