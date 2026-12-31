<template>
  <div class="space-y-6 pb-8">
    <Message
      v-if="errorMessage"
      severity="error"
      :closable="false"
    >
      {{ errorMessage }}
    </Message>

    <SectionHeader
      icon="tracking"
      :title="t('Learner details')"
      :show-student-view-button="false"
    >
      <BaseButton
        :label="t('Back')"
        icon="back"
        only-icon
        type="tertiary-alternative-text"
        :route="backRoute"
      />
      <BaseButton
        :label="t('Print')"
        icon="file-text"
        only-icon
        type="tertiary-alternative"
        @click="printReport"
      />
      <BaseButton
        :label="t('Export to CSV')"
        icon="file-delimited-outline"
        only-icon
        type="tertiary-alternative"
        :is-loading="exportFormat === 'csv'"
        @click="downloadExport('csv')"
      />
      <BaseButton
        :label="t('Export to XLS')"
        icon="file-excel"
        only-icon
        type="tertiary-alternative"
        :is-loading="exportFormat === 'xlsx'"
        @click="downloadExport('xlsx')"
      />
      <BaseButton
        v-if="canOpenTranscript"
        :label="t('Transcript')"
        icon="certificate-selected"
        only-icon
        type="tertiary-alternative"
        :route="{ name: 'Transcript', query: { userId } }"
      />
      <BaseButton
        v-if="report.meta.actions?.canViewActivityReport"
        :label="t('Access details')"
        icon="tracking"
        only-icon
        type="tertiary-alternative"
        :route="{ name: 'GlobalReportingLearnerActivityReport', params: { userId }, query: route.query }"
      />
      <BaseButton
        v-if="report.meta.actions?.emailUrl"
        :label="t('Send message by e-mail')"
        icon="email-outline"
        only-icon
        type="tertiary-alternative"
        :to-url="report.meta.actions.emailUrl"
      />
      <BaseButton
        v-if="report.meta.actions?.loginAsUrl"
        :label="t('Login as')"
        icon="account-key"
        only-icon
        type="tertiary-alternative"
        :to-url="report.meta.actions.loginAsUrl"
      />
      <BaseButton
        v-if="report.meta.actions?.assignSkillUrl"
        :label="t('Assign skill')"
        icon="shield-star"
        only-icon
        type="tertiary-alternative"
        :to-url="report.meta.actions.assignSkillUrl"
      />
      <BaseButton
        v-if="report.meta.actions?.canViewAttendances"
        :label="t('# attended')"
        icon="tracking"
        only-icon
        type="tertiary-alternative"
        :route="{ name: 'GlobalReportingLearnerAttendances', params: { userId }, query: route.query }"
      />
      <BaseButton
        v-if="report.meta.actions?.blogUrl"
        :label="t('Blog')"
        icon="file-text"
        only-icon
        type="tertiary-alternative"
        :to-url="report.meta.actions.blogUrl"
      />
    </SectionHeader>

    <div
      v-if="sessionOrigin && user.id"
      data-testid="learner-session-origin"
      class="rounded-lg border border-gray-25 bg-white p-3 text-body-2"
    >
      <BaseAppLink
        :to="sessionOrigin"
        class="text-primary"
      >
        {{ t("Session overview") }}
      </BaseAppLink>
      <span v-if="originSession"> — {{ originSession.title }}</span>
    </div>

    <div
      v-if="loading"
      class="space-y-5"
      aria-busy="true"
      data-testid="learner-detail-skeleton"
    >
      <section class="grid gap-4 lg:grid-cols-3">
        <Skeleton :height="`${SKELETON.profileHeight}px`" />
        <Skeleton :height="`${SKELETON.profileHeight}px`" />
        <div class="flex flex-col gap-3">
          <Skeleton
            v-for="card in SKELETON.asideCards"
            :key="card"
            :height="`${SKELETON.asideCardHeight}px`"
          />
        </div>
      </section>
      <Skeleton :height="`${SKELETON.skillsHeight}px`" />
      <Skeleton :height="`${SKELETON.sessionHeight}px`" />
    </div>

    <template v-else-if="user.id">
      <section class="grid gap-4 lg:grid-cols-3">
        <article class="min-w-0 rounded-lg border border-gray-25 bg-white p-5 shadow-sm">
          <div class="flex flex-col items-center text-center">
            <BaseUserAvatar
              :image-url="user.pictureUrl"
              :alt="user.fullName"
              size="xlarge"
            />
            <h1 class="mt-4 max-w-full truncate text-xl font-semibold text-gray-90">
              {{ user.fullName }}
              <span
                v-if="user.username"
                class="font-normal text-gray-90"
              >
                ({{ user.username }})
              </span>
            </h1>
            <p
              v-if="user.email"
              class="mt-1 max-w-full truncate text-body-2 text-gray-90"
              :title="user.email"
            >
              {{ user.email }}
            </p>
          </div>
        </article>

        <article class="min-w-0 rounded-lg border border-gray-25 bg-white p-5 shadow-sm">
          <dl class="grid grid-cols-[auto,1fr] items-center gap-x-5 gap-y-3 text-body-2 text-gray-90">
            <dt class="font-semibold">{{ t("Status") }}</dt>
            <dd>{{ t(user.status || "User") }}</dd>

            <dt class="font-semibold">{{ t("Official code") }}</dt>
            <dd>{{ user.officialCode || "-" }}</dd>

            <dt class="font-semibold">{{ t("Online") }}</dt>
            <dd>
              <span
                class="badge"
                :class="user.online ? 'badge--success' : 'badge--default'"
              >
                {{ user.online ? t("Yes") : t("No") }}
              </span>
            </dd>

            <dt class="font-semibold">{{ t("Phone") }}</dt>
            <dd>{{ user.phone || "-" }}</dd>

            <template v-if="user.timezone">
              <dt class="font-semibold">{{ t("Time zone") }}</dt>
              <dd>{{ user.timezone }}</dd>
            </template>
          </dl>

          <div
            v-if="bosses.length"
            class="mt-5 border-t border-gray-25 pt-4"
          >
            <h2 class="mb-2 text-body-2 font-semibold text-gray-90">{{ t("Student's superior") }}</h2>
            <p
              v-for="boss in bosses"
              :key="boss.id"
              class="mb-1 text-body-2 text-gray-90"
            >
              {{ boss.fullName }}
              <span v-if="boss.username">({{ boss.username }})</span>
            </p>
          </div>
        </article>

        <aside class="flex min-w-0 flex-col gap-3">
          <InfoCard
            :title="t('First login in platform')"
            :value="formatDateTime(user.firstLogin, t('No connection'))"
            icon="calendar-plus"
          />
          <InfoCard
            :title="t('Latest login in platform')"
            :value="formatDateTime(user.lastLogin, t('No connection'))"
            icon="calendar-plus"
          />

          <article
            v-if="report.meta.legal"
            class="rounded-lg border border-gray-25 bg-white p-4 shadow-sm"
          >
            <div class="flex items-start gap-3">
              <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-support-1 text-primary">
                <BaseIcon icon="shield-check" />
              </span>
              <div class="min-w-0 flex-1">
                <h2 class="text-body-2 font-semibold text-gray-90">{{ t("Legal accepted") }}</h2>
                <p class="mt-1 text-body-2 text-gray-90">
                  {{
                    report.meta.legal.accepted
                      ? formatDateTime(report.meta.legal.acceptedAt, t("Accepted"))
                      : t("Not registered")
                  }}
                </p>
                <BaseButton
                  v-if="report.meta.legal.actionUrl"
                  data-testid="learner-legal-action"
                  class="mt-3"
                  :label="t(report.meta.legal.actionLabel)"
                  :icon="report.meta.legal.accepted ? 'delete' : 'send'"
                  :type="report.meta.legal.accepted ? 'danger' : 'primary'"
                  :is-loading="legalActionLoading"
                  @click="runLegalAction"
                />
              </div>
            </div>
          </article>

          <GlobalReportingLearnerCertificate
            v-if="report.meta.canGenerateCertificate"
            :user-id="userId"
          />
        </aside>
      </section>

      <section class="space-y-4">
        <SectionHeader
          class="section-header--plain"
          size="3"
          icon="shield-star"
          :title="t('Acquired skills')"
          :show-student-view-button="false"
        />
        <div class="rounded-lg border border-gray-25 bg-white p-4 shadow-sm">
          <p
            v-if="!skills.length"
            class="text-body-2 text-gray-90"
          >
            {{ t("No acquired skill") }}
          </p>
          <GlobalReportingLearnerSkillTree
            v-else-if="skillTree"
            :mode="skillTree.mode"
            :nodes="skillTree.nodes"
            :skill-url="skillDetailUrl"
          />
          <div
            v-else
            class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3"
          >
            <article
              v-for="skill in skills"
              :key="skill.id"
              class="rounded-lg border border-gray-25 p-3"
            >
              <a
                :href="skillDetailUrl(skill)"
                :data-testid="`learner-skill-link-${skill.id}`"
                class="flex items-center gap-3 text-gray-90 hover:text-primary"
              >
                <img
                  :src="skill.image"
                  :alt="skill.title"
                  class="h-16 w-16 shrink-0 rounded-lg object-contain"
                />
                <span class="min-w-0">
                  <span class="block font-semibold underline">{{ skill.title }}</span>
                  <span
                    v-if="skill.shortCode"
                    class="mt-1 block text-body-2 text-gray-90"
                  >
                    {{ skill.shortCode }}
                  </span>
                </span>
              </a>
              <div
                v-if="skill.acquiredAt"
                class="mt-2 text-caption text-gray-90"
              >
                {{ formatDateTime(skill.acquiredAt) }}
              </div>
            </article>
          </div>

          <template v-if="classes.length">
            <h3 class="mb-2 mt-5 text-body-1 font-semibold text-gray-90">{{ t("Classes") }}</h3>
            <GlobalReportingLearnerClasses :classes="classes" />
          </template>
        </div>
      </section>

      <GlobalReportingLearnerSynthesis
        v-if="synthesis"
        :synthesis="synthesis"
        :export-format="exportFormat"
        @export="(format) => downloadExport(format, null, true)"
      />

      <section
        v-for="subscription in subscriptions"
        :key="subscription.sessionId"
        class="space-y-4"
        :data-testid="`learner-subscription-${subscription.sessionId}`"
      >
        <div>
          <SectionHeader
            class="section-header--plain"
            size="3"
            :icon="subscription.sessionId ? 'sessions' : 'courses'"
            :title="subscription.sessionId ? subscription.title : t('Courses')"
            :show-student-view-button="false"
          >
            <BaseButton
              :label="t('Export to CSV')"
              icon="file-delimited-outline"
              only-icon
              size="small"
              type="tertiary-alternative"
              :is-loading="exportFormat === `csv-${subscription.sessionId}`"
              @click="downloadExport('csv', subscription.sessionId)"
            />
            <BaseButton
              :label="t('Export to XLS')"
              icon="file-excel"
              only-icon
              size="small"
              type="tertiary-alternative"
              :is-loading="exportFormat === `xlsx-${subscription.sessionId}`"
              @click="downloadExport('xlsx', subscription.sessionId)"
            />
            <template v-if="subscription.canExportPdf">
              <BaseButton
                :label="t('Attestation of attendance')"
                icon="file-pdf"
                only-icon
                size="small"
                type="tertiary-alternative"
                :to-url="sessionPdfUrl(subscription.sessionId, 'attendance')"
              />
              <BaseButton
                :label="t('Certificate of achievement')"
                icon="certificate-selected"
                only-icon
                size="small"
                type="tertiary-alternative"
                @click="openCertificate(subscription.sessionId)"
              />
              <BaseButton
                v-for="learningPathReport in learningPathReports"
                :key="learningPathReport.type"
                :label="t(learningPathReport.label)"
                :icon="learningPathReport.icon"
                only-icon
                size="small"
                type="tertiary-alternative"
                :to-url="sessionPdfUrl(subscription.sessionId, learningPathReport.type)"
              />
            </template>
          </SectionHeader>
          <!-- Aligned with the title, after the icon box of the section header. -->
          <p
            v-if="subscription.accessStartDate && subscription.accessEndDate"
            class="mt-1 ps-14 text-body-2 text-gray-90"
          >
            {{ t("From") }} {{ formatDate(subscription.accessStartDate) }} {{ t("Until") }}
            {{ formatDate(subscription.accessEndDate) }}
          </p>
        </div>

        <BaseTable
          v-model:rows="rowsPerPage"
          v-model:selected-items="selectedCourses[subscription.sessionId]"
          :values="coursesOf(subscription)"
          :total-items="coursesOf(subscription).length"
          data-key="id"
          :row-class="(data) => (data.subscribed === false ? 'text-gray-50' : '')"
          :text-for-empty="t('No results found')"
        >
          <template
            v-if="subscription.canManageSubscriptions"
            #header
          >
            <div
              class="flex flex-wrap items-center gap-2"
              data-testid="learner-bulk-subscription"
            >
              <BaseButton
                :label="t('Subscribe')"
                icon="plus"
                size="small"
                type="success"
                :disabled="!selectedCourses[subscription.sessionId]?.length"
                :is-loading="subscriptionLoading === `subscribe-${subscription.sessionId}`"
                @click="
                  updateSubscriptions(subscription.sessionId, selectedCourses[subscription.sessionId], 'subscribe')
                "
              />
              <BaseButton
                :label="t('Unsubscribe')"
                icon="delete"
                size="small"
                type="danger"
                :disabled="!selectedCourses[subscription.sessionId]?.length"
                :is-loading="subscriptionLoading === `unsubscribe-${subscription.sessionId}`"
                @click="
                  updateSubscriptions(subscription.sessionId, selectedCourses[subscription.sessionId], 'unsubscribe')
                "
              />
            </div>
          </template>
          <Column
            v-if="subscription.canManageSubscriptions"
            selection-mode="multiple"
          />
          <Column
            field="title"
            :header="t('Course')"
            :footer="t('Total')"
          >
            <template #body="{ data }">
              <BaseAppLink
                :to="{ name: 'CourseHome', params: { id: data.id }, query: { sid: data.sessionId || undefined } }"
                class="table-link"
              >
                {{ data.title }}
              </BaseAppLink>
            </template>
          </Column>
          <Column
            field="timeSeconds"
            :header="t('Time')"
            :footer="formatDuration(subscription.totals.timeSeconds)"
          >
            <template #body="{ data }">{{ formatDuration(data.timeSeconds) }}</template>
          </Column>
          <Column
            field="learningPathProgress"
            :header="t('Progress')"
            :footer="formatPercent(subscription.totals.learningPathProgress)"
          >
            <template #body="{ data }">{{ formatPercent(data.learningPathProgress) }}</template>
          </Column>
          <Column
            field="score"
            :header="t('Score')"
            :footer="formatPercent(subscription.totals.score)"
          >
            <template #body="{ data }">{{ formatPercent(data.score) }}</template>
          </Column>
          <Column
            v-if="displayTheoreticalTime"
            field="theoreticalTime"
            :header="t('Theoretical time')"
            :footer="subscription.totals.theoreticalTime"
          />
          <Column
            v-if="subscription.canManageSubscriptions"
            :header="t('Subscription')"
          >
            <template #body="{ data }">
              <BaseButton
                v-if="data.subscribed"
                :label="t('Unsubscribe')"
                icon="delete"
                only-icon
                size="small"
                type="danger-text"
                :disabled="!!subscriptionLoading"
                @click="updateSubscriptions(subscription.sessionId, [data], 'unsubscribe')"
              />
              <BaseButton
                v-else
                :label="t('Subscribe')"
                icon="plus"
                only-icon
                size="small"
                type="success-text"
                :disabled="!!subscriptionLoading"
                @click="updateSubscriptions(subscription.sessionId, [data], 'subscribe')"
              />
            </template>
          </Column>
          <Column
            field="absences"
            :header="t('Absences')"
            :footer="subscription.totals.absences"
          />
          <Column
            field="gradebook"
            :header="t('Gradebooks')"
            :footer="subscription.totals.gradebook"
          />
          <Column :header="t('Details')">
            <template #body="{ data }">
              <BaseButton
                v-if="data.subscribed !== false"
                :label="t('Details')"
                icon="next"
                only-icon
                size="small"
                type="primary-alternative"
                :route="courseDetailRoute(data)"
              />
            </template>
          </Column>
        </BaseTable>
      </section>

      <GlobalReportingLearnerMessages
        v-if="messages"
        :user-id="userId"
        :messages="messages"
        @changed="loadReport(false)"
      />

      <GlobalReportingLearnerContacts
        v-if="report.meta.messageContacts"
        :user-id="userId"
        :contacts="report.meta.messageContacts"
        :query="route.query"
      />

      <GlobalReportingLearnerCalendar
        v-if="report.meta.learningCalendar"
        :calendar="report.meta.learningCalendar"
      />
    </template>

    <BaseDialogConfirmCancel
      :is-visible="certificateSessionId > 0"
      :title="t('Certificate of achievement')"
      :cancel-label="t('Cancel')"
      :confirm-label="t('Generate')"
      show-header-close-button
      @update:is-visible="certificateSessionId = 0"
      @cancel-clicked="certificateSessionId = 0"
      @confirm-clicked="downloadCertificate"
    >
      <BaseCheckbox
        id="hide-connection-time"
        v-model="hideConnectionTime"
        name="hide_connection_time"
        :label="t('Hide connection time')"
      />
    </BaseDialogConfirmCancel>
  </div>
