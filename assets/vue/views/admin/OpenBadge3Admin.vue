<template>
  <section class="flex flex-col gap-4">
    <div class="flex flex-wrap items-center justify-between gap-3">
      <h2>{{ t("Open Badges 3.0") }}</h2>
      <BaseButton
        :label="t('Refresh')"
        icon="refresh"
        type="primary-alternative"
        :is-loading="loading"
        @click="refresh"
      />
    </div>
    <p
      v-if="error"
      class="text-sm text-danger"
      role="alert"
    >
      {{ error }}
    </p>
    <p
      v-if="message"
      class="text-sm text-success"
      role="status"
    >
      {{ message }}
    </p>
    <div
      v-if="data && !data.available"
      class="rounded-lg border border-gray-25 p-4"
    >
      {{ t("Open Badges issuer is not configured for this portal. Contact the server operator.") }}
    </div>
    <template v-if="data?.available">
      <div class="flex flex-col gap-3 rounded-lg border border-gray-25 p-4">
        <h3 class="text-lg font-semibold">{{ t("Issuer") }}</h3>
        <div class="grid gap-3 md:grid-cols-2">
          <div>
            <p class="text-sm text-gray-90">{{ t("Institution") }}</p>
            <p class="font-semibold">{{ data.issuerName }}</p>
            <p class="break-all text-sm">{{ data.issuerId }}</p>
          </div>
          <div>
            <p class="text-sm text-gray-90">{{ t("Signed status list") }}</p>
            <p :class="data.statusFresh ? 'text-success' : 'text-danger'">
              {{ data.statusFresh ? t("Status list is current") : t("Status unavailable") }}
            </p>
            <p class="text-sm">{{ formatDate(data.statusValidUntil) }}</p>
          </div>
        </div>
        <p class="break-all text-sm">{{ t("Signing key") }}: {{ data.keyId }}</p>
        <p class="text-sm">
          {{
            t(
              "Private keys and signing remain on the server. Requests are processed by the configured operator command.",
            )
          }}
        </p>
      </div>
      <div class="flex flex-col gap-3 rounded-lg border border-gray-25 p-4">
        <div class="flex flex-wrap items-center gap-3">
          <div class="w-48 [&>.field]:mb-0">
            <BaseInputText
              id="ob3-owner-id"
              v-model="ownerId"
              name="ownerId"
              :label="t('User ID')"
              inputmode="numeric"
            />
          </div>
          <BaseButton
            :label="t('Search')"
            icon="search"
            type="primary-alternative"
            :disabled="busy"
            @click="applyOwnerFilter"
          />
        </div>
        <h3 class="text-lg font-semibold">{{ t("Eligible skill assignments") }}</h3>
        <BaseTable
          :key="tableKey"
          v-model:rows="assignmentSize"
          :values="assignments"
          :total-items="assignmentTotal"
          :is-loading="loadingAssignments"
          :text-for-empty="t('No results found')"
          data-key="assignmentId"
          lazy
          scrollable
          @page="onAssignmentPage"
        >
          <Column
            field="assignmentId"
            :header="t('Assignment ID')"
          />
          <Column
            field="username"
            :header="t('Username')"
          />
          <Column
            field="title"
            :header="t('Badge')"
          />
          <Column
            field="courseId"
            :header="t('Course ID')"
          />
          <Column
            field="sessionId"
            :header="t('Session ID')"
          />
          <Column :header="t('Actions')">
            <template #body="{ data: row }">
              <BaseButton
                :label="t('Preview')"
                icon="search"
                type="primary-alternative"
                only-icon
                :disabled="busy"
                @click="loadPreview(row.assignmentId)"
              />
            </template>
          </Column>
        </BaseTable>
      </div>
      <div class="flex flex-col gap-3 rounded-lg border border-gray-25 p-4">
        <div class="flex flex-wrap items-center justify-between gap-3">
          <h3 class="text-lg font-semibold">{{ t("Issued credentials") }}</h3>
          <div class="w-48 [&>.field]:mb-0">
            <BaseSelect
              id="ob3-status"
              v-model="status"
              name="status"
              :label="t('Status')"
              :options="statusOptions"
              :disabled="busy"
              @change="resetLedger"
            />
          </div>
        </div>
        <BaseTable
          :key="ledgerKey"
          v-model:rows="size"
          :values="data.items"
          :total-items="data.total"
          :is-loading="loading"
          :text-for-empty="t('No results found')"
          data-key="token"
          lazy
          scrollable
          @page="onLedgerPage"
        >
          <Column
            field="assignmentId"
            :header="t('Assignment ID')"
          />
          <Column
            field="ownerId"
            :header="t('User ID')"
          />
          <Column
            field="title"
            :header="t('Badge')"
          />
          <Column :header="t('Issued')">
            <template #body="{ data: row }">{{ formatDate(row.issuedAt) }}</template>
          </Column>
          <Column :header="t('Status')">
            <template #body="{ data: row }">
              <span :class="row.revokedAt ? 'text-danger' : data.statusFresh ? 'text-success' : 'text-gray-90'">
                {{ row.revokedAt ? t("Revoked") : data.statusFresh ? t("Not revoked") : t("Status unavailable") }}
              </span>
            </template>
          </Column>
          <Column :header="t('Actions')">
            <template #body="{ data: row }">
              <BaseButton
                v-if="!row.revokedAt"
                :label="t('Request revocation')"
                icon="alert-circle"
                type="danger-text"
                only-icon
                size="small"
                :disabled="busy"
                @click="requestRevoke(row)"
              />
            </template>
          </Column>
        </BaseTable>
      </div>
      <div class="flex flex-col gap-3 rounded-lg border border-gray-25 p-4">
        <h3 class="text-lg font-semibold">{{ t("Operation history") }}</h3>
        <BaseTable
          v-model:rows="operationSize"
          :values="data.operations"
          :total-items="data.operationsTotal"
          :is-loading="loading"
          :text-for-empty="t('No results found')"
          data-key="id"
          lazy
          scrollable
          @page="onOperationPage"
        >
          <Column
            field="actorId"
            :header="t('Administrator ID')"
          />
          <Column :header="t('Actions')">
            <template #body="{ data: row }">
              {{ row.action === "revoke" ? t("Request revocation") : t("Request issuance") }}
            </template>
          </Column>
          <Column :header="t('Target')">
            <template #body="{ data: row }"
              ><span class="break-all text-sm">{{ row.target }}</span></template
            >
          </Column>
          <Column :header="t('Status')">
            <template #body="{ data: row }">
              {{ operationLabel(row.state) }}
              <span
                v-if="row.cancelledById"
                class="block text-sm"
                >{{ t("Administrator ID") }}: {{ row.cancelledById }}</span
              >
            </template>
          </Column>
          <Column :header="t('Date')">
            <template #body="{ data: row }">{{ formatDate(row.requestedAt) }}</template>
          </Column>
          <Column :header="t('Actions')">
            <template #body="{ data: row }">
              <BaseButton
                v-if="row.state === 'pending'"
                :label="t('Cancel request')"
                icon="close"
                type="tertiary-alternative"
                only-icon
                :disabled="busy"
                @click="requestCancel(row)"
              />
            </template>
          </Column>
        </BaseTable>
      </div>
    </template>
    <BaseDialog
      :is-visible="previewOpen"
      :title="t('Review issuance')"
      :style="{ width: '36rem', maxWidth: 'calc(100vw - 2rem)' }"
      :show-close-button="false"
      :show-header-close-button="!busy"
      :close-on-escape="!busy"
      @update:is-visible="onPreviewVisibilityChange"
    >
      <p
        v-if="previewError"
        class="mb-3 text-sm text-danger"
        role="alert"
      >
        {{ previewError }}
      </p>
      <p
        v-if="previewMessage"
        class="text-sm text-success"
        role="status"
      >
        {{ previewMessage }}
      </p>
      <p
        v-else-if="busy && !preview && !previewError"
        role="status"
      >
        {{ t("Loading...") }}
      </p>
      <div
        v-if="preview"
        class="flex flex-col gap-3"
      >
        <div class="flex items-start gap-3">
          <img
            :src="`data:image/png;base64,${preview.imageBase64}`"
            alt=""
            class="h-16 w-16 shrink-0 object-contain"
          />
          <div class="min-w-0">
            <p class="break-words font-semibold">{{ preview.title }}</p>
            <p class="text-sm">{{ t("Username") }}: {{ preview.username }} ({{ preview.ownerId }})</p>
          </div>
        </div>
        <p class="whitespace-pre-wrap break-words text-sm">{{ preview.description }}</p>
        <div>
          <p class="font-semibold">{{ t("Criteria") }}</p>
          <p class="whitespace-pre-wrap break-words text-sm">{{ preview.criteria }}</p>
        </div>
        <BaseCheckbox
          id="ob3-recipient-approved"
          v-model="approved"
          name="recipientApproved"
          :label="t('I confirm recipient approval and reviewed the achievement information for public release.')"
          :disabled="busy"
        />
      </div>
      <template #footer>
        <BaseButton
          :label="previewMessage ? t('Close') : t('Cancel')"
          icon="close"
          type="tertiary-alternative"
          :disabled="busy"
          @click="onPreviewVisibilityChange(false)"
        />
        <BaseButton
          v-if="preview"
          :label="t('Request issuance')"
          icon="send"
          type="success"
          :disabled="!approved || busy"
          :is-loading="busy"
          @click="requestIssue"
        />
      </template>
    </BaseDialog>
  </section>
