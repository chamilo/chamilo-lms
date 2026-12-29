<script setup>
import { computed, onMounted, ref } from "vue"
import { useI18n } from "vue-i18n"
import commonFileService from "../../services/commonFileService"
import { useNotification } from "../../composables/notification"
import { useConfirmation } from "../../composables/useConfirmation"
import { useFormatDate } from "../../composables/formatDate"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import BaseIcon from "../../components/basecomponents/BaseIcon.vue"
import BaseDialog from "../../components/basecomponents/BaseDialog.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseFileUpload from "../../components/basecomponents/BaseFileUpload.vue"
import Message from "primevue/message"

const { t } = useI18n()
const notification = useNotification()
const { requireConfirmation } = useConfirmation()
const { abbreviatedDatetime } = useFormatDate()

const isLoading = ref(false)
const items = ref([])
const allowedExtensions = ref([])

const accept = computed(() => allowedExtensions.value.map((extension) => `.${extension}`).join(","))

const uploadDialogVisible = ref(false)
const uploadFile = ref(null)
const isUploading = ref(false)

const renameDialogVisible = ref(false)
const renameTitle = ref("")
const renamingItem = ref(null)

const replaceDialogVisible = ref(false)
const replaceFile = ref(null)
const replacingItem = ref(null)

function extensionOf(fileName) {
  return String(fileName).split(".").pop().toLowerCase()
}

function formatSize(bytes) {
  if (bytes >= 1048576) {
    return `${(bytes / 1048576).toFixed(1)} MB`
  }

  return `${Math.max(1, Math.round(bytes / 1024))} KB`
}

function absoluteUrl(item) {
  return new URL(item.url, window.location.origin).href
}

async function loadData() {
  isLoading.value = true
  try {
    const data = await commonFileService.list()
    items.value = data.items
    allowedExtensions.value = data.allowedExtensions
  } catch (e) {
    notification.showErrorNotification(e)
  } finally {
    isLoading.value = false
  }
}

function openUploadDialog() {
  uploadFile.value = null
  uploadDialogVisible.value = true
}

async function upload() {
  if (!uploadFile.value) {
    notification.showErrorNotification(t("Please select a file."))
    return
  }

  isUploading.value = true
  try {
    await commonFileService.upload([uploadFile.value])
    notification.showSuccessNotification(t("The file has been added"))
    uploadDialogVisible.value = false
    await loadData()
  } catch (e) {
    notification.showErrorNotification(e)
  } finally {
    isUploading.value = false
  }
}

function openRenameDialog(item) {
  renamingItem.value = item
  renameTitle.value = item.title
  renameDialogVisible.value = true
}

async function rename() {
  if (!renameTitle.value.trim()) {
    notification.showErrorNotification(t("The title is required."))
    return
  }

  try {
    await commonFileService.rename(renamingItem.value.id, renameTitle.value)
    notification.showSuccessNotification(t("Saved"))
    renameDialogVisible.value = false
    await loadData()
  } catch (e) {
    notification.showErrorNotification(e)
  }
}

function openReplaceDialog(item) {
  replacingItem.value = item
  replaceFile.value = null
  replaceDialogVisible.value = true
}

async function replace() {
  if (!replaceFile.value) {
    notification.showErrorNotification(t("Please select a file."))
    return
  }

  isUploading.value = true
  try {
    await commonFileService.replace(replacingItem.value.id, replaceFile.value)
    notification.showSuccessNotification(t("The file has been replaced"))
    replaceDialogVisible.value = false
    await loadData()
  } catch (e) {
    notification.showErrorNotification(e)
  } finally {
    isUploading.value = false
  }
}

function confirmDelete(item) {
  requireConfirmation({
    message: t("Delete the common file {0}? The contents that use it will no longer show this image or this link.", [
      item.title,
    ]),
    accept: async () => {
      try {
        await commonFileService.remove(item.id)
        notification.showSuccessNotification(t("Deleted"))
        await loadData()
      } catch (e) {
        notification.showErrorNotification(e)
      }
    },
  })
}

async function copyAddress(item) {
  try {
    await navigator.clipboard.writeText(absoluteUrl(item))
    notification.showSuccessNotification(t("The address has been copied"))
  } catch (e) {
    notification.showErrorNotification(e)
  }
}

onMounted(() => {
  loadData()
})
</script>

