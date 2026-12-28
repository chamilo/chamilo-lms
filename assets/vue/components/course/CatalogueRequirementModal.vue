<template>
  <BaseDialog
    v-model:is-visible="visible"
    :close-label="t('Close')"
    :style="{ width: '30rem' }"
    :title="t('Session requirements and dependencies')"
  >
    <div v-if="hasData">
      <div
        v-for="section in requirements"
        :key="section.name"
        class="mb-4"
      >
        <h4 class="mb-2 font-semibold text-gray-90">
          {{ $t(section.name) }}
        </h4>
        <ul class="list-disc ps-5 text-sm text-gray-90">
          <li
            v-for="req in section.requirements"
            :key="req.name"
            class="flex items-center gap-2"
          >
            <i
              v-if="req.status !== null"
              :class="req.status ? 'mdi mdi-check-circle text-success' : 'mdi mdi-alert-circle text-danger'"
            ></i>
            <span
              dir="auto"
              v-html="req.adminLink || req.name"
            ></span>
          </li>
        </ul>
      </div>

      <div
        v-if="graphImage"
        class="mt-4 text-center"
      >
        <img
          :src="graphImage"
          :alt="$t('Graph')"
          class="max-w-full max-h-96 mx-auto rounded"
        />
      </div>
    </div>

    <div
      v-else
      class="text-sm text-gray-90"
    >
      {{ t("No dependencies") }}
    </div>
  </BaseDialog>
</template>

<script setup>
import BaseDialog from "../basecomponents/BaseDialog.vue"
import { computed } from "vue"
import { useI18n } from "vue-i18n"

const { t } = useI18n()

const props = defineProps({
  modelValue: Boolean,
  courseId: Number,
  sessionId: Number,
  requirements: Array,
  dependencies: Array,
  graphImage: String,
})

const emit = defineEmits(["update:modelValue"])

const visible = computed({
  get: () => props.modelValue,
  set: (value) => emit("update:modelValue", value),
})

const requirements = computed(() => props.requirements || [])
const dependencies = computed(() => props.dependencies || [])

const hasData = computed(() => {
  return requirements.value.length > 0 || dependencies.value.length > 0
})
</script>