</template>

<script setup>
import { computed, onBeforeUnmount, ref, watch } from "vue"
import { useI18n } from "vue-i18n"
import Column from "primevue/column"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseCheckbox from "../../components/basecomponents/BaseCheckbox.vue"
import BaseDialog from "../../components/basecomponents/BaseDialog.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseSelect from "../../components/basecomponents/BaseSelect.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import { useConfirmation } from "../../composables/useConfirmation"
import { useSecurityStore } from "../../store/securityStore"

const { t, locale } = useI18n()
const { requireConfirmation } = useConfirmation()
const securityStore = useSecurityStore()
const data = ref(null)
const assignments = ref([])
const assignmentTotal = ref(0)
const ownerId = ref("")
const filterOwner = ref("")
const status = ref("all")
const statusOptions = computed(() => [
  { label: t("All"), value: "all" },
  { label: t("Not revoked"), value: "not_revoked" },
  { label: t("Revoked"), value: "revoked" },
])
const page = ref(1)
const size = ref(20)
const assignmentPage = ref(1)
const assignmentSize = ref(20)
const operationPage = ref(1)
const operationSize = ref(20)
const ledgerKey = ref(0)
const tableKey = ref(0)
const loading = ref(false)
const loadingAssignments = ref(false)
const busy = ref(false)
const preview = ref(null)
const previewOpen = ref(false)
const previewError = ref("")
const previewMessage = ref("")
const approved = ref(false)
const error = ref("")
const message = ref("")
let listRequest = null
let assignmentRequest = null
let previewRequest = null
let submitRequest = null

