<script setup>
import { computed, ref, watch } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute, useRouter } from "vue-router"
import Message from "primevue/message"
import ExtraFieldInput from "../../components/admin/ExtraFieldInput.vue"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseSelect from "../../components/basecomponents/BaseSelect.vue"
import BaseTinyEditor from "../../components/basecomponents/BaseTinyEditor.vue"
import LayoutFormButtons from "../../components/layout/LayoutFormButtons.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import { useConfirmation } from "../../composables/useConfirmation"
import baseService from "../../services/baseService"

const props = defineProps({ kind: { type: String, required: true } })
const { t } = useI18n()
const { requireConfirmation } = useConfirmation()
const route = useRoute()
const router = useRouter()
const promotion = computed(() => props.kind === "promotions")
const id = computed(() => Number(route.params.id || 0))
const endpoint = computed(() => `/admin/career-management-data/${props.kind}/form/${id.value}`)
const back = computed(() => ({ name: promotion.value ? "AdminPromotionList" : "AdminCareerList" }))
const state = ref(null)
const fields = ref(null)
const loading = ref(false)
const saving = ref(false)
const uncertain = ref(false)
const error = ref("")
const extraValues = ref({})
const fieldErrors = ref({})
const context = { cid: 0, sid: 0, gid: 0 }
const config = { skipCourseContext: true }
const statuses = computed(() => [
  { value: 1, label: t(promotion.value ? "Active" : "Unarchived") },
  { value: 0, label: t(promotion.value ? "Inactive" : "Archived") },
])
const extraPatch = computed(() => {
  const patch = Object.create(null)
  for (const field of state.value?.extraFields?.fields || []) {
    if (field.valueType === 9) continue
    const value = extraValues.value[field.variable]
    if (JSON.stringify(value) !== JSON.stringify(initialExtra(field))) {
      patch[field.variable] = [6, 7].includes(field.valueType) ? localDate(value, field.valueType === 7) : value
    }
  }
  return patch
})
const dirty = computed(
  () =>
    !!state.value &&
    (JSON.stringify(fields.value) !== JSON.stringify(state.value.fields) || Object.keys(extraPatch.value).length > 0),
)

function initialExtra(field) {
  const value = field.initialValue
  if (Array.isArray(value)) return [...value]
  if ([6, 7].includes(field.valueType) && typeof value === "string" && value) {
    // The shared date input interprets a date-only ISO string as UTC; use local wall-clock values.
    return field.valueType === 6 && /^\d{4}-\d{2}-\d{2}$/.test(value) ? `${value}T00:00:00` : value.replace(" ", "T")
  }
  return value ?? ""
}
function localDate(value, includeTime) {
  if (!value) return ""
  const date = new Date(value)
  if (Number.isNaN(date.getTime())) return String(value)
  const pad = (number) => String(number).padStart(2, "0")
  const day = `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`
  return includeTime ? `${day} ${pad(date.getHours())}:${pad(date.getMinutes())}` : day
}
function clearExtra(variable) {
  extraValues.value[variable] = ""
  delete fieldErrors.value[variable]
}
let sequence = 0

async function load() {
  const current = ++sequence
  state.value = null
  fields.value = null
  extraValues.value = {}
  fieldErrors.value = {}
  error.value = ""
  uncertain.value = false
  loading.value = true
  try {
    const response = await baseService.get(endpoint.value, context, config)
    if (current !== sequence) return
    state.value = response
    fields.value = { ...response.fields }
    extraValues.value = Object.fromEntries(
      response.extraFields.fields.map((field) => [field.variable, initialExtra(field)]),
    )
  } catch (exception) {
    if (current === sequence)
      error.value = t(exception?.response?.data?.error || "An error occurred. Please try again.")
  } finally {
    if (current === sequence) loading.value = false
  }
}
function navigate(destination) {
  if (saving.value) return
  if (dirty.value) requireConfirmation({ message: t("Discard unsaved selections?"), accept: destination })
  else destination()
}
function goBack() {
  navigate(() => router.push(back.value))
}
function openOperations() {
  navigate(() =>
    router.push({
      name: promotion.value ? "AdminPromotionOperations" : "AdminCareerOperations",
      params: { id: id.value },
    }),
  )
}
function legacyEdit() {
  const url = `/main/admin/${props.kind}.php?action=edit&id=${id.value}`
  navigate(() => {
    window.location.href = url
  })
}
async function save() {
  if (!fields.value || saving.value || uncertain.value) return
  if (!fields.value.title.trim() || (promotion.value && !fields.value.careerId)) {
    error.value = t("Required field")
    return
  }
  const current = sequence
  const destination = back.value
  saving.value = true
  error.value = ""
  fieldErrors.value = {}
  try {
    await baseService.post(
      endpoint.value,
      {
        ...fields.value,
        revision: state.value.revision,
        extraFields: extraPatch.value,
        extraRevision: state.value.extraFields.revision,
      },
      {},
      { ...config, params: context },
    )
    if (current === sequence) await router.push(destination)
  } catch (exception) {
    if (current !== sequence) return
    fieldErrors.value = exception?.response?.data?.fieldErrors || {}
    uncertain.value = !exception?.response || exception.response.status === 409 || exception.response.status >= 500
    error.value = t(exception?.response?.data?.error || "An error occurred. Please try again.")
  } finally {
    saving.value = false
  }
}
watch(endpoint, load, { immediate: true })
</script>

