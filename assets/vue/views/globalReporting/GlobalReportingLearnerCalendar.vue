<template>
  <section
    class="space-y-4"
    data-testid="learner-calendar"
  >
    <SectionHeader
      class="section-header--plain"
      size="3"
      icon="agenda-plan"
      :title="t('Learning calendar')"
      :show-student-view-button="false"
    />
    <dl class="grid grid-cols-1 gap-4 sm:grid-cols-3">
      <div
        v-for="figure in calendar.figures"
        :key="figure.label"
        class="rounded-xl bg-gray-20 p-4"
      >
        <dt class="text-sm font-medium text-gray-90">{{ figure.label }}</dt>
        <dd class="mt-2 text-xl font-semibold text-gray-90">{{ figure.value }}</dd>
      </div>
    </dl>
    <Chart
      v-if="calendar.points.length"
      type="line"
      class="h-80"
      :data="chartData"
      :options="chartOptions"
    />
  </section>
</template>

<script setup>
import { computed } from "vue"
import { useI18n } from "vue-i18n"
import Chart from "primevue/chart"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import { useTheme } from "../../composables/theme"

// The days of a learner in the calendar of the LearningCalendar plugin, on the learner report.
const props = defineProps({
  calendar: { type: Object, required: true },
})

const { t } = useI18n()
const { getColorTheme } = useTheme()

const chartData = computed(() => {
  const color = getColorTheme("--color-primary-base").value.to("srgb").toString({ format: "hex" })

  return {
    labels: props.calendar.points.map(([date]) => date),
    datasets: [
      {
        label: t("Number of days"),
        data: props.calendar.points.map(([, days]) => days),
        borderColor: color,
        backgroundColor: color,
      },
    ],
  }
})
const chartOptions = {
  maintainAspectRatio: false,
  plugins: { legend: { display: false } },
  scales: { y: { suggestedMin: -20, suggestedMax: 20, title: { display: true, text: t("Number of days") } } },
}
</script>
