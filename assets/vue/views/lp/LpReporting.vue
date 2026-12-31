<script setup>
import { computed, onMounted, ref } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute, useRouter } from "vue-router"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseCheckbox from "../../components/basecomponents/BaseCheckbox.vue"
import BaseSelect from "../../components/basecomponents/BaseSelect.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import BaseTag from "../../components/basecomponents/BaseTag.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import LpReportingLearnerDetail from "../../components/lp/LpReportingLearnerDetail.vue"
import { useNotification } from "../../composables/notification"
import { useConfirmation } from "../../composables/useConfirmation"
import { formatDate, formatDuration, formatPercentage } from "../../composables/lp/reportingFormat"
import lpService from "../../services/lpService"
import { usePlatformConfig } from "../../store/platformConfig"

const props = defineProps({
  embedded: {
    type: Boolean,
    default: false,
  },
})
const emit = defineEmits(["close"])

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const platformConfig = usePlatformConfig()
const { requireConfirmation } = useConfirmation()
const { showErrorNotification, showSuccessNotification } = useNotification()

const report = ref(null)
const isLoading = ref(false)
const isResetting = ref(false)
const recycleOpen = ref(false)
const recycleItems = ref([])
const recycleLoading = ref(false)
const restoringArchiveId = ref(0)
const recalculatingUserId = ref(0)
const groupFilter = ref(String(route.query.groupFilter || ""))
const showTeachers = ref(["1", "true", "yes", "on"].includes(String(route.query.showTeachers || "").toLowerCase()))
const deleteExerciseAttempts = ref(false)
const selectedStudentId = ref(Number(route.query.studentId || 0))

const selfMode = computed(
  () =>
    props.embedded ||
    route.name === "LpRuntimeReporting" ||
    ["1", "true", "yes", "on"].includes(String(route.query.self || "").toLowerCase()),
)
const lpId = computed(() => Number(route.params.lpId || 0))
const contextParams = computed(() => ({
  cid: Number(route.query.cid || 0),
  sid: Number(route.query.sid || 0),
  gid: Number(route.query.gid || 0),
}))
const filterOptions = computed(() => [{ label: t("All"), value: "" }, ...(report.value?.groupOptions || [])])
const hasLearners = computed(() => (report.value?.learners || []).length > 0)
const reportingPdfUrl = computed(() => lpService.buildReportingPdfUrl(lpId.value, reportingParams(0)))

function reportingParams(studentId = selectedStudentId.value) {
  const params = {
    ...contextParams.value,
    groupFilter: selfMode.value ? undefined : groupFilter.value || undefined,
    self: selfMode.value ? 1 : undefined,
    showTeachers: selfMode.value || showTeachers.value ? 1 : 0,
  }

  if (studentId > 0) {
    params.studentId = studentId
  }

  return params
}

function syncRouteQuery(studentId = selectedStudentId.value) {
  const query = {
    ...route.query,
    cid: contextParams.value.cid || undefined,
    sid: contextParams.value.sid || undefined,
    gid: contextParams.value.gid || undefined,
    groupFilter: selfMode.value ? undefined : groupFilter.value || undefined,
    self: selfMode.value ? 1 : undefined,
    showTeachers: selfMode.value || showTeachers.value ? 1 : undefined,
    studentId: studentId > 0 ? studentId : undefined,
  }

  router.replace({ query })
}

async function loadReporting(studentId = selectedStudentId.value) {
  if (!lpId.value || !contextParams.value.cid) {
    showErrorNotification(t("An error occurred"))
    return
  }

  isLoading.value = true

  try {
    report.value = await lpService.getReporting(lpId.value, reportingParams(studentId))
    selectedStudentId.value = Number(report.value?.detail?.user?.id || 0)
    syncRouteQuery(selectedStudentId.value)
  } catch (error) {
    showErrorNotification(error?.response?.data?.detail || error)
  } finally {
    isLoading.value = false
  }
}

async function applyFilters() {
  selectedStudentId.value = 0
  await loadReporting(0)
}

async function toggleTeachers() {
  showTeachers.value = !showTeachers.value
  await applyFilters()
}

async function openLearnerDetail(learner) {
  selectedStudentId.value = Number(learner.id || 0)
  await loadReporting(selectedStudentId.value)
}

