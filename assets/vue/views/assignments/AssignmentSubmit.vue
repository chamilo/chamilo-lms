<template>
  <div>
    <SectionHeader
      :show-student-view-button="false"
      :title="`${t('Upload your assignment')} – ${publicationTitle}`"
    >
      <BaseButton
        :label="t('Back')"
        icon="back"
        only-icon
        type="tertiary-alternative-text"
        @click="goBack"
      />
    </SectionHeader>

    <div
      v-if="!loadFailed"
      class="space-y-4"
    >
      <p v-if="allowedExtensions.length > 0">
        {{ t("Allowed file formats: {0}", [allowedExtensions.map((ext) => "." + ext).join(", ")]) }}
      </p>
      <div
        v-if="allowText && allowFile"
        class="flex gap-2"
      >
        <BaseButton
          :label="t('Text')"
          :type="activeTab === 'text' ? 'tertiary' : 'tertiary-alternative'"
          icon="edit"
          @click="activeTab = 'text'"
        />
        <BaseButton
          :label="t('File')"
          :type="activeTab === 'file' ? 'tertiary' : 'tertiary-alternative'"
          icon="file-generic"
          @click="activeTab = 'file'"
        />
      </div>
      <div v-if="activeTab === 'text'">
        <BaseInputTextWithVuelidate
          id="assignment-submission-title"
          v-model="submissionTitle"
          :label="t('Submission title')"
          :vuelidate-property="v$.submissionTitle"
          name="title"
        />
        <BaseTinyEditor
          v-model="text"
          :error-text="v$.text.$errors[0]?.$message"
          :full-page="false"
          :is-invalid="v$.text.$error"
          :title="t('Your answer')"
          editor-id="assignment-submission-text-editor"
        />
      </div>
      <template v-else>
        <p v-if="multipleFiles">
          {{ t("Select up to 10 files. Multiple files will be submitted together as one ZIP archive.") }}
        </p>
        <Dashboard
          v-if="metadataReady"
          :props="{ width: '100%', height: 300, hideUploadButton: true, disabled: submitting }"
          :uppy="uppy"
        />
      </template>
      <div class="flex justify-end">
        <BaseButton
          :disabled="!metadataReady || submitting || (activeTab === 'file' && !fileCount)"
          :label="t('Submit')"
          icon="send"
          type="success"
          @click="submit"
        />
      </div>
    </div>
  </div>
</template>
<script setup>
import { ref, onMounted, onBeforeUnmount } from "vue"
import useVuelidate from "@vuelidate/core"
import { helpers, required } from "@vuelidate/validators"
import { useRoute, useRouter } from "vue-router"
import { getCourseContext } from "../../utils/courseContext"
import { useI18n } from "vue-i18n"
import { useNotification } from "../../composables/notification"
import "@uppy/core/dist/style.css"
import "@uppy/dashboard/dist/style.css"
import { Dashboard } from "@uppy/vue"
import Uppy from "@uppy/core"
import assignmentService from "../../services/assignmentService"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseInputTextWithVuelidate from "../../components/basecomponents/BaseInputTextWithVuelidate.vue"
import BaseTinyEditor from "../../components/basecomponents/BaseTinyEditor.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import { usePlatformConfig } from "../../store/platformConfig"
import { useUppyLocale } from "../../composables/uppyLocale"
const { t } = useI18n()
const { uppyLocale } = useUppyLocale()
const route = useRoute()
const router = useRouter()
const platformConfigStore = usePlatformConfig()
const { cid, sid, gid } = getCourseContext()
const { showSuccessNotification, showErrorNotification } = useNotification()
const allowText = route.query.allowText === "1"
const allowFile = route.query.allowFile === "1"
const publicationId = Number(route.params.id)
const parentResourceNodeId = Number(route.params.node)
// The document of the assignment that is answered, if any.
const documentId = Number(route.query.document || 0)
const publicationTitle = ref("")
const text = ref("")
const submissionTitle = ref("")
const activeTab = ref(allowText ? "text" : "file")
const allowedExtensions = ref([])
const endsOn = ref(null)
const metadataReady = ref(false)
const loadFailed = ref(false)
const multipleFiles = ref(false)
const fileCount = ref(0)
const submitting = ref(false)
const requiredField = helpers.withMessage(t("This field is required"), required)
const v$ = useVuelidate(
  { submissionTitle: { required: requiredField }, text: { required: requiredField } },
  { submissionTitle, text },
)
const returnQuery = () => ({
  ...route.query,
  document: undefined,
  cid,
  ...(sid && { sid }),
  ...(gid && { gid }),
})
function isDeadlinePassed() {
  if (!endsOn.value) return false
  const s = String(endsOn.value)
  return new Date() > new Date(s.includes("T") ? s : s.replace(" ", "T"))
}
onMounted(loadPublicationTitle)
async function loadPublicationTitle() {
  try {
    const data = await assignmentService.getPublication(publicationId, {
      cid,
      ...(sid && { sid }),
      ...(gid && { gid }),
    })
    publicationTitle.value = data.title
    // What was written while the page was loading is kept.
    submissionTitle.value ||= data.title
    if (documentId) {
      const template = await assignmentService.getTemplate(publicationId, documentId)
      submissionTitle.value = template.title
      text.value = template.html
      // Without a text to start from, the file is uploaded already filled.
      if (allowText && allowFile && !template.html) activeTab.value = "file"
    }

    if (data.extensions) {
      allowedExtensions.value = data.extensions
        .split(" ")
        .map((ext) => ext.trim().toLowerCase())
        .filter((ext) => ext.length > 0)
    }
    endsOn.value = data.assignment?.endsOn ?? null
    multipleFiles.value = data.assignment?.allowMultipleFiles === true
    uppy.setOptions({ restrictions: { maxNumberOfFiles: multipleFiles.value ? 10 : 1 } })
    metadataReady.value = true

    if (isDeadlinePassed()) {
      showErrorNotification(t("The submission deadline has passed. You can no longer submit."))
      router.push({
        name: "AssignmentDetail",
        params: { id: publicationId, node: parentResourceNodeId },
        query: returnQuery(),
      })
    }
  } catch (e) {
    loadFailed.value = true
    showErrorNotification(e)
  }
}
function isFileExtensionAllowed(filename) {
  if (allowedExtensions.value.length === 0) {
    return true
  }

  const fileExtension = filename.split(".").pop().toLowerCase()
  return allowedExtensions.value.includes(fileExtension)
}

