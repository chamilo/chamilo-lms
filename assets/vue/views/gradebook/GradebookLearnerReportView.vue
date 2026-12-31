<template>
  <section class="space-y-4">
    <div class="flex flex-wrap items-center justify-between gap-2">
      <div class="flex flex-wrap items-center gap-2">
        <BaseButton
          :label="t('Back')"
          :route="backRoute"
          icon="back"
          only-icon
          type="primary-text"
        />
        <BaseButton
          v-if="report?.canManage && report?.settings?.allowSkillRelItems"
          :label="t('Skills')"
          :route="skillsRoute"
          icon="progress-star"
          type="primary"
        />
        <BaseButton
          v-if="report?.learner?.id"
          :label="t('Export badges')"
          :route="badgesRoute"
          icon="export"
          type="primary"
        />
        <BaseButton
          v-if="report && (report.canManage || report.settings?.hidePdfReportButton !== true)"
          :label="t('Export to PDF')"
          :to-url="gradebookService.buildExportUrl('learner', 'pdf', getContextParams())"
          icon="file-pdf"
          type="primary"
        />
        <BaseButton
          v-if="canEditComment"
          :label="t('Add comment')"
          icon="comment"
          type="secondary"
          @click="openCommentDialog"
        />
      </div>
    </div>

    <div
      v-if="isLoading && !report"
      class="rounded-xl border border-gray-20 bg-white p-6 text-center text-sm text-gray-90 shadow-sm"
    >
      {{ t("Loading") }}...
    </div>

    <template v-else-if="report">
      <div class="rounded-xl border border-gray-20 bg-white p-4 shadow-sm">
        <div class="flex flex-wrap items-start justify-between gap-4">
          <BaseUserAvatar
            :alt="report.learner?.fullName || t('Learner')"
            :image-url="report.learner?.avatar"
            size="xlarge"
          />
          <div class="flex-1">
            <p
              v-if="categorySubtitle"
              class="text-sm text-gray-90"
            >
              {{ categorySubtitle }}
            </p>
            <h1 class="mt-1 text-xl font-semibold text-gray-90">
              {{ report.learner?.fullName || t("Learner") }}
            </h1>
            <div class="mt-1 flex flex-wrap gap-x-4 gap-y-1 text-sm text-gray-90">
              <span v-if="report.learner?.username">{{ report.learner.username }}</span>
              <span v-if="report.learner?.officialCode">{{ report.learner.officialCode }}</span>
              <a
                v-if="report.settings?.showEmailAddresses && report.learner?.email"
                class="text-primary hover:underline"
                :href="`mailto:${report.learner.email}`"
              >
                {{ report.learner.email }}
              </a>
            </div>
          </div>

          <BaseMessage
            v-if="report.total"
            :title="t('Result')"
            type="info"
          >
            <div class="text-lg">
              <template v-if="report.total.score !== null && report.total.score !== undefined">
                {{ formatWeightedScore(report.total.score, report.settings?.numberDecimals) }}
                <template v-if="report.total.maxScore !== null && report.total.maxScore !== undefined">
                  / {{ formatWeightedScore(report.total.maxScore, report.settings?.numberDecimals) }}
                </template>
                <template v-if="report.total.percentage !== null && report.total.percentage !== undefined">
                  ({{ formatNumber(report.total.percentage) }}%)
                </template>
              </template>
              <span v-else>-</span>
            </div>
          </BaseMessage>
        </div>

        <div
          v-if="report.canManage && report.settings?.allowComments && report.comment"
          class="mt-4 rounded-lg bg-gray-10 p-3 text-sm text-gray-90"
        >
          <div class="font-semibold">{{ t("Comment") }}</div>
          <p class="mt-1 whitespace-pre-line">{{ report.comment }}</p>
        </div>
      </div>

      <BaseTable
        :is-loading="isLoading"
        :text-for-empty="t('No data available')"
        :total-items="rows.length"
        :values="rows"
        data-key="rowKey"
      >
        <Column
          :header="t('Type')"
          field="typeLabel"
          header-style="width: 3rem"
          sortable
        >
          <template #body="{ data }">
            <BaseIcon
              :icon="data.icon"
              :title="t(data.typeLabel)"
              size="small"
            />
          </template>
        </Column>
        <Column
          :header="t('Assessment')"
          field="title"
          sortable
        >
          <template #body="{ data }">
            <div class="flex min-w-0 flex-wrap items-center gap-2">
              <RouterLink
                v-if="report.canManage && 'evaluation' === data.kind"
                :to="{
                  name: 'GradebookEvaluationResults',
                  params: { node: route.params.node, evaluationId: data.id },
                  query: { ...route.query },
                }"
                class="break-words font-semibold text-primary hover:underline"
              >
                {{ data.title }}
              </RouterLink>
              <RouterLink
                v-else-if="data.url"
                :to="data.url"
                class="break-words font-semibold text-primary hover:underline"
              >
                {{ data.title }}
              </RouterLink>
              <span
                v-else
                class="break-words font-semibold text-gray-90"
              >
                {{ data.title }}
              </span>
              <BaseTag
                v-if="'link' === data.kind"
                :label="t(data.typeLabel)"
                type="info"
              />
            </div>
          </template>
        </Column>
        <Column
          :header="t('Course')"
          field="courseTitle"
          sortable
        />
        <Column
          :header="t('Category')"
          field="categoryTitle"
          sortable
        />
        <Column
          :header="t('Score average')"
          field="averagePercentage"
          sortable
        >
          <template #body="{ data }">
            <span v-if="data.averageScore !== null && data.averageScore !== undefined">
              {{ formatNumber(data.averageScore) }}
              <template v-if="data.averageMaxScore !== null && data.averageMaxScore !== undefined">
                / {{ formatNumber(data.averageMaxScore) }}
              </template>
            </span>
            <span v-else>-</span>
          </template>
        </Column>
        <Column
          :header="t('Result')"
          field="percentage"
          sortable
        >
          <template #body="{ data }">
            <span v-if="data.score !== null && data.score !== undefined">
              {{ formatNumber(data.score) }}
              <template v-if="data.maxScore !== null && data.maxScore !== undefined">
                / {{ formatNumber(data.maxScore) }}
              </template>
              <template v-if="data.percentage !== null && data.percentage !== undefined">
                ({{ formatNumber(data.percentage) }}%)
              </template>
            </span>
            <span v-else>-</span>
          </template>
        </Column>
        <Column
          v-if="report.settings?.customScoreDisplay"
          :header="t('Ranking')"
          field="percentage"
          sortable
        >
          <template #body="{ data }">
            {{ data.ranking || "-" }}
          </template>
        </Column>
      </BaseTable>

      <figure
        v-if="!report.canManage && rows.length"
        class="rounded-xl border border-gray-20 bg-white p-4 shadow-sm"
        data-testid="gradebook-learner-chart"
      >
        <figcaption class="mb-4 text-center font-semibold text-gray-90">{{ t("Results and feedback") }}</figcaption>
        <BaseChart
          :data="chartData"
          :options="chartOptions"
          type="line"
        />
      </figure>
    </template>

    <BaseDialog
      v-model:is-visible="commentDialogVisible"
      :title="t('Add comment')"
      header-icon="comment"
    >
      <BaseTextArea
        id="gradebook-learner-comment"
        v-model="commentForm"
        label="Comment"
        name="gradebook_learner_comment"
        rows="6"
      />

      <template #footer>
        <BaseButton
          :disabled="isSavingComment"
          :is-loading="isSavingComment"
          :label="t('Save')"
          icon="save"
          type="success"
          @click="saveComment"
        />
      </template>
    </BaseDialog>
  </section>
