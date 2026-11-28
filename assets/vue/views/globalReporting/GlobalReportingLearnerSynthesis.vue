<template>
  <section
    class="overflow-hidden rounded-xl border border-gray-25 bg-white shadow-sm"
    data-testid="learner-synthesis"
  >
    <header class="flex items-center gap-3 border-b border-gray-25 p-4">
      <BaseIcon
        icon="tracking"
        class="ch-tool-icon"
      />
      <h2 class="text-lg font-semibold text-gray-90">{{ t("Synthesis") }}</h2>
    </header>

    <div class="grid gap-4 p-4 md:grid-cols-2">
      <article
        class="flex items-start gap-3 rounded-lg border border-gray-25 bg-support-2 p-4"
        data-testid="learner-synthesis-average"
      >
        <span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-lg bg-support-1 text-primary">
          <BaseIcon icon="progress-star" />
        </span>
        <div class="min-w-0 flex-1">
          <h3 class="text-body-2 font-semibold text-gray-90">{{ t("Average progress in sessions") }}</h3>
          <p class="mt-1 text-2xl font-semibold text-primary">{{ formatPercent(synthesis.averageProgress) }}</p>
          <ProgressBar
            :value="Number(synthesis.averageProgress || 0)"
            :show-value="false"
            class="mt-2 h-2"
          />
        </div>
      </article>

      <article
        class="flex items-start gap-3 rounded-lg border border-gray-25 bg-support-2 p-4"
        data-testid="learner-synthesis-last-week"
      >
        <span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-lg bg-support-1 text-primary">
          <BaseIcon icon="clock" />
        </span>
        <div class="min-w-0 flex-1">
          <h3 class="text-body-2 font-semibold text-gray-90">{{ t("Time spent in courses last week") }}</h3>
          <p class="mt-1 text-2xl font-semibold text-primary">{{ formatDuration(synthesis.lastWeek.timeSeconds) }}</p>
          <p class="text-caption text-gray-50">{{ synthesis.lastWeek.start }} - {{ synthesis.lastWeek.end }}</p>
        </div>
        <div class="no-print flex shrink-0 flex-wrap justify-end gap-2">
          <BaseButton
            :label="t('Details')"
            icon="clock"
            size="small"
            type="primary"
            @click="detailsVisible = true"
          />
          <BaseButton
            :label="t('Export to CSV')"
            icon="file-delimited-outline"
            only-icon
            size="small"
            type="primary-alternative"
            :is-loading="exportFormat === 'time-csv'"
            @click="emit('export', 'csv')"
          />
          <BaseButton
            :label="t('Export to XLS')"
            icon="file-excel"
            only-icon
            size="small"
            type="primary-alternative"
            :is-loading="exportFormat === 'time-xlsx'"
            @click="emit('export', 'xlsx')"
          />
        </div>
      </article>
    </div>

    <div class="px-4 pb-4">
      <BaseAccordion
        v-model="openPanels"
        :panels="panels"
        multiple
      >
        <template #sessions>
          <p
            v-if="!synthesis.sessions.length"
            class="text-body-2 text-gray-50"
          >
            {{ t("No results found") }}
          </p>
          <div
            v-for="(session, index) in synthesis.sessions"
            :key="session.sessionId"
            :class="{ 'mt-3': index > 0 }"
          >
            <div class="flex justify-between gap-2 text-body-2">
              <span class="text-gray-90">{{ session.title }}</span>
              <span class="text-gray-50">{{ formatPercent(session.progress) }}</span>
            </div>
            <ProgressBar
              :value="Number(session.progress || 0)"
              :show-value="false"
              class="mt-1 h-2"
            />
          </div>
        </template>

        <template #weeks>
          <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-4">
            <table
              v-for="(weekGroup, index) in weekGroups"
              :key="index"
              class="w-full text-body-2"
            >
              <thead>
                <tr class="border-b border-gray-25 text-left text-caption text-gray-50">
                  <th class="py-2 font-semibold">{{ t("Week") }}</th>
                  <th class="py-2 text-right font-semibold">{{ t("Time spent") }}</th>
                </tr>
              </thead>
              <tbody>
                <tr
                  v-for="week in weekGroup"
                  :key="week.label"
                  class="border-b border-gray-20 text-gray-90"
                >
                  <td class="py-2">{{ week.label }}</td>
                  <td class="py-2 text-right">{{ formatDuration(week.timeSeconds) }}</td>
                </tr>
              </tbody>
            </table>
          </div>
        </template>
      </BaseAccordion>
    </div>

    <BaseDialog
      v-model:is-visible="detailsVisible"
      :title="t('Time report')"
      header-icon="clock"
      :close-label="t('Close')"
    >
      <p
        v-if="!synthesis.lastWeek.connections.length"
        class="text-sm text-gray-50"
      >
        {{ t("No results found") }}
      </p>
      <div
        v-else
        class="overflow-x-auto"
      >
        <table
          class="w-full text-body-2 text-gray-90"
          data-testid="learner-time-report"
        >
          <thead>
            <tr class="border-b border-gray-25 text-left text-caption text-gray-50">
              <th class="p-2">{{ t("Session name") }}</th>
              <th class="p-2">{{ t("Course name") }}</th>
              <th class="p-2">{{ t("Starting access date") }}</th>
              <th class="p-2">{{ t("Ending access date") }}</th>
              <th class="p-2 text-right">{{ t("Time spent") }}</th>
            </tr>
          </thead>
          <tbody
            v-for="(day, index) in connectionDays"
            :key="day.date"
            :class="index % 2 ? 'bg-support-1' : 'bg-gray-15'"
          >
            <tr
              v-for="(connection, connectionIndex) in day.connections"
              :key="connectionIndex"
            >
              <td class="p-2">{{ connection.sessionTitle || "-" }}</td>
              <td class="p-2">{{ connection.courseTitle }}</td>
              <td class="p-2">{{ connection.loginDate }}</td>
              <td class="p-2">{{ connection.logoutDate }}</td>
              <td class="p-2 text-right">{{ formatDuration(connection.timeSeconds) }}</td>
            </tr>
            <tr class="border-b border-gray-25 font-semibold">
              <td
                class="p-2 text-right"
                colspan="4"
              >
                {{ t("Total") }}
              </td>
              <td class="p-2 text-right">{{ formatDuration(day.timeSeconds) }}</td>
            </tr>
          </tbody>
        </table>
      </div>
    </BaseDialog>
  </section>