</template>

<script setup>
import Column from "primevue/column"
import Message from "primevue/message"
import Skeleton from "primevue/skeleton"
import { computed, defineComponent, h, onMounted, reactive, ref } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute } from "vue-router"
import { sessionOverviewRoute, sessionReportingQuery } from "../../utils/sessionReportingNavigation"
import BaseAppLink from "../../components/basecomponents/BaseAppLink.vue"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseCheckbox from "../../components/basecomponents/BaseCheckbox.vue"
import BaseDialogConfirmCancel from "../../components/basecomponents/BaseDialogConfirmCancel.vue"
import BaseIcon from "../../components/basecomponents/BaseIcon.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import BaseUserAvatar from "../../components/basecomponents/BaseUserAvatar.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import globalReportingService from "../../services/globalReportingService"
import GlobalReportingLearnerCalendar from "./GlobalReportingLearnerCalendar.vue"
import GlobalReportingLearnerCertificate from "./GlobalReportingLearnerCertificate.vue"
import GlobalReportingLearnerClasses from "./GlobalReportingLearnerClasses.vue"
import GlobalReportingLearnerContacts from "./GlobalReportingLearnerContacts.vue"
import GlobalReportingLearnerMessages from "./GlobalReportingLearnerMessages.vue"
import GlobalReportingLearnerSkillTree from "./GlobalReportingLearnerSkillTree.vue"
import GlobalReportingLearnerSynthesis from "./GlobalReportingLearnerSynthesis.vue"
import legalAgreementService from "../../services/legalAgreementService"
import { useConfirmation } from "../../composables/useConfirmation"
import { useFormatDate } from "../../composables/formatDate"
import { useNotification } from "../../composables/notification"
import { usePlatformConfig } from "../../store/platformConfig"
import { useSecurityStore } from "../../store/securityStore"

