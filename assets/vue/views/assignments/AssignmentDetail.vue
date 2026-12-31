<template>
  <SectionHeader :title="t('Assignment')">
    <template v-if="assignment">
      <BaseButton
        v-if="!fromLearnpath"
        :label="t('Back')"
        icon="back"
        only-icon
        size="small"
        type="tertiary-alternative-text"
        @click="goBack"
      />
      <template v-if="forceStudentView && !isAfterEndDate && canSubmitMore">
        <BaseButton
          v-if="allowTextFlag && !allowFileFlag"
          icon="edit"
          :label="t('Write my submission')"
          type="primary"
          @click="goToSubmit({ text: true })"
        />
        <BaseButton
          v-else-if="allowFileFlag && !allowTextFlag"
          icon="upload"
          :label="t('Upload file')"
          type="primary"
          @click="goToSubmit({ file: true })"
        />
        <template v-else>
          <BaseButton
            v-if="allowTextFlag"
            icon="edit"
            :label="t('Write my submission')"
            type="primary"
            @click="goToSubmit({ text: true })"
          />
          <BaseButton
            v-if="allowFileFlag"
            icon="upload"
            :label="t('Upload file')"
            type="primary"
            @click="goToSubmit({ file: true })"
          />
        </template>
      </template>
      <template v-else-if="isTeacherUI && !forceStudentView">
        <BaseButton
          v-if="'users' === submissionView"
          :label="t('List by documents')"
          icon="file-text"
          size="small"
          type="primary"
          data-testid="assignment-view-documents"
          @click="switchSubmissionView('documents')"
        />
        <BaseButton
          v-else
          :label="t('List by users')"
          icon="account-group"
          size="small"
          type="primary"
          data-testid="assignment-view-users"
          @click="switchSubmissionView('users')"
        />
        <BaseButton
          v-if="following !== null"
          :label="following ? t('Following') : t('Follow')"
          :title="t('Get an e-mail when a learner comments on a submission of this assignment')"
          :icon="following ? 'bell' : 'bell-off-outline'"
          :type="following ? 'primary' : 'tertiary-alternative'"
          size="small"
          data-testid="assignment-follow-toggle"
          :is-loading="followBusy"
          @click="toggleFollow"
        />
        <BaseButton
          v-if="platformConfigStore.getSetting('work.block_assignment_add_documents') !== 'true'"
          :label="t('Add document')"
          icon="file-add"
          only-icon
          size="small"
          type="success"
          @click="addDocument"
        />
        <BaseButton
          :label="t('Assign users')"
          icon="user-add"
          only-icon
          size="small"
          type="success"
          @click="addUsers"
        />
        <BaseButton
          :label="t('Export to PDF')"
          icon="file-pdf"
          only-icon
          size="small"
          type="tertiary-alternative"
          :is-loading="exportPdfBusy"
          data-testid="assignment-export-pdf"
          @click="exportPdf"
        />
        <BaseButton
          v-if="platformConfigStore.getSetting('work.block_assignment_edition') !== 'true' || securityStore.isAdmin"
          :label="t('Edit assignment')"
          icon="edit"
          only-icon
          size="small"
          type="tertiary-alternative"
          @click="editAssignment"
        />
        <BaseButton
          :label="t('Users without submission')"
          icon="list"
          only-icon
          size="small"
          type="tertiary-alternative"
          @click="showUnsubmittedUsers"
        />
        <BaseButton
          :label="t('Download assignments package')"
          icon="zip-pack"
          type="primary"
          @click="downloadAssignments"
        />
        <BaseButton
          :label="t('Upload corrections package')"
          :title="t('Each file name must match: YYYY-MM-DD_HH-MM_username_originalTitle.ext')"
          icon="zip-unpack"
          type="success"
          @click="uploadCorrections"
        />
        <BaseButton
          :label="t('Delete all corrections')"
          icon="delete"
          type="danger"
          @click="deleteAllCorrections"
        />
      </template>
    </template>
  </SectionHeader>

  <div>
    <p v-if="!assignment && !loadFailed">{{ t("Loading...") }}</p>
    <div
      v-else-if="assignment"
      class="space-y-6"
    >
      <BaseMessage
        v-if="forceStudentView && isAfterEndDate"
        type="warning"
      >
        {{ t("You can no longer submit. The deadline has passed.") }}
      </BaseMessage>
      <BaseMessage
        v-else-if="forceStudentView && isExpired"
        type="warning"
      >
        {{ t("Expiry date already passed") }}: {{ abbreviatedDatetime(assignment.assignment.expiresOn) }}
      </BaseMessage>

      <p v-if="forceStudentView && maxSubmissions > 0 && studentSubmissionCount !== null">
        {{ t("Submissions used: {0} of {1}", [studentSubmissionCount, maxSubmissions]) }}
        <span v-if="!canSubmitMore">{{ t("You have reached the maximum number of submissions.") }}</span>
      </p>

      <section>
        <SectionHeader
          :show-student-view-button="false"
          :title="assignment.title || ''"
          size="3"
        />
        <div
          class="prose max-w-none text-gray-90"
          dir="auto"
          v-html="assignment.description"
        />
      </section>
      <section
        v-if="extraItems.length"
        class="rounded border border-gray-25 bg-gray-10 p-4"
        data-testid="assignment-extra-fields"
      >
        <p
          v-for="item in extraItems"
          :key="item.variable"
        >
          {{ item.label }}:
          <a
            v-if="item.url"
            :href="item.url"
            class="text-primary hover:underline"
            rel="noopener"
            target="_blank"
            @click="extraFileDownloaded = true"
          >
            <img
              v-if="FIELD_TYPE_FILE_IMAGE === item.type"
              :alt="item.label"
              :src="item.url"
              class="mt-1 w-72"
            />
            <span v-else>{{ t("Download") }}</span>
          </a>
          <strong
            v-else
            class="whitespace-pre-line"
            >{{ formatExtraValue(item) }}</strong
          >
        </p>
      </section>
      <section v-if="addedDocuments.length">
        <SectionHeader
          :show-student-view-button="false"
          :title="t('Documents')"
          size="3"
        />
        <ul class="space-y-2">
          <li
            v-for="doc in addedDocuments"
            :key="doc.iid"
            class="flex items-center gap-2"
          >
            <a
              :href="doc.document.downloadUrl"
              class="text-primary hover:underline"
              target="_blank"
            >
              {{ doc.document.title }}
            </a>
            <BaseButton
              v-if="canAnswerDocument(doc.document)"
              :label="`${t('Upload from template')}: ${doc.document.title}`"
              icon="plus"
              only-icon
              size="small"
              type="success-text"
              data-testid="assignment-answer-document"
              @click="goToSubmit({ text: allowTextFlag, file: allowFileFlag, document: getDocumentId(doc.document) })"
            />
          </li>
        </ul>
      </section>
      <div>
        <StudentSubmissionList
          v-if="forceStudentView"
          :assignment-id="assignmentId"
          :is-after-deadline="isAfterEndDate"
          :flags="{ allowText: allowTextFlag, allowFile: allowFileFlag }"
          @update:answered-documents="answeredDocuments = $event"
          @update:submission-count="studentSubmissionCount = $event"
        />
        <TeacherSubmissionGroupList
          v-else-if="'users' === submissionView"
          :key="submissionListKey"
          :assignment-id="assignmentId"
        />
        <!-- Every submission, latest first, as the 1.11 list did -->
        <TeacherSubmissionList
          v-else
          :key="`documents-${submissionListKey}`"
          :assignment-id="assignmentId"
          selectable
        />
      </div>
    </div>
  </div>

  <!-- The submission named in the address: the links of the notifications and of the reports -->
  <CorrectAndRateModal
    v-if="linkedSubmission"
    v-model="linkedSubmissionVisible"
    :flags="{ allowText: allowTextFlag || (isTeacherUI && !forceStudentView), allowFile: allowFileFlag }"
    :item="linkedSubmission"
    @comment-sent="submissionListKey++"
  />

  <BaseDialogConfirmCancel
    v-model:is-visible="exportPdfDialogVisible"
    :title="t('Export to PDF')"
    :confirm-label="t('Export to PDF')"
    :cancel-label="t('Cancel')"
    confirm-icon="file-pdf"
    @confirm-clicked="confirmExportPdf"
    @cancel-clicked="cancelExportPdf"
  >
    <BaseCheckbox
      id="assignment-export-include-teacher-only"
      v-model="includeTeacherOnlyComments"
      name="includeTeacherOnlyComments"
      :label="t('Include teacher-only comments')"
      data-testid="assignment-export-include-teacher-only"
    />
  </BaseDialogConfirmCancel>
