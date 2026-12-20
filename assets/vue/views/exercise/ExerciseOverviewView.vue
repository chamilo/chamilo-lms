<template>
  <section class="space-y-6">
    <SectionHeader
      v-if="!isLearnpathContext"
      :title="t('Tests')"
    >
      <div class="exercise-overview-toolbar flex flex-wrap items-center gap-1">
        <BaseButton
          :label="t('Return to exercises list')"
          :route="{ name: 'ExerciseList', params: route.params, query: getContextParams() }"
          icon="back"
          only-icon
          size="small"
          type="tertiary-alternative-text"
        />
        <BaseButton
          v-if="overview.canManage"
          :label="t('Edit')"
          :route="{ name: 'ExerciseEdit', params: route.params, query: getContextParams() }"
          icon="edit"
          only-icon
          size="small"
          type="secondary-text"
        />
        <BaseButton
          v-if="overview.canReport"
          :label="t('Results and feedback')"
          :route="{ name: 'ExerciseReport', params: route.params, query: getContextParams() }"
          icon="tracking"
          only-icon
          size="small"
          type="primary-text"
        />
      </div>
    </SectionHeader>

    <div
      v-if="errorMessage"
      class="rounded-xl border border-danger-border bg-danger-light p-4 text-sm text-danger"
    >
      {{ errorMessage }}
    </div>

    <div
      v-if="isLoading"
      class="rounded-xl border border-gray-20 bg-white p-6 text-sm text-gray-90 shadow-sm"
    >
      {{ t("Loading") }}
    </div>

    <template v-else>
      <article class="exercise-overview rounded-xl border border-gray-20 bg-white p-6 shadow-sm">
        <div class="flex flex-col gap-4 md:flex-row md:items-start md:justify-between">
          <div class="space-y-3">
            <div class="flex items-center gap-3">
              <span
                :class="chamiloIconToClass['multiple-marked']"
                class="ch-tool-icon-gradient text-3xl"
                aria-hidden="true"
              />
              <h1 class="text-2xl font-semibold text-gray-90">
                {{ displayText(overview.title, t("Untitled")) }}
              </h1>
            </div>
            <div
              v-if="hasHtmlContent(overview.description)"
              class="exercise-overview-html max-w-4xl text-sm text-gray-90"
              dir="auto"
              v-html="displayTranslatedHtml(overview.description)"
            />
            <div class="flex flex-wrap gap-3 text-xs font-medium text-gray-90">
              <span>{{ t("Questions") }}: {{ overview.questionCount || 0 }}</span>
              <span>{{ t("Total score") }}: {{ formatScore(overview.maxScore) }}</span>
              <span v-if="overview.oneQuestionPerPage">{{ t("One question per page") }}</span>
              <span v-if="overview.duration">{{ t("Duration") }}: {{ t("{0} min", [overview.duration]) }}</span>
            </div>
          </div>
          <div class="flex flex-wrap gap-2">
            <span :class="['rounded-full px-3 py-1 text-xs font-semibold', availabilityBadgeClass(overview.availabilityStatus)]">
              {{ availabilityLabel(overview.availabilityStatus) }}
            </span>
            <span
              v-if="!overview.visible"
              class="rounded-full bg-gray-10 px-3 py-1 text-xs font-semibold text-gray-90"
            >
              {{ t("Hidden") }}
            </span>
          </div>
        </div>
      </article>

      <div
        v-if="overview.notice"
        :class="overviewAlertClass('info')"
      >
        {{ t(overview.notice) }}
      </div>

      <section
        v-if="overview.accessConditions"
        id="exercise-access-conditions"
        class="space-y-3"
      >
        <div
          v-if="!overview.accessConditions.timeRequirementMet"
          :class="overviewAlertClass('warning')"
        >
          <p>
            {{
              t("You must spend {0} more in this course before starting this test.", [
                formatMinutes(overview.accessConditions.remainingMinutes),
              ])
            }}
          </p>
          <p class="mt-1 font-normal">
            {{
              t("Time spent in the course: {0} of {1}", [
                formatMinutes(overview.accessConditions.spentMinutes),
                formatMinutes(overview.accessConditions.requiredMinutes),
              ])
            }}
          </p>
        </div>

        <div
          v-if="!overview.accessConditions.userIdentifierPresent"
          class="space-y-3 rounded-xl border border-warning-border bg-warning-light p-4 text-sm"
        >
          <p class="font-medium text-warning">
            {{ t("Your {0} is required to start this test.", [overview.accessConditions.userIdentifierLabel]) }}
          </p>
          <template v-if="overview.accessConditions.allowUserIdentifierOptOut && !userIdentifierAccepted">
            <p
              v-if="overview.accessConditions.userIdentifierOptOutPrompt"
              class="text-gray-90"
            >
              {{ overview.accessConditions.userIdentifierOptOutPrompt }}
            </p>
            <div class="flex flex-wrap gap-2">
              <BaseButton
                :label="t('Yes')"
                icon="check"
                size="normal"
                type="primary"
                @click="userIdentifierAccepted = true"
              />
              <BaseButton
                :disabled="isSavingUserIdentifier"
                :label="t('No')"
                icon="close"
                size="normal"
                type="tertiary-alternative"
                @click="saveUserIdentifier(USER_IDENTIFIER_OPT_OUT_VALUE)"
              />
            </div>
          </template>
          <div
            v-else
            class="flex flex-wrap items-end gap-2"
          >
            <div class="flex flex-col gap-1">
              <label
                class="font-medium text-gray-90"
                for="exercise-user-identifier"
              >
                {{ overview.accessConditions.userIdentifierLabel }}
              </label>
              <input
                id="exercise-user-identifier"
                v-model.trim="userIdentifier"
                :placeholder="t('Digits only')"
                class="rounded-md border border-gray-25 px-3 py-2"
                inputmode="numeric"
                pattern="[0-9]*"
                type="text"
                @keyup.enter="saveUserIdentifier(userIdentifier)"
              />
            </div>
            <BaseButton
              :disabled="isSavingUserIdentifier"
              :label="t('Save')"
              icon="save"
              size="normal"
              type="primary"
              @click="saveUserIdentifier(userIdentifier)"
            />
          </div>
          <p
            v-if="userIdentifierError"
            class="font-medium text-danger"
          >
            {{ userIdentifierError }}
          </p>
        </div>
      </section>

      <div
        v-if="overview.maxAttempt > 0"
        :class="overviewAlertClass(overview.attemptLimitReached ? 'danger' : 'info')"
      >
        {{ t("Attempts") }}: {{ overview.currentUserAttemptCount || 0 }} / {{ overview.maxAttempt || 0 }}
      </div>

      <div
        v-if="overview.canStart"
        class="rounded-xl border border-gray-20 bg-white p-5 shadow-sm"
      >
        <div class="flex flex-wrap items-center gap-2">
          <BaseButton
            v-if="overview.browserCheckEnabled"
            :disabled="isCheckingBrowser"
            :label="isCheckingBrowser ? t('Loading') : t('Test your browser')"
            icon="sync"
            size="normal"
            :type="browserCheckButtonType"
            @click="testBrowser"
          />
          <BaseButton
            :disabled="isStartingAttempt"
            :label="isStartingAttempt ? t('Starting') : t(overview.startButtonLabel || 'Start test')"
            icon="play-box-outline"
            size="normal"
            type="success"
            @click="startAndOpenPlayer"
          />
        </div>
        <p
          v-if="browserCheckMessage"
          :class="[
            'mt-3 text-sm font-medium',
            browserCheckStatus === 'success' ? 'text-success' : 'text-danger',
          ]"
        >
          {{ browserCheckMessage }}
        </p>
      </div>

      <section
        v-if="overview.showAttemptsTable"
        class="rounded-xl border border-gray-20 bg-white p-5 shadow-sm"
      >
        <h2 class="mb-4 text-base font-semibold text-gray-90">{{ t("Attempt history") }}</h2>
        <BaseTable
          :values="overview.currentUserAttempts"
          :total-items="overview.currentUserAttempts.length"
          data-key="attemptId"
          :text-for-empty="t('No attempts yet')"
        >
          <Column
            :header="t('Attempt')"
            field="number"
          >
            <template #body="{ data }">
              {{ data.number }}
            </template>
          </Column>
          <Column :header="t('Start date')">
            <template #body="{ data }">
              {{ formatDate(data.startDate) }}
            </template>
          </Column>
          <Column v-if="overview.currentUserAttempts.some((attempt) => attempt.userIp)" :header="t('IP')">
            <template #body="{ data }">
              {{ data.userIp || "-" }}
            </template>
          </Column>
          <Column
            v-if="overview.showScoreColumn"
            :header="t('Score')"
          >
            <template #body="{ data }">
              {{ formatScore(data.score) }} / {{ formatScore(data.maxScore) }}
            </template>
          </Column>
          <Column
            v-if="overview.showDetailsColumn"
            :header="t('Details')"
          >
            <template #body="{ data }">
              <div class="flex flex-wrap items-center gap-2">
                <BaseButton
                  :label="t('Show')"
                  :route="{
                    name: 'ExerciseResult',
                    params: { ...route.params, exerciseId: getExerciseId(), attemptId: data.attemptId },
                    query: getContextParams(),
                  }"
                  icon="information"
                  size="small"
                  type="tertiary-alternative"
                />
                <span
                  v-if="data.showValidationStatus"
                  :class="[
                    'rounded-full px-2 py-0.5 text-xs font-semibold',
                    data.revised ? 'bg-success-light text-success' : 'bg-info-light text-info',
                  ]"
                >
                  {{ data.revised ? t("Validated") : t("Not validated") }}
                </span>
              </div>
            </template>
          </Column>
        </BaseTable>
      </section>
    </template>
  </section>
