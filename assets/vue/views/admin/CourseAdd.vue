<template>
  <div class="flex flex-col gap-6">
    <SectionHeader
      :title="t('Create a course')"
      :show-student-view-button="false"
    >
      <BaseButton
        v-if="!saving"
        :label="t('Back')"
        icon="back"
        only-icon
        size="small"
        type="tertiary-alternative-text"
        :route="{ name: 'AdminCourseList' }"
      />
    </SectionHeader>
    <p
      v-if="loading"
      role="status"
    >
      {{ t("Loading...") }}
    </p>
    <Message
      v-if="loadFailed"
      severity="error"
      :closable="false"
      >{{ t("Error") }}</Message
    >
    <form
      v-if="data"
      class="flex w-full flex-col gap-6"
      @submit.prevent="submit"
    >
      <Fieldset :legend="t('Course information')">
        <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
          <BaseInputText
            id="title"
            v-model="form.title"
            name="title"
            :label="t('Title')"
            required
            show-required-marker
            maxlength="255"
          />
          <BaseInputText
            v-if="!data.hideCode"
            id="visual_code"
            v-model="form.visual_code"
            name="visual_code"
            :label="t('Code')"
            :help-text="t('Only letters (a-z) and numbers (0-9)')"
            :maxlength="data.codeMaxLength"
            pattern="[a-zA-Z0-9]+"
          />
          <BaseMultiSelect
            v-model="form.course_categories"
            input-id="course_categories"
            :label="t('Categories')"
            :options="data.categories"
            option-label="label"
            option-value="value"
            filter
            :required="data.categoryRequired"
            :show-required-marker="data.categoryRequired"
          />
          <BaseAutocomplete
            id="course_teachers"
            v-model="form.course_teachers"
            :label="t('Teachers')"
            :search="searchTeachers"
            option-label="label"
            is-multiple
          />
          <BaseInputText
            id="department_name"
            v-model="form.department_name"
            name="department_name"
            :label="t('Department')"
            maxlength="30"
          />
          <BaseInputText
            id="department_url"
            v-model="form.department_url"
            name="department_url"
            :label="t('Department URL')"
            maxlength="255"
          />
          <BaseSelect
            v-if="data.languages.length > 1"
            id="course_language"
            v-model="form.course_language"
            name="course_language"
            :label="t('Language')"
            :options="data.languages"
            required
            show-required-marker
          />
          <p v-else>{{ t("Language") }}: {{ data.languages[0]?.label }}</p>
          <BaseSelect
            v-if="data.rooms.length"
            id="room_id"
            v-model="form.room_id"
            name="room_id"
            :label="t('Default room')"
            :options="data.rooms"
            filter
            allow-clear
          />
        </div>
      </Fieldset>
      <Fieldset :legend="t('Course template')">
        <div class="flex flex-col gap-4">
          <Message
            v-if="data.templateRequiredByPlatform"
            severity="info"
            :closable="false"
          >
            {{ t("This course will be created using the platform default course template.") }}
            <strong v-if="data.globalTemplateLabel">{{ data.globalTemplateLabel }}</strong>
          </Message>
          <BaseAutocomplete
            v-else-if="data.canSelectTemplate"
            id="course_template"
            v-model="form.course_template"
            :label="t('Pick a course as template for this new course')"
            :search="searchTemplates"
            option-label="label"
          />
          <BaseCheckbox
            id="exemplary_content"
            v-model="form.exemplary_content"
            name="exemplary_content"
            :label="t('Fill with demo content')"
          />
        </div>
      </Fieldset>
      <Fieldset :legend="t('Course access')">
        <div class="flex flex-col gap-4">
          <BaseRadioButtons
            v-model="form.visibility"
            name="visibility"
            :title="t('Course access')"
            :options="data.visibilityOptions"
          />
          <BaseRadioButtons
            v-model="form.subscribe"
            name="subscribe"
            :title="t('Subscription')"
            :options="[
              { value: 1, label: t('Allowed') },
              { value: 0, label: t('This function is only available to trainers') },
            ]"
          />
          <BaseRadioButtons
            v-model="form.unsubscribe"
            name="unsubscribe"
            :title="t('Unsubscribe')"
            :options="[
              { value: 1, label: t('Users are allowed to unsubscribe from this course') },
              { value: 0, label: t('Users are not allowed to unsubscribe from this course') },
            ]"
          />
        </div>
      </Fieldset>
      <Fieldset :legend="t('Settings')">
        <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
          <BaseInputText
            id="disk_quota"
            v-model="form.disk_quota"
            name="disk_quota"
            :label="`${t('Disk Space')} (MB)`"
            type="number"
            min="0"
            max="2147483647"
            step="1"
            required
          />
          <BaseInputText
            id="video_url"
            v-model="form.video_url"
            name="video_url"
            :label="t('Video URL')"
            maxlength="255"
          />
          <BaseCheckbox
            id="sticky"
            v-model="form.sticky"
            name="sticky"
            :label="t('Special course')"
          />
          <BaseSelect
            v-if="data.gradeModelEnabled"
            id="gradebook_model_id"
            v-model="form.gradebook_model_id"
            name="gradebook_model_id"
            :label="t('Grading model')"
            :options="data.gradeModels"
          />
          <BaseInputText
            v-if="data.showDuration"
            id="duration"
            v-model="form.duration"
            name="duration"
            :label="t('Duration (minutes)')"
            type="number"
            min="0"
            max="35791394"
            step="1"
          />
        </div>
      </Fieldset>
      <Fieldset
        v-if="data.extraFields.length"
        :legend="t('Extra fields')"
      >
        <div class="grid grid-cols-1 items-start gap-4 md:grid-cols-2">
          <div
            v-for="field in data.extraFields"
            :key="field.variable"
            class="min-w-0"
            :class="{ 'md:col-span-2': [2, 3, 8, 9, 10, 13, 16, 18, 24, 25, 26, 27].includes(field.valueType) }"
          >
            <div v-if="field.readOnly && 9 !== field.valueType">
              <label class="block font-semibold">{{ field.displayText }}</label>
              <p>{{ frozenLabel(field) || "—" }}</p>
            </div>
            <BaseMultiSelect
              v-else-if="5 === field.valueType || (13 === field.valueType && field.options.length)"
              v-model="extraValues[field.variable]"
              :input-id="`extra_${field.variable}`"
              :label="field.displayText"
              :options="field.options"
              option-label="label"
              option-value="value"
              :filter="field.options.length > 0"
              :show-toggle-all="field.options.length > 0"
              :show-required-marker="field.required"
              :is-invalid="Boolean(fieldErrors[field.variable])"
              :error-text="fieldErrors[field.variable] || ''"
            />
            <ExtraFieldInput
              v-else
              v-model="extraValues[field.variable]"
              :field="displayField(field)"
              :disabled="field.readOnly"
              :is-invalid="Boolean(fieldErrors[field.variable])"
              :error-text="fieldErrors[field.variable] || ''"
            />
            <small
              v-if="fieldErrors[field.variable] && (field.readOnly || [8, 24, 25, 26, 27].includes(field.valueType))"
              class="p-error"
              >{{ fieldErrors[field.variable] }}</small
            >
          </div>
        </div>
      </Fieldset>
      <Message
        v-if="uncertain"
        severity="warn"
        :closable="false"
      >
        {{ t("Course creation may have completed. Check the course list before retrying.") }}
      </Message>
      <LayoutFormButtons class="flex-wrap">
        <BaseButton
          :label="t('Cancel')"
          icon="close"
          type="tertiary-alternative"
          :disabled="saving"
          @click="router.push({ name: 'AdminCourseList' })"
        />
        <BaseButton
          :label="t('Create a course')"
          icon="plus"
          type="success"
          :is-loading="saving"
          :disabled="saving || uncertain || !form.course_language"
          is-submit
        />
      </LayoutFormButtons>
    </form>
  </div>