const InfoCard = defineComponent({
  name: "GlobalReportingLearnerInfoCard",
  props: {
    title: { type: String, required: true },
    value: { type: String, required: true },
    icon: { type: String, required: true },
  },
  setup(props) {
    return () =>
      h("article", { class: "rounded-lg border border-gray-25 bg-white p-4 shadow-sm" }, [
        h("div", { class: "flex items-start gap-3" }, [
          h(
            "span",
            {
              class: "flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-support-1 text-primary",
            },
            [h(BaseIcon, { icon: props.icon })],
          ),
          h("div", { class: "min-w-0" }, [
            h("h2", { class: "text-body-2 font-semibold text-gray-90" }, props.title),
            h("p", { class: "mt-1 break-words text-body-2 text-gray-90" }, props.value),
          ]),
        ]),
      ])
  },
})

// Heights of the loaded page at 1440 px (admin, learner with one session of two courses, no skill):
// the profile row, its side cards (three cards and two 12 px gaps fill the row), the skills section (title
// and card) and one session section (title and table). The synthesis depends on a setting, so the skeleton
// leaves it out.
const SKELETON = {
  profileHeight: 266,
  asideCards: 3,
  asideCardHeight: 80.7,
  skillsHeight: 96,
  sessionHeight: 342,
}