function closeLearnerDetail() {
  selectedStudentId.value = 0
  report.value = {
    ...report.value,
    detail: {},
  }
  syncRouteQuery(0)
}

async function loadRecycleBin() {
  recycleLoading.value = true
  try {
    const response = await lpService.getTrackingRecycleBin(lpId.value, reportingParams(0))
    recycleItems.value = response?.items || []
  } catch (error) {
    showErrorNotification(error)
  } finally {
    recycleLoading.value = false
  }
}

async function toggleRecycleBin() {
  recycleOpen.value = !recycleOpen.value
  if (recycleOpen.value) {
    await loadRecycleBin()
  }
}

function confirmRecycleRestore(archive) {
  requireConfirmation({
    message: t("Are you sure you want to restore the learner's progress?"),
    accept: () => restoreRecycleArchive(Number(archive.id)),
  })
}

async function restoreRecycleArchive(archiveId) {
  restoringArchiveId.value = archiveId
  try {
    await lpService.restoreTrackingRecycleBin(lpId.value, archiveId, reportingParams(0))
  } catch (error) {
    showErrorNotification(error)
    return
  } finally {
    restoringArchiveId.value = 0
  }

  // Restore has succeeded; a later refresh failure must not leave this row visible.
  recycleItems.value = recycleItems.value.filter((item) => Number(item.id) !== archiveId)
  showSuccessNotification(t("Learning path tracking restored"))

  // The restored archive is already removed from the visible list.
  // Avoid a redundant recycle-bin request immediately after the successful write.
  await loadReporting(selectedStudentId.value)
}

function confirmReset(userIds) {
  if (!userIds.length) {
    return
  }

  requireConfirmation({
    message: t("Are you sure to delete results"),
    accept: () => resetUsers(userIds),
  })
}

async function resetUsers(userIds) {
  isResetting.value = true

  try {
    await lpService.resetReporting(lpId.value, reportingParams(0), {
      userIds,
      deleteExerciseAttempts: deleteExerciseAttempts.value,
    })

    if (userIds.includes(selectedStudentId.value)) {
      selectedStudentId.value = 0
    }

    showSuccessNotification(t("Learning path was reset for the learner"))
    await loadReporting(selectedStudentId.value)
    if (recycleOpen.value) {
      await loadRecycleBin()
    }
  } catch (error) {
    showErrorNotification(error)
  } finally {
    isResetting.value = false
  }
}

function confirmResetAll() {
  confirmReset((report.value?.learners || []).map((learner) => Number(learner.id)).filter((id) => id > 0))
}

function confirmRecalculate(userId) {
  if (userId <= 0) {
    return
  }

  requireConfirmation({
    message: t("Recalculate results"),
    accept: () => recalculateUser(userId),
  })
}

async function recalculateUser(userId) {
  recalculatingUserId.value = userId

  try {
    await lpService.recalculateReporting(lpId.value, reportingParams(0), {
      userId,
    })

    showSuccessNotification(t("Results recalculated"))
    await loadReporting(selectedStudentId.value)
  } catch (error) {
    showErrorNotification(error)
  } finally {
    recalculatingUserId.value = 0
  }
}

function goBack() {
  if (props.embedded) {
    emit("close")

    return
  }

  if ("toolbox" === route.query.returnTo) {
    router.push({
      name: "ToolboxList",
      params: { node: route.params.node },
      query: contextParams.value,
    })

    return
  }

  if ("global-reporting-learner-course-detail" === route.query.returnTo) {
    const returnUserId = Number(route.query.returnUserId || route.query.studentId || 0)
    const returnCourseId = Number(route.query.returnCourseId || route.query.cid || 0)

    if (returnUserId > 0 && returnCourseId > 0) {
      router.push({
        name: "GlobalReportingLearnerCourseDetail",
        params: {
          userId: returnUserId,
          courseId: returnCourseId,
        },
        query: {
          sid: Number(route.query.returnSessionId || route.query.sid || 0) || undefined,
          returnPage: route.query.returnPage || undefined,
          returnItemsPerPage: route.query.returnItemsPerPage || undefined,
          returnKeyword: route.query.returnKeyword || undefined,
          returnActive: route.query.returnActive || undefined,
          returnSleepingDays: route.query.returnSleepingDays || undefined,
          returnTo: route.query.returnParentTo || undefined,
          returnOverviewSessionId:
            route.query.returnParentTo === "admin-session-overview" ? route.query.returnOverviewSessionId : undefined,
          returnList: route.query.returnList || undefined,
          returnStatus: route.query.returnStatus || undefined,
        },
      })

      return
    }
  }

  if (selfMode.value) {
    router.push({
      name: "LpRuntime",
      params: {
        node: route.params.node,
        lpId: lpId.value,
      },
      query: {
        ...contextParams.value,
        gradebook: route.query.gradebook || undefined,
        isStudentView: platformConfig.isStudentViewActive ? "true" : "false",
        item_id: Number(route.query.returnItemId || 0) || undefined,
        origin: "learnpath",
      },
    })

    return
  }

  router.push({
    name: "LpList",
    params: { node: route.params.node },
    query: contextParams.value,
  })
}

