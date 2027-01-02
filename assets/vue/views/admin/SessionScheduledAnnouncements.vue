<script setup>
import { computed, reactive, ref, watch } from "vue"
import { useRoute } from "vue-router"
import { useI18n } from "vue-i18n"
import Column from "primevue/column"
import api from "../../config/api"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseCalendar from "../../components/basecomponents/BaseCalendar.vue"
import BaseCheckbox from "../../components/basecomponents/BaseCheckbox.vue"
import BaseFileUpload from "../../components/basecomponents/BaseFileUpload.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseSelect from "../../components/basecomponents/BaseSelect.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import BaseTinyEditor from "../../components/basecomponents/BaseTinyEditor.vue"
import LayoutFormButtons from "../../components/layout/LayoutFormButtons.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import { useConfirmation } from "../../composables/useConfirmation"
import { useNotification } from "../../composables/notification"

const { t } = useI18n()
const route = useRoute()
const { requireConfirmation } = useConfirmation()
const { showSuccessNotification, showErrorNotification, showWarningNotification } = useNotification()
const sessionId = computed(() => Number(route.params.sessionId))
const endpoint = computed(() => `/admin/session-announcements-data/${sessionId.value}`)
const data = ref(null)
const loading = ref(false)
const busy = ref(false)
const editing = ref(false)
const error = ref(false)
const result = ref(null)
const attachment = ref(null)
const attachmentInputKey = ref(0)
const dateValidationAttempted = ref(false)
let loadSequence = 0
const form = reactive({})
const types = computed(() =>
  [
    { value: "fixed", label: t("Specific dispatch date") },
    ...(data.value?.start || data.value?.end
      ? [{ value: "session", label: t("Dispatch based on the session's start/end dates") }]
      : []),
    ...(data.value?.duration > 0 || form.mode === "enrollment"
      ? [{ value: "enrollment", label: t("Based on learner enrollment") }]
      : []),
  ].filter(
    (option) =>
      !form.id || (form.originalMode === "enrollment" ? option.value === "enrollment" : option.value !== "enrollment"),
  ),
)
const references = computed(() => [
  ...(data.value?.start ? [{ value: "start", label: t("Start Date") }] : []),
  ...(data.value?.end ? [{ value: "end", label: t("End Date") }] : []),
])
const directions = computed(() => [
  { value: "before", label: t("Before") },
  { value: "after", label: t("After") },
])

function localInput(value) {
  if (!value) return ""
  const date = new Date(value)
  const local = new Date(date.getTime() - date.getTimezoneOffset() * 60000)
  return local.toISOString().slice(0, 16)
}

const dispatchDate = computed({
  get: () => {
    if (!form.date) return null
    const date = new Date(form.date)
    return Number.isNaN(date.getTime()) ? null : date
  },
  set: (value) => {
    form.date = value instanceof Date && !Number.isNaN(value.getTime()) ? localInput(value) : ""
  },
})
const dispatchDateError = computed(() =>
  dateValidationAttempted.value && form.mode === "fixed" && !dispatchDate.value ? t("Invalid dispatch date.") : "",
)

function selectAttachment(file) {
  if (busy.value) return
  attachment.value = file
  attachmentInputKey.value++
}

function clearAttachment() {
  if (busy.value) return
  attachment.value = null
  attachmentInputKey.value++
}

function formatDate(value) {
  return value ? new Date(value).toLocaleString() : ""
}

function reset(item = null) {
  Object.assign(form, {
    id: item?.id ?? null,
    originalMode: item?.mode ?? null,
    mode: item?.mode ?? (data.value?.duration > 0 ? "enrollment" : "fixed"),
    subject: item?.subject ?? "",
    message: item?.message ?? "",
    days: String(item?.days ?? 0),
    date: localInput(item?.date),
    reference: references.value[0]?.value ?? "start",
    direction: "after",
    sent: item?.sent ?? false,
    coachCopy: item?.coachCopy ?? false,
    existingAttachment: item?.attachment ?? null,
    removeAttachment: false,
  })
  attachment.value = null
  attachmentInputKey.value++
  dateValidationAttempted.value = false
  editing.value = true
}

async function load() {
  const sequence = ++loadSequence
  loading.value = true
  error.value = false
  try {
    const response = await api.get(endpoint.value)
    if (sequence === loadSequence) data.value = response.data
  } catch (e) {
    if (sequence === loadSequence) {
      data.value = null
      error.value = true
      showErrorNotification(e)
    }
  } finally {
    if (sequence === loadSequence) loading.value = false
  }
}

