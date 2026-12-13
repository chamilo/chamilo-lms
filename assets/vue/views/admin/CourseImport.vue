<script setup>
import { computed, ref } from "vue"
import { useI18n } from "vue-i18n"
import Column from "primevue/column"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseCheckbox from "../../components/basecomponents/BaseCheckbox.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import baseService from "../../services/baseService"

const { t, te } = useI18n()
const fileInput = ref(null)
const addMe = ref(false)
const busy = ref(false)
const error = ref("")
const result = ref(null)
const created = computed(
  () => (result.value?.results || []).filter((row) => ["created", "warning"].includes(row.status)).length,
)
const issues = computed(() => (result.value?.results || []).filter((row) => row.status !== "created").length)
const statuses = {
  created: "Created",
  warning: "Warning",
  error: "Error",
  uncertain: "Creation uncertain",
  skipped: "Not processed",
}

function messageText(message) {
  if (typeof message !== "string") return t("An error occurred. Please try again.")
  for (const prefix of ["Unknown trainer", "Could not subscribe teacher"]) {
    if (message.startsWith(`${prefix}: `)) return `${t(prefix)}: ${message.slice(prefix.length + 2)}`
  }
  return te(message) ? t(message) : message
}

async function importCourses() {
  if (busy.value) return
  const file = fileInput.value?.files?.[0]
  if (!file) return
  busy.value = true
  error.value = ""
  result.value = null
  try {
    const data = new FormData()
    data.append("import_file", file)
    data.append("add_me_as_teacher", addMe.value ? "1" : "0")
    const response = await baseService.post(
      "/admin/course-import-data",
      data,
      {},
      { skipCourseContext: true, timeout: 0 },
    )
    if (typeof response.validated !== "boolean" || !Array.isArray(response.results)) {
      throw new Error("Invalid course import response")
    }
    result.value = response
    if (response.validated && fileInput.value) fileInput.value.value = ""
  } catch (exception) {
    const detail = exception?.response?.data?.error
    error.value = messageText(
      typeof detail === "string" ? detail : "Course import failed. Check the course list before retrying.",
    )
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <div class="flex flex-col gap-6">
    <SectionHeader :title="t('Import courses list') + ' CSV'">
      <BaseButton
        v-if="!busy"
        :label="t('Back')"
        icon="back"
        only-icon
        size="small"
        type="tertiary-alternative-text"
        :route="{ name: 'AdminCoursesSection' }"
      />
    </SectionHeader>
    <p
      v-if="error"
      role="alert"
      class="text-danger"
    >
      {{ error }}
    </p>
    <form
      class="flex flex-col gap-4"
      @submit.prevent="importCourses"
    >
      <div class="flex flex-col gap-1">
        <label for="import_file">{{ t("CSV file import location") }}</label>
        <input
          id="import_file"
          ref="fileInput"
          name="import_file"
          type="file"
          accept=".csv,text/csv"
          class="border border-gray-300 rounded px-3 py-2"
          :disabled="busy"
          required
        />
      </div>
      <BaseCheckbox
        id="add_me_as_teacher"
        v-model="addMe"
        name="add_me_as_teacher"
        :label="t('Add me as teacher in the imported courses.')"
        :disabled="busy"
      />
      <div class="flex flex-wrap justify-end gap-4">
        <BaseButton
          v-if="!busy"
          :label="t('Cancel')"
          icon="close"
          type="tertiary-alternative"
          :route="{ name: 'AdminCoursesSection' }"
        />
        <BaseButton
          name="import_courses"
          :label="t('Import')"
          icon="import"
          type="success"
          is-submit
          :disabled="busy"
          :is-loading="busy"
        />
      </div>
      <div
        v-if="busy"
        role="status"
        class="flex flex-col gap-2"
      >
        <p>{{ t("In progress") }} — {{ t("Do not close this page while importing courses.") }}</p>
        <progress
          class="w-full"
          :aria-label="t('Progress')"
        />
      </div>
    </form>
    <section
      v-if="result"
      data-testid="course-import-results"
      class="flex flex-col gap-3"
    >
      <SectionHeader
        :title="t('Results and feedback')"
        size="3"
        :show-student-view-button="false"
      />
      <p
        v-if="!result.validated"
        role="alert"
        class="text-danger"
      >
        {{ t("The CSV contains errors. No courses were imported.") }}
      </p>
      <p
        v-else
        role="status"
        :class="issues ? 'text-warning' : 'text-success'"
      >
        {{ t("Created") }}: {{ created }} / {{ result.results.length }} — {{ t("Warning") }} / {{ t("Error") }}:
        {{ issues }}
      </p>
      <BaseTable
        :values="result.results"
        :total-items="result.results.length"
        data-key="line"
      >
        <Column
          :header="t('Line')"
          field="line"
        />
        <Column
          :header="t('Code')"
          field="code"
        />
        <Column :header="t('Title')">
          <template #body="{ data }">
            <RouterLink
              v-if="data.courseId"
              :to="{ name: 'AdminCourseInformation', params: { id: data.courseId } }"
              class="text-primary"
              >{{ data.title }}</RouterLink
            >
            <span v-else>{{ data.title }}</span>
          </template>
        </Column>
        <Column :header="t('Status')">
          <template #body="{ data }">
            <strong
              :class="
                data.status === 'created' ? 'text-success' : data.status === 'warning' ? 'text-warning' : 'text-danger'
              "
              >{{ t(statuses[data.status]) }}</strong
            >
            <ul
              v-if="data.messages.length"
              class="list-disc list-inside"
            >
              <li
                v-for="(message, index) in data.messages"
                :key="index"
              >
                {{ messageText(message) }}
              </li>
            </ul>
          </template>
        </Column>
      </BaseTable>
    </section>
    <section class="flex flex-col gap-2">
      <p>{{ t("The CSV file must look like this") }} ({{ t("Fields in bold are mandatory.") }})</p>
      <pre
        class="w-full overflow-auto bg-gray-100 border-s-4 border-gray-400 p-4 rounded-md text-sm font-mono"
      ><strong>Code,Title,CourseCategory</strong>,CourseCategoryName,Teacher,Language
BIO0015,Biology,BIO,Science,teacher1,en_US
BIO0016,Maths,MATH,Engineering,teacher2|teacher3,english
BIO0017,Language,,,,en_US</pre>
      <p>{{ t("The CourseCategory column is required, but its value may be empty.") }}</p>
      <p>
        {{
          t("Course imports require comma-separated CSV files. The maximum file size is 5 MiB and 5000 course records.")
        }}
      </p>
      <p>
        {{ t("Only course details, one category and teachers are imported. Users and OtherTeachers are ignored.") }}
      </p>
    </section>
  </div>
</template>
