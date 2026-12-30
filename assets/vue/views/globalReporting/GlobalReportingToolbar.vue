<template>
  <!-- Page header of every reporting page: title, then plain icon buttons with a vertical divider before each separate group. -->
  <SectionHeader
    :title="title"
    :icon="icon"
    :show-student-view-button="false"
  >
    <template v-if="returnAction">
      <BaseButton
        :label="t(returnAction.label)"
        icon="arrow-left"
        only-icon
        type="primary-text"
        :route="returnAction.route"
      />
      <BaseDivider
        v-if="hasNavigation"
        layout="vertical"
      />
    </template>

    <BaseButton
      v-for="action in internalActions"
      :key="action.route.name"
      :label="t(action.label)"
      :icon="action.icon"
      only-icon
      type="primary-text"
      :disabled="isCurrentPage(action)"
      :route="action.route"
    />

    <BaseButton
      v-for="action in externalActions"
      :key="action.url ?? action.route.name"
      :label="t(action.label)"
      :icon="action.icon"
      only-icon
      type="primary-text"
      :route="action.route"
      :to-url="action.url"
    />

    <template v-if="showCourseQuestionTabs">
      <BaseDivider layout="vertical" />
      <BaseButton
        :label="t('Question stats')"
        icon="chart-bar"
        only-icon
        type="primary-text"
        :route="{ name: 'GlobalReportingQuestionStats' }"
      />
      <BaseButton
        :label="t('Detailed questions stats')"
        icon="format-list-bulleted"
        only-icon
        type="primary-text"
        :route="{ name: 'GlobalReportingQuestionStatsDetail' }"
      />
    </template>

    <template v-if="showPrint || showCsv">
      <BaseDivider
        v-if="hasNavigation || showCourseQuestionTabs"
        layout="vertical"
      />
      <BaseButton
        v-if="showPrint"
        :label="t('Print')"
        icon="file-text"
        only-icon
        type="primary-text"
        @click="$emit('print')"
      />
      <BaseButton
        v-if="showCsv"
        :label="t('Export as CSV')"
        icon="file-delimited-outline"
        only-icon
        type="primary-text"
        :is-loading="csvLoading"
        @click="$emit('exportCsv')"
      />
    </template>
  </SectionHeader>
</template>

<script setup>
import { computed, onMounted, reactive } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute } from "vue-router"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseDivider from "../../components/basecomponents/BaseDivider.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import globalReportingService from "../../services/globalReportingService"

defineProps({
  title: {
    type: String,
    required: true,
  },
  // ChamiloIcons key shown before the title.
  icon: {
    type: String,
    default: "",
  },
  showPrint: {
    type: Boolean,
    default: true,
  },
  showCsv: {
    type: Boolean,
    default: false,
  },
  csvLoading: {
    type: Boolean,
    default: false,
  },
})

defineEmits(["print", "exportCsv"])

const route = useRoute()
const { t } = useI18n()
const dashboard = reactive({
  isAdministrator: false,
  isHumanResourcesManager: false,
  isSessionAdministratorOnly: false,
  canViewGlobalReports: false,
  isStudentBoss: false,
  myProgressEnabled: true,
  learningCalendarEnabled: false,
  studentFollowUpEnabled: false,
})

const isCourseList = computed(() => route.name === "GlobalReportingCourses")
const isSessionList = computed(() => route.name === "GlobalReportingSessions")
const showCourseQuestionTabs = computed(() => isCourseList.value && dashboard.isAdministrator)
const hasNavigation = computed(() => internalActions.value.length > 0 || externalActions.value.length > 0)

const returnAction = computed(() => {
  if (route.query.returnTo === "global-reporting-overview" && route.name !== "GlobalReportingOverview") {
    return {
      label: "Overview",
      route: { name: "GlobalReportingOverview" },
    }
  }

  if (route.query.returnTo !== "global-reporting-sessions" || isSessionList.value) {
    return null
  }

  const query = {}
  if (route.query.returnPage) {
    query.page = route.query.returnPage
  }
  if (route.query.returnItemsPerPage) {
    query.itemsPerPage = route.query.returnItemsPerPage
  }
  if (route.query.returnKeyword) {
    query.keyword = route.query.returnKeyword
  }

  return {
    label: "Course sessions",
    route: {
      name: "GlobalReportingSessions",
      query,
    },
  }
})

