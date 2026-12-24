<template>
  <BaseDialog
    v-model:is-visible="isVisible"
    :style="{ width: '600px' }"
    :title="t('Upload correction')"
    @hide="onDialogHide"
  >
    <Dashboard
      v-if="uppyInstance"
      :uppy="uppyInstance"
      :height="300"
      :showProgressDetails="true"
      :hideUploadButton="false"
      :hidePauseResumeButton="false"
      :hideCancelButton="false"
      note="Only one file allowed"
    />
  </BaseDialog>
</template>

<script setup>
import { ref, watch, onBeforeUnmount, shallowRef, markRaw, computed } from "vue"
import { Dashboard } from "@uppy/vue"
import Uppy from "@uppy/core"
import { useI18n } from "vue-i18n"
import BaseDialog from "../basecomponents/BaseDialog.vue"
import { useNotification } from "../../composables/notification"
import assignmentService from "../../services/assignmentService"
import "@uppy/core/dist/style.css"
import "@uppy/dashboard/dist/style.css"
import { useUppyLocale } from "../../composables/uppyLocale"

const props = defineProps({
  parentResourceNodeId: {
    type: Number,
    required: true,
  },
  submissionId: {
    type: Number,
    required: true,
  },
  visible: {
    type: Boolean,
    required: true,
  },
})

const emit = defineEmits(["close", "uploaded"])

const { t } = useI18n()
const isVisible = ref(false)

const uppy = shallowRef(null)
const uppyInstance = computed(() => uppy.value)

const { showErrorNotification } = useNotification()
const { uppyLocale } = useUppyLocale()

watch(
  () => props.visible,
  (newVal) => {
    isVisible.value = newVal
    if (newVal) {
      setupUppy()
    } else {
      destroyUppy()
    }
  },
)

function setupUppy() {
  // Always recreate to guarantee clean state per open.
  destroyUppy()

  const instance = markRaw(
    new Uppy({
      restrictions: { maxNumberOfFiles: 1 },
      autoProceed: true,
      locale: uppyLocale.value,
    }),
  )

  instance.on("file-added", async (file) => {
    try {
      const formData = new FormData()
      formData.append("uploadFile", file.data)

      await assignmentService.uploadCorrection(formData, {
        parentResourceNodeId: props.parentResourceNodeId,
        submissionId: props.submissionId,
      })

      emit("uploaded", file)
      closeUploader()
    } catch (error) {
      showErrorNotification(error)
    }
  })

  uppy.value = instance
}

function destroyUppy() {
  if (!uppy.value) return

  try {
    // Cancel running uploads (if any) before closing.
    uppy.value.cancelAll()

    // Uppy provides close() for cleanup.
    if (typeof uppy.value.close === "function") {
      uppy.value.close({ reason: "unmount" })
    }
  } catch (e) {
    console.warn("[UppyModalUploader] Failed to destroy Uppy instance", e)
  } finally {
    uppy.value = null
  }
}

function closeUploader() {
  destroyUppy()
  emit("close")
}

function onDialogHide() {
  closeUploader()
}

onBeforeUnmount(() => {
  destroyUppy()
})
</script>
