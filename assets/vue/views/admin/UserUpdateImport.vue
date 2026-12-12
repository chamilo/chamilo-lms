<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from "vue"
import { useI18n } from "vue-i18n"
import Column from "primevue/column"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseCheckbox from "../../components/basecomponents/BaseCheckbox.vue"
import BaseDialog from "../../components/basecomponents/BaseDialog.vue"
import BaseRadioButtons from "../../components/basecomponents/BaseRadioButtons.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import { useConfirmation } from "../../composables/useConfirmation"
import baseService from "../../services/baseService"

const { t } = useI18n()
const { requireConfirmation } = useConfirmation()
const fileInput = ref(null)
const format = ref("csv")
const sendMail = ref("0")
const resetPassword = ref(false)
const forcePassword = ref(false)
const clearEmptyFields = ref(false)
const resume = ref(false)
const ready = ref(false)
const busy = ref(false)
const starting = ref(false)
const running = ref(false)
const resultsVisible = ref(false)
const error = ref("")
const formError = ref("")
const job = ref(null)
const settings = ref(null)
let disposed = false
let timer = null

const options = { skipCourseContext: true }
const formats = [
  { label: "CSV", value: "csv" },
  { label: "XML", value: "xml" },
]
const mailOptions = computed(() => [
  { label: t("Yes"), value: "1" },
  { label: t("No"), value: "0" },
])
const pending = computed(() => !!job.value && !job.value.complete)
const percent = computed(() => (job.value?.total ? Math.floor((job.value.cursor / job.value.total) * 100) : 0))
const errorCount = computed(() => (job.value?.results || []).filter((result) => result.status === "error").length)
const warningCount = computed(
  () =>
    (job.value?.results || []).filter((result) => result.status === "partial" || result.status === "uncertain").length,
)
const issueCount = computed(() => errorCount.value + warningCount.value)
const importState = computed(() => {
  if (starting.value) return "processing"
  if (!job.value) return "idle"
  if (job.value.cancelled) return "cancelled"
  if (pending.value) return running.value || busy.value ? "processing" : "paused"
  return issueCount.value ? "issues" : "completed"
})
const resultTitle = computed(
  () =>
    ({
      processing: t("In progress"),
      paused: t("Continue last import"),
      cancelled: t("Import cancelled"),
      issues: `${t("Import completed")} — ${t("Warning")}`,
      completed: t("Import completed"),
    })[importState.value] || t("Results and feedback"),
)

const canCloseResults = computed(() => !busy.value && !running.value && !starting.value)

function revealResults() {
  resultsVisible.value = true
}

async function setResultsVisible(value) {
  if (value) {
    revealResults()
    return
  }
  if (!canCloseResults.value) return
  if (!job.value || pending.value) {
    resultsVisible.value = false
    return
  }
  busy.value = true
  error.value = ""
  try {
    await baseService.post(
      "/admin/user-update-import-dismiss",
      new URLSearchParams({ jobId: job.value.id }),
      {},
      options,
    )
    job.value = null
    resultsVisible.value = false
  } catch (exception) {
    // Keep the results available if the server could not acknowledge dismissal.
    showError(exception)
  } finally {
    busy.value = false
  }
}
const required = computed(() => new Set(["UserName"]))
const fields = computed(() => [
  "UserName",
  "LastName",
  "FirstName",
  "Email",
  "NewUserName",
  "Password",
  "AuthSource",
  "OfficialCode",
  "PhoneNumber",
  "Status",
  "ExpiryDate",
  "Active",
  "Language",
  "Courses",
  "Sessions",
  "ClassId",
  ...(settings.value?.extraFields || []),
])
const examples = computed(() => ({
  UserName: "existing_user",
  LastName: "Doe",
  FirstName: "Alex",
  Email: "alex@example.org",
  NewUserName: "",
  Password: "",
  AuthSource: "",
  OfficialCode: "123",
  Language: "en_US",
  PhoneNumber: "123456789",
  Status: "user",
  Active: "1",
  ExpiryDate: "",
  Courses: "COURSE1|COURSE2",
  Sessions: "1|2",
  ClassId: "1",
}))
const xmlFields = computed(() => fields.value.filter((field) => /^[A-Za-z_][A-Za-z0-9_.-]*$/.test(field)))
const xmlExample = (field) => `<${field}>${examples.value[field] ?? "xxx"}</${field}>`
const statusLabel = (value) =>
  ({ success: t("Success"), partial: t("Warning"), uncertain: t("Warning"), error: t("Error") })[value] || value

