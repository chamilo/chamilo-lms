<template>
  <div>
    <BaseTable
      v-model:selected-items="selected"
      :is-loading="loading"
      :sort-field="sortField"
      :sort-order="sortOrder"
      v-model:rows="loadParams.itemsPerPage"
      :total-items="totalRecords"
      :values="submissions"
      data-key="iid"
      lazy
      @page="onPage"
      @sort="onSort"
    >
      <Column
        v-if="selectable"
        :exportable="false"
        selection-mode="multiple"
      />
      <Column
        field="user.fullName"
        :header="t('Full name')"
        sortable
      >
        <template #body="{ data }">
          {{ getUserDisplayName(data?.user) }}
        </template>
      </Column>

      <Column
        field="title"
        :header="t('Title')"
        sortable
      />

      <Column :header="t('Feedback')">
        <template #body="{ data }">
          <div class="flex justify-center items-center gap-2">
            <BaseAppLink
              v-if="data.correctionTitle && data.correctionDownloadUrl"
              :aria-label="data.correctionTitle"
              :title="data.correctionTitle"
              :url="data.correctionDownloadUrl"
              class="text-success"
              download
              target="_blank"
            >
              <BaseIcon icon="check" />
            </BaseAppLink>
            <BaseIcon
              v-else-if="data.correctionTitle"
              class="text-success"
              icon="check"
            />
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
        </template>
      </Column>

      <Column :header="t('Score')">
        <template #body="{ data }">
          <template v-if="data.qualification !== null && data.qualification !== undefined && data.qualification !== ''">
            <BaseTag
              v-if="
                data.publicationParent?.qualification !== null &&
                data.publicationParent?.qualification !== undefined &&
                data.publicationParent?.qualification !== ''
              "
              :label="`${Number(data.qualification).toFixed(1)} / ${Number(data.publicationParent.qualification).toFixed(1)}`"
              :type="scoreType(data)"
              class="whitespace-nowrap"
            />
            <BaseTag
              v-else
              :label="Number(data.qualification).toFixed(1)"
              type="success"
            />
          </template>
          <span v-else>{{ t("Not graded yet") }}</span>
        </template>
      </Column>

      <Column
        field="sentDate"
        :header="t('Date')"
        sortable
      >
        <template #body="{ data }">
          {{ abbreviatedDatetime(data.sentDate) }}
        </template>
      </Column>

      <Column :header="t('Upload correction')">
        <template #body="{ data }">
          <div class="flex flex-col items-center gap-1">
            <BaseButton
              icon="file-upload"
              size="small"
              only-icon
              :label="t('Upload correction')"
              type="success-text"
              :class="actionBtnClass"
              @click="openUploader(data)"
            />
            <div
              v-if="data.correctionTitle"
              class="mt-1 truncate text-caption text-gray-90 max-w-[150px]"
              :title="data.correctionTitle"
            >
              {{ data.correctionTitle }}
            </div>
          </div>
        </template>
      </Column>

      <Column :header="t('Actions')">
        <template #body="{ data }">
          <div class="flex justify-center gap-2">
            <BaseButton
              v-if="isHtmlSubmission(data) || getSubmissionPreviewUrl(data)"
              icon="link-external"
              size="small"
              only-icon
              :label="t('Preview')"
              :class="actionBtnClass"
              @click="openSubmissionPreview(data)"
              type="primary-text"
            />
            <BaseButton
              icon="download"
              size="small"
              only-icon
              :label="t('Download')"
              :class="actionBtnClass"
              @click="saveCorrection(data)"
              type="primary-text"
            />
            <BaseButton
              v-if="canUseAiTaskGrader"
              icon="robot"
              size="small"
              only-icon
              :label="t('AI grade')"
              :class="actionBtnClass"
              @click="openCorrectAndRate(data)"
              type="tertiary-text"
            />
            <BaseButton
              icon="reply-all"
              size="small"
              only-icon
              :label="t('Correct and rate')"
              :class="actionBtnClass"
              @click="openCorrectAndRate(data)"
              type="success-text"
            />
            <BaseButton
              v-if="!editionBlocked"
              icon="edit"
              size="small"
              only-icon
              :label="t('Edit')"
              :class="actionBtnClass"
              @click="editSubmission(data)"
              type="secondary-text"
            />
            <BaseButton
              icon="folder-move"
              size="small"
              only-icon
              :label="t('Move')"
              :class="actionBtnClass"
              @click="moveSubmission(data)"
              type="secondary-text"
            />
            <BaseButton
              :icon="
                RESOURCE_LINK_PUBLISHED === data.firstResourceLink?.visibility
                  ? 'eye-on'
                  : RESOURCE_LINK_DRAFT === data.firstResourceLink?.visibility
                    ? 'eye-off'
                    : ''
              "
              :label="t('Visibility')"
              only-icon
              size="small"
              type="tertiary-text"
              :class="actionBtnClass"
              @click="viewSubmission(data)"
            />
            <BaseButton
              icon="delete"
              size="small"
              only-icon
              :label="t('Delete')"
              :class="actionBtnClass"
              @click="deleteSubmission(data)"
              type="danger-text"
            />
          </div>
        </template>
      </Column>

      <template
        v-if="selectable"
        #footer
      >
        <BaseButton
          :disabled="0 === selected.length || loading"
          :label="t('Delete selected')"
          icon="delete"
          size="small"
          type="danger-text"
          data-testid="assignment-submissions-delete-selected"
          @click="deleteSelectedSubmissions"
        />
        <BaseButton
          :disabled="0 === selected.length || loading"
          :label="t('Set visible')"
          icon="eye-on"
          size="small"
          type="tertiary-text"
          data-testid="assignment-submissions-show-selected"
          @click="setSelectedVisibility(RESOURCE_LINK_PUBLISHED)"
        />
        <BaseButton
          :disabled="0 === selected.length || loading"
          :label="t('Set invisible')"
          icon="eye-off"
          size="small"
          type="tertiary-text"
          data-testid="assignment-submissions-hide-selected"
          @click="setSelectedVisibility(RESOURCE_LINK_DRAFT)"
        />
      </template>
    </BaseTable>

    <UppyModalUploader
      :parentResourceNodeId="getResourceNodeId(selectedSubmission?.resourceNode)"
      :submissionId="selectedSubmission?.iid || 0"
      :visible="showUploader"
      @close="closeUploader"
      @uploaded="onCorrectionUploaded"
    />
  </div>

  <EditStudentSubmissionForm
    v-model="showEditDialog"
    :item="editingItem"
    @updated="loadData"
  />

  <CorrectAndRateModal
    v-model="showCorrectAndRateDialog"
    :item="correctingItem"
    @commentSent="loadData"
  />

  <MoveSubmissionModal
    v-model="showMoveDialog"
    :submission="selectedSubmission"
    :currentAssignmentId="props.assignmentId"
    @moved="onSubmissionsChanged"
  />
