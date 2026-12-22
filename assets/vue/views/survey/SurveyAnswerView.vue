<template>
  <section class="space-y-6">
    <div class="flex flex-col gap-4 md:flex-row md:items-center md:justify-between">
      <div>
        <h1 class="text-3xl font-bold text-gray-90">
          {{ previewMode ? t("Survey preview") : t("Answer survey") }}
        </h1>
        <p
          v-if="survey.title"
          class="mt-1 text-sm text-gray-90"
        >
          {{ displayText(survey.title, t("Untitled")) }}
        </p>
      </div>

      <div class="flex flex-wrap items-center justify-end gap-2">
        <BaseButton
          v-if="showBackToSurveyList"
          :label="t('Back to survey list')"
          :route="buildListRoute()"
          icon="back"
          type="tertiary-alternative"
        />
        <BaseButton
          v-if="previewMode"
          :label="t('Configure')"
          :route="buildConfigureRoute()"
          icon="settings"
          type="secondary"
        />
      </div>
    </div>

    <div class="border-b border-gray-20" />

    <BaseMessage
      v-if="previewMode"
      type="info"
    >
      {{ t("Preview mode does not save answers.") }}
    </BaseMessage>

    <PersonalityProfileChart
      v-if="isAnswered && personalityProfile.length > 0 && !previewMode"
      :profile="personalityProfile"
      :title="t('Your personality profile')"
    />

    <BaseMessage
      v-if="isFinished"
      :title="t('Survey completed')"
      type="success"
    >
      {{ displayText(survey.thanks || message || t("Thank you for answering the survey.")) }}
    </BaseMessage>

    <form
      v-else
      class="space-y-6"
      novalidate
      @submit.prevent="submitSurvey"
    >
      <div
        v-if="survey.intro && currentPageIndex === 0"
        class="rounded-2xl border border-gray-20 bg-white p-6 shadow-sm"
      >
        <h2 class="mb-2 text-lg font-semibold text-gray-90">{{ t("Introduction") }}</h2>
        <p class="whitespace-pre-line text-sm text-gray-90">{{ displayText(survey.intro) }}</p>
      </div>

      <div
        v-if="profileFields.length && currentPageIndex === 0"
        class="rounded-2xl border border-gray-20 bg-white p-6 shadow-sm"
      >
        <div class="mb-4 flex items-center gap-3">
          <BaseIcon
            icon="account"
            size="small"
          />
          <div>
            <h2 class="text-lg font-semibold text-gray-90">{{ t("Profile information") }}</h2>
            <p class="text-sm text-gray-90">{{ t("Please review the requested profile fields before answering the survey.") }}</p>
          </div>
        </div>

        <div class="grid gap-4 md:grid-cols-2">
          <div
            v-for="field in profileFields"
            :key="field.key"
            class="space-y-1"
          >
            <BaseSelect
              v-if="field.type === 'select'"
              :id="`profile_${field.key}`"
              v-model="profileValues[field.key]"
              :disabled="!canInteract || field.readOnly"
              :label="t(field.label)"
              :name="`profile_${field.key}`"
              :options="field.options"
              :placeholder="t('Select an option')"
              :show-required-marker="field.required"
            />

            <Fieldset
              v-else-if="field.type === 'multiselect'"
              :legend="field.required ? `${t(field.label)} *` : t(field.label)"
            >
              <BaseCheckbox
                v-for="option in field.options"
                :id="`profile_${field.key}_${option.value}`"
                :key="option.value"
                :disabled="!canInteract || field.readOnly"
                :label="option.label"
                :model-value="isProfileMultiSelected(field, option.value)"
                :name="`profile_${field.key}[]`"
                @update:model-value="toggleProfileMultiValue(field, option.value, $event)"
              />
            </Fieldset>

            <BaseTextArea
              v-else-if="field.type === 'textarea'"
              :id="`profile_${field.key}`"
              v-model="profileValues[field.key]"
              :disabled="!canInteract || field.readOnly"
              :label="field.label"
              :name="`profile_${field.key}`"
              rows="3"
            />

            <BaseInputText
              v-else
              :id="`profile_${field.key}`"
              v-model="profileValues[field.key]"
              :disabled="!canInteract || field.readOnly"
              :label="t(field.label)"
              :name="`profile_${field.key}`"
              :show-required-marker="field.required"
              :type="field.inputType || 'text'"
            />

            <p
              v-if="field.readOnly"
              class="text-xs text-gray-90"
            >
              {{ t("This profile field is read-only.") }}
            </p>
            <p
              v-if="field.helpText"
              class="text-xs text-gray-90"
            >
              {{ field.helpText }}
            </p>
            <p
              v-if="profileValidation[field.key]?.$error"
              class="text-error"
              data-validation-error
            >
              {{ profileValidation[field.key].$errors[0].$message }}
            </p>
          </div>
        </div>
      </div>

      <BaseMessage
        v-if="isAnswered && !canSubmit"
        type="info"
      >
        {{ t("You already filled this survey.") }}
      </BaseMessage>

      <div class="flex flex-col gap-2 rounded-xl border border-gray-20 bg-white p-4 text-sm text-gray-90 md:flex-row md:items-center md:justify-between">
        <span>{{ t("Page") }} {{ currentPageIndex + 1 }} / {{ totalPages }}</span>
        <span v-if="survey.anonymous">{{ t("Anonymous") }}</span>
      </div>

      <div class="space-y-4">
        <article
          v-for="(question, index) in currentVisibleQuestions"
          :key="question.iid"
          class="rounded-2xl border border-gray-20 bg-white p-6 shadow-sm"
        >
          <div class="mb-4 flex items-start gap-3">
            <BaseIcon
              :icon="questionTypeIcon(question.type)"
              size="small"
            />
            <div class="min-w-0 flex-1">
              <h2 class="text-lg font-semibold text-gray-90">
                <span v-if="survey.displayQuestionNumber">{{ questionNumber(question, index) }}. </span>
                <span dir="auto">{{ displayText(question.question, t("Untitled")) }}</span>
                <span
                  v-if="question.isRequired"
                  class="form_required"
                >*</span>
              </h2>
              <p
                v-if="displayText(question.comment)"
                class="mt-1 text-sm text-gray-90"
              >
                {{ displayText(question.comment) }}
              </p>
            </div>
          </div>

          <div v-if="question.type === 'personality_agreement'" class="grid gap-4 md:grid-cols-2">
            <BaseSelect
              :id="`question_${question.iid}_most`"
              :disabled="!canInteract"
              :label="t('Most like me')"
              :model-value="String(agreementValue(question, 'most'))"
              :name="`question_${question.iid}_most`"
              :options="optionChoices(question, String)"
              :placeholder="t('Select an option')"
              @update:model-value="setAgreementValue(question, 'most', $event)"
            />
            <BaseSelect
              :id="`question_${question.iid}_least`"
              :disabled="!canInteract"
              :label="t('Least like me')"
              :model-value="String(agreementValue(question, 'least'))"
              :name="`question_${question.iid}_least`"
              :options="optionChoices(question, String)"
              :placeholder="t('Select an option')"
              @update:model-value="setAgreementValue(question, 'least', $event)"
            />
          </div>

          <div v-else-if="question.type === 'personality_order'" class="space-y-2">
            <p class="text-xs text-gray-90">{{ t('Use the arrows to rank these options from most to least preferred.') }}</p>
            <div
              v-for="(option, index) in rankedOptions(question)"
              :key="option.iid"
              class="flex items-center gap-3 rounded-lg border border-gray-20 px-3 py-2"
            >
              <span class="w-6 font-semibold">{{ index + 1 }}.</span>
              <span class="flex-1">{{ displayText(option.text, option.label) }}</span>
              <BaseButton
                :disabled="!canInteract || index === 0"
                :label="t('Move up')"
                icon="up"
                only-icon
                type="secondary-text"
                @click="moveRankedOption(question, index, -1)"
              />
              <BaseButton
                :disabled="!canInteract || index === question.options.length - 1"
                :label="t('Move down')"
                icon="down"
                only-icon
                type="secondary-text"
                @click="moveRankedOption(question, index, 1)"
              />
            </div>
          </div>

          <div v-else-if="question.type === 'personality_scale'" class="space-y-3">
            <div
              v-for="option in question.options"
              :key="option.iid"
              class="md:w-96"
            >
              <BaseSelect
                :id="`question_${question.iid}_${option.iid}`"
                allow-clear
                :disabled="!canInteract"
                :label="displayText(option.text, option.label)"
                :model-value="String(scoreValue(question, option))"
                :name="`question_${question.iid}_${option.iid}`"
                :options="valueChoices([1, 2, 3, 4, 5])"
                :placeholder="t('Select rating')"
                @update:model-value="setScoreValue(question, option, $event ?? '')"
              />
            </div>
          </div>

          <div v-else-if="['yesno', 'multiplechoice', 'selectivedisplay', 'personality_choice'].includes(question.type)">
            <div :class="question.display === 'horizontal' ? 'flex flex-wrap gap-4' : 'space-y-2'">
              <BaseRadioButton
                v-for="option in question.options"
                :id="`question_${question.iid}_${option.iid}`"
                :key="option.iid"
                v-model="answers[String(question.iid)]"
                :disabled="!canInteract"
                :label="displayText(option.text, option.label)"
                :name="`question_${question.iid}`"
                :value="option.iid"
              />
            </div>
          </div>

          <div v-else-if="question.type === 'multiplechoiceother'">
            <div :class="question.display === 'horizontal' ? 'flex flex-wrap gap-4' : 'space-y-2'">
              <BaseRadioButton
                v-for="option in question.options"
                :id="`question_${question.iid}_${option.iid}`"
                :key="option.iid"
                v-model="answers[String(question.iid)]"
                :disabled="!canInteract"
                :label="option.isOther ? t('Other') : displayText(option.text, option.label)"
                :name="`question_${question.iid}`"
                :value="option.iid"
              />
            </div>
            <BaseInputText
              v-if="isOtherSelected(question)"
              :id="`other_question_${question.iid}`"
              v-model="otherAnswers[String(question.iid)]"
              class="mt-3"
              :disabled="!canInteract"
              :label="t('Please specify')"
              :name="`other_question_${question.iid}`"
            />
          </div>

          <div v-else-if="question.type === 'multipleresponse'">
            <div :class="question.display === 'horizontal' ? 'flex flex-wrap gap-4' : 'space-y-2'">
              <BaseCheckbox
                v-for="option in question.options"
                :id="`question_${question.iid}_${option.iid}`"
                :key="option.iid"
                :disabled="!canInteract"
                :label="displayText(option.text, option.label)"
                :model-value="isChecked(question, option)"
                :name="`question_${question.iid}[]`"
                @update:model-value="toggleMultipleAnswer(question, option, $event)"
              />
            </div>
          </div>

          <div
            v-else-if="question.type === 'dropdown' || question.type === 'percentage'"
            class="md:w-96"
          >
            <BaseSelect
              :id="`question_${question.iid}`"
              v-model="answers[String(question.iid)]"
              :disabled="!canInteract"
              :label="t('Answer')"
              :name="`question_${question.iid}`"
              :options="optionChoices(question)"
              :placeholder="t('Select an option')"
            />
          </div>

          <div v-else-if="question.type === 'score'">
            <div class="space-y-3">
              <div
                v-for="option in question.options"
                :key="option.iid"
                class="md:w-96"
              >
                <BaseSelect
                  :id="`question_${question.iid}_${option.iid}`"
                  allow-clear
                  :disabled="!canInteract"
                  :label="displayText(option.text, option.label)"
                  :model-value="String(scoreValue(question, option))"
                  :name="`question_${question.iid}_${option.iid}`"
                  :options="valueChoices(scoreOptions(question))"
                  @update:model-value="setScoreValue(question, option, $event ?? '')"
                />
              </div>
            </div>
          </div>

          <BaseTextArea
            v-else-if="question.type === 'open' || question.type === 'comment'"
            :id="`question_${question.iid}`"
            v-model="answers[String(question.iid)]"
            :disabled="!canInteract"
            label="Answer"
            :name="`question_${question.iid}`"
            rows="5"
          />

          <BaseMessage
            v-else
            type="info"
          >
            {{ t("This question type is not supported in the modern survey view.") }}
          </BaseMessage>

          <p
            v-if="answerValidation[String(question.iid)]?.$error"
            class="mt-2 text-error"
            data-validation-error
          >
            {{ answerValidation[String(question.iid)].$errors[0].$message }}
          </p>
        </article>
      </div>

      <div class="flex flex-wrap justify-between gap-2 border-t border-gray-20 pt-4">
        <BaseButton
          v-if="canGoBack"
          :label="t('Previous')"
          icon="back"
          type="tertiary-alternative"
          @click="goToPreviousPage"
        />
        <span v-else />

        <div class="flex flex-wrap gap-2">
          <BaseButton
            v-if="canGoNext"
            :label="t('Next')"
            icon="next"
            type="primary"
            @click="goToNextPage"
          />
          <BaseButton
            v-else
            :disabled="previewMode || !canSubmit"
            :is-loading="isSaving"
            :label="previewMode ? t('Preview only') : t('Submit answers')"
            icon="save"
            is-submit
            type="success"
          />
        </div>
      </div>
    </form>
  </section>
