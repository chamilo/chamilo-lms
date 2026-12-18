<script setup>
import { computed, onBeforeUnmount, ref, shallowRef, watch } from "vue"
import { useI18n } from "vue-i18n"
import Uppy from "@uppy/core"
import { Dashboard } from "@uppy/vue"
import ImageEditor from "@uppy/image-editor"
import Message from "primevue/message"
import BaseCheckbox from "../../components/basecomponents/BaseCheckbox.vue"
import { useUppyLocale } from "../../composables/uppyLocale"
import "@uppy/core/dist/style.css"
import "@uppy/dashboard/dist/style.css"
import "@uppy/image-editor/dist/style.css"

const props = defineProps({
  modelValue: { type: Object, default: null },
  currentUrl: { type: String, default: "" },
  deletePicture: { type: Boolean, default: false },
  disabled: { type: Boolean, default: false },
})
const emit = defineEmits(["update:modelValue", "update:deletePicture", "busy"])
const { t } = useI18n()
const { uppyLocale } = useUppyLocale()
const preview = ref("")
const error = ref("")
const editing = ref(false)
const visibleUrl = computed(() => (props.deletePicture ? "" : preview.value || props.currentUrl))
const restrictions = {
  maxNumberOfFiles: 1,
  maxFileSize: 5 * 1024 * 1024,
  allowedFileTypes: ["image/jpeg", "image/png", "image/gif"],
}
const uppy = shallowRef(
  new Uppy({ autoProceed: false, locale: uppyLocale.value, restrictions }).use(ImageEditor, {
    cropperOptions: { viewMode: 1, background: false, autoCropArea: 1, responsive: true },
    actions: {
      revert: true,
      rotate: true,
      granularRotate: true,
      flip: true,
      zoomIn: true,
      zoomOut: true,
      cropSquare: true,
      cropWidescreen: true,
      cropWidescreenVertical: true,
    },
  }),
)
let synchronizing = false
let disposing = false
let staged = null

function setEditing(value) {
  editing.value = value
  emit("busy", value)
}

function revokePreview() {
  if (preview.value) URL.revokeObjectURL(preview.value)
  preview.value = ""
}

function synchronize(file) {
  if (uppy.value.getFiles()[0]?.data === file || (!file && !uppy.value.getFiles().length)) return
  synchronizing = true
  try {
    uppy.value.getFiles().forEach((item) => uppy.value.removeFile(item.id))
    if (file) uppy.value.addFile({ name: file.name, type: file.type, data: file })
  } finally {
    synchronizing = false
  }
}

function stage(file) {
  if (synchronizing || disposing || !file?.data) return
  const mime = file.data.type || file.type
  if (!restrictions.allowedFileTypes.includes(mime) || file.data.size > restrictions.maxFileSize) {
    error.value = `${t("Only PNG, JPG or GIF images allowed")} (5 MiB)`
    synchronize(staged)
    return
  }
  error.value = ""
  staged = file.data instanceof File ? file.data : new File([file.data], file.name, { type: mime })
  emit("update:deletePicture", false)
  emit("update:modelValue", staged)
}

uppy.value.on("file-added", stage)
uppy.value.on("file-editor:start", () => setEditing(true))
uppy.value.on("file-editor:complete", (file) => {
  stage(file)
  setEditing(false)
})
uppy.value.on("file-editor:cancel", () => setEditing(false))
uppy.value.on("file-removed", () => {
  if (synchronizing || disposing) return
  staged = null
  error.value = ""
  emit("update:modelValue", null)
  setEditing(false)
})

watch(
  () => props.modelValue,
  (file) => {
    revokePreview()
    if (file) preview.value = URL.createObjectURL(file)
    // The parent owns the staged file, including when advanced settings are collapsed.
    if (file !== staged || (file && !uppy.value.getFiles().length)) {
      staged = file
      synchronize(file)
    }
  },
  { immediate: true },
)

function markDelete(value) {
  if (value) {
    staged = null
    synchronize(null)
    emit("update:modelValue", null)
  }
  emit("update:deletePicture", value)
}

onBeforeUnmount(() => {
  disposing = true
  setEditing(false)
  revokePreview()
  uppy.value.destroy()
})
</script>

<template>
  <div class="flex flex-col gap-3">
    <Message
      v-if="error"
      severity="error"
      :closable="false"
      >{{ error }}</Message
    >
    <div class="grid items-start gap-4 lg:grid-cols-2">
      <div
        class="min-w-0"
        :inert="disabled"
      >
        <Dashboard
          :uppy="uppy"
          :plugins="['ImageEditor']"
          :props="{
            proudlyDisplayPoweredByUppy: false,
            hideUploadButton: true,
            height: 460,
            width: '100%',
            note: `${t('Only PNG, JPG or GIF images allowed')} (5 MiB)`,
          }"
        />
      </div>
      <div class="min-w-0 rounded-lg border border-gray-25 bg-white p-3">
        <div class="mb-3 font-semibold text-gray-800">{{ t("Preview") }}</div>
        <img
          v-if="visibleUrl"
          :src="visibleUrl"
          :alt="t('Image')"
          class="max-h-80 w-full rounded-lg object-contain"
        />
        <p
          v-else
          class="text-gray-70"
        >
          {{ t("No image") }}
        </p>
      </div>
    </div>
    <BaseCheckbox
      v-if="currentUrl"
      id="delete_picture"
      name="delete_picture"
      :model-value="deletePicture"
      :label="t('Delete picture')"
      :disabled="disabled || editing"
      @update:model-value="markDelete"
    />
  </div>
</template>