const route = useRoute()
const { t } = useI18n()
const { abbreviatedDatetime, abbreviatedDate } = useFormatDate()
const loading = ref(true)
const exportFormat = ref("")
const errorMessage = ref("")
const rowsPerPage = ref(20)
const report = reactive({
  total: 0,
  items: [],
  meta: {},
})

const userId = computed(() => Number(route.params.userId || 0))
const platformConfigStore = usePlatformConfig()
const securityStore = useSecurityStore()
// Only the people who issue official transcripts open the transcript of a learner.
const canOpenTranscript = computed(
  () =>
    "true" === platformConfigStore.getSetting("certificate.transcript_enabled") &&
    (securityStore.isAdmin || securityStore.isHRM || securityStore.isSessionAdmin),
)
const user = computed(() => report.meta.user || {})
const bosses = computed(() => report.meta.bosses || [])
const skills = computed(() => report.meta.skills || [])
const skillTree = computed(() => report.meta.skillTree || null)
const classes = computed(() => report.meta.classes || [])
const subscriptions = computed(() => report.meta.subscriptions || [])
// Null when tracking.improve_tracking_in_mystudent_php is off.
const synthesis = computed(() => report.meta.synthesis || null)
const displayTheoreticalTime = computed(() => Boolean(report.meta.displayTheoreticalTime))
// The selected courses of each session table, by session id.
const selectedCourses = reactive({})
const subscriptionLoading = ref("")
// Null when message.private_messages_about_user is off.
const messages = computed(() => report.meta.messages || null)