</template>

<script setup>
import { computed, onMounted, onUpdated, reactive, ref, watch } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute, useRouter } from "vue-router"
import { useTranslatedHtml } from "../../composables/useTranslatedHtml"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import { chamiloIconToClass } from "../../components/basecomponents/ChamiloIcons"
import exerciseService from "../../services/exerciseService"
import { markInlineTextImages } from "../../utils/inlineTextImages"
import { usePlatformConfig } from "../../store/platformConfig"
import { useStudentViewRefresh } from "../../composables/useStudentViewRefresh"
import SectionHeader from "../../components/layout/SectionHeader.vue"

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const { displayTranslatedHtml } = useTranslatedHtml()
const platformConfig = usePlatformConfig()

const isLoading = ref(false)
const isStartingAttempt = ref(false)
const isCheckingBrowser = ref(false)
const browserCheckStatus = ref("idle")
const browserCheckMessage = ref("")
const errorMessage = ref("")
const USER_IDENTIFIER_OPT_OUT_VALUE = "NONE"
const userIdentifier = ref("")
const userIdentifierAccepted = ref(false)
const userIdentifierError = ref("")
const isSavingUserIdentifier = ref(false)
const overview = reactive({
  exerciseId: 0,
  title: "",
  description: "",
  visible: false,
  categoryTitle: "",
  questionCount: 0,
  attemptCount: 0,
  currentUserAttemptCount: 0,
  currentUserAttempts: [],
  averageScore: 0,
  maxScore: 0,
  passPercentage: 0,
  startTime: null,
  endTime: null,
  duration: null,
  maxAttempt: 0,
  feedbackType: 0,
  resultsDisabled: 0,
  oneQuestionPerPage: false,
  randomAnswers: false,
  random: 0,
  randomByCategory: 0,
  canManage: false,
  canOpen: false,
  canStart: false,
  canReport: false,
  browserCheckEnabled: false,
  availabilityStatus: "open",
  showAttemptsTable: false,
  showScoreColumn: false,
  showDetailsColumn: false,
  attemptLimitReached: false,
  startButtonLabel: "Start test",
  notice: "",
  accessConditions: null,
})

