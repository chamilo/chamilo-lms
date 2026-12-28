<template>
  <BaseDialog
    v-model:isVisible="visibleProxy"
    :title="`${t('Update file')} — ${fileTitle}`"
    header-icon="file-upload"
    :style="{ width: '720px' }"
  >
    <div class="space-y-4">
      <!-- Uploader -->
      <div>
        <div class="flex items-center justify-between">
          <div class="font-semibold">{{ t("New version") }}</div>
          <BaseButton
            type="primary"
            icon="file-upload"
            :label="t('Choose file')"
            @click="showUploader = true"
          />
        </div>
        <div
          v-if="pickedName"
          class="mt-2 text-caption text-gray-90"
        >
          {{ t("{0} selected", [pickedName]) }}
        </div>

        <!-- Rename toggle -->
        <div class="mt-4">
          <BaseCheckbox
            id="renameTitle"
            v-model="renameTitle"
            :label="t('Change title to selected filename')"
            name="rename_title"
          />
        </div>
      </div>

      <UppyModalUploader
        :visible="showUploader"
        @close="showUploader = false"
        @file-added="onFileChosen"
      />

      <!-- Folder -->
      <BaseSelect
        id="dropbox-update-folder"
        v-model="categoryId"
        :label="t('Folder')"
        :message-text="t('You can replace the file, move it to another folder, or both.')"
        :options="folderOptions"
        name="category"
        option-label="title"
        option-value="id"
      />
    </div>
    <template #footer>
      <BaseButton
        type="success"
        icon="save"
        :label="t('Update')"
        :disabled="saving || (!pickedFile && categoryId === initialCategoryId)"
        :isLoading="saving"
        @click="submit"
      />
    </template>
  </BaseDialog>
</template>

<script setup>
import { ref, computed, onMounted } from "vue"
import { useI18n } from "vue-i18n"
import BaseDialog from "../../components/basecomponents/BaseDialog.vue"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseSelect from "../../components/basecomponents/BaseSelect.vue"
import UppyModalUploader from "../../components/dropbox/UppyModalUploader.vue"
import BaseCheckbox from "../../components/basecomponents/BaseCheckbox.vue"
import service from "../../services/dropbox"

const { t } = useI18n()

const props = defineProps({
  isVisible: { type: Boolean, default: false },
  fileId: { type: Number, required: true },
  fileTitle: { type: String, default: "" },
})

const emit = defineEmits(["update:isVisible", "updated"])

const visibleProxy = computed({
  get: () => props.isVisible,
  set: (v) => emit("update:isVisible", v),
})

const showUploader = ref(false)
const pickedFile = ref(null) // Blob/File
const pickedName = ref("")
const renameTitle = ref(true) // ✅ default checked

const folderOptions = ref([{ id: 0, title: t("Root") }])
const categoryId = ref(0)
const initialCategoryId = ref(0)
const saving = ref(false)

onMounted(async () => {
  const f = await service.getFile(props.fileId)
  initialCategoryId.value = f?.categoryId ?? 0
  categoryId.value = initialCategoryId.value
  folderOptions.value = await service.listCategories({ area: "sent" })
})

function onFileChosen(fileObj) {
  const blob = fileObj?.data instanceof Blob ? fileObj.data : fileObj
  if (!(blob instanceof Blob)) return
  pickedFile.value = blob
  pickedName.value = fileObj?.name || blob?.name || ""
  showUploader.value = false
}

async function submit() {
  saving.value = true
  try {
    await service.updateFile({
      id: props.fileId,
      file: pickedFile.value ?? null,
      categoryId: categoryId.value,
      renameTitle: !!renameTitle.value,
      newTitle: pickedName.value || "",
    })
    emit("updated")
    close()
  } finally {
    saving.value = false
  }
}

function close() {
  visibleProxy.value = false
}
</script>
