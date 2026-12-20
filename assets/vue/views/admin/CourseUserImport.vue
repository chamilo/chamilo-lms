<script setup>
import { computed, ref, watch } from "vue"
import { useI18n } from "vue-i18n"
import Column from "primevue/column"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseCheckbox from "../../components/basecomponents/BaseCheckbox.vue"
import BaseFileUpload from "../../components/basecomponents/BaseFileUpload.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import { useConfirmation } from "../../composables/useConfirmation"
import baseService from "../../services/baseService"

const { t, te } = useI18n()
const { requireConfirmation } = useConfirmation()
const file = ref(null)
const subscribe = ref(true)
const unsubscribe = ref(false)
const busy = ref(false)
const error = ref("")
const preview = ref(null)
const result = ref(null)
const rows = computed(() => result.value?.results || preview.value?.results || [])
// Show potential removals first so they cannot be hidden behind many additions.
const tableRows = computed(() =>
  preview.value
    ? [...rows.value].sort((a, b) => Number(b.status === "remove") - Number(a.status === "remove"))
    : rows.value,
)
const adds = computed(() => rows.value.filter((row) => row.status === "add").length)
const removes = computed(() => rows.value.filter((row) => row.status === "remove").length)
const skipped = computed(() => rows.value.filter((row) => ["skipped", "error"].includes(row.status)).length)
const unchanged = computed(() => rows.value.filter((row) => row.status === "existing").length)
const enrolled = computed(() => rows.value.filter((row) => row.status === "enrolled").length)
const removed = computed(() => rows.value.filter((row) => row.status === "removed").length)
const canPreview = computed(() => !busy.value && file.value && (subscribe.value || unsubscribe.value))
const canApply = computed(() => canPreview.value && preview.value?.token && adds.value + removes.value > 0)
const statuses = {
  add: "Add",
  remove: "Remove",
  existing: "Already registered in course",
  skipped: "Skipped",
  error: "Error",
  enrolled: "Registered",
  removed: "Removed",
}

watch([file, subscribe, unsubscribe], () => {
  preview.value = null
  result.value = null
  error.value = ""
})

/**
 * Keep the picked CSV file for the preview.
 * @param {File} selected - The picked file.
 */
function selectFile(selected) {
  file.value = selected || null
}

function messageText(message) {
  return typeof message === "string" && te(message) ? t(message) : message
}

function roleText(role) {
  if (role === "1") return t("Trainer")
  if (role === "5") return t("Learner")
  return role
}

function statusClass(status) {
  if (["add", "enrolled"].includes(status)) return "text-success"
  if (["remove", "removed", "error"].includes(status)) return "text-danger"
  if (status === "skipped") return "text-warning"
  return "text-gray-90"
}

async function requestImport(mode, token = "") {
  if (!canPreview.value || (mode === "apply" && (!canApply.value || preview.value.token !== token))) return
  busy.value = true
  error.value = ""
  preview.value = null
  result.value = null
  try {
    const data = new FormData()
    data.append("import_file", file.value)
    data.append("subscribe", subscribe.value ? "1" : "0")
    data.append("unsubscribe", unsubscribe.value ? "1" : "0")
    data.append("mode", mode)
    if (token) data.append("token", token)
    const response = await baseService.post(
      "/admin/course-user-import-data",
      data,
      {},
      {
        skipCourseContext: true,
        timeout: 0,
      },
    )
    if (typeof response.validated !== "boolean" || !Array.isArray(response.results)) {
      throw new Error("Invalid course user import response")
    }
    if (mode === "preview") preview.value = response
    else result.value = response
  } catch (exception) {
    error.value = messageText(
      exception?.response?.data?.error || "Enrollment failed. Check the course list before retrying.",
    )
  } finally {
    busy.value = false
  }
}

function confirmImport() {
  if (!canApply.value) return
  const token = preview.value.token
  requireConfirmation({
    message: `${t("Confirm import")}? ${t("Add")}: ${adds.value} — ${t("Remove")}: ${removes.value}. ${removes.value ? t("Removed enrollments cannot be restored automatically.") : ""}`,
    accept: () => requestImport("apply", token),
  })
}
</script>

