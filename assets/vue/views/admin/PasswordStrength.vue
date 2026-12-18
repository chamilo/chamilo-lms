<template>
  <section
    class="space-y-5"
    data-testid="password-strength-page"
  >
    <SectionHeader
      :title="t('Password strength checker')"
      :show-student-view-button="false"
    >
      <BaseButton
        :label="t('Back')"
        :route="{ name: 'AdminSecuritySection' }"
        icon="arrow-left"
        type="tertiary-alternative"
      />
    </SectionHeader>
    <p>
      {{
        t(
          "This report lists active users whose current password matches a list of commonly used passwords. The password itself is never displayed.",
        )
      }}
    </p>
    <details
      id="password-castle-demo"
      class="rounded-lg border p-4"
    >
      <summary class="cursor-pointer font-semibold">{{ t("Password fortress: visual preview") }}</summary>
      <p class="my-3">
        {{ t("Try an example password to explore the visual indicator. Do not enter a real password here.") }}
      </p>
      <div class="space-y-3">
        <div class="flex flex-wrap items-end gap-2">
          <div class="w-full md:max-w-lg">
            <BaseInputText
              id="password-castle-example"
              v-model="example"
              :label="t('Example password')"
              name="example-password"
              :type="showExample ? 'text' : 'password'"
              autocomplete="off"
            />
          </div>
          <BaseButton
            :label="t(showExample ? 'Hide' : 'Show')"
            :icon="showExample ? 'eye-off' : 'visible'"
            type="tertiary-alternative"
            only-icon
            @click="showExample = !showExample"
          />
        </div>
        <PasswordCastle
          :policy="demoPolicy"
          target="#password-castle-example"
        />
      </div>
    </details>
    <p
      v-if="feedback"
      role="status"
      :class="severity === 'success' ? 'text-success' : 'text-danger'"
    >
      {{ feedback }}
    </p>
    <p
      v-if="error"
      role="alert"
      class="text-danger"
    >
      {{ error }}
    </p>
    <template v-if="report">
      <p
        v-if="!report.mailerConfigured"
        class="rounded-lg border border-warning p-3"
        role="status"
      >
        {{ t("E-mail settings need to be configured") }}
      </p>
      <form
        class="space-y-3"
        @submit.prevent="confirmScan"
      >
        <p>
          {{
            t(
              "This scan can take time because every active user password has to be checked against a list of commonly used passwords. Passwords are never displayed.",
            )
          }}
        </p>
        <div class="flex flex-wrap items-end gap-3">
          <div class="w-full md:max-w-lg">
            <BaseInputText
              id="password-strength-user-ids-filter"
              v-model="filter"
              name="user_ids_filter"
              :label="t('User IDs to scan')"
              :disabled="busy"
              maxlength="50000"
            />
          </div>
          <BaseButton
            id="password-strength-start-button"
            :label="t('Run password strength scan')"
            icon="search"
            is-submit
            :disabled="busy"
          />
        </div>
        <p class="text-sm text-gray-70">{{ t("Leave this field empty to scan all active users.") }}</p>
      </form>
      <div
        v-if="scanning || progress"
        class="space-y-2 rounded-lg border p-4"
        aria-live="polite"
      >
        <h2 class="font-semibold">{{ t(scanning ? "Scanning passwords..." : "Verified users") }}</h2>
        <p>{{ t("Verified users") }}: {{ progress?.scanned_count ?? 0 }} / {{ progress?.scan_total ?? 0 }}</p>
        <p>{{ t("Users with commonly used passwords found so far") }}: {{ progress?.weak_count ?? 0 }}</p>
        <progress
          class="h-4 w-full"
          :value="progress?.scanned_count ?? 0"
          :max="Math.max(1, progress?.scan_total ?? 0)"
        />
        <BaseButton
          v-if="scanning"
          :label="t('Stop')"
          icon="stop"
          type="tertiary-alternative"
          @click="stopRequested = true"
        />
        <ul
          v-if="recent.length"
          class="max-h-48 overflow-auto text-sm"
        >
          <li
            v-for="entry in recent"
            :key="entry.id"
            :class="entry.weak ? 'text-danger' : ''"
          >
            {{ entry.name }} ({{ entry.username }})
            <span v-if="entry.weak">— {{ t("Commonly used password detected") }}</span>
          </li>
        </ul>
      </div>
      <div
        v-if="report.has_scanned && !scanning"
        class="space-y-3"
        data-testid="password-strength-results"
      >
        <h2 class="text-lg font-semibold">
          {{ t("Users with commonly used passwords found") }}: {{ report.users.length }}
        </h2>
        <p>{{ t("Verified users") }}: {{ report.scanned_count }}</p>
        <div class="flex flex-wrap gap-2">
          <BaseButton
            v-for="action in actions"
            :key="action.name"
            :label="t(action.label)"
            :icon="action.icon"
            :type="action.type"
            :disabled="busy || !selected.some((row) => allowed(row, action))"
            @click="
              confirmAction(
                action,
                selected.filter((row) => allowed(row, action)),
              )
            "
          />
          <BaseButton
            :label="t('Run a new scan')"
            icon="refresh"
            type="tertiary-alternative"
            :disabled="busy"
            @click="clearScan"
          />
        </div>
        <BaseTable
          v-model:selected-items="selected"
          :values="report.users"
          :is-loading="busy"
          :text-for-empty="t('No results found')"
          data-key="id"
          scrollable
        >
          <Column selection-mode="multiple" />
          <Column
            field="name"
            :header="t('Name')"
            sortable
          />
          <Column
            field="username"
            :header="t('Username')"
            sortable
          />
          <Column
            field="email"
            :header="t('E-mail')"
            sortable
          />
          <Column :header="t('Actions')">
            <template #body="{ data }">
              <div class="flex flex-wrap gap-1">
                <BaseButton
                  v-for="action in actions.filter((item) => allowed(data, item))"
                  :key="action.name"
                  :label="t(action.label)"
                  :icon="action.icon"
                  :type="action.type"
                  only-icon
                  size="small"
                  :disabled="busy"
                  @click="confirmAction(action, [data])"
                />
              </div>
            </template>
          </Column>
        </BaseTable>
      </div>
    </template>
    <p
      v-else-if="loading"
      role="status"
    >
      {{ t("Loading") }}
    </p>
  </section>
