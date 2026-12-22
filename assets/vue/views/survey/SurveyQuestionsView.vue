<template>
  <section class="space-y-6">
    <div class="flex flex-col gap-4 md:flex-row md:items-center md:justify-between">
      <div>
        <h1 class="text-3xl font-bold text-gray-90">{{ t("Survey questions") }}</h1>
        <p
          v-if="survey.title"
          class="mt-1 text-sm text-gray-90"
        >
          {{ displayText(survey.title, t("Untitled")) }}
        </p>
      </div>

      <div class="flex flex-wrap items-center justify-end gap-2">
        <BaseButton
          v-if="!isLearningPathContext"
          :label="t('Back to survey list')"
          :route="buildListRoute()"
          icon="back"
          type="tertiary-alternative"
        />
        <BaseButton
          v-if="isLearningPathContext"
          :disabled="questions.length === 0"
          :is-loading="isFinishingLearningPath"
          :label="t('Finish and return to learning path')"
          icon="check"
          type="success"
          @click="finishLearningPathSurvey"
        />
        <BaseButton
          :label="t('Configure')"
          :route="buildConfigureRoute()"
          icon="settings"
          type="secondary"
        />
      </div>
    </div>

    <div class="border-b border-gray-20" />

    <BaseMessage
      v-if="isLearningPathContext && questions.length === 0 && !isLoading"
      type="info"
    >
      {{ t("Add at least one question before returning to the learning path.") }}
    </BaseMessage>

    <BaseMessage
      v-if="hasAnswers && !settings.allowAnsweredQuestionEdit"
      type="info"
    >
      {{ t("This survey already has answers. Question editing is disabled by configuration.") }}
    </BaseMessage>

    <div
      v-if="isPersonalitySurvey"
      class="rounded-2xl border border-gray-20 bg-white p-6 shadow-sm"
    >
      <h2 class="mb-2 text-lg font-semibold text-gray-90">{{ t("Personality categories") }}</h2>
      <p class="mb-4 text-sm text-gray-90">
        {{ t("Define preference categories before adding personality questions. Each answer option must belong to a category.") }}
      </p>
      <div class="flex flex-wrap gap-2">
        <div
          v-for="category in personalityCategories"
          :key="category.id"
          class="flex items-center gap-2 rounded-lg border border-gray-20 px-3 py-2 text-sm"
        >
          <span>{{ category.label }}</span>
          <BaseButton
            v-if="canEdit"
            :label="t('Delete')"
            icon="delete"
            only-icon
            type="danger-text"
            size="small"
            @click="confirmDeleteCategory(category)"
          />
        </div>
      </div>
      <div v-if="canEdit" class="mt-4 flex max-w-xl items-end gap-2">
        <div class="flex-1">
          <BaseInputText
            id="personality_category_label"
            v-model="newCategoryLabel"
            :label="t('Category name')"
            name="personality_category_label"
            maxlength="120"
          />
        </div>
        <BaseButton
          :disabled="!newCategoryLabel.trim() || isSaving"
          :label="t('Add category')"
          icon="plus"
          type="success"
          @click="addCategory"
        />
      </div>
    </div>

    <div
      v-if="canEdit"
      class="rounded-2xl border border-gray-20 bg-white p-6 shadow-sm"
    >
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
      v-if="canEdit && isFormVisible"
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
            class="grid gap-3 rounded-lg border border-gray-20 bg-white p-3"
            :class="isPersonalityQuestionType ? 'md:grid-cols-[1fr_16rem_auto]' : 'md:grid-cols-[1fr_auto]'"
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
            <BaseSelect
              v-if="isPersonalityQuestionType"
              :id="`personality_option_category_${index}`"
              v-model="option.value"
              :label="t('Personality category')"
              :options="personalityCategoryOptions"
              :name="`personality_option_category_${index}`"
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
      data-key="iid"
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
              icon="edit"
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
import { useRoute, useRouter } from "vue-router"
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
import lpService from "../../services/lpService"
import surveyService from "../../services/surveyService"
import useVuelidate from "@vuelidate/core"
import { helpers } from "@vuelidate/validators"
import { useNotification } from "../../composables/notification"

const { t } = useI18n()
const { showErrorNotification, showSuccessNotification } = useNotification()
const route = useRoute()
const router = useRouter()
const { displayTranslatedHtml } = useTranslatedHtml()
const { requireConfirmation } = useConfirmation()

const survey = ref({})
const questions = ref([])
const settings = ref({})
const choices = ref({})
const canEdit = ref(false)
const hasAnswers = ref(false)
const isLoading = ref(false)
const isSaving = ref(false)
const isFinishingLearningPath = ref(false)
const isFormVisible = ref(false)
const isEditing = ref(false)
const form = ref(createEmptyForm())
const newCategoryLabel = ref("")
const formSection = ref(null)

