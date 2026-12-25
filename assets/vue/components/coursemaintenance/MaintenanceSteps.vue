<template>
  <ol class="flex flex-wrap items-center gap-4">
    <li
      v-for="(label, index) in steps"
      :key="label"
      :aria-current="index + 1 === current ? 'step' : undefined"
      :class="index + 1 === current ? 'font-semibold text-primary' : 'text-gray-90'"
      class="flex items-center gap-2"
    >
      <span
        :class="index + 1 === current ? 'border-primary bg-primary text-white' : 'border-gray-25 bg-white'"
        class="flex h-6 w-6 items-center justify-center rounded-full border text-caption"
      >
        <BaseIcon
          v-if="index + 1 < current"
          icon="confirm"
          size="small"
        />
        <template v-else>{{ index + 1 }}</template>
      </span>
      {{ label }}
    </li>
  </ol>
</template>

<script setup>
import BaseIcon from "../basecomponents/BaseIcon.vue"

defineProps({
  steps: {
    type: Array,
    required: true,
  },
  current: {
    type: Number,
    required: true,
  },
})
</script>