async function save() {
  if (busy.value) return
  dateValidationAttempted.value = true
  if (dispatchDateError.value) return

  if (!String(form.message ?? "").trim()) {
    showErrorNotification(t("Message is required"))
    return
  }

  busy.value = true
  try {
    const payload = new FormData()
    for (const key of ["subject", "message", "mode", "days", "reference", "direction"]) {
      payload.append(key, String(form[key]))
    }
    if (form.mode === "fixed") {
      const date = new Date(form.date)
      if (Number.isNaN(date.getTime())) {
        showErrorNotification(t("Invalid dispatch date."))
        return
      }
      payload.append("date", date.toISOString().replace(/\.\d{3}Z$/, "Z"))
    }
    payload.append("sent", form.sent ? "1" : "0")
    payload.append("coachCopy", form.coachCopy ? "1" : "0")
    payload.append("removeAttachment", form.removeAttachment ? "1" : "0")
    if (attachment.value) payload.append("attachment", attachment.value)
    await api.post(form.id ? `${endpoint.value}/${form.id}` : endpoint.value, payload)
    editing.value = false
    await load()
    showSuccessNotification(t("Update successful"))
  } catch (e) {
    showErrorNotification(e)
  } finally {
    busy.value = false
  }
}

function remove(item) {
  requireConfirmation({
    message: t("Delete announcement and delivery history"),
    accept: async () => {
      busy.value = true
      try {
        await api.delete(`${endpoint.value}/${item.id}`)
        await load()
      } catch (e) {
        showErrorNotification(e)
      } finally {
        busy.value = false
      }
    },
  })
}

function run() {
  requireConfirmation({
    message: t("Send pending announcements for this session?"),
    accept: async () => {
      busy.value = true
      try {
        result.value = (await api.post(`${endpoint.value}/run`, {})).data
        await load()
        if (result.value.relative.failed > 0) showWarningNotification(t("Some announcement deliveries need review."))
        else showSuccessNotification(t("Update successful"))
      } catch (e) {
        showErrorNotification(e)
      } finally {
        busy.value = false
      }
    },
  })
}

watch(
  sessionId,
  () => {
    editing.value = false
    data.value = null
    result.value = null
    load()
  },
  { immediate: true },
)
</script>

