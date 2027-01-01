<template>
  <figure
    class="rounded-xl border border-gray-20 bg-white p-4 shadow-sm"
    data-testid="gradebook-learner-chart"
  >
    <figcaption class="mb-4 text-center font-semibold text-gray-90">{{ t("Results and feedback") }}</figcaption>
    <BaseChart
      :data="data"
      :options="options"
      type="line"
    />
  </figure>
</template>

<script setup>
import { computed } from "vue"
import { useI18n } from "vue-i18n"
import BaseChart from "../basecomponents/BaseChart.vue"

const props = defineProps({
  labels: {
    type: Array,
    required: true,
  },
  mine: {
    type: Array,
    required: true,
  },
  average: {
    type: Array,
    required: true,
  },
  // The highest score when the platform uses its own scale, percentages without it
  maximum: {
    type: Number,
    default: null,
  },
})

const { t } = useI18n()

const data = computed(() => ({
  labels: props.labels,
  datasets: [
    {
      label: t("Me"),
      backgroundColor: "rgb(255, 99, 132)",
      borderColor: "rgb(255, 99, 132)",
      data: props.mine,
    },
    {
      label: t("Average"),
      backgroundColor: "rgb(75, 192, 192)",
      borderColor: "rgb(75, 192, 192)",
      data: props.average,
    },
  ],
}))
const options = computed(() => ({
  scales: {
    y:
      null === props.maximum
        ? { beginAtZero: true, max: 100, ticks: { callback: (value) => `${value}%` } }
        : { beginAtZero: true, max: props.maximum },
  },
}))
</script>
