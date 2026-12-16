<script setup>
import { computed, ref, watch } from "vue"
import { useRoute, useRouter } from "vue-router"
import { useI18n } from "vue-i18n"
import Message from "primevue/message"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseCheckbox from "../../components/basecomponents/BaseCheckbox.vue"
import BaseFileUpload from "../../components/basecomponents/BaseFileUpload.vue"
import BaseSelect from "../../components/basecomponents/BaseSelect.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import { useConfirmation } from "../../composables/useConfirmation"
import baseService from "../../services/baseService"

const props = defineProps({ importMode: { type: Boolean, default: false } })
const { t } = useI18n()
const { requireConfirmation } = useConfirmation()
const route = useRoute()
const router = useRouter()
const context = { cid: 0, sid: 0, gid: 0 }
const config = { skipCourseContext: true }
const state = ref(null)
const file = ref(null)
const fileInputKey = ref(0)
const format = ref("csv")
const selected = ref(0)
const addExisting = ref(false)
const overwrite = ref(false)
const deleteMissing = ref(false)
const updateCoaches = ref(false)
const addMe = ref(false)
const createResources = ref(false)
const sendMail = ref(true)
const loading = ref(false)
const busy = ref(false)
const uncertain = ref(false)
const error = ref("")
const result = ref(null)
let sequence = 0
const title = computed(() => t(props.importMode ? "Import sessions list" : "Export sessions list"))
const formats = computed(() =>
  (props.importMode ? ["csv", "xml"] : ["csv", "xlsx", "xml"]).map((value) => ({ value, label: value.toUpperCase() })),
)
const sessionOptions = computed(() => [
  { value: 0, label: t("All the sessions") },
  ...(state.value?.sessions || []).map(({ id, title }) => ({ value: id, label: title })),
])
const examples = {
  csv: 'SessionName,Tutor,DateStart,DateEnd,Users,Courses,VisibilityAfterExpiration,DisplayStartDate,DisplayEndDate,TutorStartDate,TutorEndDate,Classes\nExample session,teacher,2027-01-01,2027-02-01,student1|student2,"COURSE1[teacher][student1]|COURSE2[][]",read_only,2027-01-01,2027-02-01,2027-01-01,2027-02-01,class1\n',
  xml: '<?xml version="1.0" encoding="UTF-8"?>\n<Sessions>\n  <Users>\n    <User>\n      <Username>example_teacher</Username>\n      <Lastname>Example</Lastname>\n      <Firstname>Teacher</Firstname>\n      <Email>teacher@example.test</Email>\n      <OfficialCode>123</OfficialCode>\n      <Phone></Phone>\n      <Status>teacher</Status>\n    </User>\n    <User>\n      <Username>example_student</Username>\n      <Lastname>Example</Lastname>\n      <Firstname>Student</Firstname>\n      <Email>student@example.test</Email>\n      <Status>student</Status>\n    </User>\n  </Users>\n  <Courses>\n    <Course>\n      <CourseCode>EXAMPLECOURSE</CourseCode>\n      <CourseTeacher>example_teacher</CourseTeacher>\n      <CourseLanguage>English</CourseLanguage>\n      <CourseTitle>Example course</CourseTitle>\n    </Course>\n  </Courses>\n  <Session>\n    <SessionName>Example session</SessionName>\n    <Tutor>example_teacher</Tutor>\n    <DateStart>2027-01-01</DateStart>\n    <DateEnd>2027-02-01</DateEnd>\n    <User>example_student</User>\n    <Course>\n      <CourseCode>EXAMPLECOURSE</CourseCode>\n      <Tutor>example_teacher</Tutor>\n      <User>example_student</User>\n    </Course>\n  </Session>\n</Sessions>\n',
}
const example = computed(() => examples[format.value] || examples.csv)