<template>
  <div class="flex flex-col gap-4">
    <SectionHeader :title="t('Scheduled announcements')">
      <BaseButton
        :label="t('Back')"
        icon="back"
        type="tertiary-alternative-text"
        :route="{ name: 'AdminSessionOverview', query: { id_session: String(sessionId) } }"
        only-icon
        size="small"
      />
      <template v-if="data && !editing">
        <BaseButton
          :label="t('Add')"
          icon="plus"
          :disabled="busy"
          @click="reset()"
          type="success"
          only-icon
          size="small"
        />
        <BaseButton
          :label="t('Send pending announcements')"
          icon="send"
          type="secondary-text"
          :disabled="busy"
          @click="run"
          only-icon
          size="small"
        />
      </template>
    </SectionHeader>
    <p v-if="loading">{{ t("Loading") }}</p>
    <p
      v-else-if="error"
      class="text-danger"
    >
      {{ t("An error occurred. Please try again.") }}
    </p>
    <template v-else-if="data">
      <div class="flex flex-col gap-1">
        <h2 class="text-xl font-semibold">{{ data.title }}</h2>
        <p
          v-if="data.duration > 0"
          class="text-sm text-gray-90"
        >
          {{ t("Duration") }}: {{ data.duration }} {{ t("Days") }}
        </p>
        <p
          v-else
          class="text-sm text-gray-90"
        >
          {{ formatDate(data.start) }} — {{ formatDate(data.end) }}
        </p>
      </div>
      <template v-if="!editing">
        <div
          v-if="result"
          class="rounded border p-3"
          role="status"
        >
          <p>{{ t("Fixed-date announcements processed") }}: {{ result.fixed }}</p>
          <p>
            {{ t("Enrollment-relative announcements") }}: {{ t("Sent") }} {{ result.relative.sent }} ·
            {{ t("Needs review") }} {{ result.relative.failed }}
          </p>
        </div>
        <BaseTable
          :values="data.items"
          data-key="id"
          :is-loading="loading"
        >
          <Column
            field="subject"
            :header="t('Subject')"
            sortable
          />
          <Column :header="t('Schedule type')">
            <template #body="{ data: item }">
              <span v-if="item.mode === 'enrollment'">{{ t("Days after enrollment") }}: {{ item.days }}</span>
              <span v-else>{{ formatDate(item.date) }}</span>
            </template>
          </Column>
          <Column :header="t('Sent')">
            <template #body="{ data: item }">{{
              item.mode === "enrollment" ? item.delivered : t(item.sent ? "Yes" : "No")
            }}</template>
          </Column>
          <Column :header="t('Needs review')">
            <template #body="{ data: item }">{{ item.unresolved ?? "—" }}</template>
          </Column>
          <Column :header="t('Actions')">
            <template #body="{ data: item }">
              <div class="flex gap-2">
                <BaseButton
                  :label="t('Edit')"
                  icon="pencil"
                  type="secondary-text"
                  size="small"
                  only-icon
                  :disabled="busy"
                  @click="reset(item)"
                />
                <BaseButton
                  :label="t('Delete')"
                  icon="delete"
                  type="danger-text"
                  size="small"
                  only-icon
                  :disabled="busy"
                  @click="remove(item)"
                />
              </div>
            </template>
          </Column>
        </BaseTable>
      </template>
      <form
        v-else
        class="flex w-full max-w-4xl flex-col gap-4"
        :inert="busy"
        @submit.prevent="save"
      >
        <h3 class="text-lg font-semibold">{{ form.id ? t("Edit") : t("Add") }}</h3>
        <BaseSelect
          id="schedule_mode"
          name="mode"
          v-model="form.mode"
          :label="t('Schedule type')"
          :options="types"
          :required="true"
        />
        <template v-if="form.mode === 'fixed'">
          <BaseCalendar
            id="dispatch_date"
            v-model="dispatchDate"
            :label="`${t('Date')} (${t('Browser local time')}) *`"
            :is-invalid="Boolean(dispatchDateError)"
            :error-text="dispatchDateError"
            :disabled="busy"
            show-time
          />
        </template>
        <template v-else>
          <template v-if="form.mode === 'session'">
            <BaseSelect
              id="reference"
              name="reference"
              v-model="form.reference"
              :label="t('Reference date')"
              :options="references"
              :required="true"
            />
            <BaseSelect
              id="direction"
              name="direction"
              v-model="form.direction"
              :label="t('After or before')"
              :options="directions"
              :required="true"
            />
          </template>
          <BaseInputText
            id="delay_days"
            name="days"
            v-model="form.days"
            type="number"
            min="0"
            :max="form.mode === 'enrollment' ? data.duration : 36500"
            :label="t(form.mode === 'enrollment' ? 'Days after enrollment' : 'Days')"
            :required="true"
          />
          <p
            v-if="form.mode === 'enrollment'"
            class="text-sm text-gray-90"
          >
            {{
              t(
                "Messages are scheduled from each learner’s registration date. Dates before the announcement was created are skipped.",
              )
            }}
          </p>
        </template>
        <BaseInputText
          id="subject"
          name="subject"
          v-model="form.subject"
          :label="t('Subject')"
          maxlength="255"
          :required="true"
        />
        <BaseTinyEditor
          editor-id="message"
          :enable-image-map="false"
          v-model="form.message"
          :title="t('Message')"
          :show-required-marker="true"
          :full-page="false"
        />
        <div class="flex flex-col gap-2">
          <span class="font-semibold">{{ t("Tags") }}</span>
          <div class="flex flex-wrap gap-2">
            <code
              v-for="tag in data.tags"
              :key="tag"
              class="rounded border px-2 py-1 text-sm"
              >{{ tag }}</code
            >
          </div>
        </div>
        <div
          v-if="data.attachmentEnabled"
          class="flex flex-col gap-2"
        >
          <a
            v-if="form.existingAttachment && !form.removeAttachment"
            :href="form.existingAttachment.url"
            target="_blank"
            rel="noopener noreferrer"
            >{{ form.existingAttachment.name }}</a
          >
          <BaseCheckbox
            v-if="form.existingAttachment"
            id="remove_attachment"
            v-model="form.removeAttachment"
            name="removeAttachment"
            :label="t('Remove attachment')"
            :disabled="busy"
          />
          <fieldset :disabled="busy">
            <BaseFileUpload
              id="attachment"
              :key="attachmentInputKey"
              name="attachment"
              :field-label="t('Attachment')"
              :label="t('Choose file')"
              accept=".pdf,.txt,.png,.jpg,.jpeg,.docx,.xlsx,.pptx"
              @file-selected="selectAttachment"
            />
          </fieldset>
          <div
            v-if="attachment"
            class="flex items-center gap-2"
          >
            <span class="min-w-0 break-all">{{ attachment.name }}</span>
            <BaseButton
              :label="t('Clear')"
              icon="close"
              only-icon
              size="small"
              type="tertiary-alternative-text"
              :disabled="busy"
              @click="clearAttachment"
            />
          </div>
        </div>
        <BaseCheckbox
          v-if="form.mode !== 'enrollment' && data.coachCopyEnabled"
          id="coach_copy"
          v-model="form.coachCopy"
          name="coachCopy"
          :label="t('Send to coaches')"
          :disabled="busy"
        />
        <BaseCheckbox
          v-if="form.id && form.mode !== 'enrollment'"
          id="announcement_sent"
          v-model="form.sent"
          name="sent"
          :label="t('Message Sent')"
          :disabled="busy"
        />
        <LayoutFormButtons>
          <BaseButton
            :label="t('Cancel')"
            icon="close"
            type="tertiary-alternative"
            :disabled="busy"
            @click="editing = false"
          />
          <BaseButton
            :label="t('Save')"
            icon="save"
            type="success"
            :is-submit="true"
            :is-loading="busy"
            :disabled="busy"
          />
        </LayoutFormButtons>
      </form>
    </template>
  </div>
</template>
