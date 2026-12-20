<script setup>
import BaseTag from "../../components/basecomponents/BaseTag.vue"
import { computed, ref, watch } from "vue"
import { useRoute, useRouter } from "vue-router"
import { useI18n } from "vue-i18n"
import Column from "primevue/column"
import Message from "primevue/message"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseCalendar from "../../components/basecomponents/BaseCalendar.vue"
import BaseCheckbox from "../../components/basecomponents/BaseCheckbox.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseMultiSelect from "../../components/basecomponents/BaseMultiSelect.vue"
import BaseSelect from "../../components/basecomponents/BaseSelect.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import BaseTinyEditor from "../../components/basecomponents/BaseTinyEditor.vue"
import LayoutFormButtons from "../../components/layout/LayoutFormButtons.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import { useConfirmation } from "../../composables/useConfirmation"
import baseService from "../../services/baseService"

const props = defineProps({ mode: { type: String, required: true } })
const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const { requireConfirmation } = useConfirmation()
const endpoint = "/admin/system-announcement-data"
const context = { cid: 0, sid: 0, gid: 0 }
const config = { skipCourseContext: true }
const listing = computed(() => props.mode === "list")
const id = computed(() => Number(route.params.announcementId || 0))
const listRoute = { name: "AdminSystemAnnouncements" }
const title = computed(() => (listing.value ? "Portal news" : id.value ? "Edit News" : "Add news"))
const rows = ref([])
const selected = ref([])
const form = ref(null)
const loading = ref(false)
const saving = ref(false)
const error = ref("")
const success = ref("")
const warning = ref("")
const search = ref("")
let generation = 0
const filtered = computed(() => {
  const term = search.value.trim().toLocaleLowerCase()
  return rows.value.filter((row) =>
    [row.title, row.roles, row.language].some((value) => value.toLocaleLowerCase().includes(term)),
  )
})
const careerOptions = computed(() => [{ value: 0, label: t("All") }, ...(form.value?.careerOptions || [])])
const promotionOptions = computed(() => [
  { value: 0, label: t("All") },
  ...(form.value?.promotionOptions || []).filter((item) => item.careerId === form.value?.careerId),
])

// The API uses the platform/user's local wall-clock time.
function calendarDate(value) {
  const [year, month, day, hour, minute, second] = value.split(/[- :]/).map(Number)
  return new Date(year, month - 1, day, hour, minute, second)
}

function localDate(value) {
  if (!(value instanceof Date) || Number.isNaN(value.getTime())) return null
  const pad = (part) => String(part).padStart(2, "0")
  return `${value.getFullYear()}-${pad(value.getMonth() + 1)}-${pad(value.getDate())} ${pad(value.getHours())}:${pad(value.getMinutes())}:${pad(value.getSeconds())}`
}

function report(exception) {
  error.value = t(exception?.response?.data?.error || "An error occurred. Please try again.")
}

async function load() {
  const token = ++generation
  loading.value = true
  error.value = ""
  form.value = null
  selected.value = []
  rows.value = []
  try {
    const data = await baseService.get(listing.value ? endpoint : `${endpoint}/${id.value}`, context, config)
    if (token !== generation) return
    if (listing.value) {
      rows.value = data.items
    } else {
      form.value = {
        ...data,
        start: calendarDate(data.start),
        end: calendarDate(data.end),
        sendMail: false,
        sendTest: false,
      }
    }
  } catch (exception) {
    if (token === generation) report(exception)
  } finally {
    if (token === generation) loading.value = false
  }
}

function requestSave() {
  if (saving.value || !form.value) return
  if (form.value.sendMail && !form.value.sendTest) {
    requireConfirmation({ title: t("Send mail"), accept: save })
    return
  }
  save()
}

