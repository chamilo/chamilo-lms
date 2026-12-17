<script setup>
import { computed, ref, watch } from "vue"
import { useRoute, useRouter } from "vue-router"
import { useI18n } from "vue-i18n"
import Column from "primevue/column"
import Message from "primevue/message"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseCheckbox from "../../components/basecomponents/BaseCheckbox.vue"
import BaseInputNumber from "../../components/basecomponents/BaseInputNumber.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseSelect from "../../components/basecomponents/BaseSelect.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import BaseTextArea from "../../components/basecomponents/BaseTextArea.vue"
import LayoutFormButtons from "../../components/layout/LayoutFormButtons.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import { useConfirmation } from "../../composables/useConfirmation"
import baseService from "../../services/baseService"

const props = defineProps({ mode: { type: String, required: true } })
const { t } = useI18n()
const { requireConfirmation } = useConfirmation()
const route = useRoute()
const router = useRouter()
const endpoint = "/admin/notification-event-data"
const context = { cid: 0, sid: 0, gid: 0 }
const config = { skipCourseContext: true }
const listRoute = { name: "AdminNotificationEvents" }
const listing = computed(() => props.mode === "list")
const id = computed(() => Number(route.params.id || 0))
const title = computed(() => (listing.value ? "Notifications" : id.value ? "Edit notification" : "Add notification"))
const rows = ref([])
const form = ref(null)
const justifications = ref([])
const search = ref("")
const loading = ref(false)
const loaded = ref(false)
const saving = ref(false)
const error = ref("")
const success = ref("")
let generation = 0
const eventLabels = { 1: "Account expiration", 2: "Justification expiration" }
const eventOptions = computed(() => Object.entries(eventLabels).map(([value, label]) => ({ value, label: t(label) })))
const justificationOptions = computed(() => {
  const options = [...justifications.value]
  const existing = form.value?.eventId
  if (id.value && existing !== null && existing !== undefined && !options.some((option) => option.value === existing)) {
    options.push({ value: existing, label: `${t("Not available")} (#${existing})` })
  }
  return options
})
const filtered = computed(() => {
  const term = search.value.trim().toLocaleLowerCase()
  return rows.value.filter((row) =>
    [row.title, eventLabel(row.eventType)].some((value) => value.toLocaleLowerCase().includes(term)),
  )
})

function eventLabel(type) {
  return eventLabels[type] ? t(eventLabels[type]) : String(type)
}

function report(exception) {
  error.value = t(exception?.response?.data?.error || "An error occurred. Please try again.")
}

async function load() {
  const token = ++generation
  loading.value = true
  loaded.value = false
  error.value = ""
  form.value = null
  rows.value = []
  justifications.value = []
  if (!listing.value) success.value = ""
  try {
    const data = await baseService.get(listing.value ? endpoint : `${endpoint}/${id.value}`, context, config)
    if (token !== generation) return
    if (listing.value) {
      rows.value = data.items
    } else {
      form.value = data.item
      justifications.value = data.justifications
    }
    loaded.value = true
  } catch (exception) {
    if (token === generation) report(exception)
  } finally {
    if (token === generation) loading.value = false
  }
}

function changeType() {
  if (!id.value && form.value) form.value.eventId = null
}

async function save() {
  if (saving.value || !form.value) return
  const current = form.value
  if (!current.title.trim() || !current.eventType || (!id.value && current.eventType === "2" && !current.eventId)) {
    error.value = t("Required field")
    return
  }
  const dayDiff = current.dayDiff ?? 0
  if (!Number.isInteger(dayDiff) || dayDiff < 0 || dayDiff > 2147483647) {
    error.value = t("Invalid data")
    return
  }
  const token = generation
  const editing = id.value > 0
  saving.value = true
  error.value = ""
  try {
    await baseService.post(
      `${endpoint}/${id.value}`,
      {
        title: current.title,
        content: current.content,
        link: current.link,
        persistent: current.persistent,
        dayDiff,
        eventType: current.eventType,
        eventId: current.eventId,
      },
      {},
      { ...config, params: context },
    )
    if (token === generation) {
      success.value = t(editing ? "Updated" : "Saved.")
      await router.push(listRoute)
    }
  } catch (exception) {
    if (token === generation) report(exception)
  } finally {
    saving.value = false
  }
}

function remove(row) {
  if (saving.value) return
  requireConfirmation({
    message: t("Please confirm your choice"),
    accept: async () => {
      if (saving.value) return
      const token = generation
      saving.value = true
      error.value = ""
      success.value = ""
      try {
        await baseService.post(`${endpoint}/${row.id}/delete`, {}, {}, { ...config, params: context })
        if (token === generation) {
          rows.value = rows.value.filter((item) => item.id !== row.id)
          success.value = t("Deleted")
        }
      } catch (exception) {
        if (token === generation) report(exception)
      } finally {
        saving.value = false
      }
    },
  })
}

watch(() => [props.mode, id.value], load, { immediate: true })
</script>

