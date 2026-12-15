<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from "vue"
import { useI18n } from "vue-i18n"
import Column from "primevue/column"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseCheckbox from "../../components/basecomponents/BaseCheckbox.vue"
import BaseDialog from "../../components/basecomponents/BaseDialog.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import { useConfirmation } from "../../composables/useConfirmation"
import baseService from "../../services/baseService"

const { t } = useI18n()
const { requireConfirmation } = useConfirmation()
const options = { skipCourseContext: true }
const renameSessionsLabel = computed(() => t("Anonymize user's sessions"))
const fileInput = ref(null)
const job = ref(null)
const renameSessions = ref(false)
const ready = ref(false)
const busy = ref(false)
const running = ref(false)
const resultsVisible = ref(false)
const error = ref("")
let timer = null
let disposed = false

const preview = computed(() => job.value && !job.value.confirmed)
const pending = computed(() => job.value?.confirmed && !job.value.complete)
const canClose = computed(() => !busy.value && !running.value)
const percent = computed(() => (job.value?.total ? Math.floor((job.value.cursor / job.value.total) * 100) : 0))
const errors = computed(() => (job.value?.results || []).filter((row) => row.status !== "success").length)
const sessionCount = computed(() => (job.value?.entries || []).reduce((sum, row) => sum + row.sessionsEligible, 0))
const sessionSkipped = computed(() => (job.value?.entries || []).reduce((sum, row) => sum + row.sessionsSkipped, 0))
const resultState = computed(() => {
  if (job.value?.cancelled) return "cancelled"
  if (job.value?.blocked) return "blocked"
  if (pending.value) return running.value || busy.value ? "processing" : "paused"
  return errors.value ? "issues" : "completed"
})
const resultTitle = computed(
  () =>
    ({
      cancelled: t("Import cancelled"),
      blocked: t("Warning"),
      processing: t("In progress"),
      paused: t("Continue last import"),
      issues: `${t("Anonymization completed")} — ${t("Warning")}`,
      completed: t("Anonymization completed"),
    })[resultState.value],
)

function showError(exception) {
  const message = exception?.response?.data?.error
  error.value = typeof message === "string" ? message : t("An error occurred. Please try again.")
}

async function load() {
  busy.value = true
  error.value = ""
  try {
    const response = await baseService.get("/admin/user-anonymize-import-data", {}, options)
    job.value = response.job
    ready.value = true
  } catch (exception) {
    showError(exception)
  } finally {
    busy.value = false
  }
}

async function upload() {
  if (busy.value || job.value) return
  const file = fileInput.value?.files?.[0]
  if (!file) {
    error.value = t("Please select a file")
    return
  }
  busy.value = true
  error.value = ""
  try {
    const data = new FormData()
    data.append("import_file", file)
    const response = await baseService.post("/admin/user-anonymize-import-data", data, {}, options)
    job.value = response.job
    renameSessions.value = false
    if (fileInput.value) fileInput.value.value = ""
  } catch (exception) {
    showError(exception)
  } finally {
    busy.value = false
  }
}

function confirmAnonymization() {
  if (!preview.value || busy.value || !job.value.total) return
  const id = job.value.id
  const rename = renameSessions.value
  requireConfirmation({
    message: t("This operation is irreversible. Only the reviewed users will be anonymized."),
    accept: async () => {
      if (!preview.value || busy.value || job.value.id !== id) return
      busy.value = true
      error.value = ""
      try {
        const response = await baseService.post(
          "/admin/user-anonymize-import-confirm",
          new URLSearchParams({ jobId: id, confirmed: "1", anonymize_sessions: rename ? "1" : "0" }),
          {},
          options,
        )
        job.value = response.job
        resultsVisible.value = true
        running.value = true
      } catch (exception) {
        showError(exception)
      } finally {
        busy.value = false
      }
      if (running.value) processBatch()
    },
  })
}

function pause() {
  running.value = false
  if (timer !== null) clearTimeout(timer)
  timer = null
}

async function processBatch() {
  if (disposed || busy.value || !running.value || !pending.value || job.value.blocked) return
  busy.value = true
  error.value = ""
  try {
    const response = await baseService.post(
      "/admin/user-anonymize-import-process",
      new URLSearchParams({ jobId: job.value.id, cursor: String(job.value.cursor) }),
      {},
      options,
    )
    job.value = response.job
  } catch (exception) {
    // Never automatically retry an irreversible request after a lost response.
    pause()
    showError(exception)
  } finally {
    busy.value = false
  }
  if (disposed || !pending.value || job.value.blocked) pause()
  if (running.value) {
    timer = setTimeout(() => {
      timer = null
      processBatch()
    }, 1000)
  }
}