</template>

<script setup>
import { nextTick, watch, reactive, ref, computed } from "vue"
import { useI18n } from "vue-i18n"
import Column from "primevue/column"
import BaseButton from "../basecomponents/BaseButton.vue"
import BaseIcon from "../basecomponents/BaseIcon.vue"
import BaseTable from "../basecomponents/BaseTable.vue"
import BaseTag from "../basecomponents/BaseTag.vue"
import { useFormatDate } from "../../composables/formatDate"
import { useNotification } from "../../composables/notification"
import { useConfirmation } from "../../composables/useConfirmation"
import assignmentService from "../../services/assignmentService"
import UppyModalUploader from "./UppyModalUploader.vue"
import { RESOURCE_LINK_DRAFT, RESOURCE_LINK_PUBLISHED } from "../../constants/entity/resourcelink"
import EditStudentSubmissionForm from "./EditStudentSubmissionForm.vue"
import CorrectAndRateModal from "./CorrectAndRateModal.vue"
import MoveSubmissionModal from "./MoveSubmissionModal.vue"
import { useCidReqStore } from "../../store/cidReq"
import { storeToRefs } from "pinia"
import { usePlatformConfig } from "../../store/platformConfig"
import { useCourseSettings } from "../../store/courseSettingStore"
import { useSecurityStore } from "../../store/securityStore"
import { getCourseContext } from "../../utils/courseContext"
import {
  getAssignmentSortStorageKey,
  loadAssignmentSort,
  saveAssignmentSort,
} from "../../utils/assignmentSubmissionSort"

const props = defineProps({
  assignmentId: {
    type: Number,
    required: true,
  },
  userId: {
    type: Number,
    default: null,
  },
  // Checkboxes and batch actions, for the list of every submission of the assignment
  selectable: {
    type: Boolean,
    default: false,
  },
})

const emit = defineEmits(["submissions-changed"])

const { t } = useI18n()
const { abbreviatedDatetime } = useFormatDate()
const notification = useNotification()

const loading = ref(false)
const selected = ref([])
const { requireConfirmation } = useConfirmation()
const submissions = ref([])
const totalRecords = ref(0)
const sortField = ref("sentDate")
const sortOrder = ref(-1)
const loadParams = reactive({
  page: 1,
  itemsPerPage: null,
})

const showUploader = ref(false)
const selectedSubmission = ref(null)
const showEditDialog = ref(false)
const editingItem = ref(null)
const showCorrectAndRateDialog = ref(false)
const correctingItem = ref(null)
const showMoveDialog = ref(false)
const actionBtnClass = "w-10 h-10 !p-2"
const cidReqStore = useCidReqStore()
const { course, session } = storeToRefs(cidReqStore)