function getQueryValue(value) {
  const normalizedValue = Array.isArray(value) ? value[0] : value

  if (typeof normalizedValue === "string" && normalizedValue.includes("¬_multiple_attempt=")) {
    return normalizedValue.split("¬_multiple_attempt=")[0]
  }

  return normalizedValue
}

function addOptionalQueryParam(params, key) {
  const value = getQueryValue(route.query[key])
  if (value !== undefined && value !== null && value !== "") {
    params[key] = value
  }
}

function getContextParams() {
  const params = {
    cid: getQueryValue(route.query.cid),
    sid: getQueryValue(route.query.sid),
    gid: getQueryValue(route.query.gid),
  }

  addOptionalQueryParam(params, "origin")
  addOptionalQueryParam(params, "lp_init")
  addOptionalQueryParam(params, "learnpath_id")
  addOptionalQueryParam(params, "learnpath_item_id")
  addOptionalQueryParam(params, "learnpath_item_view_id")
  addOptionalQueryParam(params, "lp_id")
  addOptionalQueryParam(params, "item_id")
  addOptionalQueryParam(params, "node")
  addOptionalQueryParam(params, "type")
  addOptionalQueryParam(params, "returnToLp")
  addOptionalQueryParam(params, "embedded")
  addOptionalQueryParam(params, "gradebook")
  addOptionalQueryParam(params, "preview")
  addOptionalQueryParam(params, "attemptId")

  return params
}