async function save() {
  if (saving.value || !form.value) return
  const current = form.value
  const start = localDate(current.start)
  const end = localDate(current.end)
  if (!current.title.trim() || !current.content.trim() || !current.roles.length) {
    error.value = t("Required field")
    return
  }
  if (!start || !end || end <= start) {
    error.value = t("Invalid date range")
    return
  }
  const payload = {
    title: current.title,
    content: current.content,
    start,
    end,
    language: current.language,
    roles: current.roles,
    groupIds: current.groupIds,
    careerId: current.careerId,
    promotionId: current.promotionId,
    sendMail: current.sendMail,
    sendTest: current.sendTest,
  }
  saving.value = true
  error.value = ""
  success.value = ""
  warning.value = ""
  const wasEdit = !!id.value
  try {
    const result = await baseService.post(
      `${endpoint}/${id.value}`,
      payload,
      {},
      { ...config, params: context, timeout: 120000 },
    )
    success.value = t(wasEdit ? "Announcement has been updated" : "Announcement has been added")
    if (result.mailWarning) warning.value = t("Announcement saved, but notification sending did not complete.")
    await router.push(listRoute)
  } catch (exception) {
    report(exception)
    if (!exception?.response && (payload.sendMail || payload.sendTest)) {
      warning.value = t("Check the announcement list before retrying notification sending.")
    }
  } finally {
    saving.value = false
  }
}

function remove(items) {
  if (!items.length || saving.value) return
  requireConfirmation({
    message: t("Please confirm your choice"),
    accept: async () => {
      if (saving.value) return
      saving.value = true
      error.value = ""
      success.value = ""
      warning.value = ""
      try {
        await baseService.post(
          `${endpoint}/delete`,
          { ids: items.map((item) => item.id) },
          {},
          { ...config, params: context },
        )
        await load()
        if (!error.value) success.value = t("Announcement has been deleted")
      } catch (exception) {
        report(exception)
      } finally {
        saving.value = false
      }
    },
  })
}

watch(
  [() => props.mode, id],
  () => {
    if (!listing.value) {
      success.value = ""
      warning.value = ""
    }
    load()
  },
  { immediate: true },
)
</script>

