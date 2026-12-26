<script setup>
import { computed, reactive, ref, watch } from "vue"
import { useRoute } from "vue-router"
import { useI18n } from "vue-i18n"
import Column from "primevue/column"
import { DateTime } from "luxon"
import BaseAccordion from "../../components/basecomponents/BaseAccordion.vue"
import BaseCalendar from "../../components/basecomponents/BaseCalendar.vue"
import BaseMessage from "../../components/basecomponents/BaseMessage.vue"
import baseService from "../../services/baseService"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseSelect from "../../components/basecomponents/BaseSelect.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import { useConfirmation } from "../../composables/useConfirmation"

const route = useRoute()
const { t } = useI18n()
const { requireConfirmation } = useConfirmation()
const endpoint = "/api/global-reporting/session-certificates"
const report = ref(null)
const loading = ref(false)
const error = ref("")
const size = ref(20)
const resetKey = ref(0)
const form = reactive({ session_id: null, date_begin: null, date_end: null, extra: {} })
const openPanel = ref(null)
const applied = ref("")
let sequence = 0

const sessions = computed(() =>
  (report.value?.sessions || []).map((item) => ({ label: item.label, value: Number(item.sessionId) })),
)
function parseDate(value) {
  if (!value) return null
  if (typeof value !== "string" || !/^\d{4}-\d{2}-\d{2}$/.test(value)) return null
  const date = DateTime.fromISO(value)
  return date.isValid ? date.toJSDate() : null
}

// Keep the selected calendar day in the browser's local zone.
function selection() {
  const params = new URLSearchParams()
  if (form.session_id) params.set("session_id", String(form.session_id))
  for (const name of ["date_begin", "date_end"]) {
    if (form[name] == null || form[name] === "") continue
    const day = DateTime.fromJSDate(form[name]).toISODate()
    if (!day) return null
    params.set(name, day)
  }
  for (const key of Object.keys(form.extra).sort()) {
    const value = form.extra[key]
    if (value != null && value !== "") params.set(key, String(value))
  }
  return params.toString()
}
const current = computed(() => !!form.session_id && selection() === applied.value && !!report.value && !error.value)
async function load(page = 1, query = selection()) {
  const request = ++sequence
  loading.value = true
  error.value = ""
  const params = new URLSearchParams(query)
  params.set("page", String(page))
  params.set("size", String(size.value))
  try {
    const data = await baseService.get(endpoint, Object.fromEntries(params), {
      skipCourseContext: true,
      headers: { Accept: "application/json", "Cache-Control": "no-cache" },
    })
    if (request !== sequence) return
    for (const field of data.fields) {
      const key = "extra_" + field.variable
      if (!(key in form.extra)) form.extra[key] = ""
    }
    report.value = data
    applied.value = query
  } catch (exception) {
    if (request !== sequence) return
    const status = exception.response?.status
    if (status === 403) error.value = t("Access denied")
    else if (status === 400) error.value = t("Invalid selection.")
    else error.value = t("An error occurred. Please try again.")
  } finally {
    if (request === sequence) loading.value = false
  }
}
function search() {
  if (loading.value || !form.session_id) return
  const query = selection()
  if (query === null || (form.date_begin && form.date_end && form.date_begin > form.date_end)) {
    error.value = t("Invalid date range")
    return
  }
  resetKey.value++
  load(1, query)
}
function reset() {
  openPanel.value = null
  Object.assign(form, { session_id: null, date_begin: null, date_end: null, extra: {} })
  error.value = ""
  applied.value = ""
  resetKey.value++
  load()
}
function pageChanged(event) {
  size.value = event.rows
  load(event.page + 1, applied.value)
}
function customExport(format) {
  const url = report.value?.pluginUrl
  if (!url || !current.value || loading.value) return
  requireConfirmation({
    message: t("Please confirm your choice"),
    accept: () => window.location.assign(url + "&export_" + format + "=1"),
  })
}
watch(
  () => route.fullPath,
  async () => {
    const query = route.query
    const id = typeof query.session_id === "string" && /^\d+$/.test(query.session_id) ? Number(query.session_id) : 0
    form.session_id = id || null
    form.date_begin = parseDate(query.date_begin)
    form.date_end = parseDate(query.date_end)
    form.extra = Object.fromEntries(
      Object.entries(query).filter(([key, value]) => key.startsWith("extra_") && typeof value === "string"),
    )
    openPanel.value = Object.values(form.extra).some(Boolean) ? "extra" : null
    report.value = null
    resetKey.value++
    if (
      (query.date_begin && !form.date_begin) ||
      (query.date_end && !form.date_end) ||
      (form.date_begin && form.date_end && form.date_begin > form.date_end)
    ) {
      await load(1, "")
      if (!error.value && query === route.query) error.value = t("Invalid date range")
      return
    }
    await load()
  },
  { immediate: true },
)
</script>