</template>

<script setup>
import { computed, nextTick, onMounted, ref } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute, useRouter } from "vue-router"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseCheckbox from "../../components/basecomponents/BaseCheckbox.vue"
import BaseIcon from "../../components/basecomponents/BaseIcon.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseMessage from "../../components/basecomponents/BaseMessage.vue"
import BaseRadioButton from "../../components/basecomponents/BaseRadioButton.vue"
import BaseSelect from "../../components/basecomponents/BaseSelect.vue"
import BaseTextArea from "../../components/basecomponents/BaseTextArea.vue"
import Fieldset from "primevue/fieldset"
import useVuelidate from "@vuelidate/core"
import { helpers } from "@vuelidate/validators"
import PersonalityProfileChart from "../../components/survey/PersonalityProfileChart.vue"
import { useTranslatedHtml } from "../../composables/useTranslatedHtml"
import surveyService from "../../services/surveyService"
import { useNotification } from "../../composables/notification"

const { t } = useI18n()
const { showErrorNotification, showSuccessNotification } = useNotification()
const route = useRoute()
const router = useRouter()
const { displayTranslatedHtml } = useTranslatedHtml()

const survey = ref({})
const questions = ref([])
const pages = ref([[]])
const answers = ref({})
const otherAnswers = ref({})
const profileFields = ref([])
const personalityProfile = ref([])
const profileValues = ref({})
const settings = ref({})
const canSubmit = ref(false)
const isAnswered = ref(false)
const isFinished = ref(false)
const message = ref("")
const isLoading = ref(false)
const isSaving = ref(false)
const currentPageIndex = ref(0)