const platform = usePlatformConfig()
const courseSettingsStore = useCourseSettings()
const securityStore = useSecurityStore()
// With work.block_assignment_edition, only an administrator edits a submission.
const editionBlocked = computed(
  () => platform.getSetting("work.block_assignment_edition") === "true" && !securityStore.isAdmin,
)
const sortableFields = ["user.fullName", "title", "sentDate"]
const sortStorageKey = computed(() => getAssignmentSortStorageKey("files", securityStore.user?.id, getCourseContext()))

watch(
  sortStorageKey,
  (key) => {
    if (!key) return
    const saved = loadAssignmentSort(key, sortableFields, "sentDate", -1)
    sortField.value = saved.field
    sortOrder.value = saved.order
    if (loadParams.itemsPerPage) loadData()
  },
  { immediate: true },
)

const aiHelpersEnabled = computed(() => {
  const v = String(platform.getSetting("ai_helpers.enable_ai_helpers"))
  return v === "true"
})

const taskGraderEnabled = computed(() => {
  const v = courseSettingsStore?.getSetting?.("task_grader")
  return String(v) === "true"
})

const canUseAiTaskGrader = computed(() => {
  // Only teachers/admins and not in student view
  const canEdit = !!(securityStore.isTeacher || securityStore.isCourseAdmin)
  const notStudentView = !platform.isStudentViewActive
  return !!(canEdit && notStudentView && aiHelpersEnabled.value && taskGraderEnabled.value)
})

watch(
  loadParams,
  () => {
    if (!loadParams.itemsPerPage) return
    loadData()
  },
  { deep: true, immediate: true },
)

function buildOrderFromSort() {
  if (!sortField.value) return { sentDate: "desc" }
  return { [sortField.value]: sortOrder.value === 1 ? "asc" : "desc" }
}

async function loadData() {
  loading.value = true
  try {
    const response = await assignmentService.getAssignmentDetailForTeacher({
      assignmentId: props.assignmentId,
      page: loadParams.page,
      itemsPerPage: loadParams.itemsPerPage,
      order: buildOrderFromSort(),
      userId: props.userId,
    })

    submissions.value = response["hydra:member"]
    totalRecords.value = response["hydra:totalItems"]
    // A selection only applies to the rows on screen: another page, sort or reload starts afresh
    selected.value = []
  } catch (error) {
    notification.showErrorNotification(error)
  } finally {
    loading.value = false
  }
}

async function onSubmissionsChanged() {
  await loadData()
  emit("submissions-changed")
}

function onPage(event) {
  loadParams.page = event.page + 1
  loadParams.itemsPerPage = event.rows
}

function onSort(event) {
  if (!sortableFields.includes(event.sortField)) return

  sortField.value = event.sortField
  sortOrder.value = event.sortOrder === -1 ? -1 : 1
  saveAssignmentSort(sortStorageKey.value, sortField.value, sortOrder.value)

  const isFirstPage = loadParams.page === 1
  loadParams.page = 1
  if (isFirstPage && loadParams.itemsPerPage) loadData()
}

/**
 * Robust full name resolver:
 * API usually returns user.fullName, but we keep fallbacks to avoid blank display.
 */
function getUserDisplayName(user) {
  if (!user) return "—"
  if (typeof user === "string") return user

  if (user.fullName) return user.fullName
  if (user.fullname) return user.fullname

  const first = user.firstname || user.firstName || ""
  const last = user.lastname || user.lastName || ""
  const combined = `${first} ${last}`.trim()
  if (combined) return combined

  if (user.username) return user.username

  return "—"
}

async function onCorrectionUploaded(file) {
  if (!file || !selectedSubmission.value) {
    showUploader.value = false
    selectedSubmission.value = null
    return
  }

  notification.showSuccessNotification(t("Correction uploaded successfully!"))

  const uploadedFileName = file?.name || "Correction uploaded"
  const idx = submissions.value.findIndex((it) => it.iid === selectedSubmission.value.iid)
  if (idx !== -1) {
    submissions.value[idx].correctionTitle = uploadedFileName
  }

  showUploader.value = false
  selectedSubmission.value = null
}

function getResourceNodeId(resourceNode) {
  if (!resourceNode) return 0

  if (typeof resourceNode === "object" && "id" in resourceNode) {
    return parseInt(resourceNode.id, 10)
  }

  const idString = typeof resourceNode === "string" ? resourceNode : resourceNode["@id"]
  if (!idString || typeof idString !== "string") return 0
  const m = idString.match(/\/(\d+)$/)
  return m ? parseInt(m[1], 10) : 0
}

function openUploader(submission) {
  selectedSubmission.value = submission
  showUploader.value = true
}

function closeUploader() {
  showUploader.value = false
}