<template>
  <div class="flex flex-col gap-6">
    <SectionHeader
      :title="t('Add users to course') + ' CSV'"
      :show-student-view-button="false"
    >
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
      @submit.prevent="requestImport('preview')"
    >
      <div class="rounded-lg border border-gray-20 p-4 flex flex-col gap-2">
        <BaseFileUpload
          id="import_file"
          name="import_file"
          accept=".csv,text/csv"
          :disabled="busy"
          :help-text="t('Maximum 5 MiB and 5000 enrollment records, comma-separated CSV.')"
          :label="t('Import file')"
          required
          @file-selected="selectFile"
          @file-removed="selectFile(null)"
        />
      </div>
      <div class="rounded-lg border border-gray-20 p-4 flex flex-col gap-3">
        <p class="font-medium">{{ t("Action") }}</p>
        <BaseCheckbox
          id="subscribe"
          v-model="subscribe"
          name="subscribe"
          :label="t('Add user in the course only if not yet in')"
          :disabled="busy"
        />
        <BaseCheckbox
          id="unsubscribe"
          v-model="unsubscribe"
          name="unsubscribe"
          :label="t('Remove users from any courses that are not mentioned explicitly in this file')"
          :disabled="busy"
        />
        <p
          v-if="unsubscribe"
          class="text-warning text-sm"
          role="status"
        >
          {{ t("Only the users listed in the file are affected. Review every removal before confirming.") }}
          {{ t("Shared courses, special relations and session or group memberships are protected from removal.") }}
        </p>
      </div>
      <div class="flex flex-wrap justify-end gap-4">
        <BaseButton
          v-if="!busy"
          :label="t('Cancel')"
          icon="close"
          type="tertiary-alternative"
          :route="{ name: 'AdminCoursesSection' }"
        />
        <BaseButton
          name="preview_import"
          :label="t('Preview')"
          icon="search"
          type="primary"
          is-submit
          :disabled="!canPreview"
          :is-loading="busy"
        />
      </div>
      <p
        v-if="busy"
        role="status"
      >
        {{ t("In progress") }} — {{ t("Do not close this page during the import.") }}
      </p>
    </form>
    <section
      v-if="preview || result"
      data-testid="course-user-import-results"
      class="flex flex-col gap-4"
    >
      <SectionHeader
        :title="result ? t('Results and feedback') : t('Enrollment preview')"
        size="3"
        :show-student-view-button="false"
      />
      <p
        v-if="preview && !preview.validated"
        class="text-danger"
        role="alert"
      >
        {{ t("The CSV contains errors. No enrollments were changed.") }}
      </p>
      <p
        v-else-if="preview"
        class="text-gray-90"
      >
        {{ t("No changes have been made. Confirm the reviewed operations within 15 minutes.") }}
      </p>
      <div class="grid grid-cols-2 md:grid-cols-4 gap-3">
        <div class="rounded-md border border-gray-20 p-3">
          <p class="text-sm">{{ result ? t("Registered") : t("Add") }}</p>
          <strong class="text-success text-xl">{{ result ? enrolled : adds }}</strong>
        </div>
        <div class="rounded-md border border-gray-20 p-3">
          <p class="text-sm">{{ result ? t("Removed") : t("Remove") }}</p>
          <strong class="text-danger text-xl">{{ result ? removed : removes }}</strong>
        </div>
        <div class="rounded-md border border-gray-20 p-3">
          <p class="text-sm">{{ t("Already registered in course") }}</p>
          <strong class="text-xl">{{ unchanged }}</strong>
        </div>
        <div class="rounded-md border border-gray-20 p-3">
          <p class="text-sm">{{ t("Skipped") }} / {{ t("Error") }}</p>
          <strong
            class="text-xl"
            :class="skipped ? 'text-warning' : ''"
            >{{ skipped }}</strong
          >
        </div>
      </div>
      <BaseTable
        :values="tableRows"
        :total-items="tableRows.length"
      >
        <Column
          field="line"
          :header="t('Line')"
        />
        <Column
          field="user"
          :header="t('User')"
        />
        <Column
          field="course"
          :header="t('Course')"
        />
        <Column :header="t('Role')">
          <template #body="{ data }">{{ roleText(data.role) }}</template>
        </Column>
        <Column :header="t('Status')">
          <template #body="{ data }"
            ><strong :class="statusClass(data.status)">{{ t(statuses[data.status]) }}</strong></template
          >
        </Column>
        <Column :header="t('Message')">
          <template #body="{ data }">{{ messageText(data.message) }}</template>
        </Column>
      </BaseTable>
      <div
        v-if="preview?.validated"
        class="flex justify-end gap-4"
      >
        <BaseButton
          name="confirm_import"
          :label="t('Confirm import')"
          icon="import"
          type="success"
          :disabled="!canApply"
          @click="confirmImport"
        />
      </div>
    </section>
    <section class="flex flex-col gap-2">
      <p>{{ t("The CSV file must look like this") }} ({{ t("Fields in bold are mandatory.") }})</p>
      <pre
        class="w-full overflow-auto bg-gray-15 border-s-4 border-gray-50 p-4 rounded-md text-sm font-mono"
      ><strong>UserName,CourseCode,Status</strong>
jdoe,course01,1
adam,course01,5</pre>
      <p>1: {{ t("Trainer") }} — 5: {{ t("Learner") }}</p>
    </section>
  </div>
</template>
