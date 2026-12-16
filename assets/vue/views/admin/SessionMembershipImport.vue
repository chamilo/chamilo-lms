<script setup>
import { computed, ref, watch } from "vue"
import { useRoute, useRouter } from "vue-router"
import { useI18n } from "vue-i18n"
import Message from "primevue/message"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseCheckbox from "../../components/basecomponents/BaseCheckbox.vue"
import BaseFileUpload from "../../components/basecomponents/BaseFileUpload.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import { useConfirmation } from "../../composables/useConfirmation"
import baseService from "../../services/baseService"

const props = defineProps({ hrm: { type: Boolean, default: false } })
const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const { requireConfirmation } = useConfirmation()
const sessionId = computed(() => {
  const id = route.query.id_session
  return typeof id === "string" && /^\d+$/.test(id) && Number.isSafeInteger(Number(id)) ? Number(id) : 0
})
const title = computed(() => t(props.hrm ? "Import list of HR directors into sessions" : "Import users"))
const endpoint = computed(() =>
  props.hrm ? "/admin/session-hrm-import-data" : `/admin/session-user-import-data/${sessionId.value}`,
)
const back = computed(() =>
  props.hrm
    ? { name: "AdminSessionList" }
    : { name: "AdminSessionOverview", query: { id_session: String(sessionId.value) } },
)
const context = { cid: 0, sid: 0, gid: 0 }
const config = { skipCourseContext: true }
const fileInputKey = ref(0)
const file = ref(null)
const replace = ref(false)
const loading = ref(false)
const saving = ref(false)
const uncertain = ref(false)
const data = ref(null)
const result = ref(null)
const error = ref("")
const errors = ref([])
let sequence = 0