onMounted(() => loadReporting(selectedStudentId.value))
</script>

<template>
  <section
    :class="['flex flex-col gap-6', { 'min-h-full rounded-lg border border-gray-25 bg-white p-5 lg:p-7': embedded }]"
  >
    <SectionHeader
      :show-student-view-button="false"
      :title="t('Learner score')"
    >
      <div class="lp-report-no-print flex flex-wrap items-center justify-end gap-1">
        <BaseButton
          :label="t('Back')"
          icon="back"
          only-icon
          size="small"
          type="tertiary-alternative-text"
          @click="goBack"
        />
        <BaseButton
          v-if="hasLearners"
          :label="t('Export to PDF')"
          :to-url="reportingPdfUrl"
          icon="file-pdf"
          only-icon
          size="small"
          type="primary-text"
        />
        <BaseButton
          v-if="!selfMode"
          :label="t('Recycle bin')"
          icon="delete"
          only-icon
          size="small"
          type="secondary-text"
          @click="toggleRecycleBin"
        />
        <BaseButton
          v-if="hasLearners && !selfMode"
          :disabled="isResetting"
          :is-loading="isResetting"
          :label="t('Clean')"
          icon="clear-all"
          only-icon
          size="small"
          type="danger-text"
          @click="confirmResetAll"
        />
      </div>
    </SectionHeader>

    <p
      v-if="report?.lpTitle"
      class="text-sm text-gray-90"
    >
      {{ report.lpTitle }}
    </p>

    <section
      v-if="recycleOpen && !selfMode"
      class="lp-report-no-print flex flex-col gap-3"
    >
      <SectionHeader
        :show-student-view-button="false"
        :title="t('Recycle bin')"
        size="3"
      >
        <BaseButton
          :disabled="recycleLoading"
          :label="t('Refresh')"
          icon="refresh"
          only-icon
          size="small"
          type="secondary-text"
          @click="loadRecycleBin"
        />
      </SectionHeader>
      <BaseTable
        :is-loading="recycleLoading"
        :total-items="recycleItems.length"
        :values="recycleItems"
        :text-for-empty="t('No deleted results')"
      >
        <Column :header="t('Learner')">
          <template #body="{ data }">
            {{
              (report?.learners || []).find((student) => Number(student.id) === Number(data.user_id))?.name ||
              `${t("User")} #${data.user_id}`
            }}
          </template>
        </Column>
        <Column :header="t('Deleted at')">
          <template #body="{ data }">{{ data.deleted_at }}</template>
        </Column>
        <Column :header="t('Actions')">
          <template #body="{ data }">
            <BaseButton
              :label="t('Restore')"
              icon="refresh"
              only-icon
              size="small"
              type="primary-text"
              :disabled="restoringArchiveId > 0"
              :is-loading="restoringArchiveId === Number(data.id)"
              @click="confirmRecycleRestore(data)"
            />
          </template>
        </Column>
      </BaseTable>
    </section>

    <div
      v-if="!selfMode"
      class="lp-report-no-print flex flex-col gap-4"
    >
      <div class="flex flex-col gap-4 lg:flex-row lg:items-end lg:justify-between">
        <div class="flex min-w-0 flex-1 flex-col gap-4 md:flex-row md:items-end">
          <BaseSelect
            v-if="filterOptions.length > 1"
            id="lp-report-group-filter"
            v-model="groupFilter"
            class="w-full md:max-w-md"
            name="group_filter"
            :label="report?.allowUserGroups ? `${t('Groups')} / ${t('Classes')}` : t('Groups')"
            :options="filterOptions"
            option-label="label"
            option-value="value"
            @update:model-value="applyFilters"
          />

          <BaseCheckbox
            id="lp-report-delete-exercise-attempts"
            v-model="deleteExerciseAttempts"
            name="delete_exercise_attempts"
            :label="t('Delete exercise attempts')"
          />
        </div>

        <BaseButton
          :label="showTeachers ? t('Hide teachers') : t('Show teachers')"
          :icon="showTeachers ? 'eye-off' : 'eye-on'"
          only-icon
          size="small"
          type="info"
          @click="toggleTeachers"
        />
      </div>
    </div>

    <div v-if="!selfMode && (isLoading || report)">
      <BaseTable
        :is-loading="isLoading"
        :text-for-empty="t('No users added yet.')"
        :total-items="report?.learners?.length || 0"
        :values="report?.learners || []"
        data-key="id"
      >
        <Column
          :header="t('First name')"
          field="firstname"
          sortable
        />
        <Column
          :header="t('Last name')"
          field="lastname"
          sortable
        />
        <Column
          v-if="report?.showEmail"
          :header="t('Email')"
          field="email"
        />
        <Column :header="report?.allowUserGroups ? `${t('Groups')} / ${t('Classes')}` : t('Groups')">
          <template #body="{ data }">
            <div class="flex flex-wrap gap-1">
              <BaseTag
                v-for="name in [...(data.groups || []), ...(data.classes || [])]"
                :key="name"
                :label="name"
                type="neutral"
              />
              <span v-if="!(data.groups?.length || data.classes?.length)">-</span>
            </div>
          </template>
        </Column>
        <Column
          v-if="!report?.hideTime"
          :header="t('Time')"
        >
          <template #body="{ data }">
            {{ formatDuration(data.timeSeconds) }}
          </template>
        </Column>
        <Column :header="t('Progress')">
          <template #body="{ data }">
            <div class="flex min-w-32 items-center gap-2">
              <div class="h-2 flex-1 overflow-hidden rounded-full bg-gray-20">
                <div
                  class="h-full rounded-full bg-support-4"
                  :style="{ width: `${Math.max(0, Math.min(100, Number(data.progress || 0)))}%` }"
                />
              </div>
              <span class="w-12 text-end text-sm">{{ formatPercentage(data.progress) }}</span>
            </div>
          </template>
        </Column>
        <Column :header="t('Score')">
          <template #body="{ data }">
            {{ formatPercentage(data.score) }}
          </template>
        </Column>
        <Column :header="t('Last connection')">
          <template #body="{ data }">
            {{ formatDate(data.lastConnection) }}
          </template>
        </Column>
        <Column
          :header="t('Actions')"
          class="lp-report-no-print"
        >
          <template #body="{ data }">
            <div class="flex items-center justify-end gap-1">
              <BaseButton
                :label="t('Reporting')"
                :to-url="data.generalReportingUrl"
                icon="tracking"
                only-icon
                size="small"
                type="primary-text"
              />
              <BaseButton
                :label="t('Details')"
                icon="information"
                only-icon
                size="small"
                type="primary-text"
                @click="openLearnerDetail(data)"
              />
              <BaseButton
                :disabled="isResetting"
                :label="t('Clean')"
                icon="clear-all"
                only-icon
                size="small"
                type="danger-text"
                @click="confirmReset([Number(data.id)])"
              />
              <BaseButton
                :disabled="recalculatingUserId > 0"
                :is-loading="recalculatingUserId === Number(data.id)"
                :label="t('Recalculate results')"
                icon="refresh"
                only-icon
                size="small"
                type="secondary-text"
                @click="confirmRecalculate(Number(data.id))"
              />
            </div>
          </template>
        </Column>
      </BaseTable>
    </div>

    <LpReportingLearnerDetail
      v-if="report?.detail?.user"
      :key="report.detail.user.id"
      class="lp-report-no-print"
      :report="report"
    >
      <BaseButton
        v-if="!selfMode"
        :label="t('Close')"
        icon="close"
        only-icon
        size="small"
        type="tertiary-alternative"
        @click="closeLearnerDetail"
      />
    </LpReportingLearnerDetail>
  </section>
</template>