const surveyId = computed(() => Number(route.params.surveyId || 0))
const isPersonalitySurvey = computed(() => Number(survey.value.surveyType || 0) === 1)
const personalityCategories = computed(() => choices.value.personalityCategories || [])
const personalityCategoryOptions = computed(() =>
  personalityCategories.value.map((category) => ({ value: category.id, label: category.label })),
)
const isPersonalityQuestionType = computed(() => form.value.type.startsWith("personality_"))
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
const allowsParent = computed(() => form.value.type !== "pagebreak" && !isPersonalityQuestionType.value)
const showsMandatoryField = computed(() => ["yesno", "multiplechoice"].includes(form.value.type))
const usesPlainOptionInput = computed(() => form.value.type === "dropdown" || isPersonalityQuestionType.value)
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
    validCategory: helpers.withMessage(
      t("Every personality option must have a valid category."),
      () =>
        !isPersonalityQuestionType.value ||
        editableOptions.value.every((option) =>
          personalityCategories.value.some((category) => category.id === Number(option.value)),
        ),
    ),
  },
}))
const questionValidation = useVuelidate(questionRules, form)
const canAddOptions = computed(() => !["yesno", "percentage", "selectivedisplay"].includes(form.value.type))
const canRemoveOptions = computed(() => !["yesno", "percentage", "selectivedisplay"].includes(form.value.type) && editableOptions.value.length > 2)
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
  if (isPersonalityQuestionType.value) {
    return t("Select a personality category for every answer option. The survey will display a preference profile, not a grade.")
  }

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
  "personality_choice",
  "personality_agreement",
  "personality_scale",
  "personality_order",
]
const displayTypes = ["yesno", "multiplechoice", "multipleresponse", "multiplechoiceother", "selectivedisplay"]
const smallEditorConfig = {
  height: 160,
  menubar: false,
}
const optionEditorConfig = {
  height: 260,
  min_height: 220,
  menubar: false,
  resize: true,
}

function getQueryValue(value) {
  if (Array.isArray(value)) {
    return value[0] || ""
  }

  return value || ""
}

function cleanQueryParams(params = {}) {
  const cleanParams = {}

  for (const [key, value] of Object.entries(params)) {
    if (value !== undefined && value !== null && String(value) !== "") {
      cleanParams[key] = value
    }
  }

  return cleanParams
}

function getContextParams(extra = {}) {
  return cleanQueryParams({
    cid: getQueryValue(route.query.cid),
    sid: getQueryValue(route.query.sid),
    gid: getQueryValue(route.query.gid),
    origin: getQueryValue(route.query.origin),
    lp_id: getQueryValue(route.query.lp_id),
    lpItemId: getQueryValue(route.query.lpItemId || route.query.lp_item_id),
    type: getQueryValue(route.query.type),
    returnToLp: getQueryValue(route.query.returnToLp),
    parent: getQueryValue(route.query.parent),
    node: getQueryValue(route.query.node),
    gradebook: getQueryValue(route.query.gradebook),
    lpTool: getQueryValue(route.query.lpTool),
    ...extra,
  })
}

const learningPathId = computed(() => Number(getQueryValue(route.query.lp_id) || 0))
const learningPathItemId = computed(() =>
  Number(getQueryValue(route.query.lpItemId || route.query.lp_item_id) || 0),
)

const isLearningPathContext = computed(() => {
  return getQueryValue(route.query.origin) === "learnpath" && learningPathId.value > 0
})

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

function buildListRoute() {
  return {
    name: "SurveyList",
    params: { node: route.params.node },
    query: getContextParams(),
  }
}

function buildConfigureRoute() {
  return {
    name: "SurveyEdit",
    params: {
      node: route.params.node,
      surveyId: surveyId.value,
    },
    query: getContextParams(),
  }
}

function buildLearningPathBuilderRoute() {
  const query = getContextParams()
  delete query.action
  delete query.create
  delete query.content
  delete query.lpItemId

  return {
    name: "LpBuilder",
    params: {
      node: Number(getQueryValue(route.query.node) || route.params.node || 0),
      lpId: learningPathId.value,
    },
    query,
  }
}

async function finishLearningPathSurvey() {
  if (!isLearningPathContext.value || questions.value.length === 0 || isFinishingLearningPath.value) {
    return
  }

  isFinishingLearningPath.value = true

  try {
    if (learningPathItemId.value <= 0) {
      const context = {
        cid: Number(getQueryValue(route.query.cid) || 0),
        sid: Number(getQueryValue(route.query.sid) || 0),
        gid: Number(getQueryValue(route.query.gid) || 0),
      }
      await lpService.addBuilderResource(learningPathId.value, context, {
        resourceType: "survey",
        resourceId: surveyId.value,
        parentId: Number(getQueryValue(route.query.parent) || 0) || null,
        exportAllowed: false,
      })
    }

    await router.push(buildLearningPathBuilderRoute())
  } catch (error) {
    console.error("Error adding survey to learning path", error)
    showErrorNotification(error?.response?.data?.detail || t("An error occurred. Please try again."))
  } finally {
    isFinishingLearningPath.value = false
  }
}

function translateOptions(items) {
  return items.map((item) => ({
    ...item,
    label: item.label ? t(item.label) : "",
  }))
}

