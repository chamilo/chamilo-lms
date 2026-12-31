<template>
  <div>
    <BaseTable
      :is-loading="loading"
      v-model:multi-sort-meta="sortFields"
      v-model:rows="loadParams.itemsPerPage"
      :total-items="totalRecords"
      :values="submissions"
      data-key="@id"
      lazy
      @page="onPage"
      @sort="onSort"
    >
      <Column :header="t('Type')">
        <template #body="{}">
          <div class="flex justify-center">
            <BaseIcon icon="file-generic" />
          </div>
        </template>
      </Column>

      <Column
        field="title"
        :header="t('Title')"
      />

      <Column :header="t('Feedback')">
        <template #body="{ data }">
          <div
            v-if="hasVisibleFeedback(data)"
            class="flex flex-col items-start gap-1 py-1"
          >
            <BaseAppLink
              v-if="data.correctionTitle && data.correctionDownloadUrl"
              :url="data.correctionDownloadUrl"
              target="_blank"
              download
              class="table-link inline-flex items-center gap-2 max-w-[260px]"
              :title="data.correctionTitle"
            >
              <BaseIcon
                class="shrink-0"
                icon="check"
                size="small"
              />
              <span class="truncate">
                {{ data.correctionTitle }}
              </span>
            </BaseAppLink>

            <span
              v-else-if="data.correctionTitle"
              class="inline-flex max-w-[260px] items-center gap-2 text-body-2"
              :title="data.correctionTitle"
            >
              <BaseIcon
                class="shrink-0"
                icon="check"
                size="small"
              />
              <span class="truncate">
                {{ data.correctionTitle }}
              </span>
            </span>

            <BaseButton
              v-if="data.comments && data.comments.length > 0"
              :label="String(data.comments.length)"
              :title="t('Comments')"
              icon="comment"
              size="small"
              type="tertiary-text"
              @click="openCommentDialog(data)"
            />
          </div>

          <span v-else>—</span>
        </template>
      </Column>

      <Column :header="t('Score')">
        <template #body="{ data }">
          <BaseTag
            v-if="hasReceivedGrade(data) && data.publicationParent?.qualification"
            :label="`${Number(data.qualification).toFixed(1)} / ${Number(data.publicationParent.qualification).toFixed(1)}`"
            :type="scoreType(data)"
            class="whitespace-nowrap"
          />
          <span v-else>{{ t("Not graded yet") }}</span>
        </template>
      </Column>

      <Column
        field="sentDate"
        :header="t('Date')"
      >
        <template #body="{ data }">
          {{ abbreviatedDatetime(data.sentDate) }}
        </template>
      </Column>

      <Column :header="t('Actions')">
        <template #body="{ data }">
          <div class="flex justify-center gap-2">
            <BaseButton
              v-if="flags.allowFile"
              icon="download"
              only-icon
              size="small"
              :class="actionBtnClass"
              :label="t('Download')"
              @click="downloadSubmission(data)"
              type="primary-text"
            />
            <BaseButton
              v-if="flags.allowText"
              icon="reply-all"
              only-icon
              size="small"
              :class="actionBtnClass"
              :label="t('Comment')"
              @click="correctAndRate(data)"
              type="success-text"
            />
            <BaseButton
              v-if="data.canEdit"
              icon="edit"
              only-icon
              size="small"
              :class="actionBtnClass"
              :label="t('Edit')"
              @click="editSubmission(data)"
              type="secondary-text"
            />
            <BaseButton
              v-if="canDeleteSubmission(data)"
              icon="delete"
              only-icon
              size="small"
              :class="actionBtnClass"
              :label="t('Delete')"
              @click="deleteSubmission(data)"
              type="danger-text"
            />
            <span v-if="!flags.allowFile && !flags.allowText">—</span>
          </div>
        </template>
      </Column>
    </BaseTable>

    <CorrectAndRateModal
      v-model="showCorrectAndRateDialog"
      :item="correctingItem"
      :flags="flags"
      @commentSent="loadData"
      @update:modelValue="handleDialogVisibility"
    />

    <EditStudentSubmissionForm
      v-model="showEditDialog"
      :item="editingItem"
      by-learner
      @updated="loadData"
    />
  </div>
</template>

<script setup>
import { nextTick, reactive, ref, watch } from "vue"
import { useI18n } from "vue-i18n"
import Column from "primevue/column"
import BaseButton from "../basecomponents/BaseButton.vue"
import BaseIcon from "../basecomponents/BaseIcon.vue"
import BaseTable from "../basecomponents/BaseTable.vue"
import BaseTag from "../basecomponents/BaseTag.vue"
import CorrectAndRateModal from "./CorrectAndRateModal.vue"
import EditStudentSubmissionForm from "./EditStudentSubmissionForm.vue"
import { useFormatDate } from "../../composables/formatDate"
import { useNotification } from "../../composables/notification"
import { useConfirmation } from "../../composables/useConfirmation"
import assignmentService from "../../services/assignmentService"

const props = defineProps({
  assignmentId: { type: Number, required: true },
  flags: {
    type: Object,
    default: () => ({ allowText: true, allowFile: true }),
  },
})

const emit = defineEmits(["update:submissionCount", "update:answeredDocuments"])

