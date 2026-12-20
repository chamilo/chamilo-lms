<template>
  <div class="field file-upload">
    <label
      v-if="fieldLabel"
      :for="id"
      class="form__label"
    >
      {{ fieldLabel }}
      <span
        v-if="showRequiredMarker"
        aria-hidden="true"
        class="form_required"
      >
        *
      </span>
    </label>

    <div
      v-if="selectedFile"
      class="file-upload__attached"
    >
      <img
        v-if="previewUrl"
        :src="previewUrl"
        alt=""
        class="file-upload__preview"
      />
      <BaseIcon
        v-else
        class="file-upload__preview"
        icon="file-generic"
      />
      <span class="file-upload__name">{{ selectedFile.name }}</span>
      <span class="file-upload__size">{{ formatSize(selectedFile.size) }}</span>
      <BaseButton
        :disabled="disabled"
        :label="t('Remove attachment')"
        icon="close"
        only-icon
        size="small"
        type="tertiary-text"
        @click="remove"
      />
    </div>
    <div
      v-else
      class="file-upload__picker"
    >
      <BaseButton
        :disabled="disabled"
        :label="label"
        :size="size"
        icon="upload"
        type="primary-alternative"
        @click="showFileDialog"
      />
      <small
        v-if="helpText"
        class="file-upload__help"
      >
        {{ helpText }}
      </small>
    </div>

    <!-- sr-only, not hidden: the browser must be able to focus a required input to report it empty. -->
    <input
      :id="id"
      ref="inputFile"
      :accept="accept"
      :aria-label="fieldLabel ? undefined : label"
      :aria-required="required ? 'true' : undefined"
      class="sr-only"
      :disabled="disabled"
      :name="name"
      :required="required"
      tabindex="-1"
      type="file"
    />

    <small
      v-if="isInvalid && errorText"
      class="p-error"
    >
      {{ errorText }}
    </small>
  </div>
</template>

<script setup>
import { onBeforeUnmount, onMounted, ref } from "vue"
import { useI18n } from "vue-i18n"
import BaseButton from "./BaseButton.vue"
import BaseIcon from "./BaseIcon.vue"
import { sizeValidator } from "./validators"

defineProps({
  id: {
    type: String,
    default: undefined,
  },
  label: {
    type: String,
    required: true,
  },
  fieldLabel: {
    type: String,
    default: "",
  },
  helpText: {
    type: String,
    default: "",
  },
  errorText: {
    type: String,
    default: "",
  },
  isInvalid: {
    type: Boolean,
    default: false,
  },
  required: {
    type: Boolean,
    default: false,
  },
  disabled: {
    type: Boolean,
    default: false,
  },
  showRequiredMarker: {
    type: Boolean,
    default: false,
  },
  accept: {
    type: String,
    default: undefined,
  },
  name: {
    type: String,
    default: undefined,
  },
  size: {
    type: String,
    default: "normal",
    validator: sizeValidator,
  },
})

const emit = defineEmits(["fileSelected", "fileRemoved"])

const { t } = useI18n()

const inputFile = ref(null)
const selectedFile = ref(null)
const previewUrl = ref("")

onMounted(() => {
  inputFile.value.addEventListener("change", fileSelected)
})

onBeforeUnmount(() => {
  setPreview(null)
})

/**
 * Show a thumbnail for an image file, and free the previous one.
 *
 * @param {File|null} file
 */
const setPreview = (file) => {
  if (previewUrl.value) {
    URL.revokeObjectURL(previewUrl.value)
  }

  previewUrl.value = file?.type.startsWith("image/") ? URL.createObjectURL(file) : ""
}

/**
 * Keep the file the user picked and tell the parent.
 */
const fileSelected = () => {
  const file = inputFile.value.files[0]

  if (!file) {
    return
  }

  selectedFile.value = file
  setPreview(file)
  emit("fileSelected", file)
}

/**
 * Open the browser's file dialog.
 */
const showFileDialog = () => {
  inputFile.value.click()
}

/**
 * Format a size in bytes for people, e.g. 3 MB.
 *
 * @param {number} bytes
 * @returns {string}
 */
const formatSize = (bytes) => {
  const units = ["B", "KB", "MB", "GB"]
  let size = bytes
  let unit = 0

  while (size >= 1024 && unit < units.length - 1) {
    size /= 1024
    unit++
  }

  return `${unit ? size.toFixed(1).replace(/\.0$/, "") : size} ${units[unit]}`
}

/**
 * Empty the field, for example after the file is sent.
 */
const clear = () => {
  inputFile.value.value = ""
  selectedFile.value = null
  setPreview(null)
}

/**
 * Empty the field at the user's request and tell the parent.
 */
const remove = () => {
  clear()
  emit("fileRemoved")
}

defineExpose({
  clear,
  get files() {
    return inputFile.value?.files
  },
})
</script>