</template>

<script setup>
import { computed, onMounted, ref, watch } from "vue"
import { useI18n } from "vue-i18n"
import { useNotification } from "../../composables/notification"
import { useRoute } from "vue-router"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseChart from "../../components/basecomponents/BaseChart.vue"
import BaseDialog from "../../components/basecomponents/BaseDialog.vue"
import BaseIcon from "../../components/basecomponents/BaseIcon.vue"
import BaseMessage from "../../components/basecomponents/BaseMessage.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import BaseTag from "../../components/basecomponents/BaseTag.vue"
import BaseTextArea from "../../components/basecomponents/BaseTextArea.vue"
import BaseUserAvatar from "../../components/basecomponents/BaseUserAvatar.vue"
import gradebookService from "../../services/gradebookService"
import { formatWeightedScore } from "../../utils/gradebookScore"

const { t } = useI18n()
const { showErrorNotification, showSuccessNotification } = useNotification()
const route = useRoute()

const report = ref(null)
const isLoading = ref(false)
const isSavingComment = ref(false)
const commentDialogVisible = ref(false)
const commentForm = ref("")

const rows = computed(() =>
  (report.value?.rows || []).map((row) => ({
    ...row,
    rowKey: `${row.kind}-${row.id}`,
    averagePercentage: row.averageMaxScore ? (100 * row.averageScore) / row.averageMaxScore : null,
  })),
)
// The results of the learner next to the average of the course, as the percentages of the maximum.
const chartData = computed(() => ({
  labels: rows.value.map(({ title }) => title),
  datasets: [
    {
      label: t("Me"),
      backgroundColor: "rgb(255, 99, 132)",
      borderColor: "rgb(255, 99, 132)",
      data: rows.value.map(({ percentage }) => Number(percentage || 0)),
    },
    {
      label: t("Average"),
      backgroundColor: "rgb(75, 192, 192)",
      borderColor: "rgb(75, 192, 192)",
      data: rows.value.map(({ averagePercentage }) => Number(averagePercentage || 0)),
    },
  ],
}))
const chartOptions = {
  scales: { y: { beginAtZero: true, max: 100, ticks: { callback: (value) => `${value}%` } } },
}
const categorySubtitle = computed(() => {
  const categoryId = Number(getQueryValue(route.query.categoryId) || 0)
  if (categoryId <= 0) {
    return ""
  }

  return String(report.value?.category?.title || "").trim()
})