const internalActions = computed(() => {
  if (route.name === "GlobalReportingMyProgress") {
    const actions = [{ label: "View my progress", icon: "progress-star", route: { name: "GlobalReportingMyProgress" } }]

    if (dashboard.isSessionAdministratorOnly) {
      actions.unshift({ label: "Course sessions", icon: "sessions", route: { name: "GlobalReportingSessions" } })
    } else if (dashboard.canViewGlobalReports) {
      actions.unshift({ label: "Follow up", icon: "tracking", route: { name: "GlobalReportingOverview" } })
    }

    if (dashboard.isHumanResourcesManager) {
      actions.push(
        { label: "Learners", icon: "account", route: { name: "GlobalReportingLearners" } },
        { label: "Teachers", icon: "human-male-board", route: { name: "GlobalReportingTeachers" } },
        { label: "Courses", icon: "courses", route: { name: "GlobalReportingCourses" } },
        { label: "Course sessions", icon: "sessions", route: { name: "GlobalReportingSessions" } },
      )
    } else if (dashboard.isAdministrator) {
      actions.push(
        { label: "Courses", icon: "courses", route: { name: "GlobalReportingCourses" } },
        { label: "Course sessions", icon: "sessions", route: { name: "GlobalReportingSessions" } },
      )
    }

    return actions
  }

  if (isSessionList.value) {
    if (dashboard.isSessionAdministratorOnly) {
      return [
        { label: "Teachers", icon: "human-male-board", route: { name: "GlobalReportingTeachers" } },
        { label: "Course sessions", icon: "sessions", route: { name: "GlobalReportingSessions" } },
      ]
    }

    if (dashboard.isAdministrator || dashboard.isHumanResourcesManager) {
      return [
        ...(dashboard.myProgressEnabled
          ? [{ label: "View my progress", icon: "tracking", route: { name: "GlobalReportingMyProgress" } }]
          : []),
        { label: "Learners", icon: "account", route: { name: "GlobalReportingLearners" } },
        { label: "Teachers", icon: "human-male-board", route: { name: "GlobalReportingTeachers" } },
        { label: "Courses", icon: "courses", route: { name: "GlobalReportingCourses" } },
        { label: "Course sessions", icon: "sessions", route: { name: "GlobalReportingSessions" } },
        {
          label: "Assignments report",
          icon: "file-text",
          route: { name: "GlobalReportingWorksInSession" },
        },
      ]
    }

    return [{ label: "Course sessions", icon: "sessions", route: { name: "GlobalReportingSessions" } }]
  }

  if (isCourseList.value && dashboard.isAdministrator) {
    return [
      ...(dashboard.myProgressEnabled
        ? [{ label: "View my progress", icon: "tracking", route: { name: "GlobalReportingMyProgress" } }]
        : []),
      { label: "Global view", icon: "usage", route: { name: "GlobalReportingOverview" } },
      { label: "Learners", icon: "account", route: { name: "GlobalReportingLearners" } },
      { label: "Teachers", icon: "human-male-board", route: { name: "GlobalReportingTeachers" } },
      { label: "Courses", icon: "courses", route: { name: "GlobalReportingCourses" } },
      { label: "Course sessions", icon: "sessions", route: { name: "GlobalReportingSessions" } },
    ]
  }

  if (!dashboard.canViewGlobalReports) {
    const actions = dashboard.myProgressEnabled
      ? [{ label: "View my progress", icon: "tracking", route: { name: "GlobalReportingMyProgress" } }]
      : []
    if (dashboard.isStudentBoss) {
      actions.push(
        { label: "Learners", icon: "account", route: { name: "GlobalReportingLearners" } },
        {
          label: "See list of learner certificates",
          icon: "gradebook",
          route: { name: "GlobalReportingCertificates" },
        },
        { label: "Corporate report", icon: "tracking", route: { name: "GlobalReportingCompany" } },
        {
          label: "Corporate report, short version",
          icon: "graph",
          route: { name: "GlobalReportingCompanySummary" },
        },
      )
    }
    return actions
  }

  if (dashboard.isHumanResourcesManager && !dashboard.isAdministrator) {
    return [
      { label: "Overview", icon: "usage", route: { name: "GlobalReportingOverview" } },
      { label: "Learners", icon: "account", route: { name: "GlobalReportingLearners" } },
      { label: "Teachers", icon: "human-male-board", route: { name: "GlobalReportingTeachers" } },
      { label: "Courses", icon: "courses", route: { name: "GlobalReportingCourses" } },
      { label: "Course sessions", icon: "sessions", route: { name: "GlobalReportingSessions" } },
      { label: "Corporate report", icon: "tracking", route: { name: "GlobalReportingCompany" } },
      {
        label: "Corporate report, short version",
        icon: "graph",
        route: { name: "GlobalReportingCompanySummary" },
      },
    ]
  }

  const actions = [
    ...(dashboard.myProgressEnabled
      ? [{ label: "View my progress", icon: "tracking", route: { name: "GlobalReportingMyProgress" } }]
      : []),
    { label: "Global view", icon: "usage", route: { name: "GlobalReportingOverview" } },
    { label: "Learners", icon: "account", route: { name: "GlobalReportingLearners" } },
    { label: "Teachers", icon: "human-male-board", route: { name: "GlobalReportingTeachers" } },
  ]

  if (dashboard.isAdministrator) {
    actions.push(
      { label: "Admin view", icon: "certificate-not-selected", route: { name: "GlobalReportingAdmin" } },
      { label: "Exam tracking", icon: "order-bool-ascending-variant", route: { name: "GlobalReportingExams" } },
      { label: "Current courses report", icon: "courses", route: { name: "GlobalReportingCurrentCourses" } },
      {
        label: "See list of learner certificates",
        icon: "gradebook",
        route: { name: "GlobalReportingCertificates" },
      },
    )
    if (["GlobalReportingCompany", "GlobalReportingCompanySummary"].includes(route.name)) {
      actions.push(
        { label: "Corporate report", icon: "tracking", route: { name: "GlobalReportingCompany" } },
        { label: "Corporate report, short version", icon: "graph", route: { name: "GlobalReportingCompanySummary" } },
      )
    }
  }

  return actions
})

