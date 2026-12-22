<template>
  <section class="space-y-6">
    <div class="flex flex-col gap-4 md:flex-row md:items-center md:justify-between">
      <div>
        <h1 class="text-3xl font-bold text-gray-90">{{ t("Survey template questions") }}</h1>
        <p
          v-if="templateTitle"
          class="mt-1 text-sm text-gray-90"
        >
          {{ displayText(templateTitle, t("Untitled")) }}
        </p>
      </div>

      <div class="flex flex-wrap items-center justify-end gap-2">
        <BaseButton
          :label="t('Back to survey templates')"
          :route="{ name: 'SurveyTemplateList' }"
          icon="back"
          only-icon
          type="tertiary-alternative"
        />
        <BaseButton
          :label="t('Configure')"
          :route="{ name: 'SurveyTemplateEdit', params: { id: templateId } }"
          icon="settings"
          only-icon
          type="secondary"
        />
      </div>
    </div>

    <div class="border-b border-gray-20" />

    <div class="rounded-2xl border border-gray-20 bg-white p-6 shadow-sm">
      <div class="mb-4 flex flex-col gap-1">
        <h2 class="text-lg font-semibold text-gray-90">{{ t("Questions") }}</h2>
        <p class="text-sm text-gray-90">{{ t("Choose the type of question you want to add.") }}</p>
      </div>

      <div class="flex flex-wrap gap-4">
        <button
          v-for="questionType in questionTypeCards"
          :key="questionType.value"
          :title="questionType.label"
          class="group flex h-24 w-24 flex-col items-center justify-center gap-2 rounded-xl border border-gray-20 bg-white p-3 text-center shadow-sm transition hover:-translate-y-0.5 hover:border-primary hover:shadow-md focus:outline-none focus:ring-2 focus:ring-primary"
          type="button"
          @click="startCreate(questionType.value)"
        >
          <BaseIcon
            :icon="questionType.icon"
            size="big"
            zoom-trigger="group"
          />
          <span class="text-xs font-semibold leading-tight text-gray-90 group-hover:text-primary">
            {{ questionType.label }}
          </span>
        </button>
      </div>
    </div>

    <form
      v-if="isFormVisible"
      ref="formSection"
      class="scroll-mt-6 space-y-6 rounded-2xl border border-gray-20 bg-white p-6 shadow-sm"
      novalidate
      @submit.prevent="submitQuestion"
    >
      <div class="flex flex-col gap-3 md:flex-row md:items-center md:justify-between">
        <div class="flex items-center gap-3">
          <BaseIcon
            icon="edit"
            size="small"
          />
          <h2 class="text-lg font-semibold text-gray-90">
            {{ isEditing ? t("Edit question") : t("Add a question") }}
          </h2>
        </div>
        <BaseButton
          :label="t('Cancel')"
          icon="close"
          type="tertiary-alternative"
          @click="cancelForm"
        />
      </div>

      <div class="grid gap-6 md:grid-cols-2">
        <BaseSelect
          id="survey_question_type"
          v-model="form.type"
          :disabled="isEditing"
          :label="t('Question type')"
          :options="questionTypeOptions"
          name="question_type"
        />

        <BaseSelect
          v-if="requiresDisplay"
          id="survey_question_display"
          v-model="form.display"
          :label="t('Display')"
          :options="displayOptions"
          name="question_display"
        />
      </div>

      <BaseMessage
        v-if="typeHelpText"
        type="info"
      >
        {{ typeHelpText }}
      </BaseMessage>

      <div>
        <BaseTinyEditor
          editor-id="survey_question_text"
          v-model="form.question"
          :editor-config="smallEditorConfig"
          :full-page="false"
          :title="t('Question')"
        />
        <p
          v-if="questionValidation.question.$error"
          class="mt-1 text-error"
        >
          {{ questionValidation.question.$errors[0].$message }}
        </p>
      </div>

      <div
        v-if="allowsParent"
        class="grid gap-6 md:grid-cols-2"
      >
        <BaseSelect
          id="survey_question_parent"
          v-model="form.parentQuestionId"
          :label="t('Parent')"
          :options="availableParentQuestions"
          name="parent_id"
        />

        <BaseSelect
          v-if="Number(form.parentQuestionId || 0) > 0"
          id="survey_question_parent_option"
          v-model="form.parentOptionId"
          :is-invalid="questionValidation.parentOptionId.$error"
          :label="t('Option')"
          :message-text="questionValidation.parentOptionId.$errors[0]?.$message"
          :options="availableParentOptions"
          name="parent_option_id"
        />
      </div>

      <div class="grid gap-6 md:grid-cols-2">
        <BaseCheckbox
          v-if="showsMandatoryField"
          id="survey_question_required"
          v-model="form.isRequired"
          :label="t('Mandatory?')"
          name="is_required"
        />

        <BaseInputNumber
          v-if="requiresMaxValue"
          id="survey_question_max_value"
          v-model="form.maxValue"
          :error-text="questionValidation.maxValue.$errors[0]?.$message"
          :is-invalid="questionValidation.maxValue.$error"
          :label="t('Maximum score')"
          :max="100"
          :min="1"
          name="maximum_score"
        />
      </div>

      <div v-if="needsOptions">
        <div class="mb-4 flex flex-col gap-3 md:flex-row md:items-center md:justify-between">
          <div>
            <h3 class="font-semibold text-gray-90">{{ t("Answer options") }}</h3>
            <p
              v-if="form.type === 'multiplechoiceother'"
              class="mt-1 text-xs text-gray-90"
            >
              {{ t("The free text option is added automatically.") }}
            </p>
          </div>
          <BaseButton
            v-if="canAddOptions"
            :label="t('Add option')"
            icon="plus"
            size="small"
            type="success"
            @click="addOption"
          />
        </div>

        <p
          v-if="questionValidation.options.$error"
          class="mb-4 text-error"
        >
          {{ questionValidation.options.$errors[0].$message }}
        </p>

        <div class="space-y-3">
          <div
            v-for="(option, index) in editableOptions"
            :key="option.localId"
            class="grid gap-3 rounded-lg border border-gray-20 bg-white p-3 md:grid-cols-[1fr_auto]"
          >
            <BaseInputText
              v-if="usesPlainOptionInput"
              :id="`survey_question_option_${index}`"
              v-model="option.text"
              :label="t('Option') + ' ' + (index + 1)"
              :name="`answers_${index}`"
            />
            <BaseTinyEditor
              v-else
              :editor-id="`survey_question_option_${index}`"
              v-model="option.text"
              :editor-config="optionEditorConfig"
              :full-page="false"
              :title="t('Option') + ' ' + (index + 1)"
            />
            <div class="flex items-center justify-end gap-1">
              <BaseButton
                :disabled="index === 0"
                :label="t('Move up')"
                icon="up"
                only-icon
                size="small"
                type="secondary-text"
                @click="moveOption(index, -1)"
              />
              <BaseButton
                :disabled="index === editableOptions.length - 1"
                :label="t('Move down')"
                icon="down"
                only-icon
                size="small"
                type="secondary-text"
                @click="moveOption(index, 1)"
              />
              <BaseButton
                v-if="canRemoveOptions"
                :label="t('Delete')"
                icon="delete"
                only-icon
                size="small"
                type="danger-text"
                @click="removeOption(index)"
              />
            </div>
          </div>
        </div>
      </div>

      <div class="flex flex-wrap justify-end gap-2 border-t border-gray-20 pt-4">
        <BaseButton
          :label="t('Cancel')"
          icon="close"
          type="tertiary-alternative"
          @click="cancelForm"
        />
        <BaseButton
          :is-loading="isSaving"
          :label="isEditing ? t('Edit question') : t('Create question')"
          icon="save"
          is-submit
          type="success"
        />
      </div>
    </form>

    <BaseTable
      :is-loading="isLoading"
      :text-for-empty="t('No questions found')"
      :total-items="questions.length"
      :values="questions"
      data-key="id"
    >
      <Column
        :header="t('Question')"
        field="question"
        sortable
      >
        <template #body="{ data }">
          <div class="min-w-80">
            <div class="flex items-start gap-2">
              <BaseIcon
                :icon="questionTypeIcon(data.type)"
                size="small"
              />
              <div>
                <p class="font-semibold text-gray-90">
                  {{ displayText(data.question, t("Untitled")) }}
                </p>
                <p
                  v-if="displayText(data.comment)"
                  class="mt-1 text-xs text-gray-90"
                >
                  {{ displayText(data.comment) }}
                </p>
                <div class="mt-2 flex flex-wrap gap-2 text-xs">
                  <BaseTag
                    :label="t(data.typeLabel || data.type)"
                    type="neutral"
                  />
                  <BaseTag
                    v-if="data.isRequired"
                    :label="t('Mandatory')"
                    type="danger"
                  />
                  <BaseTag
                    v-if="!data.isSupported"
                    :label="t('Unsupported question type')"
                    type="info"
                  />
                </div>
              </div>
            </div>
          </div>
        </template>
      </Column>

      <Column
        :header="t('Type')"
        field="typeLabel"
        sortable
      >
        <template #body="{ data }">
          {{ t(data.typeLabel || data.type) }}
        </template>
      </Column>

      <Column
        :header="t('Options')"
        field="optionCount"
        sortable
      >
        <template #body="{ data }">
          <span class="font-semibold text-gray-90">{{ data.optionCount || 0 }}</span>
        </template>
      </Column>

      <Column
        :header="t('Order')"
        field="sort"
        sortable
      >
        <template #body="{ data }">
          <span class="font-mono text-xs text-gray-90">{{ data.sort }}</span>
        </template>
      </Column>

      <Column
        :header="t('Actions')"
        class="w-48"
      >
        <template #body="{ data }">
          <div class="flex flex-wrap justify-end gap-1">
            <BaseButton
              v-if="data.canEdit"
              :label="t('Edit')"
              icon="pencil"
              only-icon
              size="small"
              type="secondary-text"
              @click="startEdit(data)"
            />
            <BaseButton
              v-if="data.canCopy"
              :label="t('Copy')"
              icon="copy"
              only-icon
              size="small"
              type="secondary-text"
              @click="copyQuestion(data)"
            />
            <BaseButton
              v-if="data.canMoveUp"
              :label="t('Move up')"
              icon="up"
              only-icon
              size="small"
              type="secondary-text"
              @click="moveQuestion(data, 'up')"
            />
            <BaseButton
              v-if="data.canMoveDown"
              :label="t('Move down')"
              icon="down"
              only-icon
              size="small"
              type="secondary-text"
              @click="moveQuestion(data, 'down')"
            />
            <BaseButton
              v-if="data.canDelete"
              :label="t('Delete')"
              icon="delete"
              only-icon
              size="small"
              type="danger-text"
              @click="confirmDelete(data)"
            />
          </div>
        </template>
      </Column>
    </BaseTable>
  </section>