function proceed() {
  if (busy.value || running.value || !pending.value || job.value.blocked) return
  resultsVisible.value = true
  running.value = true
  processBatch()
}

function cancelPending() {
  if (!pending.value || busy.value) return
  pause()
  const id = job.value.id
  requireConfirmation({
    message: t("Cancel the pending import? Changes already saved will not be reverted."),
    accept: async () => {
      if (!pending.value || busy.value || job.value.id !== id) return
      busy.value = true
      error.value = ""
      try {
        const response = await baseService.post(
          "/admin/user-anonymize-import-cancel",
          new URLSearchParams({ jobId: id, cursor: String(job.value.cursor) }),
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

async function dismiss() {
  if (busy.value || running.value || !job.value || pending.value) return
  busy.value = true
  error.value = ""
  try {
    await baseService.post(
      "/admin/user-anonymize-import-dismiss",
      new URLSearchParams({ jobId: job.value.id }),
      {},
      options,
    )
    job.value = null
    resultsVisible.value = false
    renameSessions.value = false
  } catch (exception) {
    showError(exception)
  } finally {
    busy.value = false
  }
}

async function setResultsVisible(value) {
  if (value) {
    resultsVisible.value = true
  } else if (canClose.value) {
    if (pending.value) {
      resultsVisible.value = false
    } else {
      await dismiss()
    }
  }
}

onMounted(load)
onBeforeUnmount(() => {
  disposed = true
  pause()
})
</script>

<template>
  <div class="flex flex-col gap-6">
    <SectionHeader :title="t('Anonymise users list')">
      <BaseButton
        v-if="ready && !preview"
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
      <p>{{ t("Please upload a text file listing the users to be anonymized, one username per line.") }}</p>
      <p>
        {{
          t(
            "Anonymization only replaces selected personal data. It does not revoke credentials or erase learning content.",
          )
        }}
      </p>
      <div
        v-if="job?.confirmed"
        class="flex justify-end"
      >
        <BaseButton
          :label="pending ? t('Continue last import') : t('Results and feedback')"
          name="anonymize_results"
          icon="list"
          :type="pending ? 'secondary' : 'primary'"
          :disabled="busy || running"
          @click="resultsVisible = true"
        />
      </div>
      <form
        v-if="!preview"
        class="flex flex-col gap-4"
        @submit.prevent="upload"
      >
        <div class="flex flex-col gap-1">
          <label for="import_file">{{ t("Username list") }}</label>
          <input
            id="import_file"
            ref="fileInput"
            name="import_file"
            type="file"
            accept=".txt,text/plain"
            class="border border-gray-300 rounded px-3 py-2"
            :disabled="busy || !!job"
            required
          />
        </div>
        <div class="flex flex-wrap justify-end gap-4">
          <BaseButton
            :label="t('Preview')"
            name="anonymize_preview"
            type="primary"
            icon="preview"
            is-submit
            :disabled="busy || !!job"
            :is-loading="busy"
          />
        </div>
      </form>
      <section
        v-if="preview"
        data-testid="user-anonymize-import-preview"
        class="flex flex-col gap-4"
      >
        <h3 class="font-semibold text-lg">{{ t("Users about to be anonymized:") }}</h3>
        <p class="break-all">{{ job.filename }}</p>
        <dl class="grid grid-cols-3 gap-3">
          <div>
            <dt>{{ t("Total") }}</dt>
            <dd class="text-xl font-semibold">{{ job.submitted }}</dd>
          </div>
          <div>
            <dt>{{ t("Eligible") }}</dt>
            <dd
              data-testid="anonymize-eligible"
              class="text-xl font-semibold"
            >
              {{ job.total }}
            </dd>
          </div>
          <div>
            <dt>{{ t("Excluded") }}</dt>
            <dd
              data-testid="anonymize-excluded"
              class="text-xl font-semibold text-warning"
            >
              {{ job.excluded }}
            </dd>
          </div>
        </dl>
        <BaseTable
          :values="job.entries"
          :total-items="job.entries.length"
          data-key="line"
        >
          <Column
            :header="t('Line')"
            field="line"
          />
          <Column
            :header="t('Username')"
            field="username"
          />
          <Column :header="t('Status')">
            <template #body="{ data }">
              {{ data.status === "eligible" ? t("Eligible") : data.message }}
            </template>
          </Column>
          <Column
            :header="t('Sessions eligible for renaming')"
            field="sessionsEligible"
          />
          <Column
            :header="t('Sessions skipped')"
            field="sessionsSkipped"
          />
        </BaseTable>
        <BaseCheckbox
          v-model="renameSessions"
          id="anonymize_sessions"
          name="anonymize_sessions"
          :label="renameSessionsLabel"
          :disabled="busy || !job.total"
        />
        <p>
          {{ t("Sessions eligible for renaming") }}: {{ sessionCount }} — {{ t("Sessions skipped") }}:
          {{ sessionSkipped }}
        </p>
        <p
          class="font-semibold text-danger"
          role="alert"
        >
          {{ t("This operation is irreversible. Only the reviewed users will be anonymized.") }}
        </p>
        <div class="flex flex-wrap justify-end gap-4">
          <BaseButton
            :label="t('Anonymize')"
            name="anonymize_confirm"
            icon="anonymous"
            type="danger"
            :disabled="busy || !job.total"
            @click="confirmAnonymization"
          />
          <BaseButton
            :label="t('Cancel')"
            name="anonymize_discard"
            icon="close"
            type="tertiary-alternative"
            :disabled="busy"
            @click="dismiss"
          />
        </div>
      </section>
      <BaseDialog
        v-if="job?.confirmed"
        :is-visible="resultsVisible"
        :title="t('Results and feedback')"
        :show-close-button="false"
        :show-header-close-button="canClose"
        :close-on-escape="canClose"
        :dismissable-mask="false"
        :style="{ width: '56rem', maxWidth: '95vw' }"
        @update:is-visible="setResultsVisible"
      >
        <section
          data-testid="user-anonymize-import-results"
          :data-state="resultState"
          class="flex flex-col gap-3"
        >
          <p
            v-if="error"
            role="alert"
            class="text-danger"
          >
            {{ error }}
          </p>
          <h3
            role="status"
            class="font-semibold text-lg"
          >
            {{ resultTitle }}
          </h3>
          <dl class="grid grid-cols-2 gap-3 sm:grid-cols-4">
            <div>
              <dt>{{ t("Eligible") }}</dt>
              <dd class="text-xl font-semibold">{{ job.total }}</dd>
            </div>
            <div>
              <dt>{{ t("Users anonymized") }}</dt>
              <dd class="text-xl font-semibold text-success">{{ job.anonymized }}</dd>
            </div>
            <div>
              <dt>{{ t("Error") }}</dt>
              <dd class="text-xl font-semibold">{{ errors }}</dd>
            </div>
            <div>
              <dt>{{ t("Excluded") }}</dt>
              <dd class="text-xl font-semibold">{{ job.excluded }}</dd>
            </div>
          </dl>
          <div class="flex items-center justify-between">
            <span>
              {{ t("Progress") }}:
              <strong data-testid="anonymize-progress">{{ job.cursor }} / {{ job.total }}</strong>
            </span>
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
            v-if="job.blocked"
            class="text-danger"
            role="alert"
          >
            {{ t("Anonymization failed or could not be fully verified. Check the account before continuing.") }}
          </p>
          <div
            v-if="pending"
            class="flex flex-wrap gap-2"
          >
            <BaseButton
              :label="t('Proceed with the import')"
              name="anonymize_continue"
              icon="anonymous"
              type="danger"
              :disabled="busy || running || job.blocked"
              @click="proceed"
            />
            <BaseButton
              :label="t('Pause')"
              name="anonymize_pause"
              icon="pause"
              type="secondary"
              :disabled="!running"
              @click="pause"
            />
            <BaseButton
              :label="t('Cancel')"
              name="anonymize_cancel"
              icon="close"
              type="tertiary-alternative"
              :disabled="busy"
              @click="cancelPending"
            />
          </div>
          <BaseTable
            :values="job.results"
            :total-items="job.results.length"
            data-key="line"
          >
            <Column
              :header="t('Line')"
              field="line"
            />
            <Column
              :header="t('Username')"
              field="username"
            />
            <Column
              :header="t('Status')"
              field="message"
            />
            <Column
              v-if="job.renameSessions"
              :header="t('Sessions renamed')"
              field="sessionsRenamed"
            />
            <Column
              v-if="job.renameSessions"
              :header="t('Sessions skipped')"
              field="sessionsSkipped"
            />
          </BaseTable>
        </section>
        <template #footer>
          <BaseButton
            :label="t('Close')"
            name="anonymize_results_close"
            icon="close"
            type="tertiary-alternative"
            :disabled="!canClose"
            @click="setResultsVisible(false)"
          />
        </template>
      </BaseDialog>
    </template>
  </div>
</template>