const surveyId = computed(() => Number(route.params.surveyId || 0))
const previewMode = computed(() => route.name === "SurveyPreview" || route.query.preview === "1")
const isLearningPathContext = computed(() => {
  const origin = String(getQueryValue(route.query.origin) || "")
  const returnToLp = String(getQueryValue(route.query.returnToLp) || "")

  return (
    origin === "learnpath" ||
    returnToLp === "1" ||
    Boolean(getQueryValue(route.query.lp_id)) ||
    Boolean(getQueryValue(route.query.lpItemId || route.query.lp_item_id))
  )
})
const isPublicAnswerContext = computed(() => {
  return (
    Boolean(getQueryValue(route.query.invitationCode || route.query.invitationcode)) ||
    Boolean(getQueryValue(route.query.publicCid)) ||
    Boolean(getQueryValue(route.query.publicSid)) ||
    Boolean(getQueryValue(route.query.publicGid))
  )
})
const showBackToSurveyList = computed(() => {
  return !isLearningPathContext.value && !isPublicAnswerContext.value
})
const canInteract = computed(() => previewMode.value || canSubmit.value)
const totalPages = computed(() => Math.max(1, pages.value.length))
const currentQuestionIds = computed(() => pages.value[currentPageIndex.value] || [])
const currentQuestions = computed(() => questions.value.filter((question) => currentQuestionIds.value.includes(Number(question.iid))))
const currentVisibleQuestions = computed(() => currentQuestions.value.filter((question) => isQuestionVisible(question)))