const externalActions = computed(() => {
  const skills =
    (route.name === "GlobalReportingLearners" && (dashboard.isHumanResourcesManager || dashboard.isStudentBoss)) ||
    (route.name === "GlobalReportingTeachers" && dashboard.isHumanResourcesManager)
      ? [{ label: "Skills", icon: "shield-star", route: { name: "MySkills" } }]
      : []

  if (route.name === "GlobalReportingMyProgress") {
    return []
  }

  if (isSessionList.value) {
    const actions = []

    actions.push({
      label: "Teachers time report by session",
      icon: "tracking",
      route: { name: "GlobalReportingTeacherTime" },
    })

    if (dashboard.isAdministrator && !dashboard.isSessionAdministratorOnly) {
      actions.push({
        label: "Sessions plan calendar",
        icon: "agenda-plan",
        route: { name: "CalendarSessionsPlan" },
      })
    }

    if (dashboard.isHumanResourcesManager) {
      actions.push({
        label: "Filter certificates in sessions",
        icon: "filter",
        route: { name: "GlobalReportingSessionCertificates" },
      })
    }

    return actions
  }

  if (isCourseList.value) {
    return []
  }

  const actions = [...skills]

  if (dashboard.learningCalendarEnabled) {
    actions.push({ label: "Learning calendar", icon: "agenda-plan", url: "/plugin/LearningCalendar/start.php" })
  }

  if (dashboard.studentFollowUpEnabled) {
    actions.push({ label: "Student follow-up", icon: "search", url: "/plugin/StudentFollowUp/my_students.php" })
  }

  return actions
})

/**
 * Whether the action leads to the page already shown. Its button is disabled instead.
 * @param {{route: {name: string}}} action
 * @returns {boolean}
 */
function isCurrentPage(action) {
  return route.name === action.route.name
}

async function loadDashboard() {
  try {
    Object.assign(dashboard, await globalReportingService.getDashboard())
  } catch {
    // The page itself displays the loading error. The toolbar stays usable with its base actions.
  }
}

onMounted(loadDashboard)
</script>