</template>

<script setup>
import { computed, nextTick, onMounted, ref, watch } from "vue"
import { useI18n } from "vue-i18n"
import { useNotification } from "../../composables/notification"
import { useRoute } from "vue-router"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseCheckbox from "../../components/basecomponents/BaseCheckbox.vue"
import BaseIcon from "../../components/basecomponents/BaseIcon.vue"
import BaseInputNumber from "../../components/basecomponents/BaseInputNumber.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseSelect from "../../components/basecomponents/BaseSelect.vue"
import BaseMessage from "../../components/basecomponents/BaseMessage.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import BaseTag from "../../components/basecomponents/BaseTag.vue"
import BaseTinyEditor from "../../components/basecomponents/BaseTinyEditor.vue"
import { useConfirmation } from "../../composables/useConfirmation"
import { useTranslatedHtml } from "../../composables/useTranslatedHtml"
import surveyTemplateService from "../../services/surveyTemplateService"
import useVuelidate from "@vuelidate/core"
import { helpers } from "@vuelidate/validators"

const { t } = useI18n()
const { showErrorNotification, showSuccessNotification } = useNotification()
const route = useRoute()
const { displayTranslatedHtml } = useTranslatedHtml()
const { requireConfirmation } = useConfirmation()

const templateTitle = ref("")
const questions = ref([])
const choices = ref({})
const isLoading = ref(false)
const isSaving = ref(false)
const isFormVisible = ref(false)
const isEditing = ref(false)
const form = ref(createEmptyForm())
const formSection = ref(null)