</template>

<script setup>
import { onMounted, reactive, ref } from "vue"
import { useI18n } from "vue-i18n"
import { useRouter } from "vue-router"
import Fieldset from "primevue/fieldset"
import Message from "primevue/message"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import LayoutFormButtons from "../../components/layout/LayoutFormButtons.vue"
import BaseAutocomplete from "../../components/basecomponents/BaseAutocomplete.vue"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseCheckbox from "../../components/basecomponents/BaseCheckbox.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseMultiSelect from "../../components/basecomponents/BaseMultiSelect.vue"
import BaseRadioButtons from "../../components/basecomponents/BaseRadioButtons.vue"
import BaseSelect from "../../components/basecomponents/BaseSelect.vue"
import ExtraFieldInput from "../../components/admin/ExtraFieldInput.vue"
import baseService from "../../services/baseService"
import { useNotification } from "../../composables/notification"

const { t } = useI18n()
const router = useRouter()
const { showSuccessNotification, showErrorNotification } = useNotification()
const data = ref(null)
const loading = ref(true)
const loadFailed = ref(false)
const saving = ref(false)
const uncertain = ref(false)
const form = reactive({
  title: "",
  visual_code: "",
  course_categories: [],
  course_teachers: [],
  department_name: "",
  department_url: "",
  course_language: "",
  room_id: null,
  course_template: "",
  exemplary_content: false,
  visibility: 2,
  subscribe: 1,
  unsubscribe: 0,
  disk_quota: "0",
  video_url: "",
  sticky: false,
  gradebook_model_id: -1,
  duration: "",
})
const extraValues = reactive({})
const fieldErrors = reactive({})
const requestConfig = { skipCourseContext: true }