const profileRules = computed(() => {
  if (previewMode.value || currentPageIndex.value !== 0) {
    return {}
  }

  return Object.fromEntries(
    profileFields.value
      .filter((field) => field.required)
      .map((field) => [
        field.key,
        {
          required: helpers.withMessage(t("Required field"), (value) =>
            Array.isArray(value) ? value.length > 0 : String(value ?? "").trim() !== "",
          ),
        },
      ]),
  )
})
const profileValidation = useVuelidate(profileRules, profileValues)

const answerRules = computed(() => {
  if (previewMode.value) {
    return {}
  }

  return Object.fromEntries(
    currentVisibleQuestions.value
      .filter((question) => isMandatoryQuestionType(question.type) && question.isRequired)
      .map((question) => [
        String(question.iid),
        {
          required: helpers.withMessage(
            t("Required field"),
            (value) =>
              hasAnswerValue(question.type, value) ||
              ("multiplechoiceother" === question.type &&
                String(otherAnswers.value[String(question.iid)] || "").trim() !== ""),
          ),
        },
      ]),
  )
})
const answerValidation = useVuelidate(answerRules, answers)
const canGoNext = computed(() => currentPageIndex.value < totalPages.value - 1)
const canGoBack = computed(() => settings.value.backwardsEnabled && currentPageIndex.value > 0)