function coursesOf(subscription) {
  return report.items.filter((course) => (course.sessionId || 0) === subscription.sessionId)
}

function sessionPdfUrl(sessionId, type) {
  return `/api/global-reporting/sessions/${Number(sessionId)}/learner-report.pdf?type=${type}&userId=${userId.value}`
}

// The PDF files about the learning paths of a session.
const learningPathReports = [
  { type: "learning-path-results", label: "Test result", icon: "learning-paths" },
  { type: "learning-path-certificate", label: "Certificate of achievement per learning path", icon: "progress-star" },
  { type: "learning-path-tests", label: "Export LP Quiz results", icon: "clipboard-check" },
]

// The certificate asks first whether to leave out the connection time.
const certificateSessionId = ref(0)
const hideConnectionTime = ref(false)

function openCertificate(sessionId) {
  hideConnectionTime.value = false
  certificateSessionId.value = sessionId
}

function downloadCertificate() {
  const url = sessionPdfUrl(certificateSessionId.value, "achievement")
  window.location.href = hideConnectionTime.value ? `${url}&hideConnectionTime=1` : url
  certificateSessionId.value = 0
}

function skillDetailUrl(skill) {
  const origin = `/reporting/learners/${userId.value}`
  return `/badge/${Number(skill.id)}/user/${userId.value}?origin=${encodeURIComponent(origin)}`
}
const sessionOrigin = computed(() => sessionOverviewRoute(route.query))
const originSession = computed(() =>
  subscriptions.value.find((subscription) => String(subscription.sessionId) === sessionOrigin.value?.query.id_session),
)
const backRoute = computed(() => {
  if (sessionOrigin.value) return sessionOrigin.value

  if (route.query.returnTo === "global-reporting-admin-users") {
    return {
      name: "GlobalReportingAdminUsers",
      query: {
        page: route.query.returnPage || undefined,
        itemsPerPage: route.query.returnItemsPerPage || undefined,
        keyword: route.query.returnKeyword || undefined,
      },
    }
  }

  if (route.query.returnTo === "global-reporting-admin-student-bosses") {
    return {
      name: "GlobalReportingStudentBosses",
      query: {
        page: route.query.returnPage || undefined,
        itemsPerPage: route.query.returnItemsPerPage || undefined,
        language: route.query.returnLanguage || undefined,
      },
    }
  }

  const lists = { users: "GlobalReportingUsers", teachers: "GlobalReportingTeachers" }

  return {
    name: lists[route.query.returnList] || "GlobalReportingLearners",
    query: {
      page: route.query.returnPage || undefined,
      itemsPerPage: route.query.returnItemsPerPage || undefined,
      keyword: route.query.returnKeyword || undefined,
      status: route.query.returnStatus || undefined,
      active: route.query.returnActive || undefined,
      sleepingDays: route.query.returnSleepingDays || undefined,
      returnTo: route.query.returnTo || undefined,
    },
  }
})

