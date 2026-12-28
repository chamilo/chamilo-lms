<script setup>
import { computed, onMounted, ref, watchEffect } from "vue"
import { useI18n } from "vue-i18n"
import Rating from "primevue/rating"
import Button from "primevue/button"
import Dialog from "primevue/dialog"
import BaseButton from "../basecomponents/BaseButton.vue"
import BaseCheckbox from "../basecomponents/BaseCheckbox.vue"
import BaseDialogConfirmCancel from "../basecomponents/BaseDialogConfirmCancel.vue"
import BaseMessage from "../basecomponents/BaseMessage.vue"
import BaseTag from "../basecomponents/BaseTag.vue"
import sessionSubscriptionService from "../../services/sessionSubscriptionService"
import { useSubscriptionRequestStatus } from "../../composables/useSubscriptionRequestStatus"
import { useSecurityStore } from "../../store/securityStore"
import { usePlatformConfig } from "../../store/platformConfig"
import { useLocale } from "../../composables/locale"
import CatalogueRequirementModal from "../course/CatalogueRequirementModal.vue"
import { useSessionRequirementStatus } from "../../composables/session/useSessionRequirementStatus"
import sessionRelUserService from "../../services/sessionRelUserService"
import sessionRelCourseRelUserService from "../../services/sessionRelCourseRelUserService"
import { sanitizeHtmlWithSafeLinks } from "../../utils/sanitizeHtml"

const props = defineProps({
  session: Object,
})

const { t } = useI18n()
const showDescriptionDialog = ref(false)
const showCourseDialog = ref(false)
const showRequirementModal = ref(false)
const fallback = ref(false)

const platformConfigStore = usePlatformConfig()
const allowDescription = computed(
  () => platformConfigStore.getSetting("catalog.show_courses_descriptions_in_catalog") !== "false",
)
const { getOriginalLanguageName } = useLocale()

const safeDescription = computed(() =>
  sanitizeHtmlWithSafeLinks(props.session.description, {
    FORBID_TAGS: ["form", "input", "button", "iframe", "object", "embed"],
  }),
)

const showGoDialog = ref(false)
const isLoading = ref(false)

const securityStore = useSecurityStore()

const thumbnail = computed(() => (!fallback.value ? props.session.imageUrl || null : null))
const hasThumbnail = computed(() => !!props.session.imageUrl && !fallback.value)

const now = new Date()
const isPast = computed(() => {
  if (!props.session.endDate) {
    return false
  }

  const date = new Date(props.session.endDate)

  return !isNaN(date) && date < now
})

const isFuture = computed(() => {
  if (!props.session.startDate) {
    return false
  }

  const date = new Date(props.session.startDate)

  return !isNaN(date) && date > now
})

const onImageError = () => {
  fallback.value = true
}

watchEffect(() => {
  console.log("session.courses =", props.session.courses)
  if (props.session.courses) {
    props.session.courses.forEach((c, i) => console.log(`Course[${i}]`, c.course?.title))
  }
})

const validCourses = computed(() => {
  return (props.session.courses || []).filter((item) => item.title)
})

const courseCount = computed(() => validCourses.value.length)

const formattedStartDate = computed(() => {
  const d = new Date(props.session.startDate)
  return isNaN(d) ? "-" : d.toLocaleDateString()
})

const formattedEndDate = computed(() => {
  if (!props.session.endDate) return "-"
  const d = new Date(props.session.endDate)
  return isNaN(d.getTime()) ? "-" : d.toLocaleDateString()
})

const duration = computed(() => {
  const durations = (props.session.courses || []).map((item) => item.duration).filter((d) => typeof d === "number")

  const total = durations.reduce((a, b) => a + b, 0)
  const inHours = total / 3600
  const hasMissing = (props.session.courses || []).some((item) => item.duration == null)
  return hasMissing ? `${inHours.toFixed(2)}+ h` : `${inHours.toFixed(2)} h`
})