function getQueryValue(value) {
  return Array.isArray(value) ? value[0] : value
}

function getContextParams() {
  return {
    cid: getQueryValue(route.query.cid),
    sid: getQueryValue(route.query.sid),
    gid: getQueryValue(route.query.gid),
    publicCid: getQueryValue(route.query.publicCid),
    publicSid: getQueryValue(route.query.publicSid),
    publicGid: getQueryValue(route.query.publicGid),
    invitationCode: getQueryValue(route.query.invitationCode || route.query.invitationcode),
    lpItemId: getQueryValue(route.query.lpItemId || route.query.lp_item_id),
    lp_id: getQueryValue(route.query.lp_id),
    origin: getQueryValue(route.query.origin),
    type: getQueryValue(route.query.type),
    returnToLp: getQueryValue(route.query.returnToLp),
    embedded: getQueryValue(route.query.embedded),
    preview: previewMode.value ? 1 : undefined,
  }
}

function buildListRoute() {
  return {
    name: "SurveyList",
    params: { node: route.params.node },
    query: {
      ...getContextParams(),
      invitationCode: undefined,
      preview: undefined,
    },
  }
}

function buildConfigureRoute() {
  return {
    name: "SurveyEdit",
    params: {
      node: route.params.node,
      surveyId: surveyId.value,
    },
    query: {
      ...getContextParams(),
      invitationCode: undefined,
      preview: undefined,
    },
  }
}

function normalizeResponse(data) {
  survey.value = data.survey || {}
  questions.value = Array.isArray(data.questions) ? data.questions : []
  pages.value = Array.isArray(data.pages) && data.pages.length ? data.pages : [[]]
  settings.value = data.settings || {}
  canSubmit.value = true === data.canSubmit
  isAnswered.value = true === data.isAnswered
  isFinished.value = true === data.isFinished
  message.value = data.message || ""
  answers.value = data.answers || {}
  for (const question of questions.value) {
    if (question.type === "personality_order" && !Array.isArray(answers.value[String(question.iid)])) {
      answers.value[String(question.iid)] = question.options.map((option) => Number(option.iid))
    }
  }
  otherAnswers.value = extractOtherAnswers(data.answers || {})
  personalityProfile.value = Array.isArray(data.personalityProfile) ? data.personalityProfile : []
  profileFields.value = Array.isArray(data.profileFields) ? data.profileFields : []
  profileValues.value = buildProfileValues(profileFields.value)
}

function buildProfileValues(fields) {
  const values = {}
  fields.forEach((field) => {
    values[field.key] = field.value ?? (field.type === "multiselect" ? [] : "")
  })

  return values
}

function isProfileMultiSelected(field, value) {
  const values = Array.isArray(profileValues.value[field.key]) ? profileValues.value[field.key].map(String) : []

  return values.includes(String(value))
}

function toggleProfileMultiValue(field, value, checked) {
  const currentValues = Array.isArray(profileValues.value[field.key]) ? [...profileValues.value[field.key]].map(String) : []
  const stringValue = String(value)

  if (checked && !currentValues.includes(stringValue)) {
    currentValues.push(stringValue)
  }

  if (!checked) {
    const index = currentValues.indexOf(stringValue)
    if (index >= 0) {
      currentValues.splice(index, 1)
    }
  }

  profileValues.value[field.key] = currentValues
}

function extractOtherAnswers(values) {
  const items = {}
  Object.entries(values).forEach(([key, value]) => {
    if (key.startsWith("other_")) {
      items[key.replace("other_", "")] = value
    }
  })

  return items
}