const templateId = computed(() => Number(route.params.id || 0))
const questionTypeOptions = computed(() => translateOptions(choices.value.types || []))
const questionTypeCards = computed(() =>
  questionTypeOptions.value.map((questionType) => ({
    ...questionType,
    icon: questionTypeIcon(questionType.value),
  })),
)
const displayOptions = computed(() => translateOptions(choices.value.display || []))
const parentQuestions = computed(() => translateOptions(choices.value.parentQuestions || []))
const parentOptionMap = computed(() => choices.value.parentOptions || {})
const needsOptions = computed(() => optionTypes.includes(form.value.type) && form.value.type !== "percentage")
const requiresDisplay = computed(() => displayTypes.includes(form.value.type))
const requiresMaxValue = computed(() => form.value.type === "score")
const allowsParent = computed(() => form.value.type !== "pagebreak")
const showsMandatoryField = computed(() => ["yesno", "multiplechoice"].includes(form.value.type))
const usesPlainOptionInput = computed(() => form.value.type === "dropdown")
const editableOptions = computed(() => form.value.options.filter((option) => !option.isOther))

const questionRules = computed(() => ({
  question: {
    notBlank: helpers.withMessage(t("The question text is required."), (value) => "" !== stripHtml(value).trim()),
  },
  maxValue: {
    positive: helpers.withMessage(
      t("The maximum score is required."),
      (value) => "score" !== form.value.type || Number(value || 0) > 0,
    ),
  },
  parentOptionId: {
    selected: helpers.withMessage(
      t("Please select a parent option."),
      (value) => Number(form.value.parentQuestionId || 0) <= 0 || Number(value || 0) > 0,
    ),
  },
  options: {
    filled: helpers.withMessage(t("Please fill all answer options."), () => {
      if (!needsOptions.value) {
        return true
      }

      const filledOptions = editableOptions.value.filter((option) => stripHtml(option.text).trim())

      return filledOptions.length >= ("score" === form.value.type ? 1 : 2)
    }),
  },
}))
const questionValidation = useVuelidate(questionRules, form)
const canAddOptions = computed(() => !["yesno", "percentage", "selectivedisplay"].includes(form.value.type))
const canRemoveOptions = computed(
  () => !["yesno", "percentage", "selectivedisplay"].includes(form.value.type) && editableOptions.value.length > 2,
)
const availableParentQuestions = computed(() => {
  const currentSort = Number(form.value.sort || Number.MAX_SAFE_INTEGER)
  const currentId = Number(form.value.questionId || 0)

  return parentQuestions.value.filter((question) => {
    const value = Number(question.value || 0)
    if (value === 0) {
      return true
    }
    if (currentId > 0 && value === currentId) {
      return false
    }

    return Number(question.sort || 0) < currentSort
  })
})
const availableParentOptions = computed(() => {
  const parentQuestionId = Number(form.value.parentQuestionId || 0)

  return translateOptions(parentOptionMap.value[parentQuestionId] || [])
})
const typeHelpText = computed(() => {
  if (form.value.type === "open") {
    return t("You can use the tags {{class_name}} and {{student_full_name}} in the question.")
  }
  if (form.value.type === "selectivedisplay") {
    return t("This question is shown conditionally while answering the survey.")
  }
  if (form.value.type === "multiplechoiceother") {
    return t("The free text option is added automatically.")
  }
  if (form.value.type === "percentage") {
    return t("The percentage options from 1 to 100 are generated automatically.")
  }

  return ""
})