function isEmbeddedInLearnpath() {
  if (typeof window === "undefined") {
    return false
  }

  try {
    if (window.parent && window.parent !== window) {
      const parentPath = window.parent.location?.pathname || ""
      const referrer = document.referrer || ""

      return parentPath.includes("/resources/lp/")
        || parentPath.includes("/main/lp/")
        || parentPath.includes("/main/newscorm/")
        || referrer.includes("/resources/lp/")
        || referrer.includes("/main/lp/")
        || referrer.includes("/main/newscorm/")
    }
  } catch (error) {
    return (document.referrer || "").includes("/resources/lp/")
      || (document.referrer || "").includes("/main/lp/")
      || (document.referrer || "").includes("/main/newscorm/")
  }

  return false
}

const isLearnpathContext = computed(() => {
  const origin = String(getQueryValue(route.query.origin) || "")

  return origin === "learnpath"
    || Boolean(getQueryValue(route.query.lp_init))
    || Boolean(getQueryValue(route.query.learnpath_id))
    || isEmbeddedInLearnpath()
})

const browserCheckButtonType = computed(() => {
  if (browserCheckStatus.value === "success") {
    return "success"
  }

  if (browserCheckStatus.value === "error") {
    return "danger"
  }

  return "secondary"
})

function getExerciseId() {
  return Number(getQueryValue(route.params.exerciseId) || 0)
}

function getRuntimeStartContextParams() {
  const params = { ...getContextParams() }

  if (
    overview.canManage &&
    !isLearnpathContext.value &&
    !platformConfig.isStudentViewActive &&
    !Object.prototype.hasOwnProperty.call(params, "preview")
  ) {
    params.preview = 1
  }

  return params
}

function buildPlayerQuery(startResponse = null, contextParams = null) {
  const query = { ...(contextParams || getContextParams()) }
  const attemptId = Number(startResponse?.attemptId || 0)

  if (attemptId > 0) {
    query.attemptId = attemptId
  }

  return query
}

async function openPlayer(startResponse = null, contextParams = null) {
  await router.push({
    name: "ExercisePlayer",
    params: route.params,
    query: buildPlayerQuery(startResponse, contextParams),
  })
}

function openLegacyRuntime(startResponse = null) {
  const overviewUrl = startResponse?.legacyUrls?.overview || startResponse?.legacyUrls?.exercise || ""
  if (overviewUrl && typeof window !== "undefined") {
    window.location.href = overviewUrl

    return true
  }

  return false
}

async function testBrowser() {
  const exerciseId = getExerciseId()
  if (exerciseId <= 0) {
    browserCheckStatus.value = "error"
    browserCheckMessage.value = t("Your browser could not be verified. Please try again, or try another browser or device before starting your test.")

    return
  }

  isCheckingBrowser.value = true
  browserCheckStatus.value = "idle"
  browserCheckMessage.value = ""

  try {
    const contextParams = getContextParams()
    const [firstCheckOk, secondCheckOk] = await Promise.all([
      exerciseService.checkExerciseBrowser(contextParams, exerciseId, false),
      exerciseService.checkExerciseBrowser(contextParams, exerciseId, true),
    ])

    if (firstCheckOk && secondCheckOk) {
      browserCheckStatus.value = "success"
      browserCheckMessage.value = t("Your browser has been verified. You can safely proceed.")

      return
    }

    browserCheckStatus.value = "error"
    browserCheckMessage.value = t("Your browser could not be verified. Please try again, or try another browser or device before starting your test.")
  } catch (error) {
    console.error("Error testing browser before exercise start", error)
    browserCheckStatus.value = "error"
    browserCheckMessage.value = t("Your browser could not be verified. Please try again, or try another browser or device before starting your test.")
  } finally {
    isCheckingBrowser.value = false
  }
}

async function startAndOpenPlayer() {
  const exerciseId = getExerciseId()
  if (exerciseId <= 0) {
    errorMessage.value = t("Invalid exercise")

    return
  }

  isStartingAttempt.value = true
  errorMessage.value = ""

  try {
    const runtimeContextParams = getRuntimeStartContextParams()
    const response = await exerciseService.startExerciseAttempt({ exerciseId }, runtimeContextParams, exerciseId)

    if (response?.success) {
      await openPlayer(response, runtimeContextParams)

      return
    }

    if (true === response?.usesLegacyRuntime && openLegacyRuntime(response)) {
      return
    }

    errorMessage.value = response?.message ? t(response.message) : t("Could not start the attempt")
  } catch (error) {
    console.error("Error starting exercise attempt from overview", error)
    errorMessage.value = t("Could not start the attempt")
  } finally {
    isStartingAttempt.value = false
  }
}