async function getJson(path, signal, options = {}) {
  const response = await fetch(path, {
    credentials: "same-origin",
    cache: "no-store",
    redirect: "error",
    signal,
    headers: { Accept: "application/json", ...(options.headers || {}) },
    ...options,
  })
  if (!response.ok) throw new Error("Open Badges request failed")
  return response.json()
}

function formatDate(value) {
  if (!value) return "-"
  const date = new Date(value)
  if (Number.isNaN(date.getTime())) return "-"
  return new Intl.DateTimeFormat(locale.value.replaceAll("_", "-"), {
    dateStyle: "medium",
    timeStyle: "short",
  }).format(date)
}

function operationLabel(value) {
  if (value === "completed") return t("Completed")
  if (value === "failed") return t("Failed")
  if (value === "cancelled") return t("Cancelled")
  return t("Pending")
}

async function load() {
  listRequest?.abort()
  const current = new AbortController()
  listRequest = current
  loading.value = true
  try {
    const params = new URLSearchParams({
      page: String(page.value),
      size: String(size.value),
      operationPage: String(operationPage.value),
      operationSize: String(operationSize.value),
      ownerId: filterOwner.value || "0",
      status: status.value === "all" ? "" : status.value,
    })
    const result = await getJson(`/admin/open-badges3-data?${params}`, current.signal)
    if (listRequest === current && !current.signal.aborted) data.value = result
  } catch {
    if (listRequest === current && !current.signal.aborted) {
      data.value = null
      error.value = t("An error occurred")
    }
  } finally {
    if (listRequest === current) loading.value = false
  }
}

async function loadAssignments() {
  assignmentRequest?.abort()
  if (!data.value?.available || !securityStore.isAdmin) return
  const current = new AbortController()
  assignmentRequest = current
  loadingAssignments.value = true
  try {
    const params = new URLSearchParams({
      page: String(assignmentPage.value),
      size: String(assignmentSize.value),
      ownerId: filterOwner.value || "0",
    })
    const result = await getJson(`/admin/open-badges3-assignments?${params}`, current.signal)
    if (assignmentRequest === current && !current.signal.aborted) {
      assignments.value = result.items
      assignmentTotal.value = result.total
    }
  } catch {
    if (assignmentRequest === current && !current.signal.aborted) {
      assignments.value = []
      assignmentTotal.value = 0
      error.value = t("An error occurred")
    }
  } finally {
    if (assignmentRequest === current) loadingAssignments.value = false
  }
}