function getResourceLinkId(item) {
  const link = item?.firstResourceLink
  const iriId = String(link?.["@id"] || "").match(/\/resource_links\/(\d+)$/)?.[1]

  return Number(iriId || link?.id || item?.resourceLinkListFromEntity?.[0]?.id)
}

async function setSelectedVisibility(visibility) {
  loading.value = true
  try {
    for (const item of selected.value) {
      if (Number(item.firstResourceLink?.visibility) !== visibility) {
        await assignmentService.updateSubmissionVisibility(
          props.assignmentId,
          item.iid,
          getResourceLinkId(item),
          visibility,
        )
      }
    }
    notification.showSuccessNotification(t("Visibility updated successfully!"))
  } catch (error) {
    notification.showErrorNotification(error)
  } finally {
    await loadData()
  }
}

async function viewSubmission(item) {
  const currentVisibility = Number(item?.firstResourceLink?.visibility)
  if (![RESOURCE_LINK_DRAFT, RESOURCE_LINK_PUBLISHED].includes(currentVisibility)) {
    notification.showErrorNotification(t("Can not change visibility"))
    return
  }

  const resourceLinkId = getResourceLinkId(item)
  if (!Number.isSafeInteger(resourceLinkId) || resourceLinkId <= 0) {
    notification.showErrorNotification(t("Invalid resource link ID"))
    return
  }

  const submissionId = Number(item?.iid)
  if (!Number.isSafeInteger(submissionId) || submissionId <= 0) {
    notification.showErrorNotification(t("Invalid submission"))
    return
  }

  const nextVisibility = currentVisibility === RESOURCE_LINK_PUBLISHED ? RESOURCE_LINK_DRAFT : RESOURCE_LINK_PUBLISHED

  try {
    await assignmentService.updateSubmissionVisibility(
      props.assignmentId,
      submissionId,
      resourceLinkId,
      nextVisibility,
    )
    notification.showSuccessNotification(t("Visibility updated successfully!"))
    await loadData()
  } catch (error) {
    notification.showErrorNotification(error)
  }
}

function getSubmissionPreviewUrl(item) {
  const contentUrl = String(item?.contentUrl || "").trim()
  if (contentUrl) {
    return contentUrl
  }

  const downloadUrl = String(item?.downloadUrl || "").trim()
  if (!downloadUrl) {
    return ""
  }

  return downloadUrl.replace(/\/download(\?.*)?$/, "/view$1")
}

function isHtmlSubmission(item) {
  return /\.html?$/i.test(String(item?.title || "").trim())
}

function openSubmissionPreview(item) {
  if (isHtmlSubmission(item)) {
    openCorrectAndRate(item)
    return
  }

  const previewUrl = getSubmissionPreviewUrl(item)

  if (!previewUrl) {
    notification.showErrorNotification(t("No download available"))
    return
  }

  window.open(previewUrl, "_blank", "noopener,noreferrer")
}

function saveCorrection(item) {
  if (!item?.iid) {
    notification.showErrorNotification(t("No download available"))
    return
  }
  const params = new URLSearchParams({
    cid: course.value?.id ?? 0,
    sid: session.value?.id ?? 0,
  })
  const link = document.createElement("a")
  link.href = `/assignments/submissions/${item.iid}/download?${params}`
  document.body.appendChild(link)
  link.click()
  document.body.removeChild(link)
}

function editSubmission(item) {
  editingItem.value = item
  showEditDialog.value = true
}

function deleteSelectedSubmissions() {
  requireConfirmation({
    message: t("Are you sure you want to delete the selected items?"),
    accept: async () => {
      loading.value = true
      try {
        for (const item of selected.value) {
          await assignmentService.deleteAssignmentSubmission(item.iid)
        }
        notification.showSuccessNotification(t("Deleted"))
      } catch (error) {
        notification.showErrorNotification(error)
      } finally {
        selected.value = []
        await onSubmissionsChanged()
      }
    },
  })
}

/**
 * Asks for confirmation, then deletes a submission.
 *
 * @param {Object} item
 */
function deleteSubmission(item) {
  requireConfirmation({
    message: t("Are you sure you want to delete this submission?"),
    accept: async () => {
      try {
        await assignmentService.deleteAssignmentSubmission(item.iid)
        notification.showSuccessNotification(t("Submission deleted successfully!"))
        await onSubmissionsChanged()
      } catch (error) {
        notification.showErrorNotification(error)
      }
    },
  })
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

function openCorrectAndRate(item) {
  correctingItem.value = null
  nextTick(() => {
    correctingItem.value = item
    showCorrectAndRateDialog.value = true
  })
}

function openCommentDialog(item) {
  openCorrectAndRate(item)
}

function moveSubmission(item) {
  selectedSubmission.value = item
  showMoveDialog.value = true
}
</script>