async function load() {
  const current = ++sequence
  state.value = null
  result.value = null
  error.value = ""
  uncertain.value = false
  loading.value = true
  file.value = null
  format.value = "csv"
  selected.value = 0
  addExisting.value = false
  overwrite.value = false
  deleteMissing.value = false
  updateCoaches.value = false
  addMe.value = false
  createResources.value = false
  sendMail.value = true
  try {
    const data = await baseService.get(
      props.importMode ? "/admin/session-import-data" : "/admin/session-export-data",
      context,
      config,
    )
    if (current !== sequence) return
    if (!props.importMode && route.query.session_id !== undefined) {
      const requested = Number(route.query.session_id)
      if (
        !Number.isSafeInteger(requested) ||
        requested < 0 ||
        (requested !== 0 && !data.sessions.some(({ id }) => id === requested))
      ) {
        error.value = t("Invalid selection.")
        return
      }
      selected.value = requested
    }
    if (props.importMode) {
      overwrite.value = Boolean(data.defaults?.overwrite)
      sendMail.value = Boolean(data.defaults?.sendMail)
    }
    state.value = data
  } catch (exception) {
    if (current === sequence)
      error.value = t(exception?.response?.data?.error || "An error occurred. Please try again.")
  } finally {
    if (current === sequence) loading.value = false
  }
}
function selectFile(selectedFile) {
  if (busy.value || uncertain.value || !state.value || !props.importMode) return
  file.value = selectedFile
  result.value = null
  error.value = ""
}
function resetFile() {
  file.value = null
  fileInputKey.value++
}
function download(blob, filename) {
  const url = URL.createObjectURL(blob)
  const anchor = document.createElement("a")
  anchor.href = url
  anchor.download = filename
  document.body.appendChild(anchor)
  anchor.click()
  anchor.remove()
  window.setTimeout(() => URL.revokeObjectURL(url), 1000)
}
function downloadExample() {
  download(new Blob([example.value], { type: "text/plain;charset=utf-8" }), `example_session.${format.value}`)
}
function importOptions() {
  const provision = format.value === "xml" && createResources.value && state.value?.canCreateResources
  return {
    add_to_existing: !overwrite.value && addExisting.value,
    overwrite: overwrite.value,
    delete_users_not_in_list: overwrite.value && deleteMissing.value,
    update_course_coaches: overwrite.value && updateCoaches.value,
    add_me_as_coach: addMe.value,
    create_resources: Boolean(provision),
    sendMail: Boolean(provision && sendMail.value),
  }
}
function submit() {
  if (!state.value || loading.value || busy.value || uncertain.value) return
  if (!props.importMode) {
    exportFile()
    return
  }
  if (!file.value || file.value.size > state.value.maxBytes) {
    error.value = t("The import file is empty or exceeds 5 MiB.")
    return
  }
  const current = sequence
  const upload = file.value
  const type = format.value
  const options = importOptions()
  const destructive = options.overwrite || options.delete_users_not_in_list || options.update_course_coaches
  const message = options.create_resources
    ? t(
        "New users and courses may be created before session import. Check the results before retrying a failed import.",
      )
    : destructive
      ? t("Existing session properties or memberships may change. Confirm the imported lists before continuing.")
      : t("Please confirm your choice")
  requireConfirmation({
    message,
    accept: () => {
      if (
        current === sequence &&
        file.value === upload &&
        format.value === type &&
        JSON.stringify(importOptions()) === JSON.stringify(options)
      )
        importFile()
    },
  })
}
async function exportFile() {
  const current = sequence
  busy.value = true
  error.value = ""
  const type = format.value
  try {
    const response = await baseService.getRaw("/admin/session-export-file", {
      ...config,
      params: { ...context, session_id: selected.value, format: type },
      responseType: "blob",
    })
    if (current !== sequence) return
    const contentType = response.headers["content-type"] || ""
    if (
      !/^(text\/csv|application\/xml|application\/vnd\.openxmlformats-officedocument\.spreadsheetml\.sheet)/i.test(
        contentType,
      )
    )
      throw new Error("Invalid export response")
    const disposition = response.headers["content-disposition"] || ""
    const filename = disposition.match(/filename="?([^";]+)"?/i)?.[1] || `export_sessions.${type}`
    download(response.data, filename)
  } catch (exception) {
    if (current !== sequence) return
    let message = "An error occurred. Please try again."
    try {
      const data = JSON.parse(await exception.response.data.text())
      if (typeof data.error === "string") message = data.error
    } catch {
      // Keep a generic message when the server does not return JSON.
    }
    if (current === sequence) error.value = t(message)
  } finally {
    busy.value = false
  }
}
async function importFile() {
  if (!file.value || busy.value) return
  const current = sequence
  busy.value = true
  error.value = ""
  result.value = null
  const form = new FormData()
  form.append("import_file", file.value)
  form.append("file_type", format.value)
  for (const [key, value] of Object.entries(importOptions())) {
    form.append(key, value ? "1" : "0")
  }
  try {
    const data = await baseService.post("/admin/session-import-data", form, {}, { ...config, params: context })
    if (current !== sequence) return
    if (!Array.isArray(data.ids) || !Number.isInteger(data.created) || !Number.isInteger(data.updated))
      throw new Error("Invalid import result")
    result.value = data
    resetFile()
  } catch (exception) {
    if (current !== sequence) return
    uncertain.value =
      !exception?.response || exception.response.status >= 500 || Boolean(exception.response.data?.uncertain)
    error.value = t(exception?.response?.data?.error || "An error occurred. Please try again.")
  } finally {
    busy.value = false
  }
}
function back() {
  if (!busy.value) router.push({ name: "AdminSessionList" })
}
watch([() => props.importMode, () => route.query.session_id], load, { immediate: true })
watch(format, () => {
  if (props.importMode) {
    resetFile()
    createResources.value = false
  }
})
watch(overwrite, (enabled) => {
  if (enabled) addExisting.value = false
  else {
    deleteMissing.value = false
    updateCoaches.value = false
  }
})
</script>