onMounted(async () => {
  try {
    const response = await baseService.get("/admin/course-add-data", { cid: 0, sid: 0, gid: 0 }, requestConfig)
    data.value = response
    form.course_teachers = [response.defaultTeacher]
    form.course_language = response.defaultLanguage || ""
    form.visibility = response.defaultVisibility
    form.disk_quota = String(response.defaultQuota)
    form.gradebook_model_id = response.defaultGradeModel
    for (const field of response.extraFields) {
      let value = field.initialValue
      // Date picker values must represent local dates, not midnight UTC.
      if (6 === field.valueType && /^\d{4}-\d{2}-\d{2}$/.test(value)) {
        value = `${value}T00:00:00`
      } else if (7 === field.valueType && typeof value === "string") {
        value = value.replace(" ", "T")
      }
      extraValues[field.variable] = value
    }
  } catch (error) {
    loadFailed.value = true
    showErrorNotification(error)
  } finally {
    loading.value = false
  }
})

function frozenLabel(field) {
  const values = Array.isArray(field.initialValue) ? field.initialValue : [field.initialValue]
  return values
    .map((value) => field.options.find((option) => String(option.value ?? option.id) === String(value))?.label ?? value)
    .join(", ")
}

function displayField(field) {
  return field.required ? { ...field, displayText: `${field.displayText} *` } : field
}

function searchTeachers(query) {
  return baseService.get(
    "/admin/course-add-search-data",
    { type: "teachers", q: query, cid: 0, sid: 0, gid: 0 },
    requestConfig,
  )
}

function searchTemplates(query) {
  return baseService.get(
    "/admin/course-add-search-data",
    { type: "templates", q: query, cid: 0, sid: 0, gid: 0 },
    requestConfig,
  )
}

function localDate(value, includeTime) {
  const date = new Date(value)
  if (Number.isNaN(date.getTime())) return String(value)
  const pad = (n) => String(n).padStart(2, "0")
  const day = `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`
  return includeTime ? `${day} ${pad(date.getHours())}:${pad(date.getMinutes())}` : day
}

function appendExtraFields(payload) {
  for (const field of data.value.extraFields) {
    if (field.readOnly || 9 === field.valueType) continue
    const key = `extra_${field.variable}`
    const value = extraValues[field.variable]
    if ([24, 25].includes(field.valueType)) {
      const [address, coordinates] = Array.isArray(value) ? value : [value || "", ""]
      if (address) payload.set(key, address)
      if (coordinates) payload.set(`${key}_coordinates`, coordinates)
    } else if ([8, 26, 27].includes(field.valueType)) {
      const [first, second, third] = Array.isArray(value) ? value : ["", "", ""]
      if (first || second || third) {
        payload.set(`${key}[${key}]`, first || "")
        payload.set(`${key}[${key}_second]`, second || "")
        if (27 === field.valueType) payload.set(`${key}[${key}_third]`, third || "")
      }
    } else if ([16, 18].includes(field.valueType)) {
      if (value instanceof File) payload.set(key, value, value.name)
    } else if ([6, 7].includes(field.valueType)) {
      if (value) payload.set(key, localDate(value, 7 === field.valueType))
    } else if (Array.isArray(value)) {
      value.forEach((entry) => payload.append(`${key}[]`, String(entry)))
    } else if (null !== value && undefined !== value && "" !== value) {
      payload.set(key, String(value))
    }
  }
}

function buildFormData() {
  const payload = new FormData()
  for (const key of [
    "title",
    "department_name",
    "department_url",
    "course_language",
    "visibility",
    "subscribe",
    "unsubscribe",
    "disk_quota",
    "video_url",
  ]) {
    payload.set(key, String(form[key] ?? ""))
  }
  if (!data.value.hideCode) payload.set("visual_code", form.visual_code)
  form.course_categories.forEach((id) => payload.append("course_categories[]", String(id)))
  form.course_teachers.forEach((teacher) => payload.append("course_teachers[]", String(teacher.id)))
  if (form.room_id) payload.set("room_id", String(form.room_id))
  if (data.value.canSelectTemplate && form.course_template?.id)
    payload.set("course_template", String(form.course_template.id))
  payload.set("exemplary_content", form.exemplary_content ? "1" : "0")
  payload.set("sticky", form.sticky ? "1" : "0")
  if (data.value.gradeModelEnabled) payload.set("gradebook_model_id", String(form.gradebook_model_id))
  if (data.value.showDuration && "" !== form.duration) payload.set("duration", String(form.duration))
  appendExtraFields(payload)
  return payload
}

async function submit() {
  if (saving.value || uncertain.value) return
  saving.value = true
  Object.keys(fieldErrors).forEach((key) => delete fieldErrors[key])
  try {
    await baseService.post(
      "/admin/course-add-action",
      buildFormData(),
      {},
      { ...requestConfig, params: { cid: 0, sid: 0, gid: 0 } },
    )
    showSuccessNotification(t("Course created successfully"))
    await router.push({ name: "AdminCourseList" })
  } catch (error) {
    const response = error?.response
    if (response?.data?.fieldErrors) Object.assign(fieldErrors, response.data.fieldErrors)
    // A network failure or server exception is not proof that nothing was written.
    uncertain.value = !response || response.status >= 500 || Boolean(response?.data?.creationUncertain)
    showErrorNotification(error)
  } finally {
    saving.value = false
  }
}
</script>