<template>
  <div class="flex flex-col gap-4">
    <SectionHeader
      :title="`${t(id ? 'Edit' : 'Add')} — ${t(promotion ? 'Promotion' : 'Career')}`"
      :show-student-view-button="false"
    >
      <BaseButton
        :label="t('Back')"
        icon="back"
        type="tertiary-alternative-text"
        only-icon
        size="small"
        :disabled="saving"
        @click="goBack"
      />
      <BaseButton
        v-if="id && fields"
        :label="t(promotion ? 'Subscribe sessions to promotions' : 'Settings')"
        :icon="promotion ? 'sessions' : 'settings'"
        type="secondary-text"
        only-icon
        size="small"
        :disabled="saving"
        @click="openOperations"
      />
      <BaseButton
        v-if="id && fields && !promotion && state.extraFields.unsupported.length"
        :label="t('Legacy editor')"
        icon="link-external"
        type="secondary-text"
        only-icon
        size="small"
        :disabled="saving"
        @click="legacyEdit"
      />
    </SectionHeader>
    <Message
      v-if="error"
      severity="error"
      :closable="false"
      >{{ error }}</Message
    >
    <p
      v-if="loading"
      role="status"
    >
      {{ t("Loading...") }}
    </p>
    <BaseButton
      v-if="uncertain"
      :label="t('Refresh')"
      icon="refresh"
      type="primary-text"
      @click="load"
    />
    <form
      v-if="fields"
      class="flex w-full max-w-4xl flex-col gap-4"
      @submit.prevent="save"
    >
      <Message
        v-if="promotion && !state.careers.length"
        severity="info"
        :closable="false"
      >
        {{
          t("You will have to create a career before you can add promotions (promotions are sub-elements of a career)")
        }}
        <BaseAppLink :to="{ name: 'AdminCareerAdd' }">{{ t("Add") }}</BaseAppLink>
      </Message>
      <div class="grid gap-4 sm:grid-cols-2">
        <BaseInputText
          id="career-title"
          v-model="fields.title"
          name="title"
          :label="t('Title')"
          required
          maxlength="1000"
          :disabled="saving || uncertain"
        />
        <BaseSelect
          id="career-status"
          v-model="fields.status"
          name="status"
          :label="t('Status')"
          :options="statuses"
          :disabled="!!id || saving || uncertain"
        />
        <BaseSelect
          v-if="promotion"
          id="career-parent"
          v-model="fields.careerId"
          name="career_id"
          :label="t('Career')"
          :options="state.careers"
          filter
          required
          :disabled="!!id || saving || uncertain"
        />
        <div
          v-if="id && fields.createdAt"
          class="text-body-2"
        >
          <span class="font-semibold">{{ t("Created at") }}</span>
          <p>{{ fields.createdAt }} UTC</p>
        </div>
      </div>
      <BaseTinyEditor
        editor-id="career-description"
        :enable-image-map="false"
        v-model="fields.description"
        :title="t('Description')"
        compact-toolbar
        :full-page="false"
      />
      <section
        v-if="!promotion && state.extraFields.fields.length"
        class="flex flex-col gap-4"
      >
        <h2>{{ t("Extra fields") }}</h2>
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
          <div
            v-for="field in state.extraFields.fields"
            :key="field.id"
            :class="{ 'sm:col-span-2': [2, 9].includes(field.valueType) }"
            class="min-w-0"
          >
            <div class="flex items-start gap-2">
              <div class="min-w-0 flex-1">
                <ExtraFieldInput
                  v-model="extraValues[field.variable]"
                  :field="field"
                  :clearable-date="false"
                  :disabled="saving || uncertain"
                  :is-invalid="!!fieldErrors[field.variable]"
                  :error-text="fieldErrors[field.variable] ? t(fieldErrors[field.variable]) : ''"
                />
              </div>
              <BaseButton
                v-if="[6, 7].includes(field.valueType)"
                :label="`${t('Clear')}: ${field.displayText}`"
                icon="close"
                type="tertiary-alternative-text"
                only-icon
                size="small"
                :disabled="saving || uncertain || !extraValues[field.variable]"
                @click="clearExtra(field.variable)"
              />
            </div>
          </div>
        </div>
      </section>
      <Message
        v-if="!promotion && state.extraFields.unsupported.length"
        severity="info"
        :closable="false"
      >
        {{ t("Use the legacy form for this configuration.") }}
        {{ state.extraFields.unsupported.map((field) => field.label).join(", ") }}
      </Message>
      <LayoutFormButtons>
        <BaseButton
          :label="t('Cancel')"
          icon="close"
          type="tertiary-alternative"
          :disabled="saving"
          @click="goBack"
        />
        <BaseButton
          :label="t('Save')"
          icon="save"
          type="success"
          is-submit
          :disabled="saving || uncertain || (promotion && !state.careers.length)"
          :is-loading="saving"
        />
      </LayoutFormButtons>
    </form>
  </div>
</template>