const optionTypes = [
  "yesno",
  "multiplechoice",
  "multipleresponse",
  "dropdown",
  "score",
  "percentage",
  "multiplechoiceother",
  "selectivedisplay",
]
const displayTypes = ["yesno", "multiplechoice", "multipleresponse", "multiplechoiceother", "selectivedisplay"]
const smallEditorConfig = { height: 160, menubar: false }
const optionEditorConfig = { height: 260, min_height: 220, menubar: false, resize: true }

function createEmptyForm() {
  return {
    questionId: null,
    question: "",
    comment: "",
    type: "open",
    display: "vertical",
    isRequired: false,
    maxValue: 5,
    parentQuestionId: 0,
    parentOptionId: 0,
    sort: Number.MAX_SAFE_INTEGER,
    options: [],
  }
}

function translateOptions(items) {
  return items.map((item) => ({ ...item, label: item.label ? t(item.label) : "" }))
}

function normalizeResponse(data) {
  questions.value = Array.isArray(data.questions) ? data.questions : []
  choices.value = data.choices || {}
}

async function loadTemplate() {
  try {
    const data = await surveyTemplateService.getConfiguration(templateId.value)
    templateTitle.value = data.title || ""
  } catch (error) {
    console.error("Error loading survey template", error)
    showErrorNotification(error?.response?.data?.detail || t("Could not load survey template"))
  }
}