const queryParams = new URLSearchParams({
  cid,
  ...(sid && { sid }),
  ...(gid && { gid }),
}).toString()
const uppy = new Uppy({
  restrictions: { maxNumberOfFiles: 1 },
  autoProceed: false,
  locale: uppyLocale.value,
  onBeforeFileAdded: (currentFile) => {
    if (!metadataReady.value || submitting.value) return false
    if (isDeadlinePassed()) {
      showErrorNotification(t("The submission deadline has passed. You can no longer submit."))
      return false
    }
    if (currentFile.size === 0) {
      showErrorNotification(t("The selected file is empty."))
      return false
    }
    if (!isFileExtensionAllowed(currentFile.name)) {
      showErrorNotification(
        t("File type not allowed. Allowed extensions: {0}", [
          allowedExtensions.value.map((ext) => "." + ext).join(", "),
        ]),
      )
      return false
    }
    return true
  },
})
function updateFileCount() {
  fileCount.value = uppy.getFiles().length
}
uppy.on("file-added", updateFileCount)
uppy.on("file-removed", updateFileCount)
onBeforeUnmount(() => {
  uppy.destroy()
})

async function submitFiles() {
  if (!metadataReady.value || submitting.value || !fileCount.value) return
  if (isDeadlinePassed()) {
    return showErrorNotification(t("The submission deadline has passed. You can no longer submit."))
  }
  const files = uppy.getFiles()
  const formData = new FormData()
  if (files.length === 1) {
    formData.append("uploadFile", files[0].data, files[0].name)
  } else {
    if (!multipleFiles.value) return
    for (const file of files) {
      formData.append("uploadFiles[]", file.data, file.name)
    }
    formData.append("uploadCount", String(files.length))
  }
  formData.append("title", files[0].name)
  if (documentId) formData.append("documentId", String(documentId))
  formData.append("filetype", "file")
  formData.append("parentId", publicationId)
  formData.append("parentResourceNodeId", parentResourceNodeId)
  formData.append("resourceLinkList", JSON.stringify([{ visibility: 2 }]))
  submitting.value = true
  try {
    await assignmentService.uploadStudentAssignment(formData, queryParams)
    showSuccessNotification(t("File uploaded successfully"))
    leaveAfterSubmitting()
  } catch (e) {
    const detail = e?.response?.data?.detail
    showErrorNotification(typeof detail === "string" ? t(detail) : e)
  } finally {
    submitting.value = false
  }
}
async function submitText() {
  if (!metadataReady.value || submitting.value) return
  if (isDeadlinePassed()) {
    return showErrorNotification(t("The submission deadline has passed. You can no longer submit."))
  }
  if (!(await v$.value.$validate())) return
  const formData = new FormData()
  formData.append("submissionFormat", "html")
  formData.append("title", submissionTitle.value.trim())
  formData.append("comment", text.value)
  if (documentId) formData.append("documentId", String(documentId))
  formData.append("filetype", "file")
  formData.append("parentId", publicationId)
  formData.append("parentResourceNodeId", parentResourceNodeId)
  formData.append("resourceLinkList", JSON.stringify([{ visibility: 2 }]))
  submitting.value = true
  try {
    await assignmentService.uploadStudentAssignment(formData, queryParams)
    showSuccessNotification(t("Text submitted successfully"))
    leaveAfterSubmitting()
  } catch (e) {
    const detail = e?.response?.data?.detail
    showErrorNotification(typeof detail === "string" ? t(detail) : e)
  } finally {
    submitting.value = false
  }
}

/**
 * Sends the text or the files, as the visible tab says.
 *
 * @returns {Promise<void>}
 */
function submit() {
  if (activeTab.value === "text") {
    return submitText()
  }
  return submitFiles()
}
// With work.allow_redirect_to_main_page_after_work_upload, to the list of assignments; never out of a learning path.
function leaveAfterSubmitting() {
  if (
    route.query.origin !== "learnpath" &&
    platformConfigStore.getSetting("work.allow_redirect_to_main_page_after_work_upload") === "true"
  ) {
    router.push({ name: "AssignmentsList", params: { node: parentResourceNodeId }, query: { cid, sid, gid } })
    return
  }
  goBack()
}
function goBack() {
  router.push({
    name: "AssignmentDetail",
    params: { id: publicationId, node: parentResourceNodeId },
    query: returnQuery(),
  })
}
</script>