<template>
  <div class="flex flex-col gap-6">
    <SectionHeader :title="t('Common files')">
      <BaseButton
        :label="t('Add a file')"
        icon="file-upload"
        type="success"
        @click="openUploadDialog"
      />
    </SectionHeader>

    <Message
      :closable="false"
      severity="warn"
    >
      <strong class="block">{{ t("These files are public") }}</strong>
      {{
        t(
          "Every file added here is public: anyone who knows its address can open it, even without logging in. No access right protects it. Do not put any confidential document or personal data here.",
        )
      }}
    </Message>

    <BaseTable
      :values="items"
      :total-items="items.length"
      :is-loading="isLoading"
      :lazy="false"
      :text-for-empty="t('No common file yet')"
    >
      <Column :header="t('Preview')">
        <template #body="{ data }">
          <img
            v-if="data.isImage"
            :src="data.url"
            :alt="data.title"
            class="h-12 w-12 rounded object-contain"
          />
          <BaseIcon
            v-else
            :icon="'pdf' === extensionOf(data.fileName) ? 'file-pdf' : 'file-generic'"
            class="ch-tool-icon"
            size="big"
          />
        </template>
      </Column>
      <Column
        field="title"
        :header="t('Title')"
      >
        <template #body="{ data }">
          <a
            :href="data.url"
            class="font-semibold"
            rel="noopener"
            target="_blank"
          >
            {{ data.title }}
          </a>
          <div class="text-caption text-gray-90">{{ data.fileName }}</div>
        </template>
      </Column>
      <Column :header="t('Size')">
        <template #body="{ data }">{{ formatSize(data.size) }}</template>
      </Column>
      <Column
        field="creator"
        :header="t('Author')"
      />
      <Column :header="t('Updated at')">
        <template #body="{ data }">{{ abbreviatedDatetime(data.updatedAt) }}</template>
      </Column>
      <Column :header="t('Actions')">
        <template #body="{ data }">
          <div class="flex gap-2">
            <BaseButton
              :label="t('Copy the address')"
              icon="copy"
              only-icon
              size="small"
              type="primary-text"
              @click="copyAddress(data)"
            />
            <BaseButton
              :label="t('Rename')"
              icon="pencil"
              only-icon
              size="small"
              type="secondary-text"
              @click="openRenameDialog(data)"
            />
            <BaseButton
              :label="t('Replace the file')"
              icon="file-replace"
              only-icon
              size="small"
              type="secondary-text"
              @click="openReplaceDialog(data)"
            />
            <BaseButton
              :label="t('Delete')"
              icon="delete"
              only-icon
              size="small"
              type="danger-text"
              @click="confirmDelete(data)"
            />
          </div>
        </template>
      </Column>
    </BaseTable>

    <BaseDialog
      v-model:is-visible="uploadDialogVisible"
      :title="t('Add a file')"
      header-icon="file-upload"
    >
      <Message
        :closable="false"
        class="mb-4"
        severity="warn"
      >
        {{ t("This file will be public: anyone who knows its address can open it, even without logging in.") }}
      </Message>
      <div id="common-file-upload">
        <BaseFileUpload
          :accept="accept"
          :label="t('Select a file')"
          name="common-file-upload"
          @file-selected="uploadFile = $event"
        />
        <p class="mt-2 text-caption text-gray-90">{{ t("Allowed types: {0}", [allowedExtensions.join(", ")]) }}</p>
      </div>
      <template #footer>
        <BaseButton
          :is-loading="isUploading"
          :label="t('Upload')"
          icon="upload"
          type="success"
          @click="upload"
        />
      </template>
    </BaseDialog>

    <BaseDialog
      v-model:is-visible="renameDialogVisible"
      :title="t('Rename')"
      header-icon="pencil"
    >
      <BaseInputText
        id="common-file-title"
        v-model="renameTitle"
        :label="t('Title')"
        name="title"
      />
      <template #footer>
        <BaseButton
          :label="t('Save')"
          icon="save"
          type="success"
          @click="rename"
        />
      </template>
    </BaseDialog>

    <BaseDialog
      v-model:is-visible="replaceDialogVisible"
      :title="t('Replace the file')"
      header-icon="file-replace"
    >
      <p class="mb-4">
        {{ t("The new file keeps the same address, so every content that uses this file shows the new one.") }}
      </p>
      <div
        v-if="replacingItem"
        id="common-file-replace"
      >
        <BaseFileUpload
          :accept="`.${extensionOf(replacingItem.fileName)}`"
          :label="t('Select a file')"
          name="common-file-replace"
          @file-selected="replaceFile = $event"
        />
        <p class="mt-2 text-caption text-gray-90">
          {{ t("Allowed types: {0}", [extensionOf(replacingItem.fileName)]) }}
        </p>
      </div>
      <template #footer>
        <BaseButton
          :is-loading="isUploading"
          :label="t('Replace the file')"
          icon="file-replace"
          type="secondary"
          @click="replace"
        />
      </template>
    </BaseDialog>
  </div>
</template>