async function loadSurvey() {
  isLoading.value = true

  try {
    const data = await surveyService.getSurveyAnswer(getContextParams(), surveyId.value)
    normalizeResponse(data)
  } catch (error) {
    const backendMessage = error?.response?.data?.detail || error?.response?.data?.error || ""

    if (String(backendMessage).includes("Meeting poll answers must be opened in the meeting view")) {
      await router.replace({
        name: "SurveyMeeting",
        params: {
          node: route.params.node,
          surveyId: surveyId.value,
        },
        query: {
          ...getContextParams(),
          preview: previewMode.value ? 1 : undefined,
        },
      })

      return
    }

    console.error("Error loading survey answer form", error)
    showErrorNotification(backendMessage || t("Could not load survey"))
  } finally {
    isLoading.value = false
  }
}

function displayText(value, fallback = "") {
  if (!value) {
    return fallback
  }

  const textarea = document.createElement("textarea")
  textarea.innerHTML = displayTranslatedHtml(String(value)).replace(/<[^>]*>/g, " ")

  return textarea.value.replace(/\s+/g, " ").trim() || fallback
}

function questionNumber(question, index) {
  const globalIndex = questions.value.findIndex((item) => Number(item.iid) === Number(question.iid))

  return globalIndex >= 0 ? globalIndex + 1 : index + 1
}

function isQuestionVisible(question) {
  const parentQuestionId = Number(question.parentQuestionId || 0)
  const parentOptionId = Number(question.parentOptionId || 0)
  if (parentQuestionId <= 0 || parentOptionId <= 0) {
    return true
  }

  const parentAnswer = answers.value[String(parentQuestionId)]
  if (Array.isArray(parentAnswer)) {
    return parentAnswer.map(Number).includes(parentOptionId)
  }

  if (parentAnswer && typeof parentAnswer === "object") {
    return Object.prototype.hasOwnProperty.call(parentAnswer, String(parentOptionId))
  }

  return Number(parentAnswer || 0) === parentOptionId
}

function isChecked(question, option) {
  const value = answers.value[String(question.iid)]

  return Array.isArray(value) && value.map(Number).includes(Number(option.iid))
}

function toggleMultipleAnswer(question, option, checked) {
  const questionId = String(question.iid)
  const values = Array.isArray(answers.value[questionId]) ? [...answers.value[questionId]].map(Number) : []
  const optionId = Number(option.iid)

  if (checked && !values.includes(optionId)) {
    values.push(optionId)
  }

  if (!checked) {
    const index = values.indexOf(optionId)
    if (index >= 0) {
      values.splice(index, 1)
    }
  }

  answers.value[questionId] = values
}

/**
 * Build the select options of a question from its answer options.
 *
 * @param {Object} question
 * @param {Function} [toValue] Converts each option id (e.g. String to match string values).
 * @returns {Array<{label: string, value: *}>}
 */
function optionChoices(question, toValue = (id) => id) {
  return question.options.map((option) => ({
    label: displayText(option.text, option.label),
    value: toValue(option.iid),
  }))
}

/**
 * Build select options whose label and value are the same string.
 *
 * @param {Array<number|string>} values
 * @returns {Array<{label: string, value: string}>}
 */
function valueChoices(values) {
  return values.map((value) => ({ label: String(value), value: String(value) }))
}

function agreementValue(question, key) {
  return answers.value[String(question.iid)]?.[key] || ""
}

function setAgreementValue(question, key, value) {
  const questionId = String(question.iid)
  const previous = answers.value[questionId] || {}
  answers.value[questionId] = { ...previous, [key]: Number(value || 0) }
}

function rankedOptions(question) {
  const currentOrder = answers.value[String(question.iid)]
  if (!Array.isArray(currentOrder) || currentOrder.length !== question.options.length) {
    return question.options
  }
  const mapping = Object.fromEntries(question.options.map((option) => [option.iid, option]))
  return currentOrder.map((id) => mapping[Number(id)]).filter(Boolean)
}

function moveRankedOption(question, index, offset) {
  const options = rankedOptions(question).map((option) => Number(option.iid))
  const target = index + offset
  if (target < 0 || target >= options.length) return
  const previous = options[index]
  options[index] = options[target]
  options[target] = previous
  answers.value[String(question.iid)] = options
}

function scoreValue(question, option) {
  const questionId = String(question.iid)
  const values = answers.value[questionId] || {}

  return values[String(option.iid)] || ""
}