<template>
  <div
    class="flex flex-col gap-4"
    data-testid="system-announcement-administration"
  >
    <SectionHeader
      :title="t(title)"
      :show-student-view-button="false"
    >
      <BaseButton
        v-if="listing"
        :label="t('Add an announcement')"
        icon="plus"
        type="success"
        :route="{ name: 'AdminSystemAnnouncementAdd' }"
      />
      <BaseButton
        v-else
        :label="t('Back')"
        icon="back"
        type="tertiary-alternative-text"
        :route="listRoute"
        :disabled="saving"
      />
    </SectionHeader>
    <Message
      v-if="error"
      severity="error"
      :closable="false"
      role="alert"
      >{{ error }}</Message
    >
    <Message
      v-if="success"
      severity="success"
      :closable="false"
      data-testid="announcement-success"
      >{{ success }}</Message
    >
    <Message
      v-if="warning"
      severity="warn"
      :closable="false"
      >{{ warning }}</Message
    >
    <template v-if="listing">
      <div class="flex flex-wrap items-center gap-3">
        <div class="w-full sm:max-w-md [&>.field]:mb-0">
          <BaseInputText
            id="announcement-search"
            v-model="search"
            name="q"
            :label="t('Search')"
          />
        </div>
        <BaseButton
          :label="t('Delete')"
          icon="delete"
          type="danger"
          :disabled="!selected.length || saving || loading"
          data-testid="announcement-delete-selected"
          @click="remove(selected)"
        />
      </div>
      <BaseTable
        v-model:selected-items="selected"
        :values="filtered"
        :total-items="filtered.length"
        :is-loading="loading"
        data-key="id"
        :text-for-empty="t('No data available')"
      >
        <Column selection-mode="multiple" />
        <Column
          field="active"
          :header="t('Active')"
          sortable
        >
          <template #body="{ data }">
            <BaseTag
              :label="t(data.active ? 'The announcement is available' : 'The announcement is not available')"
              :type="data.active ? 'success' : 'warning'"
            />
          </template>
        </Column>
        <Column
          field="title"
          :header="t('Title')"
          sortable
        />
        <Column
          field="start"
          :header="t('Start')"
          sortable
        />
        <Column
          field="end"
          :header="t('End')"
          sortable
        />
        <Column
          field="roles"
          :header="t('Roles')"
          sortable
        />
        <Column
          field="language"
          :header="t('Language')"
          sortable
        />
        <Column :header="t('Actions')">
          <template #body="{ data }">
            <div class="flex gap-1">
              <BaseButton
                :label="t('Edit')"
                icon="pencil"
                type="secondary-text"
                only-icon
                size="small"
                :route="{ name: 'AdminSystemAnnouncementEdit', params: { announcementId: data.id } }"
                :disabled="saving"
              />
              <BaseButton
                :label="t('Delete')"
                icon="delete"
                type="danger-text"
                only-icon
                size="small"
                data-testid="announcement-delete"
                :disabled="saving"
                @click="remove([data])"
              />
            </div>
          </template>
        </Column>
      </BaseTable>
    </template>
    <form
      v-else-if="form"
      class="flex flex-col gap-4 rounded-lg border border-gray-25 p-6"
      data-testid="announcement-form"
      @submit.prevent="requestSave"
    >
      <BaseInputText
        id="title"
        v-model="form.title"
        name="title"
        :label="t('Title')"
        required
        :disabled="saving"
      />
      <BaseSelect
        id="announcement-language"
        v-model="form.language"
        name="lang"
        :label="t('Language')"
        :options="form.languageOptions"
        :disabled="saving"
      />
      <BaseTinyEditor
        v-model="form.content"
        editor-id="content"
        :title="t('Content')"
        :full-page="false"
        show-required-marker
        :editor-config="{ height: 300 }"
      />
      <div class="grid gap-4 md:grid-cols-2">
        <BaseCalendar
          id="announcement-start"
          v-model="form.start"
          :label="t('Start')"
          show-time
          :disabled="saving"
        />
        <BaseCalendar
          id="announcement-end"
          v-model="form.end"
          :label="t('End')"
          show-time
          :disabled="saving"
        />
      </div>
      <div
        v-if="form.allowCareers"
        class="grid gap-4 md:grid-cols-2"
      >
        <BaseSelect
          id="announcement-career"
          v-model="form.careerId"
          name="career_id"
          :label="t('Career')"
          :options="careerOptions"
          :disabled="saving"
          @change="form.promotionId = 0"
        />
        <BaseSelect
          id="announcement-promotion"
          v-model="form.promotionId"
          name="promotion_id"
          :label="t('Promotion')"
          :options="promotionOptions"
          :disabled="saving || !form.careerId"
        />
      </div>
      <fieldset class="rounded-lg border border-gray-25 p-4">
        <legend class="px-2 font-semibold">{{ t("Roles") }} *</legend>
        <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
          <BaseCheckbox
            v-for="role in form.roleOptions"
            :id="`announcement-role-${role.value}`"
            :key="role.value"
            v-model="form.roles"
            name="roles[]"
            :label="role.label"
            :value="role.value"
            :disabled="saving"
          />
        </div>
      </fieldset>
      <BaseMultiSelect
        v-if="form.groupOptions.length"
        v-model="form.groupIds"
        input-id="announcement-groups"
        :label="t('Announcement for a group')"
        :options="form.groupOptions"
        option-label="label"
        option-value="value"
        filter
      />
      <BaseCheckbox
        id="announcement-send-mail"
        v-model="form.sendMail"
        name="send_mail"
        :label="t('Send mail')"
        :disabled="saving || form.sendTest"
      />
      <BaseCheckbox
        id="announcement-send-test"
        v-model="form.sendTest"
        name="send_email_test"
        :label="t('Send an email to myself for testing purposes.')"
        :disabled="saving"
        @update:model-value="
          (value) => {
            if (value) form.sendMail = false
          }
        "
      />
      <LayoutFormButtons>
        <BaseButton
          :label="t('Cancel')"
          icon="close"
          type="tertiary-alternative"
          :route="listRoute"
          :disabled="saving"
        />
        <BaseButton
          :label="t(id ? 'Edit News' : 'Add news')"
          icon="save"
          type="success"
          is-submit
          :is-loading="saving"
          :disabled="saving"
          data-testid="announcement-save"
        />
      </LayoutFormButtons>
    </form>
    <p
      v-else-if="loading"
      role="status"
    >
      {{ t("Loading") }}…
    </p>
    <BaseButton
      v-else-if="error"
      :label="t('Retry')"
      icon="refresh"
      type="secondary"
      @click="load"
    />
  </div>
</template>
