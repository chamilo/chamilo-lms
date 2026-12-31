<template>
  <form @submit.prevent="onSubmit">
    <BaseInputText
      id="assignment-title"
      v-model="v$.title.$model"
      :error-text="v$.title.$errors[0]?.$message"
      :form-submitted="v$.title.$error"
      :is-invalid="v$.title.$error"
      :label="t('Assignment name')"
      name="title"
    />

    <BaseTinyEditor
      v-model="assignment.description"
      :label="t('Description')"
      editor-id=""
    />

    <BaseAdvancedSettingsButton v-model="showAdvancedSettings">
      <ResourceLanguageSelector
        id="assignment-language"
        v-model="assignment.language"
      />
      <BaseInputNumber
        id="qualification"
        v-model="assignment.qualification"
        :label="t('Maximum score')"
        :min="0"
        :step="0.01"
      />

      <template v-if="canConfigureGroupAssignment">
        <BaseCheckbox
          id="assignment-by-groups"
          v-model="chkAssignmentByGroups"
          :label="t('This is an assignment by groups')"
          name="assignment_by_groups"
        />

        <BaseSelect
          v-if="chkAssignmentByGroups && groupCategories.length > 1"
          id="assignment-group-category"
          v-model="assignment.groupCategoryWorkId"
          :message-text="v$.groupCategoryWorkId.$errors[0]?.$message"
          :is-invalid="v$.groupCategoryWorkId.$error"
          :label="t('Group category')"
          :options="groupCategories"
          name="group_category_work_id"
          option-label="name"
          option-value="id"
        />
      </template>

      <BaseCheckbox
        id="make_calification_id"
        v-model="chkAddToGradebook"
        :label="t('Add to gradebook')"
        name="make_calification"
      />

      <div v-if="chkAddToGradebook">
        <BaseSelect
          v-if="gradebookCategories.length > 1"
          v-model="assignment.gradebookId"
          :message-text="v$.gradebookId.$errors[0]?.$message"
          :is-invalid="v$.gradebookId.$error"
          :label="t('Select assessment')"
          :options="gradebookCategories"
          id="gradebook-gradebook-id"
          name="gradebook_category_id"
          option-label="name"
          option-value="id"
        />

        <BaseInputNumber
          id="weight"
          v-model="assignment.weight"
          :error-text="v$.weight.$errors[0]?.$message"
          :is-invalid="v$.weight.$error"
          :label="t('Weight inside assessment')"
          :min="0"
          :step="0.01"
        />
      </div>

      <BaseCheckbox
        id="expiry_date"
        v-model="chkExpiresOn"
        :label="t('Enable handing over deadline (visible to learners)')"
        name="enableExpiryDate"
      />

      <BaseCalendar
        v-if="chkExpiresOn"
        id="expires_on"
        v-model="assignment.expiresOn"
        :error-text="v$.expiresOn.$errors[0]?.$message"
        :is-invalid="v$.expiresOn.$error"
        :label="t('Posted sending deadline')"
        show-time
      />

      <BaseCheckbox
        id="end_date"
        v-model="chkEndsOn"
        :label="t('Enable final acceptance date (invisible to learners)')"
        name="enableEndDate"
      />

      <BaseCalendar
        v-if="chkEndsOn"
        id="ends_on"
        v-model="assignment.endsOn"
        :error-text="v$.endsOn.$errors[0]?.$message"
        :is-invalid="v$.endsOn.$error"
        :label="t('Ends at (completely closed)')"
        show-time
      />

      <BaseCheckbox
        id="add-to-calendar"
        v-model="assignment.addToCalendar"
        :label="t('Add to calendar')"
        name="add_to_calendar"
      />

      <BaseSelect
        v-model="assignment.allowTextAssignment"
        :options="documentTypes"
        option-label="label"
        option-value="value"
        id="allow-text-assignment"
        name="allow_text_assignment"
        label=""
      />

      <BaseCheckbox
        v-if="assignment.allowTextAssignment !== 1"
        id="allow-multiple-files"
        v-model="assignment.allowMultipleFiles"
        :label="t('Allow multiple files per submission')"
        name="allow_multiple_files"
      />
      <BaseInputNumber
        id="max-submissions"
        v-model="assignment.maxSubmissions"
        :label="t('Maximum number of submissions')"
        :help-text="t('0 means unlimited. The platform single-submission setting takes precedence.')"
        :min="0"
        :max="1000"
      />

      <BaseMultiSelect
        v-if="skillOptions.length"
        v-model="assignment.skillIds"
        :label="t('Skills')"
        :options="skillOptions"
        input-id="assignment-skills"
        name="skills"
        option-label="label"
        option-value="value"
      />

      <div
        v-if="extraFields.length"
        class="mb-4 grid grid-cols-1 items-start gap-4 md:grid-cols-2"
      >
        <ExtraFieldInput
          v-for="field in extraFields"
          :key="field.id"
          v-model="extraValues[field.variable]"
          :disabled="field.readOnly"
          :field="field"
        />
      </div>

      <BaseCheckbox
        id="require_extension"
        v-model="chkRequireExtension"
        :label="t('Require specific file format')"
        name="require_extension"
      />

      <div v-if="chkRequireExtension">
        <BaseMultiSelect
          v-model="assignment.allowedExtensions"
          :options="predefinedExtensions"
          :label="t('Select allowed file formats')"
          input-id="allowed-file-extensions"
        />

        <BaseInputText
          v-if="assignment.allowedExtensions.includes('other')"
          id="custom-extensions"
          v-model="assignment.customExtensions"
          :label="t('Custom extensions (separated by space)')"
        />
      </div>
    </BaseAdvancedSettingsButton>

    <div class="mt-4 flex justify-end">
      <BaseButton
        :disabled="isFormLoading"
        :label="t('Save')"
        icon="save"
        is-submit
        type="success"
      />
    </div>
  </form>
