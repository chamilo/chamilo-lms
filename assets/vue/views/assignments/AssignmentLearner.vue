<template>
  <div data-testid="assignment-learner">
    <SectionHeader
      :show-student-view-button="false"
      :title="learner?.fullName || t('Learner')"
    >
      <BaseButton
        :label="t('Back')"
        icon="back"
        only-icon
        type="tertiary-alternative-text"
        @click="router.push({ name: 'AssignmentsList', params: { node: route.params.node }, query: courseQuery })"
      />
      <template v-if="submissions.length">
        <BaseButton
          :label="t('Export to PDF')"
          :to-url="assignmentService.getLearnerDownloadUrl(userId, 'export.pdf')"
          icon="file-pdf"
          only-icon
          type="tertiary-alternative"
        />
        <BaseButton
          v-if="submissions.some((submission) => submission.hasFile)"
          :label="t('Download')"
          :to-url="assignmentService.getLearnerDownloadUrl(userId, 'files.zip')"
          icon="zip-pack"
          only-icon
          type="primary"
        />
        <BaseButton
          :label="t('Delete all papers')"
          :is-loading="deleting"
          icon="delete"
          only-icon
          type="danger"
          @click="confirmDeletion"
        />
      </template>
    </SectionHeader>

    <BaseTable
      :is-loading="loading"
      :total-items="submissions.length"
      :values="submissions"
      data-key="id"
    >
      <Column
        :header="t('Title')"
        field="assignmentTitle"
        sortable
      >
        <template #body="{ data }">{{ data.assignmentTitle }} [{{ data.title }}]</template>
      </Column>
      <Column
        :header="t('Time of reception')"
        field="sentDate"
        sortable
      >
        <template #body="{ data }">{{ abbreviatedDatetime(data.sentDate) }}</template>
      </Column>
      <Column
        :header="t('Deadline')"
        field="deadline"
        sortable
      >
        <template #body="{ data }">{{ data.deadline ? abbreviatedDatetime(data.deadline) : "-" }}</template>
      </Column>
      <Column
        :header="t('Score')"
        field="score"
        sortable
      >
        <template #body="{ data }">
          <span v-if="data.score === null">{{ t("Not graded yet") }}</span>
          <span v-else>{{ data.score }}{{ data.maximumScore ? ` / ${data.maximumScore}` : "" }}</span>
        </template>
      </Column>
      <Column :header="t('Actions')">
        <template #body="{ data }">
          <div class="flex gap-2">
            <BaseButton
              :label="t('Correct and rate')"
              icon="reply-all"
              only-icon
              size="small"
              type="success-text"
              @click="openSubmission(data)"
            />
            <BaseButton
              v-if="data.hasFile"
              :label="t('Download')"
              :to-url="assignmentService.getSubmissionDownloadUrl(data.id)"
              icon="download"
              only-icon
              size="small"
              type="primary-text"
            />
          </div>
        </template>
      </Column>
    </BaseTable>

    <CorrectAndRateModal
      v-if="openedSubmission"
      v-model="dialogVisible"
      :item="openedSubmission"
      @comment-sent="loadSubmissions"
    />
  </div>
</template>

<script setup>
import { nextTick, onMounted, ref } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute, useRouter } from "vue-router"
import Column from "primevue/column"
import CorrectAndRateModal from "../../components/assignments/CorrectAndRateModal.vue"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import { useFormatDate } from "../../composables/formatDate"
import { useNotification } from "../../composables/notification"
import { useConfirmation } from "../../composables/useConfirmation"
import assignmentService from "../../services/assignmentService"
import { getCourseContext } from "../../utils/courseContext"

// What one learner handed in, in all the assignments of the course.
const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const { abbreviatedDatetime } = useFormatDate()
const { showSuccessNotification, showErrorNotification } = useNotification()
const { requireConfirmation } = useConfirmation()

const { cid, sid, gid } = getCourseContext()
const courseQuery = { cid, sid: sid || 0, gid: gid || 0 }
const userId = Number(route.params.userId)

const learner = ref(null)
const submissions = ref([])
const loading = ref(false)
const deleting = ref(false)
const openedSubmission = ref(null)
const dialogVisible = ref(false)

async function loadSubmissions() {
  loading.value = true
  try {
    const response = await assignmentService.getLearnerSubmissions(userId)
    learner.value = response.learner
    submissions.value = response.items
  } catch (error) {
    showErrorNotification(error)
  } finally {
    loading.value = false
  }
}

async function openSubmission({ id }) {
  try {
    openedSubmission.value = await assignmentService.getPublication(id, courseQuery)
    // The dialog loads its content when it goes from closed to open.
    await nextTick()
    dialogVisible.value = true
  } catch (error) {
    showErrorNotification(error)
  }
}

function confirmDeletion() {
  requireConfirmation({
    title: t("Delete all papers"),
    message: `${t("Are you sure you want to delete")}: ${learner.value.fullName}`,
    accept: async () => {
      deleting.value = true
      try {
        const { deleted, locked } = await assignmentService.deleteLearnerSubmissions(userId)
        if (deleted > 0) {
          showSuccessNotification(t("Deleted"))
        }
        if (locked > 0) {
          showErrorNotification(
            t(
              "This option is not available because this activity is contained by an assessment, which is currently locked. To unlock the assessment, ask your platform administrator.",
            ),
          )
        }
      } catch (error) {
        showErrorNotification(error)
      } finally {
        deleting.value = false
        await loadSubmissions()
      }
    },
  })
}

onMounted(loadSubmissions)
</script>