<template>
  <div class="flex flex-col gap-4">
    <SectionHeader
      :title="title"
      :show-student-view-button="false"
    >
      <BaseButton
        :label="t('Back')"
        icon="back"
        type="tertiary-alternative-text"
        only-icon
        size="small"
        :disabled="busy"
        @click="back"
      />
    </SectionHeader>
    <p
      v-if="loading"
      role="status"
    >
      {{ t("Loading...") }}
    </p>
    <Message
      v-if="error"
      severity="error"
      :closable="false"
      >{{ error }}</Message
    >
    <Message
      v-if="result"
      severity="success"
      :closable="false"
    >
      <div>{{ t("Import completed") }}</div>
      <div>{{ t("Sessions created") }}: {{ result.created }}</div>
      <div>{{ t("Existing sessions updated") }}: {{ result.updated }}</div>
      <template v-if="result.resources">
        <div>{{ t("Users created") }}: {{ result.resources.users }}</div>
        <div>{{ t("Courses created") }}: {{ result.resources.courses }}</div>
      </template>
      <BaseButton
        v-if="result.ids.length === 1"
        :label="t('Session overview')"
        :route="{ name: 'AdminSessionOverview', query: { id_session: String(result.ids[0]) } }"
        type="tertiary-alternative"
      />
    </Message>
    <template v-if="state">
      <Message
        v-if="importMode"
        severity="info"
        :closable="false"
      >
        {{ t("CSV imports use existing resources. XML imports can also create new users and courses.") }}
      </Message>
      <form
        class="flex flex-col gap-4 rounded-lg border border-gray-20 p-4"
        @submit.prevent="submit"
      >
        <BaseSelect
          id="session-exchange-format"
          v-model="format"
          name="file_type"
          :label="t(importMode ? 'File type' : 'Output file type')"
          :options="formats"
          :disabled="busy || uncertain"
        />
        <template v-if="importMode">
          <fieldset :disabled="busy || uncertain">
            <BaseFileUpload
              id="session-exchange-file"
              :key="fileInputKey"
              name="import_file"
              :field-label="t('Import file')"
              :label="t('Choose file')"
              :accept="format === 'xml' ? '.xml,application/xml,text/xml' : '.csv,text/csv'"
              :help-text="t('Maximum 200 sessions per import (5 MiB, 10000 relationships).')"
              @file-selected="selectFile"
            />
          </fieldset>
          <BaseCheckbox
            id="session-exchange-overwrite"
            v-model="overwrite"
            name="overwrite"
            :label="t('If a session exists, update it')"
            :disabled="busy || uncertain"
          />
          <BaseCheckbox
            v-if="!overwrite"
            id="session-exchange-existing"
            v-model="addExisting"
            name="add_to_existing"
            :label="t('Add memberships to existing sessions')"
            :disabled="busy || uncertain"
          />
          <BaseCheckbox
            id="session-exchange-delete-missing"
            v-model="deleteMissing"
            name="delete_users_not_in_list"
            :label="t('Unsubscribe students which are not in the imported list')"
            :disabled="busy || uncertain || !overwrite"
          />
          <BaseCheckbox
            id="session-exchange-update-coaches"
            v-model="updateCoaches"
            name="update_course_coaches"
            :label="t('Clean and update course tutors')"
            :disabled="busy || uncertain || !overwrite"
          />
          <BaseCheckbox
            id="session-exchange-add-me"
            v-model="addMe"
            name="add_me_as_coach"
            :label="t('Add me as tutor')"
            :disabled="busy || uncertain"
          />
          <BaseCheckbox
            v-if="format === 'xml' && state.canCreateResources"
            id="session-exchange-create-resources"
            v-model="createResources"
            name="create_resources"
            :label="t('Create users and courses defined in the XML file')"
            :disabled="busy || uncertain"
          />
          <BaseCheckbox
            id="session-exchange-send-mail"
            v-model="sendMail"
            name="sendMail"
            :label="t('Send a mail to users')"
            :disabled="busy || uncertain || format !== 'xml' || !createResources || !state.canCreateResources"
          />
          <p class="text-sm">{{ t("Email is sent only when creating accounts from XML.") }}</p>
          <p
            v-if="overwrite"
            class="text-sm"
          >
            {{
              t(
                "Existing courses, HRM relationships and class memberships are preserved. Course tutors are replaced only for listed courses.",
              )
            }}
          </p>
          <p
            v-else
            class="text-sm"
          >
            {{ t("Matching sessions are not replaced. No users, tutors, courses or classes are removed.") }}
          </p>
          <Message
            v-if="format === 'xml' && createResources"
            severity="warn"
            :closable="false"
          >
            {{ t("Existing accounts are not modified. New users and courses may remain if session import fails.") }}
          </Message>
        </template>
        <template v-else>
          <BaseSelect
            id="session-exchange-session"
            v-model="selected"
            name="session_id"
            :label="t('Choose the session to export')"
            :options="sessionOptions"
            :disabled="busy"
            filter
          />
          <p class="text-sm">
            {{
              t(
                "Session exports contain session properties and enrollments, not learning results or account passwords.",
              )
            }}
          </p>
        </template>
        <div class="flex flex-wrap justify-end gap-2">
          <BaseButton
            :label="t('Back')"
            type="tertiary-alternative"
            :disabled="busy"
            @click="back"
          />
          <BaseButton
            :label="t(importMode ? 'Import session(s)' : 'Export session(s)')"
            :icon="importMode ? 'import' : 'export'"
            type="success"
            is-submit
            :disabled="busy || uncertain || (importMode && !file) || (!importMode && !state.sessions.length)"
            :is-loading="busy"
          />
        </div>
      </form>
      <template v-if="importMode">
        <div class="flex flex-col gap-2 rounded-lg border border-gray-20 p-4">
          <div class="flex flex-wrap items-center justify-between gap-2">
            <p class="font-semibold">{{ t(format === "xml" ? "Example XML file" : "Example CSV file") }}</p>
            <BaseButton
              :label="t('Download the file')"
              icon="export"
              type="tertiary-alternative"
              @click="downloadExample"
            />
          </div>
          <pre class="overflow-x-auto rounded bg-gray-10 p-3 text-sm">{{ example }}</pre>
          <p
            v-if="format === 'csv'"
            class="text-sm"
          >
            {{ t("Use existing usernames and course codes. Empty brackets keep a course without learners.") }}
          </p>
          <p
            v-else
            class="text-sm"
          >
            {{ t("To use the XML resource definitions, enable resource creation. Use test data only.") }}
          </p>
        </div>
        <div
          v-if="!busy"
          class="flex justify-end"
        >
          <BaseButton
            :label="t('Legacy session importer')"
            to-url="/main/session/session_import.php"
            type="tertiary-alternative"
          />
        </div>
      </template>
    </template>
  </div>
</template>