</template>
<script setup>
import { ref, computed, nextTick, onMounted, watch } from "vue"
import { useRoute, useRouter } from "vue-router"
import { useI18n } from "vue-i18n"
import { getCourseContext } from "../../utils/courseContext"
import { useSecurityStore } from "../../store/securityStore"
import { usePlatformConfig } from "../../store/platformConfig"
import assignmentService from "../../services/assignmentService"
import { useNotification } from "../../composables/notification"
import { useFormatDate } from "../../composables/formatDate"
import { useLocale } from "../../composables/locale"
import { useConfirmation } from "../../composables/useConfirmation"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseCheckbox from "../../components/basecomponents/BaseCheckbox.vue"
import BaseDialogConfirmCancel from "../../components/basecomponents/BaseDialogConfirmCancel.vue"
import BaseMessage from "../../components/basecomponents/BaseMessage.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import CorrectAndRateModal from "../../components/assignments/CorrectAndRateModal.vue"
import StudentSubmissionList from "../../components/assignments/StudentSubmissionList.vue"
import TeacherSubmissionGroupList from "../../components/assignments/TeacherSubmissionGroupList.vue"
import TeacherSubmissionList from "../../components/assignments/TeacherSubmissionList.vue"
import {
  getAssignmentSortStorageKey,
  loadAssignmentView,
  saveAssignmentView,
} from "../../utils/assignmentSubmissionSort"
const { t } = useI18n()
const { cid, sid, gid } = getCourseContext()
const route = useRoute()
const router = useRouter()
const securityStore = useSecurityStore()
const platformConfigStore = usePlatformConfig()
const notification = useNotification()
const { abbreviatedDatetime } = useFormatDate()
const { appParentLocale } = useLocale()
const { requireConfirmation } = useConfirmation()