async function loadQuestions() {
  isLoading.value = true

  try {
    const data = await surveyTemplateService.getQuestions(templateId.value)
    normalizeResponse(data)
  } catch (error) {
    console.error("Error loading survey template questions", error)
    showErrorNotification(error?.response?.data?.detail || t("Could not load survey template questions"))
  } finally {
    isLoading.value = false
  }
}

function startCreate(type = "open") {
  isEditing.value = false
  form.value = createEmptyForm()
  form.value.type = type
  applyTypeDefaults(form.value.type)
  showForm()
}

function startEdit(question) {
  isEditing.value = true
  form.value = {
    questionId: question.id,
    question: question.question || "",
    comment: question.comment || "",
    type: question.type || "open",
    display: question.display || "vertical",
    isRequired: true === question.isRequired,
    maxValue: Number(question.maxValue || 5),
    parentQuestionId: Number(question.parentQuestionId || 0),
    parentOptionId: Number(question.parentOptionId || 0),
    sort: Number(question.sort || Number.MAX_SAFE_INTEGER),
    options: normalizeOptionsForForm(question.options || []),
  }
  showForm()
}

function showForm() {
  questionValidation.value.$reset()
  isFormVisible.value = true
  void focusFormStart()
}

async function focusFormStart() {
  await nextTick()
  const section = formSection.value
  if (!section) {
    return
  }

  section.scrollIntoView({ behavior: "smooth", block: "start" })
}

function cancelForm() {
  isFormVisible.value = false
  isEditing.value = false
  form.value = createEmptyForm()
}

function normalizeOptionsForForm(options) {
  return options
    .filter((option) => !option.isOther)
    .map((option) => ({
      iid: Number(option.iid || option.id || 0),
      localId: `${Date.now()}_${Math.random()}`,
      text: option.text || "",
      value: Number(option.value || 0),
      isOther: false,
    }))
}

function createOption(text = "") {
  return { iid: 0, localId: `${Date.now()}_${Math.random()}`, text, value: 0, isOther: false }
}

function applyTypeDefaults(type) {
  form.value.display = displayTypes.includes(type) ? "horizontal" : ""
  form.value.maxValue = type === "score" ? Number(form.value.maxValue || 5) : 0

  if (!allowsParent.value) {
    form.value.parentQuestionId = 0
    form.value.parentOptionId = 0
  }

  if (!optionTypes.includes(type) || type === "percentage") {
    form.value.options = []
    return
  }

  if (["yesno", "selectivedisplay"].includes(type)) {
    form.value.options = [createOption(t("Yes")), createOption(t("No"))]
    return
  }

  if (form.value.options.length === 0) {
    form.value.options = [createOption(t("Option") + " 1"), createOption(t("Option") + " 2")]
  }
}

function addOption() {
  form.value.options.push(createOption(t("Option") + " " + (form.value.options.length + 1)))
}

function removeOption(index) {
  form.value.options.splice(index, 1)
}

function moveOption(index, offset) {
  const target = index + offset
  if (target < 0 || target >= form.value.options.length) {
    return
  }

  const options = [...form.value.options]
  const item = options[index]
  options[index] = options[target]
  options[target] = item
  form.value.options = options
}

function stripHtml(value) {
  const element = document.createElement("div")
  element.innerHTML = value || ""

  return element.textContent || element.innerText || ""
}

function decodeHtml(value) {
  if (!value) {
    return ""
  }

  const textarea = document.createElement("textarea")
  textarea.innerHTML = String(value)

  return textarea.value
}