</template>

<script setup>
import { computed, onMounted, onUnmounted, ref } from "vue"
import { useI18n } from "vue-i18n"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import PasswordCastle from "../../components/auth/PasswordCastle.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import { useConfirmation } from "../../composables/useConfirmation"
import baseService from "../../services/baseService"

const { t } = useI18n()
const { requireConfirmation } = useConfirmation()
const endpoint = "/admin/security/password-strength"
const config = { skipCourseContext: true }
const headers = { "X-Requested-With": "XMLHttpRequest" }
const demoPolicy = { length: 12, lowercase: 1, uppercase: 1, numeric: 1, specials: 1 }
const example = ref("")
const showExample = ref(false)
const report = ref(null)
const filter = ref("")
const selected = ref([])
const progress = ref(null)
const recent = ref([])
const loading = ref(false)
const scanning = ref(false)
const saving = ref(false)
const stopRequested = ref(false)
const busy = computed(() => loading.value || scanning.value || saving.value)
const error = ref("")
const feedback = ref("")
const severity = ref("")
let disposed = false
const actions = [
  {
    name: "request_change",
    label: "Request password change",
    icon: "email-outline",
    type: "primary",
    message: "Request password change",
    permission: "requestAllowed",
  },
  {
    name: "force_reset",
    label: "Forced password reset",
    icon: "account-key",
    type: "danger",
    message: "Are you sure you want to reset the selected users passwords?",
    permission: "resetAllowed",
  },
  {
    name: "disable_accounts",
    label: "Disable selected accounts",
    icon: "account-cancel",
    type: "danger",
    message: "Are you sure you want to disable the selected accounts?",
    permission: "disableAllowed",
  },
]
function allowed(row, action) {
  return Boolean(row[action.permission]) && (action.name === "disable_accounts" || report.value?.mailerConfigured)
}
async function load() {
  loading.value = true
  try {
    const data = await baseService.get(`${endpoint}-data`, {}, config)
    if (!disposed) {
      report.value = data
      filter.value = data.scan_filter_user_ids || ""
      selected.value = []
    }
  } catch {
    if (!disposed) error.value = t("An error occurred")
  } finally {
    loading.value = false
  }
}
function confirmScan() {
  if (busy.value) return
  if (!filter.value.trim()) {
    requireConfirmation({ message: t("Leave this field empty to scan all active users."), accept: scan })
  } else {
    void scan()
  }
}
async function scan() {
  if (busy.value || disposed) return
  scanning.value = true
  stopRequested.value = false
  feedback.value = ""
  error.value = ""
  progress.value = null
  recent.value = []
  const filterValue = filter.value
  let restart = true
  let scanId = ""
  try {
    while (!disposed && !stopRequested.value) {
      const body = new URLSearchParams({ _token: report.value.csrf_token })
      if (restart) {
        body.set("restart", "1")
        body.set("user_ids_filter", filterValue)
      } else {
        body.set("scan_id", scanId)
      }
      const data = await baseService.post(`${endpoint}/scan-batch`, body, headers, config)
      if (disposed) return
      progress.value = data
      scanId = data.scanId
      const weakIds = new Set(data.weak_users.map((user) => user.id))
      recent.value = [
        ...data.scanned_users.map((user) => ({ ...user, weak: weakIds.has(user.id) })),
        ...recent.value,
      ].slice(0, 20)
      if (data.finished) break
      restart = false
    }
  } catch (exception) {
    if (!disposed) error.value = exception.response?.data?.error || t("An error occurred")
  } finally {
    scanning.value = false
    if (!disposed) await load()
  }
}
function confirmAction(action, rows) {
  if (busy.value || !rows.length) return
  const ids = rows.map((row) => row.id)
  requireConfirmation({ title: t(action.label), message: t(action.message), accept: () => perform(action.name, ids) })
}
async function perform(action, ids = []) {
  if (busy.value || disposed) return
  saving.value = true
  error.value = ""
  feedback.value = ""
  try {
    const body = new URLSearchParams({ _token: report.value.csrf_token, action, scan_id: report.value.scanId || "" })
    ids.forEach((id) => body.append("user_ids[]", String(id)))
    const data = await baseService.post(endpoint, body, headers, config)
    if (!disposed) {
      feedback.value = data.message || t("An error occurred")
      severity.value = data.severity
    }
  } catch {
    if (!disposed) error.value = t("An error occurred")
  } finally {
    saving.value = false
    if (!disposed) await load()
  }
}
function clearScan() {
  progress.value = null
  recent.value = []
  void perform("scan_clear")
}
onMounted(load)
onUnmounted(() => {
  disposed = true
  example.value = ""
})
</script>