const assignmentId = parseInt(route.params.id, 10)
const fromLearnpath = route.query.origin === "learnpath"
const requestedStudentView = computed(() =>
  ["1", "true", "yes", "on"].includes(String(route.query.isStudentView || "").toLowerCase()),
)

const isTeacherUI = computed(() => securityStore.isCurrentTeacher)
const forceStudentView = computed(
  () => requestedStudentView.value || !isTeacherUI.value || platformConfigStore.isStudentViewActive,
)

const assignment = ref(null)
const loadFailed = ref(false)
const addedDocuments = ref([])
const submissionListKey = ref(0)
// "users": one row per learner, their submissions on demand; "documents": every submission at once.
// Kept for the session like the sort; the key waits for the user, who loads asynchronously.
const submissionViews = ["users", "documents"]
const submissionView = ref("users")
const submissionViewStorageKey = computed(() =>
  getAssignmentSortStorageKey("view", securityStore.user?.id, getCourseContext()),
)
let userChoseSubmissionView = false
watch(
  submissionViewStorageKey,
  (key) => {
    if (!key) return
    if (userChoseSubmissionView) {
      // The key arrived after the user already switched: keep that choice and store it under the key.
      saveAssignmentView(key, submissionView.value)
      return
    }
    submissionView.value = loadAssignmentView(key, submissionViews, "users")
  },
  { immediate: true },
)

function switchSubmissionView(view) {
  userChoseSubmissionView = true
  submissionView.value = view
  saveAssignmentView(submissionViewStorageKey.value, view)
}
const studentSubmissionCount = ref(null)
// null until loaded: the toggle stays hidden rather than showing a wrong state.
const following = ref(null)
const followBusy = ref(false)
const exportPdfBusy = ref(false)
const exportPdfDialogVisible = ref(false)
const includeTeacherOnlyComments = ref(false)

const oneSubmissionPerUser = computed(
  () => platformConfigStore.getSetting("work.allow_only_one_assignment_per_user") === "true",
)
const maxSubmissions = computed(() =>
  oneSubmissionPerUser.value ? 1 : Number(assignment.value?.assignment?.maxSubmissions ?? 0),
)
const canSubmitMore = computed(
  () =>
    maxSubmissions.value === 0 ||
    (studentSubmissionCount.value !== null && studentSubmissionCount.value < maxSubmissions.value),
)
function buildCidParams() {
  return {
    cid,
    ...(sid && { sid }),
    ...(gid && { gid }),
  }
}

function fromApiLocal(str) {
  if (!str) return null
  const s = String(str).includes("T") ? String(str) : String(str).replace(" ", "T")
  return new Date(s)
}
const endsOnDate = computed(() => fromApiLocal(assignment.value?.assignment?.endsOn))
const isAfterEndDate = computed(() => (endsOnDate.value ? new Date() > endsOnDate.value : false))

const expiresOnDate = computed(() => fromApiLocal(assignment.value?.assignment?.expiresOn))
const isExpired = computed(() => (expiresOnDate.value ? new Date() > expiresOnDate.value : false))