function displayText(value, fallback = "") {
  const decodedValue = decodeHtml(displayTranslatedHtml(value))
  const plainValue = decodeHtml(decodedValue.replace(/<[^>]*>/g, " "))
    .replace(/\s+/g, " ")
    .trim()

  return plainValue || fallback
}

function buildPayload() {
  const payload = {
    question: form.value.question,
    comment: form.value.comment,
    type: form.value.type,
    display: form.value.display,
    maxValue: Number(form.value.maxValue || 0),
    parentQuestionId: Number(form.value.parentQuestionId || 0),
    parentOptionId: Number(form.value.parentOptionId || 0),
    options: editableOptions.value.map((option) => ({
      iid: Number(option.iid || 0),
      text: option.text,
      value: Number(option.value || 0),
    })),
  }

  if (showsMandatoryField.value) {
    payload.isRequired = form.value.isRequired
  }

  return payload
}

async function submitQuestion() {
  if (!(await questionValidation.value.$validate())) {
    return
  }

  const wasEditing = isEditing.value
  isSaving.value = true
  try {
    const data = await surveyTemplateService.saveQuestion(
      templateId.value,
      buildPayload(),
      wasEditing ? form.value.questionId : null,
    )
    normalizeResponse(data)
    cancelForm()
    showSuccessNotification(wasEditing ? t("QuestionUpdated") : t("The question has been added."))
  } catch (error) {
    console.error("Error saving survey template question", error)
    showErrorNotification(error?.response?.data?.detail || t("Could not save survey template question"))
  } finally {
    isSaving.value = false
  }
}

function confirmDelete(question) {
  requireConfirmation({
    message: t("Are you sure you want to delete the question?"),
    accept: () => deleteQuestion(question),
  })
}

async function deleteQuestion(question) {
  try {
    const data = await surveyTemplateService.deleteQuestion(templateId.value, question.id)
    if (data?.questions) {
      normalizeResponse(data)
    } else {
      await loadQuestions()
    }
    showSuccessNotification(t("Deleted"))
  } catch (error) {
    console.error("Error deleting survey template question", error)
    showErrorNotification(error?.response?.data?.detail || t("Could not delete survey template question"))
  }
}

async function moveQuestion(question, direction) {
  try {
    const data = await surveyTemplateService.moveQuestion(templateId.value, question.id, direction)
    normalizeResponse(data)
    showSuccessNotification(t("The question has been moved"))
  } catch (error) {
    console.error("Error moving survey template question", error)
    showErrorNotification(error?.response?.data?.detail || t("Could not move survey template question"))
  }
}

async function copyQuestion(question) {
  try {
    const data = await surveyTemplateService.copyQuestion(templateId.value, question.id)
    normalizeResponse(data)
    showSuccessNotification(t("The question has been added."))
  } catch (error) {
    console.error("Error copying survey template question", error)
    showErrorNotification(error?.response?.data?.detail || t("Could not copy survey template question"))
  }
}

function questionTypeIcon(type) {
  switch (type) {
    case "yesno":
    case "selectivedisplay":
      return "thumbs-up-down"
    case "multiplechoice":
      return "format-list-bulleted"
    case "multipleresponse":
      return "format-list-bulleted-square"
    case "multiplechoiceother":
      return "format-list-bulleted-type"
    case "open":
      return "form-textarea"
    case "dropdown":
      return "form-dropdown"
    case "percentage":
      return "percent-box-outline"
    case "score":
      return "format-annotation-plus"
    case "comment":
      return "format-align-top"
    case "pagebreak":
      return "format-page-break"
    default:
      return "edit"
  }
}

watch(
  () => form.value.type,
  (newType, oldType) => {
    if (!isFormVisible.value || isEditing.value || newType === oldType) {
      return
    }
    applyTypeDefaults(newType)
  },
)

watch(
  () => form.value.parentQuestionId,
  (newValue, oldValue) => {
    if (!isFormVisible.value || newValue === oldValue) {
      return
    }
    form.value.parentOptionId = 0
  },
)

onMounted(async () => {
  await Promise.all([loadTemplate(), loadQuestions()])
})
</script>
