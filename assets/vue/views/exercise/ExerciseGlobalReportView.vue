<template>
  <section class="space-y-6">
    <div class="flex flex-col gap-3 rounded-xl border border-gray-20 bg-white p-4 shadow-sm md:flex-row md:items-center md:justify-between">
      <div>
        <h1 class="text-2xl font-semibold text-gray-90">
          {{ t("Exercises global report") }}
        </h1>
        <p class="mt-1 text-sm text-gray-90">
          {{ t("Select a course and export the global exercise results report as CSV.") }}
        </p>
      </div>

      <div class="flex flex-wrap items-center gap-1 rounded-xl border border-gray-20 bg-white px-2 py-1 shadow-sm">
        <BaseButton
          :label="t('Back to reports catalog')"
          :route="{ name: 'AdminReportsCatalog' }"
          icon="back"
          only-icon
          size="small"
          type="tertiary-alternative-text"
        />
      </div>
    </div>

    <form
      class="rounded-xl border border-gray-20 bg-white p-4 shadow-sm"
      @submit.prevent="exportCsv"
    >
      <div class="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-3">
        <BaseSelect
          id="exercise-global-report-course"
          v-model="selectedCourseId"
          :label="t('Course')"
          name="courseId"
          :options="courseSelectOptions"
          option-label="label"
          option-value="value"
        />
      </div>

      <div class="mt-6 flex flex-wrap justify-end gap-2">
        <BaseButton
          :disabled="isLoading || Number(selectedCourseId || 0) <= 0"
          :is-submit="true"
          :label="t('Export as CSV')"
          icon="export"
          type="primary"
        />
      </div>
    </form>
  </section>
</template>

<script setup>
import { computed, onMounted, ref, watch } from "vue"
import { useI18n } from "vue-i18n"
import { useNotification } from "../../composables/notification"
import { useRoute, useRouter } from "vue-router"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseSelect from "../../components/basecomponents/BaseSelect.vue"
import exerciseService from "../../services/exerciseService"

const { t } = useI18n()
const { showErrorNotification } = useNotification()
const route = useRoute()
const router = useRouter()

const isLoading = ref(false)
const selectedCourseId = ref(getCourseIdFromRoute())
const courseOptions = ref([])
const actionUrls = ref({})
const courseSelectOptions = computed(() => [
  { label: t("Select a course"), value: 0 },
  ...courseOptions.value,
])

function getQueryValue(value) {
  return Array.isArray(value) ? value[0] : value
}

function getCourseIdFromRoute() {
  const value = getQueryValue(route.query.cid) || getQueryValue(route.query.courseId)

  return value ? Number(value) : 0
}

async function loadGlobalReport() {
  isLoading.value = true

  try {
    const response = await exerciseService.getExerciseGlobalReport({ cid: selectedCourseId.value })
    courseOptions.value = Array.isArray(response.courseOptions) ? response.courseOptions : []
    actionUrls.value = response.actionUrls || {}

    if (Number(response.selectedCourseId || 0) > 0) {
      selectedCourseId.value = Number(response.selectedCourseId)
    }
  } catch (error) {
    console.error("Error loading exercise global report", error)
    showErrorNotification(t("Could not load exercise global report"))
  } finally {
    isLoading.value = false
  }
}

async function syncRoute() {
  const courseId = Number(selectedCourseId.value || 0)
  const query = courseId > 0 ? { cid: courseId } : {}

  await router.replace({ name: route.name, query })
}

async function exportCsv() {
  const courseId = Number(selectedCourseId.value || 0)
  if (courseId <= 0) {
    return
  }

  await syncRoute()

  const exportUrl = actionUrls.value.exportCsv || exerciseService.buildExerciseGlobalReportCsvUrl({ cid: courseId })
  window.location.href = exportUrl
}

onMounted(loadGlobalReport)

watch(
  () => selectedCourseId.value,
  () => {
    const courseId = Number(selectedCourseId.value || 0)
    actionUrls.value = {
      ...actionUrls.value,
      exportCsv: courseId > 0 ? exerciseService.buildExerciseGlobalReportCsvUrl({ cid: courseId }) : "",
    }
  },
)
</script>