const languages = computed(() => {
  const langs = new Set()
  for (const item of props.session.courses || []) {
    const lang = item.courseLanguage
    if (lang) langs.add(getOriginalLanguageName(lang))
  }
  return [...langs]
})

const teachers = computed(() => {
  const all = []
  for (const item of props.session.courses || []) {
    for (const t of item.teachers || []) {
      if (t.fullName) all.push(t.fullName)
    }
  }
  return [...new Set(all)]
})

const requirementStatusLoading = ref(true)
const sessionRequirementStatus = useSessionRequirementStatus(props.session.id)

onMounted(async () => {
  requirementStatusLoading.value = true
  await sessionRequirementStatus.fetchStatus()
  requirementStatusLoading.value = false
})

const isSessionLocked = computed(() => {
  return !requirementStatusLoading.value && !sessionRequirementStatus.allowSubscription.value
})

const emit = defineEmits(["rate", "requested", "subscribed"])
const emitRating = (event) => {
  emit("rate", { value: event.value, session: props.session })
}

const allowAutoSubscription = computed(
  () => platformConfigStore.getSetting("catalog.allow_session_auto_subscription") === "true",
)

const subscribeToSession = async () => {
  isLoading.value = true
  try {
    const userId = securityStore.user.id
    const sessionId = props.session.id

    await sessionRelUserService.create({
      user: `/api/users/${userId}`,
      session: `/api/sessions/${sessionId}`,
      relationType: 0,
      duration: 0,
    })

    const promises = (props.session.courses || []).map((c) =>
      sessionRelCourseRelUserService.create({
        user: `/api/users/${userId}`,
        session: `/api/sessions/${sessionId}`,
        course: `/api/courses/${c.id}`,
        status: 0,
        visibility: 1,
        legalAgreement: 0,
        progress: 0,
      }),
    )

    await Promise.all(promises)
    emit("subscribed", props.session.id)
  } catch (error) {
    console.error("Error subscribing to session:", error)
    alert("There was an error subscribing. Please try again.")
  } finally {
    isLoading.value = false
  }
}

const { statusLabel, statusType, isPending, requestError } = useSubscriptionRequestStatus()
const showRequestDialog = ref(false)
const termsAccepted = ref(false)
const requestErrorMessage = ref("")

function openRequestDialog() {
  termsAccepted.value = false
  requestErrorMessage.value = ""
  showRequestDialog.value = true
}

async function sendRequest() {
  isLoading.value = true
  requestErrorMessage.value = ""
  try {
    await sessionSubscriptionService.create(props.session.id, termsAccepted.value)
    showRequestDialog.value = false
    emit("requested")
  } catch (error) {
    requestErrorMessage.value = requestError(error)
  } finally {
    isLoading.value = false
  }
}

async function cancelRequest() {
  isLoading.value = true
  try {
    await sessionSubscriptionService.cancel(props.session.requestState.requestId)
    emit("requested")
  } catch (error) {
    requestErrorMessage.value = requestError(error)
  } finally {
    isLoading.value = false
  }
}

function openSessionRequirementModal() {
  showRequirementModal.value = true
}
</script>