// A learner answers each document of the assignment once: from its text, or uploading the file already filled.
// Unknown until the submissions are loaded.
const answeredDocuments = ref(null)
// The relation only carries the IRI of the document.
function getDocumentId(document) {
  return Number(String(document["@id"]).split("/").pop())
}
function canAnswerDocument(document) {
  return (
    forceStudentView.value &&
    !isAfterEndDate.value &&
    canSubmitMore.value &&
    answeredDocuments.value !== null &&
    !answeredDocuments.value.includes(getDocumentId(document))
  )
}

const allowTextFlag = computed(
  () => assignment.value?.allowTextAssignment === 0 || assignment.value?.allowTextAssignment === 1,
)
const allowFileFlag = computed(
  () => assignment.value?.allowTextAssignment === 0 || assignment.value?.allowTextAssignment === 2,
)

async function loadAddedDocuments() {
  try {
    const { items } = await assignmentService.getRelDocuments({
      ...buildCidParams(),
      "publication.iid": assignmentId,
    })
    addedDocuments.value = items
  } catch (e) {
    notification.showErrorNotification(e)
  }
}
const FIELD_TYPE_DATE = 6
const FIELD_TYPE_DATETIME = 7
const FIELD_TYPE_FILE_IMAGE = 16
const extraItems = ref([])
// With work.force_download_doc_before_upload_work, the file of the assignment is downloaded before submitting.
const mustDownloadFirst = ref(false)
const extraFileDownloaded = ref(false)

async function loadExtraFields() {
  try {
    const { items, downloadFirst } = await assignmentService.getExtraFields(assignmentId)
    extraItems.value = items
    mustDownloadFirst.value = downloadFirst
  } catch (e) {
    notification.showErrorNotification(e)
  }
}

function formatExtraValue({ type, value }) {
  // They have no timezone: shown as they were written.
  if (FIELD_TYPE_DATE === type) {
    return new Date(`${value}T00:00:00`).toLocaleDateString(appParentLocale.value, { dateStyle: "long" })
  }
  if (FIELD_TYPE_DATETIME === type) {
    return new Date(value.replace(" ", "T")).toLocaleString(appParentLocale.value, {
      dateStyle: "long",
      timeStyle: "short",
    })
  }
  return value
}

async function loadFollowStatus() {
  if (!isTeacherUI.value) return
  try {
    const { following: isFollowing } = await assignmentService.getFollowStatus(assignmentId)
    following.value = Boolean(isFollowing)
  } catch (e) {
    notification.showErrorNotification(e)
  }
}
onMounted(async () => {
  try {
    assignment.value = await assignmentService.getAssignmentMetadata(assignmentId, cid, sid, gid)
  } catch (e) {
    loadFailed.value = true
    notification.showErrorNotification(e)
    return
  }
  await Promise.all([loadAddedDocuments(), loadExtraFields(), loadFollowStatus(), openLinkedSubmission()])
})

const linkedSubmission = ref(null)
const linkedSubmissionVisible = ref(false)

async function openLinkedSubmission() {
  const submissionId = Number(route.query.submission || 0)
  if (!submissionId) return
  try {
    const submission = await assignmentService.getPublication(submissionId, buildCidParams())
    if (submission.publicationParent?.iid !== assignmentId) {
      notification.showErrorNotification(t("Invalid submission"))
      return
    }
    linkedSubmission.value = submission
    // The dialog loads its content when it goes from closed to open.
    await nextTick()
    linkedSubmissionVisible.value = true
  } catch (e) {
    notification.showErrorNotification(e)
  }
}

// Once closed, reloading the page does not open it again.
watch(linkedSubmissionVisible, (visible) => {
  if (visible) return
  const query = { ...route.query }
  delete query.submission
  router.replace({ query })
})

async function toggleFollow() {
  if (!isTeacherUI.value || followBusy.value) return
  followBusy.value = true
  try {
    const { following: isFollowing } = following.value
      ? await assignmentService.unfollowAssignment(assignmentId)
      : await assignmentService.followAssignment(assignmentId)
    following.value = Boolean(isFollowing)
  } catch {
    notification.showErrorNotification(t("An error occurred"))
  } finally {
    followBusy.value = false
  }
}

function goBack() {
  router.push({ name: "AssignmentsList", query: { cid, sid, gid } })
}
function goToSubmit(flags) {
  if (mustDownloadFirst.value && !extraFileDownloaded.value) {
    notification.showWarningNotification(t("Download documents first"))
    return
  }
  router.push({
    name: "AssignmentSubmit",
    params: { id: assignmentId, node: route.params.node },
    query: {
      ...route.query,
      cid,
      sid,
      gid,
      allowText: flags.text ? "1" : "0",
      allowFile: flags.file ? "1" : "0",
      ...(flags.document && { document: flags.document }),
    },
  })
}