const canEditComment = computed(
  () =>
    true === report.value?.canManage &&
    true === report.value?.settings?.allowComments &&
    Boolean(report.value?.commentCsrfToken),
)
const skillsRoute = computed(() => ({
  name: "GradebookLearnerSkills",
  params: { node: route.params.node, userId: report.value?.learner?.id || route.params.userId },
  query: { ...route.query },
}))
const badgesRoute = computed(() => ({
  name: "GradebookBadges",
  params: { node: route.params.node, userId: report.value?.learner?.id || route.params.userId },
  query: { ...route.query },
}))

const backRoute = computed(() => {
  if (route.params.userId) {
    return {
      name: "GradebookStudentsReport",
      params: { node: route.params.node },
      query: { ...route.query },
    }
  }

  return {
    name: "GradebookList",
    params: { node: route.params.node },
    query: { ...route.query },
  }
})

function getQueryValue(value) {
  return Array.isArray(value) ? value[0] : value
}

function getContextParams() {
  const params = {
    cid: getQueryValue(route.query.cid),
    sid: getQueryValue(route.query.sid),
    gid: getQueryValue(route.query.gid),
    node: route.params.node,
  }
  const categoryId = Number(getQueryValue(route.query.categoryId) || 0)
  if (categoryId > 0) {
    params.categoryId = categoryId
  }
  const userId = Number(route.params.userId || 0)
  if (userId > 0) {
    params.userId = userId
  }

  return params
}

function extractErrorMessage(error) {
  return error?.response?.data?.detail || error?.response?.data?.["hydra:description"] || t("An error occurred")
}

function formatNumber(value) {
  const number = Number(value)
  if (!Number.isFinite(number)) {
    return "-"
  }

  return number.toFixed(Number(report.value?.settings?.numberDecimals ?? 2))
}

async function loadReport() {
  isLoading.value = true

  try {
    report.value = await gradebookService.getLearnerReport(getContextParams())
  } catch (error) {
    console.error("Failed to load Gradebook learner report:", error)
    showErrorNotification(extractErrorMessage(error))
  } finally {
    isLoading.value = false
  }
}

function openCommentDialog() {
  commentForm.value = report.value?.comment || ""
  commentDialogVisible.value = true
}

async function saveComment() {
  if (!canEditComment.value || isSavingComment.value) {
    return
  }

  isSavingComment.value = true

  try {
    const response = await gradebookService.saveComment(
      {
        categoryId: Number(report.value?.category?.id || 0),
        userId: Number(report.value?.learner?.id || 0),
        comment: commentForm.value,
        submittedCsrfToken: report.value.commentCsrfToken,
      },
      getContextParams(),
    )
    report.value.comment = response.comment || ""
    commentDialogVisible.value = false
    showSuccessNotification(t("Saved"))
  } catch (error) {
    console.error("Failed to save Gradebook learner comment:", error)
    showErrorNotification(extractErrorMessage(error))
  } finally {
    isSavingComment.value = false
  }
}

onMounted(loadReport)
watch(
  () => [
    route.query.cid,
    route.query.sid,
    route.query.gid,
    route.query.categoryId,
    route.params.node,
    route.params.userId,
  ],
  loadReport,
)
</script>