<template>
  <div
    class="flex flex-col gap-4"
    data-testid="notification-event-administration"
  >
    <SectionHeader
      :title="t(title)"
      :show-student-view-button="false"
    >
      <div
        v-if="listing && loaded"
        data-testid="notification-event-add"
      >
        <BaseButton
          :label="t('Add notification')"
          icon="plus"
          type="success"
          :route="{ name: 'AdminNotificationEventAdd' }"
        />
      </div>
      <BaseButton
        v-else-if="!listing"
        :label="t('Back')"
        icon="back"
        type="tertiary-alternative-text"
        only-icon
        size="small"
        :route="listRoute"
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
      >{{ success }}</Message
    >
    <template v-if="listing && loaded">
      <div class="max-w-md">
        <BaseInputText
          id="notification-event-filter"
          v-model="search"
          name="q"
          :label="t('Search')"
        />
      </div>
      <div data-testid="notification-event-list">
        <BaseTable
          :values="filtered"
          :total-items="filtered.length"
          :is-loading="loading"
          :text-for-empty="t('No results available')"
          data-key="id"
        >
          <Column
            field="title"
            :header="t('Title')"
            sortable
          />
          <Column
            field="eventType"
            :header="t('Event type')"
            sortable
          >
            <template #body="{ data }">{{ eventLabel(data.eventType) }}</template>
          </Column>
          <Column
            field="dayDiff"
            :header="t('Time difference (days)')"
            sortable
          />
          <Column
            field="persistent"
            :header="t('Persistent')"
          >
            <template #body="{ data }">{{ t(data.persistent ? "Yes" : "No") }}</template>
          </Column>
          <Column :header="t('Actions')">
            <template #body="{ data }">
              <div
                class="flex gap-1"
                :data-testid="`notification-event-actions-${data.id}`"
              >
                <div data-testid="notification-event-edit">
                  <BaseButton
                    :label="t('Edit')"
                    icon="pencil"
                    type="secondary-text"
                    only-icon
                    size="small"
                    :route="{ name: 'AdminNotificationEventEdit', params: { id: data.id } }"
                  />
                </div>
                <BaseButton
                  :label="t('Delete')"
                  icon="delete"
                  type="danger-text"
                  only-icon
                  size="small"
                  :disabled="saving"
                  data-testid="notification-event-delete"
                  @click="remove(data)"
                />
              </div>
            </template>
          </Column>
        </BaseTable>
      </div>
    </template>
    <form
      v-else-if="!listing && form"
      class="flex max-w-2xl flex-col gap-4 rounded-lg border border-gray-20 p-6"
      data-testid="notification-event-form"
      @submit.prevent="save"
    >
      <BaseSelect
        id="notification-event-type"
        v-model="form.eventType"
        name="eventType"
        :label="t('Event type')"
        :options="eventOptions"
        :placeholder="t('Please select an option')"
        :disabled="!!id || saving"
        required
        @change="changeType"
      />
      <template v-if="form.eventType">
        <BaseSelect
          v-if="form.eventType === '2'"
          id="notification-event-justification"
          v-model="form.eventId"
          name="eventId"
          :label="t('Justification type')"
          :options="justificationOptions"
          :placeholder="t('Please select an option')"
          :disabled="!!id || saving"
          required
        />
        <BaseInputText
          id="notification-event-title"
          v-model="form.title"
          name="title"
          :label="t('Title')"
          maxlength="255"
          :disabled="saving"
          required
        />
        <BaseTextArea
          id="notification-event-content"
          v-model="form.content"
          name="content"
          label="Content"
          rows="5"
          :disabled="saving"
        />
        <BaseInputText
          id="notification-event-link"
          v-model="form.link"
          name="link"
          :label="t('Link')"
          :disabled="saving"
        />
        <BaseCheckbox
          id="notification-event-persistent"
          v-model="form.persistent"
          name="persistent"
          :label="t('Persistent')"
          :disabled="saving"
        />
        <BaseInputNumber
          id="notification-event-days"
          v-model="form.dayDiff"
          name="dayDiff"
          :label="t('Time difference (days)')"
          :min="0"
          :max="2147483647"
          :disabled="saving"
        />
      </template>
      <LayoutFormButtons>
        <BaseButton
          :label="t('Cancel')"
          icon="close"
          type="tertiary-alternative"
          :disabled="saving"
          :route="listRoute"
        />
        <BaseButton
          :label="t('Save')"
          icon="save"
          type="success"
          is-submit
          :disabled="saving || !form.eventType || (!id && form.eventType === '2' && !form.eventId)"
          :is-loading="saving"
        />
      </LayoutFormButtons>
    </form>
    <p
      v-else-if="loading"
      role="status"
    >
      {{ t("Loading...") }}
    </p>
    <BaseButton
      v-if="error && !loading && !loaded"
      :label="t('Refresh')"
      icon="refresh"
      type="primary-text"
      @click="load"
    />
  </div>
</template>