</template>

<script setup>
import BaseCalendar from "../basecomponents/BaseCalendar.vue"
import BaseInputText from "../basecomponents/BaseInputText.vue"
import BaseAdvancedSettingsButton from "../basecomponents/BaseAdvancedSettingsButton.vue"
import BaseButton from "../basecomponents/BaseButton.vue"
import BaseCheckbox from "../basecomponents/BaseCheckbox.vue"
import BaseSelect from "../basecomponents/BaseSelect.vue"
import BaseMultiSelect from "../basecomponents/BaseMultiSelect.vue"
import BaseInputNumber from "../basecomponents/BaseInputNumber.vue"
import BaseTinyEditor from "../basecomponents/BaseTinyEditor.vue"
import ExtraFieldInput from "../admin/ExtraFieldInput.vue"
import ResourceLanguageSelector from "../resources/ResourceLanguageSelector.vue"
import useVuelidate from "@vuelidate/core"
import { computed, onMounted, reactive, ref, watchEffect } from "vue"
import { helpers, required } from "@vuelidate/validators"
import { useI18n } from "vue-i18n"
import { useRoute } from "vue-router"
import { RESOURCE_LINK_PUBLISHED } from "../../constants/entity/resourcelink"
import { getCourseContext } from "../../utils/courseContext"
import { getInitialExtraValues, serializeExtraValues } from "../../utils/extraFieldValues"
import { useNotification } from "../../composables/notification"
import gradebookService from "../../services/gradebookService"
import assignmentService from "../../services/assignmentService"
import courseGroupService from "../../services/courseGroupService"

const props = defineProps({
  defaultAssignment: {
    type: Object,
    default: null,
  },
  isFormLoading: {
    type: Boolean,
    default: false,
  },
})

const emit = defineEmits(["submit"])

const { t } = useI18n()
const { showErrorNotification } = useNotification()
const route = useRoute()
const { cid, sid, gid } = getCourseContext()

const showAdvancedSettings = ref(false)
const chkAddToGradebook = ref(false)
const chkExpiresOn = ref(false)
const chkEndsOn = ref(false)
const chkAssignmentByGroups = ref(false)
const ALL_GROUPS_CATEGORY_ID = -1