function showError(exception) {
  const message = exception?.response?.data?.error
  error.value = typeof message === "string" ? message : t("An error occurred. Please try again.")
}

async function load() {
  try {
    const data = await baseService.get("/admin/user-update-import-data", {}, options)
    if (!Array.isArray(data.authSources) || !Array.isArray(data.extraFields))
      throw new Error("Invalid import options response")
    const { job: previousJob, ...importSettings } = data
    settings.value = importSettings
    sendMail.value = data.sendMailDefault ? "1" : "0"
    job.value = previousJob
    ready.value = true
  } catch (exception) {
    showError(exception)
  }
}

function clearTimer() {
  if (timer !== null) clearTimeout(timer)
  timer = null
}

function pause() {
  running.value = false
  clearTimer()
}

function scheduleNext() {
  if (disposed || !pending.value) {
    running.value = false
    return
  }
  if (!running.value) return
  clearTimer()
  timer = setTimeout(
    () => {
      timer = null
      processBatch()
    },
    job.value.resume ? 3000 : 0,
  )
}

async function startImport() {
  if (busy.value || pending.value) return
  const file = fileInput.value?.files?.[0]
  if (!file) {
    formError.value = t("Please select a file")
    return
  }
  error.value = ""
  formError.value = ""
  busy.value = true
  starting.value = true
  running.value = true
  try {
    revealResults()
    const data = new FormData()
    data.append("import_file", file)
    data.append("file_type", format.value)
    data.append("sendMail", sendMail.value)
    data.append("reset_password", resetPassword.value ? "1" : "0")
    data.append("force_password", forcePassword.value ? "1" : "0")
    data.append("clear_empty_fields", clearEmptyFields.value ? "1" : "0")
    data.append("resume_import", resume.value ? "1" : "0")
    const response = await baseService.post("/admin/user-update-import-data", data, {}, options)
    job.value = response.job
    if (fileInput.value) fileInput.value.value = ""
  } catch (exception) {
    running.value = false
    resultsVisible.value = false
    showError(exception)
    formError.value = error.value
    error.value = ""
  } finally {
    starting.value = false
    busy.value = false
  }
  scheduleNext()
}

async function processBatch() {
  if (disposed || busy.value || !pending.value) return
  clearTimer()
  busy.value = true
  error.value = ""
  try {
    const response = await baseService.post(
      "/admin/user-update-import-process",
      new URLSearchParams({ jobId: job.value.id, cursor: String(job.value.cursor) }),
      {},
      options,
    )
    job.value = response.job
    if (job.value.paused) running.value = false
  } catch (exception) {
    // A lost response may follow a successful account update. Never retry automatically.
    running.value = false
    showError(exception)
  } finally {
    busy.value = false
  }
  scheduleNext()
}

function proceed() {
  if (busy.value || running.value || !pending.value) return
  running.value = true
  revealResults()
  processBatch()
}

function cancelImport() {
  pause()
  requireConfirmation({
    message: t("Cancel the pending import? Changes already saved will not be reverted."),
    accept: async () => {
      if (busy.value || !pending.value) return
      busy.value = true
      try {
        const response = await baseService.post(
          "/admin/user-update-import-cancel",
          new URLSearchParams({ jobId: job.value.id, cursor: String(job.value.cursor) }),
          {},
          options,
        )
        job.value = response.job
      } catch (exception) {
        showError(exception)
      } finally {
        busy.value = false
      }
    },
  })
}

onMounted(load)
onBeforeUnmount(() => {
  disposed = true
  clearTimer()
})
</script>