<template>
  <div class="flex flex-col gap-4">
    <SectionHeader
      :title="t('Filter certificates in sessions')"
      icon="gradebook"
      :show-student-view-button="false"
    >
      <BaseButton
        :label="t('Back')"
        type="primary-text"
        icon="arrow-left"
        only-icon
        :route="{ name: 'GlobalReportingSessions' }"
      />
    </SectionHeader>
    <BaseMessage
      v-if="error"
      type="danger"
      >{{ error }}</BaseMessage
    >
    <form
      class="rounded-xl border border-gray-25 bg-white p-4 shadow-sm"
      @submit.prevent="search"
    >
      <div class="grid gap-4 md:grid-cols-2 lg:grid-cols-4 lg:items-end">
        <div class="lg:col-span-2">
          <BaseSelect
            id="certificate-session"
            v-model="form.session_id"
            name="session_id"
            :label="t('Session list')"
            :options="sessions"
            filter
            required
            show-required-marker
            :disabled="loading"
          />
        </div>
        <BaseCalendar
          v-for="key in ['date_begin', 'date_end']"
          :id="'certificate-' + key"
          :key="key"
          v-model="form[key]"
          :label="key === 'date_begin' ? t('Start date') : t('End date')"
          :show-time="false"
          :disabled="loading"
        />
      </div>
      <BaseAccordion
        v-if="report?.fields?.length"
        v-model="openPanel"
        class="mt-4"
        :panels="[{ value: 'extra', title: t('Extra fields') }]"
      >
        <template #extra>
          <div
            class="grid gap-4 py-2 md:grid-cols-2"
            :class="{ 'lg:grid-cols-3': report.fields.length > 2 }"
          >
            <template
              v-for="field in report.fields"
              :key="field.id"
            >
              <BaseSelect
                v-if="field.options.length"
                :id="'certificate-field-' + field.id"
                v-model="form.extra['extra_' + field.variable]"
                :name="'extra_' + field.variable"
                :label="field.label"
                :options="field.options"
                allow-clear
                :disabled="loading"
              />
              <BaseInputText
                v-else
                :id="'certificate-field-' + field.id"
                v-model="form.extra['extra_' + field.variable]"
                :name="'extra_' + field.variable"
                :label="field.label"
                maxlength="255"
                :disabled="loading"
              />
            </template>
          </div>
        </template>
      </BaseAccordion>
      <div class="mt-4 flex flex-wrap justify-end gap-2">
        <BaseButton
          :label="t('Reset')"
          type="tertiary-alternative"
          icon="refresh"
          :disabled="loading"
          @click="reset"
        />
        <BaseButton
          :label="t('Search')"
          type="primary"
          icon="search"
          is-submit
          :is-loading="loading"
          :disabled="!form.session_id || loading"
        />
      </div>
    </form>
    <section
      v-if="current"
      class="rounded-xl border border-gray-25 bg-white shadow-sm"
    >
      <header class="flex flex-wrap items-center justify-between gap-3 border-b border-gray-20 p-4">
        <h2 class="text-lg font-semibold">{{ t("Certificates found") }} ({{ report.total }})</h2>
        <div
          v-if="report.total && !loading"
          class="flex flex-wrap gap-2"
        >
          <BaseButton
            :label="t('CSV export')"
            type="primary"
            icon="file-delimited-outline"
            :to-url="endpoint + '.csv?' + applied"
          />
          <template v-if="report.pluginUrl">
            <BaseButton
              :label="t('Export all certificates to PDF')"
              type="primary-text"
              icon="file-pdf-box"
              @click="customExport('pdf')"
            />
            <BaseButton
              :label="t('Export to ZIP')"
              type="primary-text"
              icon="file-text"
              @click="customExport('zip')"
            />
          </template>
        </div>
      </header>
      <div class="p-4">
        <BaseTable
          :key="resetKey"
          v-model:rows="size"
          :values="report.items"
          :total-items="report.total"
          :is-loading="loading"
          lazy
          data-key="id"
          :text-for-empty="t('No results available')"
          @page="pageChanged"
        >
          <Column :header="t('Learner')">
            <template #body="{ data }">
              <strong>{{ data.firstname }} {{ data.lastname }}</strong>
              <div class="text-sm text-gray-90">{{ data.username }}</div>
            </template>
          </Column>
          <Column
            field="courseTitle"
            :header="t('Course')"
          />
          <Column
            field="score"
            :header="t('Score')"
          />
          <Column
            field="issued"
            :header="t('Date')"
          />
          <Column :header="t('Certificate')">
            <template #body="{ data }">
              <div
                v-if="data.certificate"
                class="flex gap-2"
              >
                <a
                  :href="data.certificate + '.html'"
                  target="_blank"
                  rel="noopener noreferrer"
                  >{{ t("Open certificate") }}</a
                >
                <a
                  :href="data.certificate + '.pdf'"
                  target="_blank"
                  rel="noopener noreferrer"
                  >{{ t("Download") }}</a
                >
              </div>
              <span v-else>{{ t("Certificate file not available") }}</span>
            </template>
          </Column>
        </BaseTable>
      </div>
    </section>
  </div>
</template>
