<script setup>
import { computed, onMounted, ref } from "vue"
import { useI18n } from "vue-i18n"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseMultiSelect from "../../components/basecomponents/BaseMultiSelect.vue"
import BaseRadioButtons from "../../components/basecomponents/BaseRadioButtons.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import baseService from "../../services/baseService"

const { t } = useI18n()
const scope = ref("all")
const format = ref("csv")
const selected = ref([])
const courses = ref([])
const loading = ref(true)
const ready = ref(false)
const exporting = ref(false)
const error = ref("")
const scopes = computed(() => [
  { label: t("Export all courses"), value: "all" },
  { label: t("Export selected courses from the following list"), value: "selected" },
])
const formats = [
  { label: "CSV", value: "csv" },
  { label: "XLSX", value: "xlsx" },
  { label: "XML", value: "xml" },
]
const canExport = computed(
  () =>
    ready.value && !exporting.value && courses.value.length > 0 && (scope.value === "all" || selected.value.length > 0),
)

async function loadOptions() {
  try {
    const data = await baseService.get("/admin/course-export-data", {}, { skipCourseContext: true })
    if (!Array.isArray(data.courses)) throw new Error("Invalid course export options response")
    courses.value = data.courses
    ready.value = true
  } catch {
    error.value = t("An error occurred. Please try again.")
  } finally {
    loading.value = false
  }
}

async function exportCourses() {
  if (!canExport.value) return
  exporting.value = true
  error.value = ""
  const requestedFormat = format.value
  try {
    const data = new URLSearchParams({
      format: requestedFormat,
      scope: scope.value,
      courseIds: JSON.stringify(scope.value === "selected" ? selected.value : []),
    })
    const response = await baseService.postRaw("/admin/course-export-data", data, {
      responseType: "blob",
      headers: { Accept: "application/octet-stream" },
      skipCourseContext: true,
    })
    const disposition = response.headers["content-disposition"] || ""
    if (!disposition.startsWith("attachment")) throw new Error("Invalid course export response")
    const url = URL.createObjectURL(response.data)
    const link = document.createElement("a")
    link.href = url
    link.download = disposition.match(/filename="?([a-zA-Z0-9_.-]+)"?/)?.[1] || `export_courses_list.${requestedFormat}`
    document.body.appendChild(link)
    link.click()
    link.remove()
    URL.revokeObjectURL(url)
  } catch {
    error.value = t("Export failed.")
  } finally {
    exporting.value = false
  }
}

onMounted(loadOptions)
</script>

<template>
  <div class="flex flex-col gap-6">
    <SectionHeader :title="t('Export courses')">
      <BaseButton
        :label="t('Back')"
        icon="back"
        only-icon
        size="small"
        type="tertiary-alternative-text"
        :route="{ name: 'AdminCoursesSection' }"
      />
    </SectionHeader>
    <p v-if="loading">{{ t("Loading") }}</p>
    <p
      v-if="error"
      role="alert"
      class="text-danger"
    >
      {{ error }}
    </p>
    <form
      v-if="ready"
      class="flex flex-col gap-4"
      @submit.prevent="exportCourses"
    >
      <BaseRadioButtons
        v-model="scope"
        name="select_type"
        :title="t('Option')"
        :options="scopes"
      />
      <BaseMultiSelect
        v-if="scope === 'selected'"
        v-model="selected"
        input-id="course_code"
        :label="t('Courses to export')"
        :options="courses"
        option-label="label"
        option-value="id"
        filter
      />
      <BaseRadioButtons
        v-model="format"
        name="file_type"
        :title="t('Output file type')"
        :options="formats"
      />
      <p class="text-sm">
        {{
          t(
            "The course export format includes only one visible category per course. Courses without a visible category have empty category fields.",
          )
        }}
      </p>
      <p
        v-if="courses.length === 0"
        role="status"
      >
        {{ t("There are no selected courses or the courses list is empty.") }}
      </p>
      <div class="flex flex-wrap justify-end gap-4">
        <BaseButton
          :label="t('Cancel')"
          icon="close"
          type="tertiary-alternative"
          :route="{ name: 'AdminCoursesSection' }"
          :disabled="exporting"
        />
        <BaseButton
          name="export_courses"
          :label="t('Export courses')"
          icon="export"
          type="primary"
          is-submit
          :disabled="!canExport"
          :is-loading="exporting"
        />
      </div>
    </form>
  </div>
</template>