const gradebookCategories = ref([])
const groupCategories = ref([])
const canConfigureGroupAssignment = computed(() => Number(gid || 0) === 0 && groupCategories.value.length > 0)
const documentTypes = ref([
  { label: t("Allow files or online text"), value: 0 },
  { label: t("Allow only text"), value: 1 },
  { label: t("Allow only files"), value: 2 },
])

const chkRequireExtension = ref(false)
const predefinedExtensions = ref([
  { name: "PDF", id: "pdf" },
  { name: "DOCX", id: "docx" },
  { name: "XLSX", id: "xlsx" },
  { name: "ZIP", id: "zip" },
  { name: "MP3", id: "mp3" },
  { name: "MP4", id: "mp4" },
  { name: t("Other extensions"), id: "other" },
])

const assignment = reactive({
  title: "",
  description: "",
  qualification: 0,
  gradebookId: null,
  weight: 0,
  expiresOn: new Date(),
  endsOn: new Date(),
  addToCalendar: false,
  allowTextAssignment: 2,
  allowMultipleFiles: false,
  maxSubmissions: 0,
  allowedExtensions: [],
  customExtensions: "",
  language: "",
  groupCategoryWorkId: null,
  skillIds: [],
})

function extractResourceLanguage(resource) {
  return String(resource?.resourceNode?.language?.isocode || resource?.language || "").trim()
}

watchEffect(() => {
  const def = props.defaultAssignment
  if (!def) return

  assignment.title = def.title
  assignment.description = def.description
  assignment.qualification = def.qualification
  assignment.addToCalendar = def.assignment.eventCalendarId > 0

  if (def.assignment.expiresOn) {
    chkExpiresOn.value = true
    assignment.expiresOn = new Date(def.assignment.expiresOn)
  }
  if (def.assignment.endsOn) {
    chkEndsOn.value = true
    assignment.endsOn = new Date(def.assignment.endsOn)
  }

  assignment.allowTextAssignment = def.allowTextAssignment
  assignment.allowMultipleFiles = def.assignment?.allowMultipleFiles === true
  assignment.maxSubmissions = Number(def.assignment?.maxSubmissions ?? 0)
  assignment.language = extractResourceLanguage(def)

  const groupCategoryWorkId = Number(def.groupCategoryWorkId || 0)
  const isGroupAssignment = groupCategoryWorkId !== 0
  chkAssignmentByGroups.value = isGroupAssignment
  assignment.groupCategoryWorkId = isGroupAssignment ? groupCategoryWorkId : null

  if (def.extensions) {
    const extensionsArray = def.extensions
      .split(" ")
      .map((ext) => ext.trim())
      .filter((ext) => ext.length > 0)

    if (extensionsArray.length > 0) {
      chkRequireExtension.value = true

      const predefinedIds = predefinedExtensions.value.map((e) => e.id).filter((id) => id !== "other")

      const predefined = extensionsArray.filter((ext) => predefinedIds.includes(ext))
      const custom = extensionsArray.filter((ext) => !predefinedIds.includes(ext))
      if (assignment.allowedExtensions.length === 0) {
        assignment.allowedExtensions = predefined

        if (custom.length > 0) {
          assignment.allowedExtensions.push("other")
          assignment.customExtensions = custom.join(" ")
        }
      }
    }
  }

  if (
    def.qualification ||
    def.assignment.eventCalendarId ||
    def.assignment.expiresOn ||
    def.assignment.endsOn ||
    def.allowTextAssignment !== undefined ||
    def.allowedExtensions ||
    isGroupAssignment
  ) {
    showAdvancedSettings.value = true
  }
})

function extractNumericId(raw) {
  if (raw === null || raw === undefined || raw === "") return 0

  const normalized = String(raw)
  const last = normalized.split("/").filter(Boolean).pop()
  const value = Number(last)

  return Number.isFinite(value) && value > 0 ? value : 0
}