const { t } = useI18n()
const { abbreviatedDatetime } = useFormatDate()
const notification = useNotification()
const { requireConfirmation } = useConfirmation()

const loading = ref(false)
const submissions = ref([])
const totalRecords = ref(0)

const sortFields = ref([{ field: "sentDate", order: -1 }])
const loadParams = reactive({
  page: 1,
  itemsPerPage: null,
})

const showCorrectAndRateDialog = ref(false)
const correctingItem = ref(null)

const showEditDialog = ref(false)
const editingItem = ref(null)

function editSubmission(item) {
  editingItem.value = item
  showEditDialog.value = true
}

/**
 * Bigger icon-only buttons for better readability and click area.
 */
const actionBtnClass = "w-10 h-10 !p-2"

/**
 * Some APIs send qualification = 0.0 by default even if not graded yet.
 * Prefer grading metadata (qualificator/qualification date) when available.
 */
function getQualificatorId(row) {
  const v = row?.qualificatorId ?? row?.qualificator_id ?? row?.qualifiedById ?? row?.qualified_by_id ?? 0

  const n = Number(v)
  return Number.isFinite(n) ? n : 0
}

function getQualificationDate(row) {
  return (
    row?.qualificationDate ??
    row?.qualification_date ??
    row?.qualifiedAt ??
    row?.qualified_at ??
    row?.dateOfQualification ??
    row?.date_of_qualification ??
    null
  )
}

function hasReceivedGrade(row) {
  // Best signals: who graded it and/or when it was graded
  if (getQualificatorId(row) > 0) return true
  if (getQualificationDate(row)) return true

  // Fallback: if API does not provide metadata, infer carefully
  const q = row?.qualification
  if (q === null || q === undefined || q === "") return false

  const qNum = Number(q)
  if (!Number.isFinite(qNum)) return false

  // Any non-zero score implies grading happened
  if (qNum !== 0) return true

  // Score is 0: only treat as graded if there is clear teacher feedback metadata
  return (row?.comments?.length ?? 0) > 0 || !!row?.correctionTitle
}

function hasVisibleFeedback(row) {
  return !!row?.correctionTitle || (row?.comments?.length ?? 0) > 0
}

/**
 * Returns the BaseTag type of a score: success above half of the maximum, danger otherwise.
 *
 * @param {Object} submission
 * @returns {string}
 */
function scoreType(submission) {
  return Number(submission.qualification) > Number(submission.publicationParent.qualification) / 2
    ? "success"
    : "danger"
}

/**
 * Tells whether the learner may delete the submission. The server answers it from the course settings.
 *
 * @param {Object} row
 * @returns {boolean}
 */
function canDeleteSubmission(row) {
  return row.canDelete ?? !hasReceivedGrade(row)
}

watch(
  loadParams,
  () => {
    if (!loadParams.itemsPerPage) return
    loadData()
  },
  { deep: true, immediate: true },
)

async function loadData() {
  loading.value = true
  try {
    const response = await assignmentService.getAssignmentDetail({
      assignmentId: props.assignmentId,
      page: loadParams.page,
      itemsPerPage: loadParams.itemsPerPage,
      order: { sentDate: "desc" },
    })
    submissions.value = response["hydra:member"]
    totalRecords.value = response["hydra:totalItems"]
    emit("update:submissionCount", response.submissionCount ?? totalRecords.value)
    emit("update:answeredDocuments", response.answeredDocuments ?? [])
  } catch (error) {
    notification.showErrorNotification(error)
  } finally {
    loading.value = false
  }
}

/**
 * Asks for confirmation, then deletes a submission of the current user.
 *
 * @param {Object} item
 */
function deleteSubmission(item) {
  if (!item?.iid) {
    notification.showErrorNotification(t("Invalid submission"))
    return
  }

  requireConfirmation({
    message: t("Are you sure you want to delete this submission?"),
    accept: async () => {
      try {
        await assignmentService.deleteAssignmentSubmission(item.iid)
        notification.showSuccessNotification(t("Submission deleted successfully!"))
        await loadData()
      } catch (e) {
        notification.showErrorNotification(e)
      }
    },
  })
}

function onPage(event) {
  loadParams.page = event.page + 1
  loadParams.itemsPerPage = event.rows
}

function onSort(event) {
  Object.keys(loadParams)
    .filter((k) => k.startsWith("order["))
    .forEach((k) => delete loadParams[k])

  event.multiSortMeta.forEach((s) => {
    loadParams[`order[${s.field}]`] = s.order === 1 ? "asc" : "desc"
  })
}

function downloadSubmission(item) {
  if (item?.downloadUrl) {
    const link = document.createElement("a")
    link.href = item.downloadUrl
    link.download = ""
    document.body.appendChild(link)
    link.click()
    document.body.removeChild(link)
  } else {
    notification.showErrorNotification(t("No download available"))
  }
}

function correctAndRate(item) {
  correctingItem.value = null
  nextTick(() => {
    correctingItem.value = item
    showCorrectAndRateDialog.value = true
  })
}

function openCommentDialog(item) {
  correctingItem.value = null
  nextTick(() => {
    correctingItem.value = item
    showCorrectAndRateDialog.value = true
  })
}

function handleDialogVisibility(newVal) {
  showCorrectAndRateDialog.value = newVal
  if (!newVal) {
    correctingItem.value = null
  }
}
</script>