function normalizeResponse(data) {
  survey.value = data.survey || {}
  questions.value = Array.isArray(data.questions) ? data.questions : []
  settings.value = data.settings || {}
  choices.value = data.choices || {}
  canEdit.value = true === data.canEdit
  hasAnswers.value = true === data.hasAnswers
}

async function loadQuestions() {
  isLoading.value = true

  try {
    const data = await surveyService.getSurveyQuestions(getContextParams(), surveyId.value)
    normalizeResponse(data)
  } catch (error) {
    console.error("Error loading survey questions", error)
    showErrorNotification(error?.response?.data?.detail || t("Could not load survey questions"))
  } finally {
    isLoading.value = false
  }
}

function confirmDeleteCategory(category) {
  requireConfirmation({
    message: t("Are you sure you want to delete this category?"),
    accept: () => deleteCategory(category),
  })
}

async function deleteCategory(category) {
  try {
    await surveyService.deletePersonalityCategory(getContextParams(), surveyId.value, category.id)
    await loadQuestions()
    showSuccessNotification(t("Deleted"))
  } catch (error) {
    showErrorNotification(
      error?.response?.data?.detail || error?.response?.data?.error || t("Could not delete category"),
    )
  }
}

async function addCategory() {
  if (!newCategoryLabel.value.trim()) return
  isSaving.value = true
  try {
    await surveyService.addPersonalityCategory(getContextParams(), surveyId.value, newCategoryLabel.value.trim())
    newCategoryLabel.value = ""
    await loadQuestions()
    showSuccessNotification(t("Category added"))
  } catch (error) {
    showErrorNotification(error?.response?.data?.detail || error?.response?.data?.error || t("Could not add category"))
  } finally {
    isSaving.value = false
  }
}

function startCreate(type = "open") {
  isEditing.value = false
  form.value = createEmptyForm()
  form.value.type = type
  applyTypeDefaults(form.value.type)
  if (settings.value.markQuestionAsRequired) {
    form.value.isRequired = true
  }
  showForm()
}

function startEdit(question) {
  isEditing.value = true
  form.value = {
    questionId: question.iid,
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

  window.setTimeout(() => {
    const questionTypeInput = section.querySelector("#survey_question_type")
    const questionTypeControl = questionTypeInput?.closest(".p-select") || questionTypeInput

    if (questionTypeControl && typeof questionTypeControl.focus === "function" && !isEditing.value) {
      questionTypeControl.focus({ preventScroll: true })
    }

    section.scrollIntoView({ behavior: "auto", block: "start" })
  }, 180)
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
      iid: Number(option.iid || 0),
      localId: `${Date.now()}_${Math.random()}`,
      text: option.text || "",
      value: Number(option.value || 0),
      isOther: false,
    }))
}

function createOption(text = "") {
  return {
    iid: 0,
    localId: `${Date.now()}_${Math.random()}`,
    text,
    value: 0,
    isOther: false,
  }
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

  isSaving.value = true

  try {
    const data = await surveyService.saveSurveyQuestion(
      buildPayload(),
      getContextParams(),
      surveyId.value,
      isEditing.value ? form.value.questionId : null,
    )
    normalizeResponse(data)
    await loadQuestions()
    cancelForm()
    showSuccessNotification(isEditing.value ? t("QuestionUpdated") : t("The question has been added."))
  } catch (error) {
    console.error("Error saving survey question", error)
    showErrorNotification(error?.response?.data?.detail || t("Could not save survey question"))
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
    await surveyService.deleteSurveyQuestion(getContextParams(), surveyId.value, question.iid)
    await loadQuestions()
    showSuccessNotification(t("Deleted"))
  } catch (error) {
    console.error("Error deleting survey question", error)
    showErrorNotification(error?.response?.data?.detail || t("Could not delete survey question"))
  }
}

async function moveQuestion(question, direction) {
  try {
    const data = await surveyService.moveSurveyQuestion(getContextParams(), surveyId.value, question.iid, direction)
    normalizeResponse(data)
    showSuccessNotification(t("The question has been moved"))
  } catch (error) {
    console.error("Error moving survey question", error)
    showErrorNotification(error?.response?.data?.detail || t("Could not move survey question"))
  }
}

async function copyQuestion(question) {
  try {
    const data = await surveyService.copySurveyQuestion(getContextParams(), surveyId.value, question.iid)
    normalizeResponse(data)
    showSuccessNotification(t("The question has been added."))
  } catch (error) {
    console.error("Error copying survey question", error)
    showErrorNotification(error?.response?.data?.detail || t("Could not copy survey question"))
  }
}

function questionTypeIcon(type) {
  switch (type) {
    case "yesno":
    case "personality":
    case "personality_agreement":
    case "selectivedisplay":
      return "thumbs-up-down"
    case "personality_choice":
      return "format-list-bulleted"
    case "personality_scale":
      return "format-annotation-plus"
    case "personality_order":
      return "format-list-bulleted-square"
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

onMounted(loadQuestions)
</script>
