<template>
  <section
    class="space-y-5"
    data-testid="file-integrity-page"
  >
    <SectionHeader
      :title="t('File integrity')"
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
          "This report compares the installed files (everything except var/ and .git/, though .git/config is still watched to catch a hijacked remote) against a trusted baseline, to detect unexpected additions, modifications or deletions.",
        )
      }}
    </p>
    <div class="flex flex-wrap gap-2">
      <BaseButton
        :label="t('Refresh')"
        icon="refresh"
        type="tertiary-alternative"
        :is-loading="loading"
        @click="load"
      />
      <BaseButton
        v-if="data?.has_cef_log"
        :label="t('CEF log')"
        icon="download"
        type="tertiary-alternative"
        :to-url="data.cef_log_url"
      />
    </div>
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
    <template v-if="data">
      <p
        v-if="!data.is_global_admin"
        class="rounded-lg border p-3"
      >
        {{
          t(
            "You can review the latest report below. Running a scan, pausing alerting, or establishing a new baseline requires a global administrator.",
          )
        }}
      </p>
      <p
        v-if="data.is_snoozed"
        class="rounded-lg border border-warning p-3"
        role="status"
      >
        {{
          t("Alerting is currently paused for maintenance. It will automatically resume at %date%.").replace(
            "%date%",
            date(data.snooze_until),
          )
        }}
      </p>
      <div
        v-if="data.run_status && (data.run_status.alive || data.run_status.status !== 'completed')"
        class="space-y-2 rounded-lg border p-4"
        role="status"
      >
        <p class="font-semibold">
          {{
            data.run_status.alive
              ? t(
                  "A scan is currently running (started at %date%). A full scan can take several minutes; this page can be safely reloaded to check progress.",
                ).replace("%date%", date(data.run_status.startedAt))
              : t(
                  "A previous scan (started at %date%) was interrupted before it finished — the process is no longer running. You can safely start a new one.",
                ).replace("%date%", date(data.run_status.startedAt))
          }}
        </p>
        <p>{{ t("Progress") }}: {{ data.run_status.completed.length }} / {{ data.run_status.total }}</p>
        <p v-if="data.run_status.current">{{ t("Currently processing") }}: {{ data.run_status.current }}</p>
        <ul class="max-h-48 overflow-auto text-sm">
          <li
            v-for="(item, index) in data.run_status.completed"
            :key="index"
          >
            {{ item.name }} ({{ item.files }} {{ t("files") }})
          </li>
        </ul>
      </div>
      <div
        class="space-y-3 rounded-lg border p-4"
        data-testid="file-integrity-report"
      >
        <p v-if="!data.report">
          {{ t("No scan has run yet. Run one from here, or from the command line with app:file-integrity:scan.") }}
        </p>
        <template v-else>
          <p>
            {{ t("Last scan") }}: {{ date(data.report.at) }} · {{ t("Files scanned") }}: {{ data.report.scannedCount }}
          </p>
          <p
            v-if="data.report.establishedBaseline"
            class="text-success"
          >
            {{
              t(
                "No baseline existed yet: this scan established one. Changes will be reported starting from the next scan.",
              )
            }}
          </p>
          <p
            v-else-if="!hasChanges(data.report) && !data.report.scanIncomplete && !data.report.unreadableCount"
            class="text-success"
          >
            {{ t("No changes detected since the baseline.") }}
          </p>
          <p
            v-if="data.report.gitConfigChanged"
            class="font-semibold text-danger"
          >
            {{ t("The Git remote configuration (.git/config) has changed. Verify this was expected.") }}
          </p>
          <p
            v-if="data.report.scanIncomplete"
            class="text-danger"
          >
            {{
              t(
                "The scan stopped early because a subdirectory could not be read (check file permissions). Results below may be partial.",
              )
            }}
          </p>
          <p v-if="data.report.truncated">
            {{ t("This entry was truncated at capture time; see the CEF log for the complete list.") }}
          </p>
          <p
            v-if="data.report.unreadableCount"
            class="text-danger"
          >
            {{
              t("%count% file(s) could not be read (permissions) and were skipped.").replace(
                "%count%",
                String(data.report.unreadableCount),
              )
            }}
          </p>
          <IntegrityChanges :report="data.report" />
        </template>
      </div>
      <div
        class="space-y-3 rounded-lg border p-4"
        data-testid="file-integrity-history"
      >
        <h2 class="text-lg font-semibold">{{ t("Alert history") }}</h2>
        <p>
          {{
            t(
              "Every scan that found something, kept even after the drift is resolved or a new baseline is established — unlike the report above, a clean scan or a rebaseline never clears this.",
            )
          }}
        </p>
        <p v-if="!data.history.length">{{ t("No alert has been recorded yet.") }}</p>
        <details
          v-for="(entry, index) in data.history"
          :key="`${entry.at}-${index}`"
          class="rounded-lg border p-3"
        >
          <summary class="cursor-pointer">
            {{ date(entry.at) }} · {{ t("Added") }}: {{ entry.addedCount }} · {{ t("Modified") }}:
            {{ entry.modifiedCount }} · {{ t("Deleted") }}: {{ entry.deletedCount }} · {{ t("Permissions changed") }}:
            {{ entry.permissionsChangedCount }}
            <strong
              v-if="entry.gitConfigChanged"
              class="text-danger"
            >
              · {{ t("Git remote changed") }}</strong
            >
          </summary>
          <p
            v-if="entry.truncated"
            class="mt-2"
          >
            {{ t("This entry was truncated at capture time; see the CEF log for the complete list.") }}
          </p>
          <IntegrityChanges :report="entry" />
        </details>
      </div>
      <div
        v-if="data.is_global_admin"
        class="space-y-3 rounded-lg border p-4"
        data-testid="file-integrity-actions"
      >
        <h2 class="text-lg font-semibold">{{ t("Actions") }}</h2>
        <div class="grid grid-cols-1 gap-4 lg:grid-cols-3">
          <div class="flex flex-col justify-end gap-2 rounded-lg border p-3">
            <p
              v-if="!data.has_baseline"
              class="text-sm"
            >
              {{ t("No baseline exists yet. The first scan will establish one.") }}
            </p>
            <BaseButton
              id="file-integrity-scan"
              :label="t('Run a scan now')"
              icon="shield-check"
              :disabled="busy || uncertain || data.run_status?.alive"
              @click="confirmScan"
            />
          </div>
          <form
            class="flex flex-col justify-end gap-2 rounded-lg border p-3"
            @submit.prevent="confirmAction('pause')"
          >
            <div>
              <BaseInputText
                id="file-integrity-pause-password"
                v-model="pausePassword"
                :label="t('Password to confirm pausing alerts')"
                name="admin_password"
                type="password"
                autocomplete="current-password"
                :disabled="busy"
                required
              />
            </div>
            <BaseButton
              id="file-integrity-pause"
              :label="t('Pause for 1 hour')"
              icon="pause"
              type="secondary"
              :disabled="busy || uncertain || !pausePassword"
              is-submit
            />
          </form>
          <form
            class="flex flex-col justify-end gap-2 rounded-lg border p-3"
            @submit.prevent="confirmAction('rebaseline')"
          >
            <div>
              <BaseInputText
                id="file-integrity-rebaseline-password"
                v-model="baselinePassword"
                :label="t('Password to confirm the new baseline')"
                name="admin_password"
                type="password"
                autocomplete="current-password"
                :disabled="busy"
                required
              />
            </div>
            <BaseButton
              id="file-integrity-rebaseline"
              :label="t('Establish new baseline')"
              icon="shield-key-outline"
              type="danger"
              :disabled="busy || uncertain || !baselinePassword || data.run_status?.alive"
              is-submit
            />
          </form>
        </div>
        <p
          v-if="busy"
          role="status"
        >
          {{ t("A full scan can take several minutes.") }}
        </p>
      </div>
      <p class="text-sm">
        {{ t("Schedule the scan from a system crontab, for example") }}:
        <code class="break-all"
          >0 3 * * * cd {{ data.project_dir }} &amp;&amp; php bin/console app:file-integrity:scan</code
        >
        ·
        <BaseAppLink
          :url="data.settings_search_url"
          class="text-primary underline"
          >{{ t("Configure") }}</BaseAppLink
        >
      </p>
    </template>
  </section>
