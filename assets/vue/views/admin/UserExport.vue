<script setup>
import { computed, onMounted, ref, watch } from "vue"
import { useI18n } from "vue-i18n"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseCheckbox from "../../components/basecomponents/BaseCheckbox.vue"
import BaseRadioButtons from "../../components/basecomponents/BaseRadioButtons.vue"
import BaseSelect from "../../components/basecomponents/BaseSelect.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import baseService from "../../services/baseService"

const { t } = useI18n()
const format = ref("csv")
const header = ref(false)
const includeLastLogin = ref(false)
const course = ref("")
const sessionCourse = ref("")
const courses = ref([])
const sessionCourses = ref([])
const loading = ref(true)
const ready = ref(false)
const exporting = ref(false)
const error = ref("")
const formats = [
  { label: "XML", value: "xml" },
  { label: "CSV", value: "csv" },
  { label: "XLSX", value: "xlsx" },
]
const courseOptions = computed(() => courses.value.map((item) => ({ label: item.label, value: item.id })))
const sessionOptions = computed(() =>
  sessionCourses.value.map((item) => ({ label: item.label, value: `${item.courseId}:${item.sessionId}` })),
)
const canExport = computed(() => ready.value && !exporting.value)

// Keep the two legacy selectors visible, but prevent ambiguous export scopes.
watch(course, (value) => {
  if (value) sessionCourse.value = ""
})
watch(sessionCourse, (value) => {
  if (value) course.value = ""
})

async function loadOptions() {
  try {
    const data = await baseService.get("/admin/user-export-data", {}, { skipCourseContext: true })
    if (!Array.isArray(data.courses) || !Array.isArray(data.sessionCourses)) {
      throw new Error("Invalid export options response")
    }
    courses.value = data.courses
    sessionCourses.value = data.sessionCourses
    ready.value = true
  } catch {
    error.value = t("An error occurred. Please try again.")
  } finally {
    loading.value = false
  }
}

async function exportUsers() {
  if (!canExport.value) return
  exporting.value = true
  error.value = ""
  try {
    const [courseId, sessionId] = sessionCourse.value ? sessionCourse.value.split(":") : [course.value || 0, 0]
    const data = new URLSearchParams({
      format: format.value,
      header: format.value !== "xml" && header.value ? "1" : "0",
      includeLastLogin: includeLastLogin.value ? "1" : "0",
      courseId: String(courseId),
      sessionId: String(sessionId),
    })
    const response = await baseService.postRaw("/admin/user-export-data", data, {
      responseType: "blob",
      headers: { Accept: "application/octet-stream" },
      skipCourseContext: true,
    })
    const disposition = response.headers["content-disposition"] || ""
    if (!disposition.startsWith("attachment")) throw new Error("Invalid export response")
    const url = URL.createObjectURL(response.data)
    const link = document.createElement("a")
    link.href = url
    link.download = disposition.match(/filename="?([a-zA-Z0-9_.-]+)"?/)?.[1] || `export_users.${format.value}`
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
    <SectionHeader :title="t('Export users list')">
      <BaseButton
        v-if="ready"
        :label="t('Back')"
        icon="back"
        only-icon
        size="small"
        type="tertiary-alternative-text"
        :route="{ name: 'AdminUsersSection' }"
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
      @submit.prevent="exportUsers"
    >
      <BaseRadioButtons
        v-model="format"
        name="file_type"
        :title="t('Output file type')"
        :options="formats"
      />
      <BaseCheckbox
        v-model="header"
        id="addcsvheader"
        name="addcsvheader"
        :label="t('Include header line?')"
        :disabled="format === 'xml'"
      />
      <p class="text-sm">
        {{
          t(
            "This will put the fields names on the first line. It is necessary when you want to import the file later on in a Chamilo portal.",
          )
        }}
      </p>
      <BaseCheckbox
        v-model="includeLastLogin"
        id="addlastlogin"
        name="addlastlogin"
        :label="t('Include last login')"
      />
      <BaseSelect
        v-model="course"
        id="course_code"
        name="course_code"
        :label="t('Only users from the course')"
        :options="courseOptions"
        hast-empty-value
        filter
      />
      <BaseSelect
        v-model="sessionCourse"
        id="course_session"
        name="course_session"
        :label="t('Only users from one course in a session')"
        :options="sessionOptions"
        hast-empty-value
        filter
      />
      <div class="flex flex-wrap justify-end gap-4">
        <BaseButton
          name="export_users"
          :label="t('Export')"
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