function addDocument() {
  if (!isTeacherUI.value) return
  router.push({ name: "AssignmentAddDocument", params: { id: assignmentId }, query: { cid, sid, gid } })
}
function addUsers() {
  if (!isTeacherUI.value) return
  router.push({ name: "AssignmentAddUser", params: { id: assignmentId }, query: { cid, sid, gid } })
}

function editAssignment() {
  if (!isTeacherUI.value) return
  router.push({
    name: "AssignmentsUpdate",
    params: { id: assignment.value["@id"] },
    query: { ...route.query, from: "AssignmentDetail", node: route.params.node },
  })
}
function showUnsubmittedUsers() {
  if (!isTeacherUI.value) return
  router.push({ name: "AssignmentMissing", params: { id: assignmentId }, query: { cid, sid, gid } })
}
async function exportPdf() {
  if (!isTeacherUI.value || exportPdfBusy.value || exportPdfDialogVisible.value) return
  exportPdfBusy.value = true
  includeTeacherOnlyComments.value = false
  try {
    const options = await assignmentService.getAssignmentPdfExportOptions(assignmentId, cid, sid, gid)
    if (options.hasTeacherOnlyComments) {
      exportPdfDialogVisible.value = true
      return
    }
    await downloadAssignmentPdf(false)
  } catch {
    notification.showErrorNotification(t("Failed to export PDF"))
  } finally {
    exportPdfBusy.value = false
  }
}

async function confirmExportPdf() {
  exportPdfDialogVisible.value = false
  if (exportPdfBusy.value) return
  exportPdfBusy.value = true
  try {
    await downloadAssignmentPdf(includeTeacherOnlyComments.value)
  } catch {
    notification.showErrorNotification(t("Failed to export PDF"))
  } finally {
    exportPdfBusy.value = false
    includeTeacherOnlyComments.value = false
  }
}

function cancelExportPdf() {
  exportPdfDialogVisible.value = false
  includeTeacherOnlyComments.value = false
}

async function downloadAssignmentPdf(includePrivate) {
  const data = await assignmentService.exportAssignmentPdf(assignmentId, cid, sid, gid, includePrivate)
  const url = window.URL.createObjectURL(new Blob([data], { type: "application/pdf" }))
  const link = document.createElement("a")
  link.href = url
  link.setAttribute("download", `assignment_${assignmentId}.pdf`)
  document.body.appendChild(link)
  link.click()
  document.body.removeChild(link)
}
async function downloadAssignments() {
  if (!isTeacherUI.value) return
  try {
    const blob = await assignmentService.downloadAssignments(assignmentId)
    const url = window.URL.createObjectURL(new Blob([blob]))
    const link = document.createElement("a")
    link.href = url
    link.setAttribute("download", `assignments_${assignmentId}.zip`)
    document.body.appendChild(link)
    link.click()
    link.remove()
  } catch {
    notification.showErrorNotification(t("Failed to download package"))
  }
}
async function uploadCorrections() {
  if (!isTeacherUI.value) return
  const input = document.createElement("input")
  input.type = "file"
  input.accept = ".zip"

  input.addEventListener("change", async () => {
    const file = input.files?.[0]
    if (!file) return
    try {
      const res = await assignmentService.uploadCorrectionsPackage(assignmentId, file)
      notification.showSuccessNotification(
        t(`Corrections uploaded: ${res.uploaded ?? 0}. Skipped: ${res.skipped ?? 0}.`),
      )
      submissionListKey.value++
    } catch {
      notification.showErrorNotification(t("Failed to upload corrections"))
    }
  })

  input.click()
}
/**
 * Asks for confirmation, then deletes every correction of the assignment.
 */
function deleteAllCorrections() {
  if (!isTeacherUI.value) return

  requireConfirmation({
    message: t("Are you sure you want to delete all corrections?"),
    accept: async () => {
      try {
        await assignmentService.deleteAllCorrections(assignmentId, cid, sid)
        notification.showSuccessNotification(t("All corrections deleted"))
        assignment.value = await assignmentService.getAssignmentMetadata(assignmentId, cid, sid, gid)
        submissionListKey.value++
      } catch {
        notification.showErrorNotification(t("Failed to delete corrections"))
      }
    },
  })
}
</script>
