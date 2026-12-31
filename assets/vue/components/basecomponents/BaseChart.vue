<template>
  <PrimeChart
    :data="data"
    :options="options"
    class="w-full md:w-30rem flex justify-center"
    :type="type"
  />
</template>

<script setup>
import PrimeChart from "primevue/chart"

defineProps({
  data: {
    type: Object,
    required: true,
  },
  type: {
    type: String,
    default: "pie",
  },
  options: {
    type: Object,
    default: () => ({}),
  },
})
</script>