// The API sends UTC dates as "Y-m-d H:i:s"; useFormatDate shows them in the user's or the platform's
// time zone, as configured.
function toIsoUtc(value) {
  return String(value).replace(" ", "T")
}

function formatDateTime(value, fallback = "-") {
  return value ? abbreviatedDatetime(toIsoUtc(value)) || String(value) : fallback
}

function formatDate(value) {
  return abbreviatedDate(toIsoUtc(value)) || String(value)
}

function formatDuration(value) {
  const seconds = Math.max(0, Number(value || 0))
  return [Math.floor(seconds / 3600), Math.floor((seconds % 3600) / 60), Math.floor(seconds % 60)]
    .map((part) => String(part).padStart(2, "0"))
    .join(":")
}

function formatPercent(value) {
  return `${Number(value || 0)
    .toFixed(2)
    .replace(/\.00$/u, "")}%`
}

function courseDetailRoute(course) {
  return {
    name: "GlobalReportingLearnerCourseDetail",
    params: {
      userId: userId.value,
      courseId: course.id,
    },
    query: {
      sid: course.sessionId || 0,
      ...sessionReportingQuery(route.query),
      returnPage: route.query.returnPage || undefined,
      returnItemsPerPage: route.query.returnItemsPerPage || undefined,
      returnKeyword: route.query.returnKeyword || undefined,
      returnActive: route.query.returnActive || undefined,
      returnSleepingDays: route.query.returnSleepingDays || undefined,
      returnTo: route.query.returnTo || undefined,
      returnList: route.query.returnList || undefined,
      returnStatus: route.query.returnStatus || undefined,
    },
  }
}