async function saveUserIdentifier(value) {
  if (value !== USER_IDENTIFIER_OPT_OUT_VALUE && !/^\d{3,}$/.test(value || "")) {
    userIdentifierError.value = t("Please enter at least 3 digits.")

    return
  }

  isSavingUserIdentifier.value = true
  userIdentifierError.value = ""

  try {
    const response = await exerciseService.saveExerciseUserIdentifier(value, getContextParams(), getExerciseId())
    if (!response?.success) {
      userIdentifierError.value = t("The value could not be saved.")

      return
    }

    userIdentifier.value = ""
    await loadOverview()
  } catch (error) {
    console.error("Error saving the user identifier required by the exercise", error)
    userIdentifierError.value = t("The value could not be saved.")
  } finally {
    isSavingUserIdentifier.value = false
  }
}

let loadOverviewToken = 0

async function loadOverview() {
  const exerciseId = getExerciseId()
  if (exerciseId <= 0) {
    errorMessage.value = t("Invalid exercise")

    return
  }

  const cid = getQueryValue(route.query.cid)
  if (!cid) {
    return
  }

  const token = ++loadOverviewToken
  isLoading.value = true
  errorMessage.value = ""

  try {
    const response = await exerciseService.getExerciseOverview(getContextParams(), exerciseId, { timeout: 15_000 })
    if (token !== loadOverviewToken) {
      return
    }
    Object.assign(overview, { accessConditions: null }, response || {})
    overview.currentUserAttempts = Array.isArray(response?.currentUserAttempts) ? response.currentUserAttempts : []
    browserCheckStatus.value = "idle"
    browserCheckMessage.value = ""
  } catch (error) {
    if (token !== loadOverviewToken) {
      return
    }
    console.error("Error loading exercise overview", error)
    errorMessage.value = t("Could not load exercise overview")
  } finally {
    if (token === loadOverviewToken) {
      isLoading.value = false
    }
  }
}


function overviewAlertClass(type) {
  switch (type) {
    case "danger":
    case "error":
      return "rounded-xl border border-danger-border bg-danger-light p-4 text-sm font-medium text-danger"
    case "warning":
      return "rounded-xl border border-warning-border bg-warning-light p-4 text-sm font-medium text-warning"
    case "success":
      return "rounded-xl border border-success-border bg-success-light p-4 text-sm font-medium text-success"
    default:
      return "rounded-xl border border-info-border bg-info-light p-4 text-sm font-medium text-info"
  }
}

function formatDate(date) {
  if (!date) {
    return t("No date")
  }

  const parsedDate = new Date(date)
  if (Number.isNaN(parsedDate.getTime())) {
    return t("No date")
  }

  return parsedDate.toLocaleString()
}

function formatMinutes(minutes) {
  const total = Math.max(0, Number(minutes || 0))

  return t("{0} h {1} min", [Math.floor(total / 60), String(total % 60).padStart(2, "0")])
}

function formatScore(score) {
  return Number(score || 0).toFixed(2)
}

function availabilityLabel(status) {
  switch (status) {
    case "not_started":
      return t("Not started")
    case "closed":
      return t("Closed")
    default:
      return t("Open")
  }
}

function availabilityBadgeClass(status) {
  switch (status) {
    case "not_started":
      return "bg-info-light text-gray-90"
    case "closed":
      return "bg-gray-10 text-gray-90"
    default:
      return "bg-success-light text-gray-90"
  }
}

function decodeHtml(value) {
  if (!value) {
    return ""
  }

  if (typeof document === "undefined") {
    return String(value)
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

// A description holding only an image or a video has no text, but must still be shown
function hasHtmlContent(value) {
  return "" !== displayText(value) || /<(img|video|audio|iframe|object|embed)\b/i.test(displayTranslatedHtml(value))
}

onMounted(loadOverview)

// After every render: the description appears once the overview is loaded, like the questions of the player
onUpdated(() => markInlineTextImages(".exercise-overview-html img"))

useStudentViewRefresh(loadOverview)

watch(
  () => [route.params.exerciseId, route.query.cid, route.query.sid, route.query.gid],
  () => loadOverview(),
)
</script>

<style scoped>
:deep(.exercise-overview-toolbar .p-button-icon) {
  font-size: 1.25rem;
}

.exercise-overview-html :deep(img),
.exercise-overview-html :deep(video) {
  max-width: 100%;
  height: auto;
}

.exercise-overview-html :deep(img[data-inline-text-image]) {
  display: inline;
  margin: 0;
  vertical-align: middle;
}
</style>