async function load() {
  const current = ++sequence
  data.value = null
  result.value = null
  error.value = ""
  errors.value = []
  file.value = null
  replace.value = false
  uncertain.value = false
  fileInputKey.value++
  if (!props.hrm && !sessionId.value) {
    error.value = t("Invalid selection.")
    return
  }
  loading.value = true
  try {
    const response = await baseService.get(endpoint.value, context, config)
    if (current !== sequence) return
    if (typeof response.readOnly !== "boolean") throw new Error("Invalid import response")
    data.value = response
  } catch (exception) {
    if (current === sequence)
      error.value = t(exception?.response?.data?.error || "An error occurred. Please try again.")
  } finally {
    if (current === sequence) loading.value = false
  }
}
function selectFile(selectedFile) {
  if (saving.value || uncertain.value || !data.value || data.value.readOnly) return
  file.value = selectedFile
  result.value = null
  errors.value = []
  error.value = ""
}
function confirmImport() {
  if (saving.value || uncertain.value || loading.value || data.value?.readOnly || !data.value) return
  if (!file.value) {
    error.value = t("Please select a CSV file to import.")
    return
  }
  const current = sequence
  const selectedFile = file.value
  const option = replace.value
  requireConfirmation({
    message: t("Please confirm your choice"),
    accept: () => {
      if (sequence === current && file.value === selectedFile && replace.value === option) submit()
    },
  })
}
async function submit() {
  if (saving.value || !file.value) return
  const current = sequence
  saving.value = true
  result.value = null
  error.value = ""
  errors.value = []
  const form = new FormData()
  form.append("import_file", file.value)
  form.append(props.hrm ? "remove_old_relationships" : "restore_courses", replace.value ? "1" : "0")
  try {
    const response = await baseService.post(endpoint.value, form, {}, { ...config, params: context })
    if (sequence !== current) return
    if (!Number.isInteger(response.added)) throw new Error("Invalid import result")
    result.value = response
    file.value = null
    fileInputKey.value++
  } catch (exception) {
    if (sequence !== current) return
    uncertain.value =
      !exception?.response || exception.response.status >= 500 || Boolean(exception.response.data?.uncertain)
    error.value = t(exception?.response?.data?.error || "An error occurred. Please try again.")
    errors.value = Array.isArray(exception?.response?.data?.errors) ? exception.response.data.errors : []
  } finally {
    saving.value = false
  }
}
function navigate() {
  if (!saving.value) router.push(back.value)
}
watch([sessionId, () => props.hrm], load, { immediate: true })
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
        :disabled="saving"
        @click="navigate"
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
    <ul
      v-if="errors.length"
      class="list-disc space-y-1 pl-6"
    >
      <li
        v-for="(item, index) in errors"
        :key="index"
      >
        {{ t("Line") }} {{ item.line }}: {{ t(item.error) }}
      </li>
    </ul>
    <Message
      v-if="result"
      severity="success"
      :closable="false"
    >
      <div>{{ t("Import completed") }}</div>
      <div>{{ t("Added") }}: {{ result.added }}</div>
      <div v-if="hrm">{{ t("Removed") }}: {{ result.removed }}</div>
      <div v-else-if="Number.isInteger(result.restored)">
        {{ t("Restored course access for existing learners") }}: {{ result.restored || 0 }}
      </div>
    </Message>
    <Message
      v-if="uncertain"
      severity="warn"
      :closable="false"
      >{{ t("Session enrollment may have completed partially. Check the session overview before retrying.") }}</Message
    >
    <template v-if="data">
      <div
        v-if="!hrm"
        class="rounded-lg border border-gray-20 bg-gray-10 p-4"
      >
        <p class="text-sm text-gray-70">{{ t("Session") }}</p>
        <p class="font-semibold">{{ data.title }}</p>
      </div>
      <Message
        v-if="data.readOnly"
        severity="warn"
        :closable="false"
        >{{ t("Shared sessions cannot be modified from this form.") }}</Message
      >
      <form
        class="flex flex-col gap-4 rounded-lg border border-gray-20 p-4"
        @submit.prevent="confirmImport"
      >
        <fieldset :disabled="saving || uncertain || data.readOnly">
          <BaseFileUpload
            id="session-membership-import-file"
            :key="fileInputKey"
            name="import_file"
            :field-label="t('CSV file')"
            :label="t('Choose file')"
            accept=".csv,text/csv"
            :help-text="t('Maximum 200 records per import (5 MiB).')"
            @file-selected="selectFile"
          />
        </fieldset>
        <BaseCheckbox
          id="session-membership-import-option"
          v-model="replace"
          name="import_option"
          :label="
            t(
              hrm
                ? 'Remove previous relationships'
                : 'Restore missing course subscriptions for existing session learners',
            )
          "
          :disabled="saving || uncertain || data.readOnly"
        />
        <p
          v-if="hrm"
          class="text-sm"
        >
          {{ t("Only editable HRM relationships in the current portal can be removed.") }}
        </p>
        <p
          v-else
          class="text-sm"
        >
          {{ t("Existing session learners keep their current course access unless this option is selected.") }}
        </p>
        <div class="flex flex-wrap justify-end gap-2">
          <BaseButton
            :label="t('Back')"
            type="tertiary-alternative"
            :disabled="saving"
            @click="navigate"
          />
          <BaseButton
            :label="t('Import')"
            icon="import"
            type="success"
            is-submit
            :disabled="saving || loading || uncertain || data.readOnly || !file"
          />
        </div>
      </form>
      <div class="rounded-lg border border-gray-20 p-4">
        <p class="mb-2 font-semibold">{{ t("The CSV file must look like this") }}</p>
        <pre
          v-if="hrm"
          class="overflow-x-auto rounded bg-gray-10 p-3"
        >
Username,SessionName
hrm1,Session 1
hrm2,Session 2</pre
        >
        <pre
          v-else
          class="overflow-x-auto rounded bg-gray-10 p-3"
        >
username
student1
student2</pre
        >
        <p
          v-if="hrm"
          class="mt-2 text-sm"
        >
          {{ t("SessionId can be used instead of SessionName.") }}
        </p>
      </div>
    </template>
  </div>
</template>