</template>

<script setup>
import ProgressBar from "primevue/progressbar"
import { computed, ref } from "vue"
import { useI18n } from "vue-i18n"
import BaseAccordion from "../../components/basecomponents/BaseAccordion.vue"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseDialog from "../../components/basecomponents/BaseDialog.vue"
import BaseIcon from "../../components/basecomponents/BaseIcon.vue"

const props = defineProps({
  // meta.synthesis of the learner-detail report (tracking.improve_tracking_in_mystudent_php).
  synthesis: { type: Object, required: true },
  // The export in progress in the parent view, to show its button as loading.
  exportFormat: { type: String, default: "" },
})
const emit = defineEmits(["export"])

const { t } = useI18n()
const detailsVisible = ref(false)

const panels = computed(() => [
  { value: "sessions", title: t("Session progress"), testid: "learner-synthesis-sessions" },
  { value: "weeks", title: t("Weekly time spent summary"), testid: "learner-synthesis-weeks" },
])
// The session progress starts open, the weekly summary closed.
const openPanels = ref(["sessions"])

// Four columns of weeks, as in the legacy page.
const weekGroups = computed(() => {
  const weeks = props.synthesis.weeks || []
  const size = Math.ceil(weeks.length / 4) || 1
  const groups = []
  for (let index = 0; index < weeks.length; index += size) {
    groups.push(weeks.slice(index, index + size))
  }

  return groups
})

// The connections of last week grouped by local day, each day with its total.
const connectionDays = computed(() => {
  const days = []
  for (const connection of props.synthesis.lastWeek.connections || []) {
    const date = String(connection.loginDate).slice(0, 10)
    let day = days[days.length - 1]
    if (!day || day.date !== date) {
      day = { date, connections: [], timeSeconds: 0 }
      days.push(day)
    }
    day.connections.push(connection)
    day.timeSeconds += Number(connection.timeSeconds || 0)
  }

  return days
})

/**
 * Formats seconds as HH:MM:SS, with more than 24 hours when needed.
 *
 * @param {number} value
 * @returns {string}
 */
function formatDuration(value) {
  const seconds = Math.max(0, Number(value || 0))
  return [Math.floor(seconds / 3600), Math.floor((seconds % 3600) / 60), Math.floor(seconds % 60)]
    .map((part) => String(part).padStart(2, "0"))
    .join(":")
}

/**
 * Formats a percentage without useless decimals.
 *
 * @param {number} value
 * @returns {string}
 */
function formatPercent(value) {
  return `${Number(value || 0)
    .toFixed(2)
    .replace(/\.00$/u, "")}%`
}
</script>