function setScoreValue(question, option, value) {
  const questionId = String(question.iid)
  const values = { ...(answers.value[questionId] || {}) }

  if (String(value) === "") {
    delete values[String(option.iid)]
  } else {
    values[String(option.iid)] = value
  }

  answers.value[questionId] = values
}

function scoreOptions(question) {
  const maxValue = Math.max(1, Number(question.maxValue || 5))

  return Array.from({ length: maxValue }, (_, index) => index + 1)
}

function isOtherSelected(question) {
  const selectedOptionId = Number(answers.value[String(question.iid)] || 0)
  const selectedOption = question.options.find((option) => Number(option.iid) === selectedOptionId)

  return true === selectedOption?.isOther
}

function isMandatoryQuestionType(type) {
  return ["yesno", "multiplechoice", "personality_choice", "personality_agreement", "personality_scale", "personality_order"].includes(type)
}

/**
 * Validate the profile fields and the mandatory questions of the current page,
 * and scroll to the first error.
 *
 * @returns {Promise<boolean>} True when the page is valid.
 */
async function validateCurrentPage() {
  const results = await Promise.all([profileValidation.value.$validate(), answerValidation.value.$validate()])

  if (results.every(Boolean)) {
    profileValidation.value.$reset()
    answerValidation.value.$reset()

    return true
  }

  await nextTick()
  document.querySelector("[data-validation-error]")?.scrollIntoView({ behavior: "smooth", block: "center" })

  return false
}

function hasAnswerValue(type, value) {
  if (type === "pagebreak") {
    return true
  }

  if (type === "open" || type === "comment") {
    return value !== undefined && value !== null && String(value).trim() !== ""
  }

  if (type === "multipleresponse") {
    return Array.isArray(value) && value.length > 0
  }

  if (type === "personality_agreement") {
    return value && Number(value.most || 0) > 0 && Number(value.least || 0) > 0 && Number(value.most) !== Number(value.least)
  }

  if (type === "personality_scale") {
    return value && typeof value === "object" && Object.values(value).some((rating) => Number(rating || 0) > 0)
  }

  if (type === "personality_order") {
    return Array.isArray(value) && value.length > 1
  }

  if (type === "score") {
    return value && typeof value === "object" && Object.values(value).some((score) => Number(score || 0) > 0)
  }

  return value !== undefined && value !== null && String(value).trim() !== "" && Number(value || 0) !== 0
}

async function goToNextPage() {
  if (!(await validateCurrentPage())) {
    return
  }

  currentPageIndex.value += 1
  window.scrollTo({ top: 0, behavior: "smooth" })
}

function goToPreviousPage() {
  if (!canGoBack.value) {
    return
  }

  currentPageIndex.value -= 1
  window.scrollTo({ top: 0, behavior: "smooth" })
}

async function submitSurvey() {

  if (previewMode.value || !canSubmit.value) {
    return
  }

  if (!(await validateAllPages())) {
    return
  }

  isSaving.value = true

  try {
    const data = await surveyService.submitSurveyAnswer(
      {
        answers: answers.value,
        otherAnswers: otherAnswers.value,
        profileValues: profileValues.value,
      },
      getContextParams(),
      surveyId.value,
    )
    normalizeResponse(data)
    showSuccessNotification(t("Survey completed"))
    if (isLearningPathContext.value && window.parent !== window) {
      window.parent.postMessage({ type: "chamilo:learning-path:refresh" }, window.location.origin)
    }
  } catch (error) {
    console.error("Error submitting survey answers", error)
    showErrorNotification(error?.response?.data?.detail || t("Could not save survey answers"))
  } finally {
    isSaving.value = false
  }
}

async function validateAllPages() {
  for (let pageIndex = 0; pageIndex < pages.value.length; pageIndex++) {
    currentPageIndex.value = pageIndex
    // The validation rules follow the current page.
    await nextTick()
    if (!(await validateCurrentPage())) {
      return false
    }
  }

  return true
}

function questionTypeIcon(type) {
  switch (type) {
    case "yesno":
    case "selectivedisplay":
    case "personality_choice":
    case "personality_agreement":
    case "personality_scale":
    case "personality_order":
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
    default:
      return "edit"
  }
}

onMounted(loadSurvey)
</script>