<template>
  <div class="flex flex-col gap-6">
    <SectionHeader :title="t('Edit users list')">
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
    <p
      v-if="error && !resultsVisible"
      role="alert"
      class="text-danger"
    >
      {{ error }}
    </p>
    <p v-if="!ready && !error">{{ t("Loading") }}</p>
    <template v-if="ready">
      <div
        v-if="job"
        class="flex justify-end"
      >
        <BaseButton
          :label="pending ? t('Continue last import') : t('Results and feedback')"
          name="import_results"
          icon="list"
          :type="pending ? 'secondary' : 'primary'"
          :disabled="busy || running"
          @click="revealResults"
        />
      </div>
      <BaseDialog
        v-if="starting || job"
        :is-visible="resultsVisible"
        :title="t('Results and feedback')"
        :show-close-button="false"
        :show-header-close-button="canCloseResults"
        :close-on-escape="canCloseResults"
        :dismissable-mask="false"
        :style="{ width: '56rem', maxWidth: '95vw' }"
        @update:is-visible="setResultsVisible"
      >
        <section
          data-testid="user-update-import-results"
          :data-state="importState"
          class="flex flex-col gap-3"
        >
          <p
            v-if="error"
            role="alert"
            class="text-danger"
          >
            {{ error }}
          </p>
          <div
            role="status"
            class="flex flex-col gap-3"
          >
            <h3
              class="text-lg font-semibold"
              :class="{
                'text-success': importState === 'completed',
                'text-warning': importState === 'issues' || importState === 'paused',
              }"
            >
              {{ resultTitle }}
            </h3>
            <progress
              v-if="starting"
              class="w-full"
              :aria-label="t('Progress')"
            ></progress>
            <template v-else>
              <p class="break-all">{{ job.filename }}</p>
              <dl class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                <div>
                  <dt>{{ t("Total") }}</dt>
                  <dd class="text-xl font-semibold">{{ job.total }}</dd>
                </div>
                <div>
                  <dt>{{ t("Users updated") }}</dt>
                  <dd class="text-xl font-semibold text-success">{{ job.updated }}</dd>
                </div>
                <div>
                  <dt>{{ t("Error") }}</dt>
                  <dd
                    data-testid="user-update-import-errors"
                    class="text-xl font-semibold"
                    :class="{ 'text-danger': errorCount > 0 }"
                  >
                    {{ errorCount }}
                  </dd>
                </div>
                <div>
                  <dt>{{ t("Warning") }}</dt>
                  <dd
                    class="text-xl font-semibold"
                    :class="{ 'text-warning': warningCount > 0 }"
                  >
                    {{ warningCount }}
                  </dd>
                </div>
              </dl>
              <div class="flex items-center justify-between gap-2">
                <span
                  >{{ t("Progress") }}:
                  <strong data-testid="user-update-import-progress">{{ job.cursor }} / {{ job.total }}</strong></span
                >
                <strong>{{ percent }}%</strong>
              </div>
              <progress
                :value="job.cursor"
                :max="job.total"
                class="w-full"
                :aria-label="t('Progress')"
              >
                {{ percent }}%
              </progress>
              <p
                v-if="job.complete && !job.cancelled"
                data-testid="user-update-import-complete"
              >
                {{ issueCount ? t("Results and feedback") : t("File imported") }}
              </p>
            </template>
          </div>
          <template v-if="!starting && job">
            <div
              v-if="pending"
              class="flex flex-wrap gap-2"
            >
              <BaseButton
                :label="t('Proceed with the import')"
                name="import_continue"
                icon="import"
                type="secondary"
                :disabled="busy || running"
                @click="proceed"
              />
              <BaseButton
                :label="t('Pause')"
                name="import_pause"
                icon="pause"
                type="secondary"
                :disabled="!running"
                @click="pause"
              />
              <BaseButton
                :label="t('Cancel')"
                name="import_cancel"
                icon="close"
                type="tertiary-alternative"
                :disabled="busy"
                @click="cancelImport"
              />
            </div>
            <details :open="issueCount > 0">
              <summary
                class="cursor-pointer font-semibold"
                data-testid="user-update-import-details"
              >
                {{ t("Results and feedback") }}
              </summary>
              <div class="mt-3 flex flex-col gap-3">
                <dl class="grid grid-cols-2 gap-2">
                  <dt>{{ t("Date") }}</dt>
                  <dd>{{ job.date }}</dd>
                  <dt>{{ t("Automatically generate a new password") }}</dt>
                  <dd>{{ job.resetPassword ? t("Yes") : t("No") }}</dd>
                  <dt>{{ t("Clear optional fields when cells are empty") }}</dt>
                  <dd>{{ job.clearEmptyFields ? t("Yes") : t("No") }}</dd>
                  <dt>{{ t("Require a password change at next login") }}</dt>
                  <dd>{{ job.forcePassword ? t("Yes") : t("No") }}</dd>
                  <dt>{{ t("Send a mail to users") }}</dt>
                  <dd>{{ job.sendMail ? t("Yes") : t("No") }}</dd>
                </dl>
                <BaseTable
                  :values="job.results"
                  :total-items="job.results.length"
                  data-key="record"
                >
                  <Column
                    :header="t('Line')"
                    field="record"
                  />
                  <Column :header="t('User')">
                    <template #body="{ data }"
                      ><strong>{{ data.username }}</strong> – {{ data.name }} – {{ data.email }}</template
                    >
                  </Column>
                  <Column :header="t('Status')">
                    <template #body="{ data }">
                      <strong>{{ statusLabel(data.status) }}</strong>
                      <ul class="list-disc list-inside">
                        <li
                          v-for="(message, index) in data.messages"
                          :key="index"
                        >
                          {{ message }}
                        </li>
                      </ul>
                    </template>
                  </Column>
                </BaseTable>
              </div>
            </details>
          </template>
        </section>
        <template #footer>
          <BaseButton
            :label="t('Close')"
            name="import_results_close"
            icon="close"
            type="tertiary-alternative"
            :disabled="!canCloseResults"
            @click="setResultsVisible(false)"
          />
        </template>
      </BaseDialog>

      <form
        class="flex flex-col gap-4"
        @submit.prevent="startImport"
      >
        <p
          v-if="formError"
          role="alert"
          class="text-danger"
        >
          {{ formError }}
        </p>
        <div class="flex flex-col gap-1">
          <label for="import_file">{{ t("Import file") }}</label>
          <input
            id="import_file"
            ref="fileInput"
            name="import_file"
            type="file"
            :accept="`.${format}`"
            class="border border-gray-300 rounded px-3 py-2"
            :disabled="busy || pending"
            required
          />
        </div>
        <BaseRadioButtons
          v-model="format"
          name="file_type"
          :title="t('File type')"
          :options="formats"
        />
        <BaseCheckbox
          v-model="resetPassword"
          id="reset_password"
          name="reset_password"
          :label="t('Automatically generate a new password')"
        />
        <BaseCheckbox
          v-if="settings.forcePasswordAvailable"
          v-model="forcePassword"
          id="force_password"
          name="force_password"
          :label="t('Require a password change at next login')"
        />
        <BaseRadioButtons
          v-if="!resetPassword"
          v-model="sendMail"
          name="sendMail"
          :title="t('Send a mail to users')"
          :options="mailOptions"
        />
        <p v-else>{{ t("Generated passwords are sent by email.") }}</p>
        <BaseCheckbox
          v-model="clearEmptyFields"
          id="clear_empty_fields"
          name="clear_empty_fields"
          :label="t('Clear optional fields when cells are empty')"
        />
        <BaseCheckbox
          v-model="resume"
          id="resume_import"
          name="resume_import"
          :label="t('Resume import')"
        />
        <div class="flex flex-wrap justify-end gap-4">
          <BaseButton
            :label="t('Import')"
            name="update_users"
            icon="import"
            type="secondary"
            is-submit
            :disabled="busy || pending"
            :is-loading="busy"
          />
        </div>
      </form>

      <section class="flex flex-col gap-2">
        <p>{{ t("The CSV file must look like this") }} ({{ t("Fields in bold are mandatory.") }})</p>
        <pre
          class="w-full overflow-auto bg-gray-100 border-s-4 border-gray-400 p-4 rounded-md text-sm font-mono"
        ><template v-for="(field, index) in fields" :key="field"><strong v-if="required.has(field)">{{ field }}</strong><template v-else>{{ field }}</template>{{ index + 1 < fields.length ? ',' : '\n' }}</template>{{ fields.map((field) => examples[field] ?? 'xxx').join(',') }}</pre>
        <p>{{ t("The XML file must look like this") }} ({{ t("Fields in bold are mandatory.") }})</p>
        <pre
          class="w-full overflow-auto bg-gray-100 border-s-4 border-gray-400 p-4 rounded-md text-sm font-mono"
        >&lt;?xml version="1.0" encoding="UTF-8"?&gt;
&lt;Contacts&gt;
  &lt;Contact&gt;
<template v-for="field in xmlFields" :key="field">    <strong v-if="required.has(field)">{{ xmlExample(field) }}</strong><template v-else>{{ xmlExample(field) }}</template>{{ '\n' }}</template>  &lt;/Contact&gt;
&lt;/Contacts&gt;</pre>
        <p>
          {{
            t(
              "Only include fields you want to update. Blank cells are ignored unless clearing optional fields is enabled. Use 0000-00-00 to remove an expiration date.",
            )
          }}
        </p>
        <p>{{ t("Status") }}: user / teacher / drh / session_admin / invited / student_boss</p>
        <p>{{ t("Authentication source") }}: {{ settings.authSources.join(" / ") }}</p>
        <p>{{ t("Update files must be CSV (comma or semicolon separated) or XML, up to 5 MiB and 5000 users.") }}</p>
      </section>
    </template>
  </div>
</template>