function printReport() {
  window.print()
}

/**
 * Downloads the learner report, one session block of it, or the time report of last week.
 *
 * @param {string} format csv or xlsx
 * @param {number|null} subscriptionSessionId
 * @param {boolean} timeReport
 */
async function downloadExport(format, subscriptionSessionId = null, timeReport = false) {
  exportFormat.value = timeReport
    ? `time-${format}`
    : null === subscriptionSessionId
      ? format
      : `${format}-${subscriptionSessionId}`
  errorMessage.value = ""

  try {
    const response = await globalReportingService.downloadSection("learner-detail", format, {
      userId: userId.value,
      subscriptionSessionId,
      timeReport: timeReport ? 1 : undefined,
    })
    const disposition = String(response.headers?.["content-disposition"] || "")
    const match = disposition.match(/filename\*?=(?:UTF-8''|")?([^";]+)/iu)
    const filename = match
      ? decodeURIComponent(match[1].replace(/"/gu, ""))
      : `learner-report-${userId.value}.${format}`
    const url = window.URL.createObjectURL(response.data)
    const anchor = document.createElement("a")
    anchor.href = url
    anchor.download = filename
    document.body.appendChild(anchor)
    anchor.click()
    anchor.remove()
    window.URL.revokeObjectURL(url)
  } catch (error) {
    errorMessage.value = error?.response?.data?.detail || error?.message || t("Could not export the report")
  } finally {
    exportFormat.value = ""
  }
}

// Without the spinner, which would replace the whole page, when only a block changed.
async function loadReport(showSpinner = true) {
  loading.value = showSpinner
  errorMessage.value = ""

  try {
    const response = await globalReportingService.getSection("learner-detail", {
      userId: userId.value,
    })
    Object.assign(report, {
      total: Number(response.total || 0),
      items: response.items || [],
      meta: response.meta || {},
    })
  } catch (error) {
    errorMessage.value = error?.response?.data?.detail || error?.message || t("An error occurred")
  } finally {
    loading.value = false
  }
}

const { requireConfirmation } = useConfirmation()

/**
 * Subscribes the learner to, or unsubscribes them from, courses of a session, then reloads the report.
 *
 * @param {number} sessionId
 * @param {Array<{id: number}>} courses
 * @param {"subscribe"|"unsubscribe"} action
 */
async function performSubscriptionUpdate(sessionId, courses, action) {
  subscriptionLoading.value = `${action}-${sessionId}`

  try {
    await globalReportingService.updateLearnerSessionCourses(
      userId.value,
      sessionId,
      courses.map((course) => course.id),
      action,
    )
    selectedCourses[sessionId] = []
    showSuccessNotification(t("Updated"))
    await loadReport(false)
  } catch (error) {
    showErrorNotification(error)
  } finally {
    subscriptionLoading.value = ""
  }
}

/**
 * Asks for confirmation before an unsubscription, which removes the learner from the course.
 *
 * @param {number} sessionId
 * @param {Array<{id: number}>} courses
 * @param {"subscribe"|"unsubscribe"} action
 */
function updateSubscriptions(sessionId, courses, action) {
  if (!courses?.length) {
    return
  }

  if ("unsubscribe" === action) {
    requireConfirmation({ accept: () => performSubscriptionUpdate(sessionId, courses, action) })

    return
  }

  performSubscriptionUpdate(sessionId, courses, action)
}
const { showSuccessNotification, showErrorNotification } = useNotification()
const legalActionLoading = ref(false)

async function performLegalAction() {
  legalActionLoading.value = true

  try {
    const response = await legalAgreementService.run(report.meta.legal.actionUrl, report.meta.legal.csrfToken)
    showSuccessNotification(response.message)
    await loadReport()
  } catch (error) {
    showErrorNotification(error)
  } finally {
    legalActionLoading.value = false
  }
}

function runLegalAction() {
  if (report.meta.legal.accepted) {
    requireConfirmation({ accept: performLegalAction })

    return
  }

  performLegalAction()
}

onMounted(() => loadReport())
</script>