async function loadGroupAssignmentOptions() {
  if (Number(gid || 0) > 0) {
    groupCategories.value = []
    return
  }

  try {
    const response = await courseGroupService.getList({
      cid,
      ...(sid ? { sid } : {}),
    })
    const categories = Array.isArray(response?.categories) ? response.categories : []
    const defaultCategoryId = Number(response?.defaultCategoryId || 0)
    const totalGroups = Number(response?.totalGroups || 0)
    const allowCategories = Boolean(response?.allowCategories)
    let options = []

    if (!allowCategories && totalGroups > 0) {
      // With group categories disabled the API intentionally exposes all groups
      // through the synthetic category #0 and there may be no real category row
      // at all. Keep 0 reserved for "not a group assignment" and use a dedicated
      // marker for one Assignment shared by every group in the current context.
      options = [{ id: ALL_GROUPS_CATEGORY_ID, name: t("Groups") }]
    } else {
      options = categories
        .filter(
          (category) => Number(category?.id || 0) > 0 && Array.isArray(category?.groups) && category.groups.length > 0,
        )
        .map((category) => ({
          id: Number(category.id),
          name: String(category?.title || `${t("Group category")} #${Number(category.id)}`),
        }))

      const uncategorizedGroups = categories.find(
        (category) => Number(category?.id || 0) === 0 && Array.isArray(category?.groups) && category.groups.length > 0,
      )
      if (uncategorizedGroups && defaultCategoryId > 0 && !options.some((option) => option.id === defaultCategoryId)) {
        const defaultCategory = categories.find((category) => Number(category?.id || 0) === defaultCategoryId)
        options.unshift({
          id: defaultCategoryId,
          name: String(defaultCategory?.title || uncategorizedGroups?.title || t("Groups")),
        })
      }
    }

    groupCategories.value = options

    const existingCategoryId = Number(props.defaultAssignment?.groupCategoryWorkId || 0)
    if (existingCategoryId !== 0) {
      chkAssignmentByGroups.value = true
      assignment.groupCategoryWorkId = existingCategoryId
      showAdvancedSettings.value = true
    } else if (options.length === 1) {
      assignment.groupCategoryWorkId = options[0].id
    }
  } catch (error) {
    showErrorNotification(error)
    groupCategories.value = []
  }
}

async function loadGradebookConfiguration() {
  try {
    const response = await gradebookService.getLinkOptions({
      cid,
      ...(sid ? { sid } : {}),
      ...(gid ? { gid } : {}),
      node: Number(route.params.node),
      type: 3,
      refId: extractNumericId(route.params.id),
    })

    gradebookCategories.value = (response?.categories || []).map((category) => ({
      id: Number(category.value),
      name: category.label,
    }))

    const rootCategoryId = Number(gradebookCategories.value?.[0]?.id || 0)
    const link = response?.link || null

    if (link) {
      chkAddToGradebook.value = true
      assignment.gradebookId = Number(link.categoryId || rootCategoryId) || null
      assignment.weight = Number(link.weight || 0)
      showAdvancedSettings.value = true
    } else {
      chkAddToGradebook.value = false
      assignment.gradebookId = rootCategoryId || null
    }
  } catch (error) {
    showErrorNotification(error)
    gradebookCategories.value = []
    assignment.gradebookId = null
  }
}

// The skills of the course, with skill.allow_skill_rel_items.
const skillOptions = ref([])

async function loadSkillOptions() {
  try {
    const { options, selected } = await assignmentService.getSkillOptions(extractNumericId(route.params.id))
    skillOptions.value = options || []
    assignment.skillIds = selected
  } catch (error) {
    showErrorNotification(error)
  }
}

// The extra fields of the type "work" that the administrator made visible.
const extraFields = ref([])
const extraValues = ref({})

async function loadExtraFields() {
  try {
    const { fields } = await assignmentService.getExtraFieldOptions(extractNumericId(route.params.id))
    extraValues.value = getInitialExtraValues(fields)
    extraFields.value = fields
  } catch (error) {
    showErrorNotification(error)
  }
}

onMounted(async () => {
  await Promise.all([loadGradebookConfiguration(), loadGroupAssignmentOptions(), loadSkillOptions(), loadExtraFields()])
})

function truncateToMinute(date) {
  const d = new Date(date)
  d.setSeconds(0, 0)
  return d
}

function maxDateByMinute(max) {
  return helpers.withMessage(
    t("Expiration date must be before or equal to end date"),
    (value) => !value || !max || +truncateToMinute(value) <= +truncateToMinute(max),
  )
}