</template>

<script setup>
import { onMounted, onUnmounted, ref } from "vue"
import { useI18n } from "vue-i18n"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import { useConfirmation } from "../../composables/useConfirmation"
import IntegrityChanges from "./IntegrityChanges.vue"
import baseService from "../../services/baseService"

const { t } = useI18n()
const { requireConfirmation } = useConfirmation()
const endpoint = "/admin/security/file-integrity"
const config = { skipCourseContext: true }
const data = ref(null)
const loading = ref(false)
const busy = ref(false)
const uncertain = ref(false)
const pausePassword = ref("")
const baselinePassword = ref("")
const feedback = ref("")
const severity = ref("")
const error = ref("")
let disposed = false
function date(timestamp) {
  return timestamp ? new Date(timestamp * 1000).toLocaleString() : "—"
}
function hasChanges(report) {
  return Boolean(
    report.addedCount ||
    report.modifiedCount ||
    report.deletedCount ||
    report.permissionsChangedCount ||
    report.gitConfigChanged,
  )
}
async function load() {
  if (loading.value || disposed) return
  loading.value = true
  try {
    const result = await baseService.get(`${endpoint}-data`, {}, config)
    if (!disposed) {
      data.value = result
      uncertain.value = false
    }
  } catch {
    if (!disposed) error.value = t("An error occurred")
  } finally {
    loading.value = false
  }
}
function confirmScan() {
  if (data.value.has_baseline) {
    void perform("scan")
  } else {
    requireConfirmation({
      message: t("This will trust every current file as correct, including any unreviewed change. Continue?"),
      accept: () => perform("scan"),
    })
  }
}
function confirmAction(action) {
  if (busy.value) return
  requireConfirmation({
    message: t(
      action === "pause"
        ? "Pause alerting for 1 hour (for maintenance)"
        : "This will trust every current file as correct, including any unreviewed change. Continue?",
    ),
    accept: () => perform(action),
  })
}
async function perform(action) {
  if (busy.value || uncertain.value || disposed) return
  busy.value = true
  feedback.value = ""
  error.value = ""
  const body = new URLSearchParams({ _token: data.value.csrf_token, action })
  if (action !== "scan") body.set("admin_password", action === "pause" ? pausePassword.value : baselinePassword.value)
  pausePassword.value = ""
  baselinePassword.value = ""
  try {
    const result = await baseService.post(`${endpoint}/action`, body, { "X-Requested-With": "XMLHttpRequest" }, config)
    if (!disposed) {
      feedback.value = result.message
      severity.value = result.severity
    }
  } catch {
    if (!disposed) {
      uncertain.value = true
      error.value = t("Check the current report before retrying this operation.")
    }
  } finally {
    busy.value = false
    if (!disposed) await load()
  }
}
onMounted(load)
onUnmounted(() => {
  disposed = true
  pausePassword.value = ""
  baselinePassword.value = ""
})
</script>