<template>
  <div
    class="course-card relative hover:shadow-lg transition duration-300 rounded-2xl overflow-hidden border border-gray-25 bg-white flex flex-col"
  >
    <div
      v-if="!hasThumbnail"
      class="w-full h-40 bg-gray-30 flex items-center justify-center"
    >
      <i class="mdi mdi-calendar text-5xl text-gray-90" />
    </div>
    <img
      v-else
      :alt="session.title"
      :src="thumbnail"
      class="w-full h-40 object-cover"
      @error="onImageError"
    />
    <Button
      v-if="allowDescription"
      :aria-label="$t('Session info')"
      class="absolute top-2 start-2 z-20"
      icon="mdi mdi-information"
      size="small"
      text
      @click="showDescriptionDialog = true"
    />
    <span
      v-if="languages.length"
      class="absolute top-0 end-0 bg-primary text-white text-caption px-2 py-1 font-semibold rounded-es-lg z-10"
    >
      {{ languages.length === 1 ? languages[0] : $t("Multilingual") }}
    </span>
    <div class="p-4 flex flex-col flex-grow gap-2">
      <h3 class="text-xl font-semibold text-gray-90">{{ session.title }}</h3>
      <div class="text-body-2 text-gray-90">
        <strong>{{ $t("Duration") }}:</strong> {{ duration }}
      </div>

      <div class="text-body-2 text-gray-90">
        <strong>{{ $t("Start date") }}:</strong> {{ formattedStartDate }}
      </div>

      <div class="text-body-2 text-gray-90">
        <strong>{{ $t("End date") }}:</strong> {{ formattedEndDate }}
      </div>

      <div
        class="text-body-2 text-primary cursor-pointer underline"
        @click="showCourseDialog = true"
      >
        {{ courseCount }} {{ $t("Course") }}<span v-if="courseCount !== 1">s</span>
      </div>

      <div
        v-if="session.category"
        class="text-body-2 text-gray-90"
      >
        <strong>{{ $t("Category") }}:</strong> {{ session.category.title }}
      </div>

      <div
        v-if="teachers.length"
        class="text-body-2 text-gray-90"
      >
        <strong>{{ $t("Teachers") }}:</strong> {{ teachers.join(", ") }}
      </div>

      <Rating
        :cancel="false"
        :model-value="session.userVote?.vote || 0"
        :stars="5"
        class="mt-2"
        @change="emitRating"
      />
      <div class="text-caption text-gray-90 mt-1">
        {{ $t("Votes") }}: {{ session.popularity || 0 }}
        |
        {{ $t("Visits") }}: {{ session.nbVisits || 0 }}
        <span v-if="session.userVote?.vote">
          |
          {{ $t("Your vote") }} [{{ session.userVote.vote }}]
        </span>
      </div>

      <div class="mt-auto pt-2">
        <Button
          v-if="requirementStatusLoading"
          :label="$t('Loading...')"
          class="w-full"
          disabled
          icon="mdi mdi-loading mdi-spin"
        />

        <Button
          v-else-if="isPast"
          :label="$t('Not available')"
          class="w-full"
          disabled
          icon="mdi mdi-lock"
        />

        <template v-else-if="session.buyButtonHtml">
          <div
            class="w-full text-center mb-2"
            v-html="session.buyButtonHtml"
          />
        </template>

        <BaseButton
          v-else-if="isSessionLocked"
          :label="$t('Check requirements')"
          class="w-full"
          icon="shield-check"
          type="primary"
          @click="openSessionRequirementModal"
        />

        <div
          v-else-if="session.requestState && !session.isSubscribed"
          class="flex flex-col gap-2"
        >
          <template v-if="isPending(session.requestState.status)">
            <BaseTag
              :label="statusLabel(session.requestState.status)"
              :type="statusType(session.requestState.status)"
            />
            <BaseButton
              :label="t('Cancel request')"
              icon="close"
              type="tertiary-alternative"
              :disabled="isLoading"
              @click="cancelRequest"
            />
          </template>
          <template v-else>
            <BaseTag
              v-if="session.requestState.status"
              :label="statusLabel(session.requestState.status)"
              :type="statusType(session.requestState.status)"
            />
            <BaseButton
              :label="t('Request subscription')"
              :name="`request_session_${session.id}`"
              icon="send"
              type="success"
              :disabled="isLoading"
              @click="openRequestDialog"
            />
          </template>
        </div>

        <Button
          v-else-if="allowAutoSubscription && !session.isSubscribed"
          :disabled="isLoading"
          :icon="isLoading ? 'mdi mdi-loading mdi-spin' : 'mdi mdi-account-plus'"
          :label="isLoading ? $t('Subscribing...') : $t('Subscribe')"
          class="w-full p-button-success"
          @click="subscribeToSession"
        />

        <Button
          v-else-if="session.isSubscribed && isFuture"
          :label="$t('Registered')"
          class="w-full p-button-outlined"
          disabled
          icon="mdi mdi-check"
        />

        <Button
          v-else-if="session.isSubscribed"
          :label="$t('Go to the session')"
          class="w-full"
          icon="mdi mdi-open-in-new"
          @click="showGoDialog = true"
        />

        <Button
          v-else
          :label="$t('Not available')"
          class="w-full"
          disabled
          icon="mdi mdi-lock"
        />
      </div>
    </div>

    <BaseDialogConfirmCancel
      v-model:is-visible="showRequestDialog"
      :title="t('Request subscription')"
      :confirm-label="t('Send request')"
      confirm-type="success"
      @confirm-clicked="sendRequest"
      @cancel-clicked="showRequestDialog = false"
    >
      <p class="mb-4 font-semibold">{{ session.title }}</p>
      <BaseMessage
        v-if="session.requestState?.full"
        severity="info"
        class="mb-4"
      >
        {{ t("There is no free seat: your request will wait until one is available.") }}
      </BaseMessage>
      <BaseMessage
        v-if="requestErrorMessage"
        severity="error"
        class="mb-4"
      >
        {{ requestErrorMessage }}
      </BaseMessage>
      <template v-if="session.requestState?.terms">
        <p class="mb-4 whitespace-pre-line">{{ session.requestState.terms }}</p>
        <BaseCheckbox
          :id="`terms_${session.id}`"
          v-model="termsAccepted"
          name="terms_accepted"
          :label="t('I accept these terms')"
        />
      </template>
    </BaseDialogConfirmCancel>

    <Dialog
      v-model:visible="showCourseDialog"
      :header="$t('Courses')"
      class="w-96"
      modal
    >
      <ul class="list-disc ps-5 text-body-2 text-gray-90">
        <template v-if="validCourses.length">
          <li
            v-for="item in validCourses"
            :key="item.id"
          >
            {{ item.title }}
          </li>
        </template>
        <template v-else>
          <li class="text-gray-90 italic">{{ $t("No course available") }}</li>
        </template>
      </ul>
    </Dialog>
    <Dialog
      v-model:visible="showGoDialog"
      :header="$t('Select a course')"
      class="w-96"
      modal
    >
      <ul class="ps-2 text-body-2 text-gray-90 space-y-3">
        <template v-if="validCourses.length">
          <li
            v-for="item in validCourses"
            :key="item.id"
            class="flex justify-between items-center border-b pb-1"
          >
            <span class="w-2/3 truncate">{{ item.title }}</span>
            <a
              :href="`/course/${item.id}/home?sid=${session.id}`"
              target="_blank"
            >
              <Button
                :label="$t('Go')"
                class="p-button-sm p-button-text"
                icon="mdi mdi-login"
                size="small"
              />
            </a>
          </li>
        </template>
        <template v-else>
          <li class="text-gray-90 italic">{{ $t("No course available") }}</li>
        </template>
      </ul>
    </Dialog>
  </div>
  <Dialog
    v-model:visible="showDescriptionDialog"
    :header="session.title"
    class="w-96"
    modal
  >
    <p
      class="text-body-2 text-gray-90 whitespace-pre-line"
      dir="auto"
      v-html="session.description ? safeDescription : $t('No description')"
    />
  </Dialog>
  <CatalogueRequirementModal
    v-if="!requirementStatusLoading && isSessionLocked"
    v-model="showRequirementModal"
    :course-id="null"
    :graph-image="sessionRequirementStatus.graphImage.value"
    :requirements="[
      ...(sessionRequirementStatus.requirementList.value || []),
      ...(sessionRequirementStatus.dependencyList.value || []),
    ]"
    :session-id="props.session.id"
  />
</template>