function minDateByMinute(min) {
  return helpers.withMessage(
    t("End date must be after or equal to expiration date"),
    (value) => !value || !min || +truncateToMinute(value) >= +truncateToMinute(min),
  )
}

const requiredField = helpers.withMessage(t("This field is required"), required)

const rules = computed(() => {
  const r = { title: { required: requiredField, $autoDirty: true } }
  if (showAdvancedSettings.value) {
    if (chkAddToGradebook.value) {
      r.gradebookId = { required: requiredField }
      r.weight = { required: requiredField }
    }
    if (canConfigureGroupAssignment.value && chkAssignmentByGroups.value) {
      r.groupCategoryWorkId = { required: requiredField }
    }
    if (chkExpiresOn.value) {
      r.expiresOn = { required: requiredField, $autoDirty: true }
      if (chkEndsOn.value) r.expiresOn.maxValue = maxDateByMinute(assignment.endsOn)
    }
    if (chkEndsOn.value) {
      r.endsOn = { required: requiredField, $autoDirty: true }
      if (chkExpiresOn.value) r.endsOn.minValue = minDateByMinute(assignment.expiresOn)
    }
    r.allowTextAssignment = { required: requiredField }
  }
  return r
})

const v$ = useVuelidate(rules, assignment)

async function onSubmit() {
  const valid = await v$.value.$validate()
  if (!valid) return

  const payload = {
    title: assignment.title,
    description: assignment.description,
    parentResourceNode: Number(route.params.node),
    // Course context derived server-side from the gated session course.
    resourceLinkList: [{ visibility: RESOURCE_LINK_PUBLISHED }],
    qualification: assignment.qualification,
    addToCalendar: assignment.addToCalendar,
    allowTextAssignment: assignment.allowTextAssignment,
    allowMultipleFiles: assignment.allowTextAssignment !== 1 && assignment.allowMultipleFiles,
    maxSubmissions: Number(assignment.maxSubmissions ?? 0),
    language: assignment.language || "",
  }

  // Without options the skills are disabled, or could not be read: the server keeps the ones it has.
  if (skillOptions.value.length) {
    payload.skillIds = assignment.skillIds.map(Number)
  }

  // Without fields there are none, or they could not be read: the server keeps the values it has.
  let extraFiles = {}
  if (extraFields.value.length) {
    const { values, files } = serializeExtraValues(extraFields.value, extraValues.value)
    payload.extraFields = values
    extraFiles = files
  }

  payload.addToGradebook = chkAddToGradebook.value
  payload.gradebookCategoryId = chkAddToGradebook.value ? Number(assignment.gradebookId) : 0
  payload.weight = chkAddToGradebook.value ? Number(assignment.weight) : 0

  // A shared group assignment is only configured from the normal course tool.
  // In an existing gid context, omit the field so edits preserve its current value.
  if (Number(gid || 0) === 0) {
    payload.groupCategoryWorkId = chkAssignmentByGroups.value ? Number(assignment.groupCategoryWorkId) : 0
  }
  if (chkExpiresOn.value) {
    payload.expiresOn = assignment.expiresOn.toISOString()
  }
  if (chkEndsOn.value) {
    payload.endsOn = assignment.endsOn.toISOString()
  }
  if (chkRequireExtension.value && assignment.allowedExtensions.length > 0) {
    let extensions = []

    assignment.allowedExtensions.forEach((ext) => {
      if (ext !== "other") {
        extensions.push(ext)
      }
    })
    if (assignment.allowedExtensions.includes("other") && assignment.customExtensions) {
      const customExts = assignment.customExtensions
        .split(" ")
        .map((ext) => ext.trim().toLowerCase().replace(".", ""))
        .filter((ext) => ext.length > 0)
      extensions.push(...customExts)
    }

    if (extensions.length > 0) {
      payload.extensions = extensions.join(" ") // Example: "pdf docx rar ai"
    }
  }
  if (props.defaultAssignment?.["@id"]) {
    payload["@id"] = props.defaultAssignment["@id"]
  }

  emit("submit", payload, extraFiles)
}
</script>