async function refresh() {
  error.value = ""
  await load()
  await loadAssignments()
}

function clearPreview() {
  previewRequest?.abort()
  previewOpen.value = false
  preview.value = null
  approved.value = false
  previewError.value = ""
  previewMessage.value = ""
}

function onPreviewVisibilityChange(visible) {
  if (!visible && !busy.value) clearPreview()
}

async function loadPreview(id) {
  if (busy.value) return
  clearPreview()
  previewOpen.value = true
  error.value = ""
  const current = new AbortController()
  previewRequest = current
  busy.value = true
  try {
    const result = await getJson(`/admin/open-badges3-preview/${encodeURIComponent(String(id))}`, current.signal)
    if (previewRequest === current && !current.signal.aborted) preview.value = result
  } catch {
    if (previewRequest === current && !current.signal.aborted) {
      previewError.value = t("The assignment is not eligible or has already been issued.")
    }
  } finally {
    if (previewRequest === current) busy.value = false
  }
}

async function submit(action, target, approvalHash = null) {
  if (busy.value) return
  busy.value = true
  error.value = ""
  message.value = ""
  previewError.value = ""
  const current = new AbortController()
  submitRequest = current
  try {
    await getJson("/admin/open-badges3-request", current.signal, {
      method: "POST",
      headers: { "Content-Type": "application/json", Accept: "application/json" },
      body: JSON.stringify({ action, target: String(target), approvalHash, confirmed: true }),
    })
    if (!current.signal.aborted) {
      message.value =
        action === "cancel"
          ? t("Request cancelled.")
          : t("Request queued. It is not completed until the operator processes it.")
      if (action === "issue") {
        preview.value = null
        approved.value = false
        previewMessage.value = message.value
      } else {
        clearPreview()
      }
      await refresh()
    }
  } catch {
    if (!current.signal.aborted) {
      const feedback =
        action === "cancel"
          ? t("The operation could not be cancelled. Refresh and try again.")
          : t("The operation could not be queued. Refresh and review the request.")
      if (action === "issue") {
        previewError.value = feedback
        approved.value = false
      } else {
        error.value = feedback
      }
    }
  } finally {
    if (submitRequest === current) busy.value = false
  }
}

function requestIssue() {
  if (busy.value || !previewOpen.value || !approved.value || !preview.value) return
  const { assignmentId, approvalHash } = preview.value
  submit("issue", assignmentId, approvalHash)
}

function requestRevoke(row) {
  requireConfirmation({
    title: t("Request revocation"),
    message: t("Revocation is permanent. Do you want to queue this request?"),
    accept: () => submit("revoke", row.token),
  })
}

function requestCancel(row) {
  requireConfirmation({
    title: t("Cancel request"),
    message: t("Cancel this pending request?"),
    accept: () => submit("cancel", row.id),
  })
}

function applyOwnerFilter() {
  const value = ownerId.value.trim()
  if (value !== "" && !/^[1-9][0-9]{0,9}$/.test(value)) {
    error.value = t("Invalid user ID")
    return
  }
  filterOwner.value = value
  page.value = 1
  assignmentPage.value = 1
  ledgerKey.value++
  tableKey.value++
  clearPreview()
  refresh()
}

function resetLedger() {
  page.value = 1
  ledgerKey.value++
  load()
}

function onLedgerPage(event) {
  page.value = event.page + 1
  size.value = Math.min(100, event.rows)
  load()
}

function onAssignmentPage(event) {
  assignmentPage.value = event.page + 1
  assignmentSize.value = Math.min(100, event.rows)
  loadAssignments()
}

function onOperationPage(event) {
  operationPage.value = event.page + 1
  operationSize.value = Math.min(100, event.rows)
  load()
}

function abortRequests() {
  listRequest?.abort()
  assignmentRequest?.abort()
  previewRequest?.abort()
  submitRequest?.abort()
}

watch(
  () => [securityStore.user?.id, securityStore.isAdmin],
  () => {
    abortRequests()
    data.value = null
    assignments.value = []
    assignmentTotal.value = 0
    clearPreview()
    error.value = ""
    message.value = ""
    busy.value = false
    page.value = 1
    assignmentPage.value = 1
    operationPage.value = 1
    if (securityStore.user?.id && securityStore.isAdmin) refresh()
  },
  { immediate: true, flush: "sync" },
)
onBeforeUnmount(abortRequests)
</script>
