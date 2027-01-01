<template>
  <SectionHeader
    v-if="securityStore.isAuthenticated"
    :title="isCertificateMode ? t('Certificate') : t('Documents')"
  >
    <BaseButton
      v-if="isCertificateMode"
      :label="t('Back')"
      :route="gradebookReturnRoute"
      icon="back"
      only-icon
      type="tertiary-alternative-text"
    />
    <BaseButton
      v-if="showNewCertificateButton"
      :label="t('Create certificate')"
      icon="file-add"
      only-icon
      type="success"
      @click="goToNewDocument"
    />
    <BaseButton
      v-if="showUploadCertificateButton"
      :label="t('Upload')"
      icon="file-upload"
      only-icon
      type="tertiary-alternative"
      @click="goToUploadFile"
    />
    <BaseButton
      v-if="showUseSystemDefaultCertificateButton"
      :disabled="isSettingDefaultCertificate"
      :label="t('Use system default certificate')"
      icon="restore"
      only-icon
      type="secondary-text"
      @click="confirmUseSystemDefaultCertificate"
    />

    <BaseButton
      v-if="showBackButtonIfNotRootFolder"
      :label="t('Back')"
      icon="back"
      only-icon
      type="tertiary-alternative-text"
      @click="back"
    />
    <BaseButton
      v-if="showNewDocumentButton"
      :label="t('New document')"
      icon="file-add"
      only-icon
      type="success"
      @click="goToNewDocument"
    />
    <BaseButton
      v-if="showOnlyofficeCreateButton"
      :label="`${t('New document')} (ONLYOFFICE)`"
      icon="onlyoffice"
      only-icon
      type="success"
      @click="goToNewOnlyofficeDocument"
    />
    <BaseButton
      v-if="showUploadButton"
      :label="t('Upload')"
      icon="file-upload"
      only-icon
      type="success"
      @click="goToUploadFile"
    />
    <BaseButton
      v-if="showNewFolderButton"
      :label="t('New folder')"
      icon="folder-generic"
      badge-icon="star"
      only-icon
      type="success"
      @click="openNew"
    />
    <BaseButton
      v-if="showNewDrawingButton"
      :label="t('New drawing')"
      icon="shape"
      badge-icon="star"
      only-icon
      type="success"
      @click="goToNewDrawing"
    />
    <BaseButton
      v-if="showRecordAudioButton"
      :label="t('Record audio')"
      icon="record-add"
      only-icon
      type="success"
      @click="showRecordAudioDialog"
    />
    <BaseButton
      v-if="showNewCloudFileButton"
      :label="t('New cloud file')"
      icon="file-cloud-add"
      only-icon
      type="success"
    />
    <BaseButton
      v-if="showSlideshowButton"
      :disabled="!hasImageInDocumentEntries"
      :label="t('Slideshow')"
      icon="view-gallery"
      only-icon
      type="tertiary-alternative"
      @click="showSlideShowWithFirstImage"
    />
    <BaseButton
      v-if="showUsageButton"
      :label="t('Usage')"
      icon="usage"
      only-icon
      type="tertiary-alternative"
      @click="showUsageDialog"
    />
    <BaseButton
      v-if="isCurrentTeacher && !isCertificateMode"
      :label="t('Version history')"
      icon="history"
      only-icon
      type="tertiary-alternative"
      @click="goToHistory()"
    />
    <BaseButton
      v-if="showDownloadAllButton && !hideDownloadIcon"
      :disabled="isDownloadingAll"
      :label="t('Download all')"
      icon="folder-generic"
      badge-icon="arrow-down"
      only-icon
      type="primary"
      @click="downloadAllItems"
    />
    <BaseButton
      v-if="showDocumentRecycleBin"
      :label="t('Recycle bin')"
      icon="delete"
      only-icon
      type="secondary"
      @click="toggleDocumentRecycleBin"
    />
    <BaseButton
      v-if="showGenerateMediaButton"
      :label="t('Generate media')"
      icon="robot"
      only-icon
      type="tertiary-alternative"
      @click="goToGenerateMedia"
    />
  </SectionHeader>

  <div
    v-if="isCertificateMode"
    class="mb-4 text-sm"
  >
    <span class="font-semibold">{{ t("Default certificate") }}:</span>
    <span class="ms-1">{{ defaultCertificateTitle || t("No data available") }}</span>
    <BaseMessage
      v-if="certificateTemplateFallback"
      :title="t('Warning')"
      class="mt-2"
      role="status"
      type="warning"
    >
      {{ t("The attached certificate is unavailable. The system default certificate will be used.") }}
    </BaseMessage>
  </div>

  <section
    v-if="recycleBinVisible && showDocumentRecycleBin"
    class="mb-4 space-y-3 rounded-xl border border-gray-25 bg-gray-20 p-4 shadow-sm [&_.p-paginator]:bg-transparent"
  >
    <header class="flex flex-wrap items-center justify-between gap-3">
      <h2 class="text-lg font-semibold">{{ t("Recycle bin") }}</h2>
      <BaseButton
        :disabled="recycleBinLoading"
        :label="t('Refresh')"
        icon="refresh"
        only-icon
        size="small"
        type="secondary-text"
        @click="loadDocumentRecycleBin"
      />
    </header>
    <p class="text-caption text-gray-90">
      {{ t("Deleted documents can be restored until they are permanently removed.") }}
    </p>
    <BaseTable
      :is-loading="recycleBinLoading"
      :text-for-empty="t('No deleted documents')"
      :values="recycledDocuments"
      data-key="id"
    >
      <Column :header="t('Title')">
        <template #body="{ data }">{{ data.title }}</template>
      </Column>
      <Column :header="t('Type')">
        <template #body="{ data }">{{ "folder" === data.filetype ? t("Folder") : data.filetype }}</template>
      </Column>
      <Column :header="t('Deleted at')">
        <template #body="{ data }">{{ data.deleted_at }}</template>
      </Column>
      <Column :header="t('Actions')">
        <template #body="{ data }">
          <BaseButton
            :disabled="recycleBinLoading"
            :label="t('Restore')"
            icon="refresh"
            only-icon
            size="small"
            type="secondary-text"
            @click="confirmRestoreDocument(data)"
          />
          <BaseButton
            :disabled="recycleBinLoading"
            :label="t('Delete permanently')"
            icon="delete"
            only-icon
            size="small"
            type="danger-text"
            @click="confirmPurgeDocument(data)"
          />
        </template>
      </Column>
    </BaseTable>
  </section>

  <BaseTable
    :key="tableRenderKey"
    v-model:filters="filters"
    v-model:rows="options.itemsPerPage"
    v-model:selected-items="selectedItems"
    :global-filter-fields="['resourceNode.title', 'resourceNode.updatedAt']"
    :is-loading="tableIsLoading"
    :total-items="totalItems"
    :values="items"
    data-key="iid"
    lazy
    @page="onPage"
    @sort="sortingChanged"
  >
    <Column
      v-if="isCurrentTeacher"
      :exportable="false"
      selection-mode="multiple"
    />

    <Column
      :header="t('Title')"
      :sortable="true"
      field="resourceNode.title"
    >
      <template #body="slotProps">
        <div class="flex flex-col gap-1">
          <div class="flex items-center">
            <DocumentEntry
              v-if="slotProps.data"
              :data="slotProps.data"
            />

            <!-- AI badge at the end of the title -->
            <BaseTag
              v-if="slotProps.data?.ai_assisted"
              aria-label="AI-assisted"
              class="ms-2 whitespace-nowrap"
              label="🤖 AI"
              title="AI-assisted"
              type="neutral"
            />

            <BaseIcon
              v-if="isAllowedToEdit && isSessionDocument(slotProps.data)"
              class="me-8"
              icon="session-star"
            />
          </div>

          <div
            v-if="getDocumentComment(slotProps.data)"
            class="max-w-3xl whitespace-pre-line text-sm text-gray-90"
            v-text="getDocumentComment(slotProps.data)"
          />
        </div>
      </template>
    </Column>

    <Column
      :header="t('Size')"
      :sortable="true"
      field="resourceNode.firstResourceFile.size"
    >
      <template #body="slotProps">
        {{
          slotProps.data.filetype === "link"
            ? t("Cloud link")
            : slotProps.data.resourceNode && slotProps.data.resourceNode.firstResourceFile
              ? prettyBytes(slotProps.data.resourceNode.firstResourceFile.size)
              : ""
        }}
      </template>
    </Column>

    <Column
      :header="t('Modified')"
      :sortable="true"
      field="resourceNode.updatedAt"
    >
      <template #body="slotProps">
        {{ relativeDatetime(slotProps.data.resourceNode.updatedAt) }}
      </template>
    </Column>

    <Column :exportable="false">
      <template #body="slotProps">
        <div class="flex flex-row justify-end gap-2">
          <BaseButton
            v-if="canShowCopyToMyFiles(slotProps.data)"
            :label="t('Copy to My Files')"
            icon="copy"
            only-icon
            size="small"
            type="secondary-text"
            @click="copyToMyFiles(slotProps.data)"
          />
          <BaseButton
            v-if="canEdit(slotProps.data)"
            :label="t('Move')"
            icon="folder-move"
            only-icon
            size="small"
            type="secondary-text"
            @click="openMoveDialog(slotProps.data)"
          />
          <BaseButton
            v-if="canEdit(slotProps.data)"
            :disabled="!(slotProps.data.filetype === 'file' || slotProps.data.filetype === 'video')"
            :label="getReplaceButtonTitle(slotProps.data)"
            icon="file-swap"
            only-icon
            size="small"
            type="secondary-text"
            @click="
              (slotProps.data.filetype === 'file' || slotProps.data.filetype === 'video') &&
              openReplaceDialog(slotProps.data)
            "
          />
          <BaseButton
            :label="t('Information')"
            icon="information"
            only-icon
            size="small"
            type="primary-text"
            @click="btnShowInformationOnClick(slotProps.data)"
          />
          <BaseButton
            v-if="
              !isCertificateMode &&
              slotProps.data.filetype === 'file' &&
              isHtmlFile(slotProps.data) &&
              canEdit(slotProps.data)
            "
            :title="t('Version history')"
            icon="history"
            size="small"
            type="secondary-text"
            @click="goToHistory(slotProps.data)"
          />
          <BaseButton
            v-if="showOnlyofficeButton(slotProps.data)"
            :label="getOnlyofficeButtonTitle(slotProps.data)"
            icon="onlyoffice"
            only-icon
            size="small"
            type="secondary-text"
            @click="openWithOnlyoffice(slotProps.data)"
          />
          <BaseButton
            v-if="showAiFeedbackButton(slotProps.data)"
            :disabled="aiFeedbackLoading"
            :label="aiFeedbackLoading ? t('In progress') : t('Get AI feedback')"
            icon="robot"
            only-icon
            size="small"
            type="secondary-text"
            @click="openAiFeedback(slotProps.data)"
          />
          <BaseButton
            v-if="canEdit(slotProps.data)"
            :icon="getVisibilityIcon(slotProps.data)"
            :label="t('Visibility')"
            only-icon
            size="small"
            type="secondary-text"
            @click="btnChangeVisibilityOnClick(slotProps.data)"
          />

          <BaseButton
            v-if="canEdit(slotProps.data) && allowAccessUrlFiles && isFile(slotProps.data) && securityStore.isAdmin"
            :label="t('Add file variation')"
            icon="file-replace"
            only-icon
            size="small"
            type="secondary-text"
            @click="goToAddVariation(slotProps.data)"
          />

          <BaseButton
            v-if="canEdit(slotProps.data)"
            :label="t('Edit')"
            icon="edit"
            only-icon
            size="small"
            type="secondary-text"
            @click="btnEditOnClick(slotProps.data)"
          />

          <BaseButton
            v-if="canEdit(slotProps.data)"
            :label="t('Delete')"
            icon="delete"
            only-icon
            size="small"
            type="danger-text"
            @click="confirmDeleteItem(slotProps.data)"
          />
          <BaseButton
            v-if="isCertificateMode && canEdit(slotProps.data)"
            :class="{ selected: slotProps.data.iid === defaultCertificateId }"
            :icon="slotProps.data.iid === defaultCertificateId ? 'certificate-selected' : 'certificate-not-selected'"
            :disabled="isSettingDefaultCertificate"
            :label="
              slotProps.data.iid === defaultCertificateId ? t('Default certificate') : t('Set as default certificate')
            "
            only-icon
            size="small"
            :type="slotProps.data.iid === defaultCertificateId ? 'success' : 'tertiary-alternative'"
            @click="selectAsDefaultCertificate(slotProps.data)"
          />
          <BaseButton
            v-if="
              securityStore.isAuthenticated && isCurrentTeacher && isHtmlFile(slotProps.data) && canEdit(slotProps.data)
            "
            :icon="getTemplateIcon(slotProps.data.iid)"
            :label="t('Template options')"
            only-icon
            size="small"
            type="secondary-text"
            @click="openTemplateForm(slotProps.data.iid)"
          />
        </div>
      </template>
    </Column>
  </BaseTable>

  <BaseToolbar
    v-if="securityStore.isAuthenticated && isCurrentTeacher"
    show-top-border
  >
    <BaseButton
      :label="t('Select all')"
      icon="select-all"
      type="primary"
      @click="selectAll"
    />
    <BaseButton
      :label="t('Unselect all')"
      icon="unselect-all"
      type="primary"
      @click="unselectAll"
    />
    <BaseButton
      :disabled="!selectedItems || !selectedItems.length"
      :label="t('Move')"
      icon="folder-move"
      type="secondary"
      @click="openMoveSelectedDialog"
    />
    <BaseButton
      :disabled="!selectedItems || !selectedItems.length"
      :label="t('Delete selected')"
      icon="delete"
      type="danger"
      @click="showDeleteMultipleDialog"
    />
    <BaseButton
      v-if="!hideDownloadIcon"
      :disabled="isDownloading || !selectedItems || !selectedItems.length"
      :label="isDownloading ? t('In progress') : t('Download selected items as ZIP')"
      icon="download"
      type="primary"
      @click="downloadSelectedItems"
    />
  </BaseToolbar>

  <BaseDialogConfirmCancel
    v-model:is-visible="isMoveDialogVisible"
    :title="isBulkMove ? t('Move') : t('Move document')"
    @confirm-clicked="moveDocument"
    @cancel-clicked="isMoveDialogVisible = false"
  >
    <p class="mb-4">{{ t("Select the destination folder") }}</p>
    <BaseSelect
      id="document-move-folder"
      v-model="selectedFolder"
      :label="t('Select a folder')"
      :options="folders"
      name="move_folder"
    />
  </BaseDialogConfirmCancel>

  <BaseDialogConfirmCancel
    v-model:is-visible="isNewFolderDialogVisible"
    confirm-type="success"
    :cancel-label="t('Cancel')"
    :confirm-label="t('Save')"
    :title="t('New folder')"
    @confirm-clicked="createNewFolder"
    @cancel-clicked="hideNewFolderDialog"
  >
    <BaseInputText
      id="title"
      v-model.trim="item.title"
      :error-text="t('Title is required')"
      :form-submitted="submitted"
      :is-invalid="submitted && !item.title"
      :label="t('Name')"
      autocomplete="off"
      autofocus
      name="title"
      required
    />
  </BaseDialogConfirmCancel>

  <BaseDialogConfirmCancel
    v-model:is-visible="isDeleteItemDialogVisible"
    confirm-type="danger"
    :title="t('Confirm')"
    @confirm-clicked="deleteSingleItem"
    @cancel-clicked="isDeleteItemDialogVisible = false"
  >
    <div class="confirmation-content">
      <BaseIcon
        class="me-2"
        icon="alert"
        size="big"
      />
      <span v-if="item">{{ t("Are you sure you want to delete {0}?", [item.title]) }}</span>
    </div>
  </BaseDialogConfirmCancel>

  <BaseDialogConfirmCancel
    v-model:is-visible="isDeleteMultipleDialogVisible"
    confirm-type="danger"
    :title="t('Confirm')"
    @confirm-clicked="deleteMultipleItems"
    @cancel-clicked="isDeleteMultipleDialogVisible = false"
  >
    <div class="confirmation-content">
      <BaseIcon
        class="me-2"
        icon="alert"
        size="big"
      />
      <span v-if="item">{{ t("Are you sure you want to delete the selected items?") }}</span>
    </div>
  </BaseDialogConfirmCancel>

  <BaseDialogConfirmCancel
    v-model:is-visible="isReplaceDialogVisible"
    :title="t('Replace file')"
    @confirm-clicked="replaceDocument"
    @cancel-clicked="isReplaceDialogVisible = false"
  >
    <BaseFileUpload
      id="replace-file"
      :label="t('Select replacement file')"
      @file-selected="selectedReplaceFile = $event"
    />
  </BaseDialogConfirmCancel>

  <BaseDialog
    v-model:is-visible="isFileUsageDialogVisible"
    :style="{ width: '28rem' }"
    :title="t('Document quota')"
    :close-label="t('Close')"
  >
    <div
      v-if="usageQuotaSummary"
      class="mb-4"
    >
      <div class="grid gap-2 text-sm">
        <div>
          <span class="font-semibold">{{ t("Limit") }}:</span>
          {{ usageQuotaSummary.limitLabel }}
        </div>
        <div>
          <span class="font-semibold">{{ t("Used space") }}:</span>
          {{ usageQuotaSummary.usedLabel }}
        </div>
        <div>
          <span class="font-semibold">{{ t("Available space") }}:</span>
          {{ usageQuotaSummary.availableLabel }}
        </div>
        <div>
          <span class="font-semibold">{{ t("Available percentage") }}:</span>
          {{ usageQuotaSummary.availablePercentLabel }}
        </div>
      </div>

      <BaseMessage
        v-if="usageQuotaSummary.showUpgradeCta"
        class="mt-4"
        type="warning"
      >
        {{ t("Space is limited through your course properties. To increase your limit, get a") }}
        <a
          class="font-semibold underline"
          href="/resources/courses/new"
        >
          {{ t("pro plan") }}
        </a>
        {{
          t(
            "and import this course's backup through Course Maintenance to your new paid course, or open a ticket to get your course converted into a pro course once you've acquired this plan.",
          )
        }}
      </BaseMessage>
    </div>

    <BaseChart :data="usageData" />
  </BaseDialog>

  <BaseDialog
    v-model:is-visible="isRecordAudioDialogVisible"
    :style="{ width: '28rem' }"
    :title="t('Record audio')"
    header-icon="record-add"
    :close-label="t('Close')"
  >
    <DocumentAudioRecorder
      :parent-resource-node-id="route.params.node"
      @document-saved="recordedAudioSaved"
      @document-not-saved="recordedAudioNotSaved"
    />
  </BaseDialog>

  <!-- AI feedback dialog -->
  <BaseDialog
    :is-visible="isAiFeedbackDialogVisible"
    :style="{ width: '56rem', maxWidth: 'calc(100vw - 2rem)' }"
    :title="t('Get AI feedback')"
    :show-close-button="false"
    @update:is-visible="!$event && closeAiFeedbackDialog()"
  >
    <div class="space-y-4">
      <div class="text-sm">
        <div class="font-semibold">
          {{ aiFeedbackDocTitle }}
        </div>
        <div>
          {{ aiFeedbackCourseTitle }}
        </div>
      </div>

      <BaseMessage
        v-if="aiFeedbackProviderOptions.length === 0"
        type="warning"
      >
        {{ t("No compatible AI providers available for this file type.") }}
      </BaseMessage>
      <BaseSelect
        id="ai-feedback-provider"
        v-model="aiFeedbackProvider"
        :disabled="aiFeedbackLoading || aiFeedbackSaving || aiFeedbackProviderOptions.length === 0"
        :label="t('AI provider')"
        :message-text="aiFeedbackModeLabel"
        :options="aiFeedbackProviderOptions"
        name="ai_feedback_provider"
        option-value="key"
      />

      <BaseTextArea
        id="ai-feedback-prompt"
        v-model="aiFeedbackPrompt"
        :disabled="aiFeedbackLoading || aiFeedbackSaving"
        label="Prompt"
        name="ai_feedback_prompt"
        rows="4"
      />

      <div class="flex flex-wrap gap-2">
        <BaseButton
          v-if="aiFeedbackAnswer"
          class="w-auto"
          :disabled="aiFeedbackLoading || aiFeedbackSaving"
          :label="t('Copy answer to clipboard')"
          icon="copy"
          type="secondary"
          @click="copyAiFeedbackToClipboard"
        />
        <BaseButton
          v-if="aiFeedbackAnswer"
          class="w-auto"
          :disabled="aiFeedbackSaving || aiFeedbackLoading"
          :label="aiFeedbackSaving ? t('In progress') : t('Save answer to my inbox')"
          icon="save"
          type="primary"
          @click="saveAiFeedbackToInbox"
        />
      </div>

      <section v-if="aiFeedbackAnswer">
        <SectionHeader
          :show-student-view-button="false"
          :title="t('Answer')"
          size="3"
        />
        <div class="whitespace-pre-wrap text-sm">
          {{ aiFeedbackAnswer }}
        </div>
      </section>

      <section v-if="aiFeedbackRecommendations.length">
        <SectionHeader
          :show-student-view-button="false"
          :title="t('Actionable recommendations')"
          size="3"
        />
        <ul class="mb-4 list-disc space-y-1 ps-5 text-sm">
          <li
            v-for="(recommendation, index) in aiFeedbackRecommendations"
            :key="index"
          >
            {{ recommendation }}
          </li>
        </ul>
        <a
          v-if="aiFeedbackRecommendationUrl"
          :href="aiFeedbackRecommendationUrl"
          class="font-semibold text-primary hover:underline"
          rel="noopener noreferrer"
          target="_blank"
        >
          {{ t("Review recommendations") }}
        </a>
      </section>
      <a
        v-if="aiFeedbackMode === 'html' && aiFeedbackHistoryUrl"
        :href="aiFeedbackHistoryUrl"
        class="inline-flex font-semibold text-primary hover:underline"
        rel="noopener noreferrer"
        target="_blank"
      >
        {{ t("AI recommendations and change history") }}
      </a>
    </div>
    <template #footer>
      <BaseButton
        :label="t('Close')"
        icon="close"
        type="tertiary-alternative"
        @click="closeAiFeedbackDialog"
      />
      <BaseButton
        :disabled="aiFeedbackSaving || aiFeedbackProviderOptions.length === 0 || !aiFeedbackPrompt.trim()"
        :is-loading="aiFeedbackLoading"
        :label="aiFeedbackLoading ? t('In progress') : t('Get AI feedback')"
        icon="confirm"
        type="secondary"
        @click="runAiFeedback"
      />
    </template>
  </BaseDialog>
  <BaseDialogConfirmCancel
    v-model:is-visible="showTemplateFormModal"
    confirm-type="success"
    :cancel-label="t('Cancel')"
    :confirm-label="t('Save')"
    :show-header-close-button="false"
    :title="t('Add as a template')"
    @confirm-clicked="submitTemplateForm"
    @cancel-clicked="closeTemplateForm"
  >
    <form
      class="flex flex-col gap-4"
      @submit.prevent="submitTemplateForm"
    >
      <BaseInputText
        id="templateTitle"
        v-model="templateFormData.title"
        :error-text="t('Title is required')"
        :form-submitted="submitted"
        :is-invalid="submitted && !templateFormData.title.trim()"
        :label="t('Name')"
        name="template_title"
        required
        show-required-marker
      />
      <BaseFileUpload
        id="template-thumbnail"
        accept=".jpg,.jpeg,.png,.gif,image/jpeg,image/png,image/gif"
        :error-text="t('Required field')"
        :field-label="t('Image')"
        :help-text="t('Only PNG, JPG or GIF images allowed')"
        :is-invalid="submitted && !selectedFile"
        :label="t('File upload')"
        name="thumbnail"
        required
        show-required-marker
        size="small"
        @file-selected="selectedFile = $event"
      />
    </form>
  </BaseDialogConfirmCancel>
  <BaseDialogConfirmCancel
    v-model:is-visible="isDeleteWarningLpDialogVisible"
    confirm-type="danger"
    :title="t('Confirm deletion')"
    @confirm-clicked="forceDeleteItem"
    @cancel-clicked="isDeleteWarningLpDialogVisible = false"
  >
    <div class="confirmation-content">
      <BaseIcon
        class="me-2"
        icon="alert"
        size="big"
      />
      <p class="mb-2">
        {{ t("The following documents are used in learning paths:") }}
      </p>
      <ul class="ps-4 mb-4">
        <li
          v-for="lp in lpListWarning"
          :key="lp.lpId + lp.documentTitle"
        >
          <b>{{ lp.documentTitle }}</b> → {{ lp.lpTitle }}
        </li>
      </ul>
      <p class="mt-4 font-semibold">
        {{ t("Do you still want to delete them?") }}
      </p>
    </div>
  </BaseDialogConfirmCancel>
</template>

<script setup>
import { RESOURCE_LINK_DRAFT, RESOURCE_LINK_PUBLISHED } from "../../constants/entity/resourcelink"
import { isEmpty } from "lodash"
import { useRoute, useRouter } from "vue-router"
import { useI18n } from "vue-i18n"
import { computed, nextTick, onMounted, ref, unref, watch } from "vue"
import { getCourseContext } from "../../utils/courseContext"
import { useDatatableList } from "../../composables/datatableList"
import { useFormatDate } from "../../composables/formatDate"
import baseService, { MAX_ITEMS_PER_PAGE } from "../../services/baseService"
import documentsService from "../../services/documents"
import aiService from "../../services/aiService"
import gradebookService from "../../services/gradebookService"
import DocumentEntry from "../../components/documents/DocumentEntry.vue"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseDialogConfirmCancel from "../../components/basecomponents/BaseDialogConfirmCancel.vue"
import BaseIcon from "../../components/basecomponents/BaseIcon.vue"
import BaseMessage from "../../components/basecomponents/BaseMessage.vue"
import BaseSelect from "../../components/basecomponents/BaseSelect.vue"
import BaseTag from "../../components/basecomponents/BaseTag.vue"
import BaseTextArea from "../../components/basecomponents/BaseTextArea.vue"
import BaseToolbar from "../../components/basecomponents/BaseToolbar.vue"
import { useFileUtils } from "../../composables/fileUtils"
import BaseChart from "../../components/basecomponents/BaseChart.vue"
import BaseDialog from "../../components/basecomponents/BaseDialog.vue"
import DocumentAudioRecorder from "../../components/documents/DocumentAudioRecorder.vue"
import { useNotification } from "../../composables/notification"
import { useConfirmation } from "../../composables/useConfirmation"
import { useSecurityStore } from "../../store/securityStore"
import prettyBytes from "pretty-bytes"
import BaseFileUpload from "../../components/basecomponents/BaseFileUpload.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import { useDocumentActionButtons } from "../../composables/document/documentActionButtons"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import { useIsAllowedToEdit } from "../../composables/userPermissions"
import { usePlatformConfig } from "../../store/platformConfig"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import { useCourseSettings } from "../../store/courseSettingStore"
import { storeToRefs } from "pinia"
import { useCidReqStore } from "../../store/cidReq"
import { useResourceNodeStore } from "../../store/resourceNodeStore"

const resourceNodeStore = useResourceNodeStore()
const { resourceNode } = storeToRefs(resourceNodeStore)
const route = useRoute()
const router = useRouter()
const securityStore = useSecurityStore()
const courseSettingsStore = useCourseSettings()
const platformConfigStore = usePlatformConfig()
const { t, locale } = useI18n()
const notification = useNotification()
const { requireConfirmation } = useConfirmation()

const isDownloadingAll = ref(false)

async function downloadAllItems() {
  isDownloadingAll.value = true

  try {
    const rootNodeId = getDocumentsRootNodeId()

    const blob = await documentsService.downloadAll(rootNodeId, { cid, sid, gid })

    const url = window.URL.createObjectURL(new Blob([blob]))
    const link = document.createElement("a")
    link.href = url
    link.setAttribute("download", "all_documents.zip")
    document.body.appendChild(link)
    link.click()
    document.body.removeChild(link)

    notification.showSuccessNotification(t("Download started"))
  } catch (error) {
    console.error("[Documents] Error downloading all documents:", error)
    notification.showErrorNotification(t("Error downloading all documents."))
  } finally {
    isDownloadingAll.value = false
  }
}

const aiHelpersEnabled = computed(() => {
  return String(platformConfigStore.getSetting("ai_helpers.enable_ai_helpers")) === "true"
})

const imageGeneratorEnabled = computed(() => {
  return String(courseSettingsStore?.getSetting?.("image_generator")) === "true"
})

const videoGeneratorEnabled = computed(() => {
  return String(courseSettingsStore?.getSetting?.("video_generator")) === "true"
})

const contentAnalyzerEnabled = computed(() => {
  const v = courseSettingsStore?.getSetting?.("content_analyzer")
  if (v === null || v === undefined || v === "") return true
  return String(v) === "true"
})

const allowAccessUrlFiles = computed(
  () => "false" !== platformConfigStore.getSetting("document.access_url_specific_files"),
)

const hideDownloadIcon = computed(() => {
  return platformConfigStore.getSetting("document.documents_hide_download_icon") === "true"
})

const {
  items: rawItems,
  totalItems,
  isLoading,
  filters,
  options,
  onUpdateOptions,
  deleteItem,
} = useDatatableList("Documents")
const { cid, sid, gid } = getCourseContext()
const { isImage, isHtml, isFile } = useFileUtils()
const { relativeDatetime } = useFormatDate()
const { isAllowedToEdit } = useIsAllowedToEdit({ tutor: true, coach: true, sessionCoach: true })
// Course tutors may edit documents, but the recycle bin belongs to teachers and coaches.
const { isAllowedToEdit: canManageRecycleBin } = useIsAllowedToEdit({ coach: true, sessionCoach: true })
const recycleBinVisible = ref(false)
const recycleBinLoading = ref(false)
const recycledDocuments = ref([])
const folders = ref([])
const selectedFolder = ref(null)
const isBulkMove = ref(false)
const isMoving = ref(false)
const isDownloading = ref(false)
const isDeleteWarningLpDialogVisible = ref(false)
const lpListWarning = ref([])

const {
  showNewDocumentButton,
  showUploadButton,
  showNewFolderButton,
  showNewDrawingButton,
  showRecordAudioButton,
  showNewCloudFileButton,
  showSlideshowButton,
  showUsageButton,
  showDownloadAllButton,
  showNewCertificateButton,
  showUploadCertificateButton,
} = useDocumentActionButtons()

const item = ref({})
const usageData = ref({})

const isNewFolderDialogVisible = ref(false)
const isDeleteItemDialogVisible = ref(false)
const isDeleteMultipleDialogVisible = ref(false)
const isFileUsageDialogVisible = ref(false)
const isRecordAudioDialogVisible = ref(false)

const submitted = ref(false)
const isMoveDialogVisible = ref(false)

filters.value.loadNode = 1

const selectedItems = ref([])

/**
 * -----------------------------------------
 * Visibility helpers (safe access)
 * -----------------------------------------
 */
function getDocumentComment(document) {
  return String(document?.comment || "").trim()
}

function getPrimaryResourceLink(doc) {
  const links = doc?.resourceLinkListFromEntity
  if (!Array.isArray(links) || links.length === 0) {
    return null
  }
  return links[0] || null
}

function getPrimaryVisibility(doc) {
  const rl = getPrimaryResourceLink(doc)
  if (!rl) return null
  const v = Number(rl.visibility)
  return Number.isFinite(v) ? v : null
}

function getVisibilityIcon(doc) {
  const v = getPrimaryVisibility(doc)
  if (v === RESOURCE_LINK_PUBLISHED) return "eye-on"
  if (v === RESOURCE_LINK_DRAFT) return "eye-off"
  return ""
}

/**
 * Student view / learner visibility filter.
 * Note: We keep all existing behaviors and only filter the UI list for learners/student-view.
 */
function isVisibleForLearner(doc) {
  const links = doc?.resourceLinkListFromEntity
  if (!Array.isArray(links) || links.length === 0) return true
  return links.some((rl) => Number(rl?.visibility) === RESOURCE_LINK_PUBLISHED)
}

const items = computed(() => {
  const list = rawItems.value

  // In student view, behave like learner even if logged as teacher.
  if (platformConfigStore.isStudentViewActive) {
    return list.filter(isVisibleForLearner)
  }

  // For real learners, also keep only published.
  if (!securityStore.isCurrentTeacher) {
    return list.filter(isVisibleForLearner)
  }

  return list
})

const tableRenderKey = computed(() => {
  const rawNode = route.params.node || route.query.node || "root"
  return `documents-table-${String(rawNode)}`
})

const hasImageInDocumentEntries = computed(() => {
  return items.value.find((i) => isImage(i)) !== undefined
})

const isCertificateMode = computed(() => {
  return route.query.filetype === "certificate"
})

const showDocumentRecycleBin = computed(
  () => canManageRecycleBin.value && !isCertificateMode.value && !platformConfigStore.isStudentViewActive,
)

const gradebookReturnRoute = computed(() => {
  const requestedRouteName = String(route.query.returnTo || "")
  const routeName = ["GradebookList", "GradebookCertificates"].includes(requestedRouteName)
    ? requestedRouteName
    : "GradebookList"
  const query = {
    cid: unref(cid),
    sid: unref(sid),
    gid: Number(route.query.returnGid ?? unref(gid) ?? 0),
  }
  const categoryId = Number(route.query.categoryId || 0)
  if (categoryId > 0) {
    query.categoryId = categoryId
  }

  return {
    name: routeName,
    params: { node: route.params.node },
    query,
  }
})

const defaultCertificateId = ref(null)
const defaultCertificateTitle = ref("")
const certificateAttachedDocumentId = ref(null)
const certificateTemplateFallback = ref(false)
const certificateCategoryId = ref(null)
const certificateCsrfToken = ref("")
const isSettingDefaultCertificate = ref(false)
const hasAttemptedDefaultCertificateCreation = ref(false)

const isCurrentTeacher = computed(() => securityStore.isCurrentTeacher && !platformConfigStore.isStudentViewActive)
const showUseSystemDefaultCertificateButton = computed(() => {
  return (
    isCertificateMode.value &&
    isCurrentTeacher.value &&
    Number(certificateAttachedDocumentId.value || 0) > 0 &&
    Boolean(certificateCategoryId.value) &&
    Boolean(certificateCsrfToken.value)
  )
})

const onlyofficePluginEnabled = computed(() => {
  return platformConfigStore.plugins?.onlyoffice?.enabled === true
})

const onlyofficeEditorPath = computed(() => {
  return String(platformConfigStore.plugins?.onlyoffice?.editorPath || "/plugin/Onlyoffice/editor.php")
})

const showOnlyofficeCreateButton = computed(() => {
  return securityStore.isAuthenticated && onlyofficePluginEnabled.value && Boolean(unref(showNewDocumentButton))
})

const onlyofficeSupportedExtensions = new Set([
  "doc",
  "docx",
  "odt",
  "rtf",
  "txt",
  "xls",
  "xlsx",
  "ods",
  "csv",
  "ppt",
  "pptx",
  "odp",
  "pdf",
])

const onlyofficeViewOnlyExtensions = new Set(["pdf"])

function getOnlyofficeFileName(doc) {
  return String(doc?.resourceNode?.firstResourceFile?.originalName || doc?.title || "").trim()
}

function getOnlyofficeExtension(doc) {
  const fileName = getOnlyofficeFileName(doc).toLowerCase()
  const parts = fileName.split(".")
  if (parts.length < 2) {
    return ""
  }

  return String(parts.pop() || "").trim()
}

function isOnlyofficeSupportedDocument(doc) {
  if (!doc) {
    return false
  }

  const filetype = String(doc?.filetype || "")
    .trim()
    .toLowerCase()

  if (!["file", "certificate"].includes(filetype)) {
    return false
  }

  const resourceFileId = doc?.resourceNode?.firstResourceFile?.id
  if (!resourceFileId) {
    return false
  }

  const ext = getOnlyofficeExtension(doc)
  if (!ext) {
    return false
  }

  return onlyofficeSupportedExtensions.has(ext)
}

function isOnlyofficeViewOnly(doc) {
  const ext = getOnlyofficeExtension(doc)
  return onlyofficeViewOnlyExtensions.has(ext)
}

function showOnlyofficeButton(doc) {
  return securityStore.isAuthenticated && onlyofficePluginEnabled.value && isOnlyofficeSupportedDocument(doc)
}

function getOnlyofficeButtonTitle() {
  return t("Open with ONLYOFFICE")
}

function buildOnlyofficeUrl(doc) {
  const sp = new URLSearchParams({
    cid: String(unref(cid) || 0),
    sid: String(unref(sid) || 0),
    docId: String(doc.iid),
    returnUrl: window.location.href,
  })

  const currentGroupId = Number(unref(gid) || 0)

  if (currentGroupId > 0) {
    sp.set("groupId", String(currentGroupId))
  }

  if (isOnlyofficeViewOnly(doc) || !canEdit(doc)) {
    sp.set("readOnly", "1")
  }

  return `${onlyofficeEditorPath.value}?${sp.toString()}`
}

function openWithOnlyoffice(doc) {
  const url = buildOnlyofficeUrl(doc)
  window.open(url, "_blank", "noopener,noreferrer")
}

function goToNewOnlyofficeDocument() {
  const sp = new URLSearchParams({
    cid: String(unref(cid) || 0),
    sid: String(unref(sid) || 0),
    gid: String(unref(gid) || 0),
    returnUrl: window.location.href,
  })

  const parentResourceNodeId = Number(route.params.node || route.query.node || 0)
  if (Number.isInteger(parentResourceNodeId) && parentResourceNodeId > 0) {
    sp.set("parentResourceNodeId", String(parentResourceNodeId))
  }

  window.location.href = `/plugin/Onlyoffice/create.php?${sp.toString()}`
}

/**
 * Local loading flag to show the table spinner immediately.
 * This prevents the "empty table" impression while the store is still preparing the request.
 */
const tableLoading = ref(true)
const hasRequestedList = ref(false)

const tableIsLoading = computed(() => {
  return tableLoading.value || isLoading.value
})

function triggerTableLoad() {
  // Make sure spinner appears immediately on any list refresh.
  hasRequestedList.value = true
  tableLoading.value = true
  onUpdateOptions(options.value)
}

/**
 * Reset pagination and selection when changing folders.
 * This prevents carrying a stale page index into a different folder.
 */
function resetTableStateForFolderChange() {
  options.value = {
    ...options.value,
    page: 1,
  }

  unselectAll()
}

// Keep local loading in sync with the loading state of the list.
watch(isLoading, (val) => {
  if (val) {
    tableLoading.value = true
    return
  }

  // If we already triggered at least one load and the list is not loading anymore, hide spinner.
  if (hasRequestedList.value) {
    tableLoading.value = false
  }
})

// If the list loading toggles late (or not at all), stop local loading when data changes.
watch([items, totalItems], () => {
  if (!hasRequestedList.value) return
  if (!isLoading.value) {
    tableLoading.value = false
  }
})

function resolveDefaultRows(total = 0) {
  const raw = platformConfigStore.getSetting("display.table_default_row", 10)
  const def = Number(raw)
  if (def === 0) return Math.min(total || MAX_ITEMS_PER_PAGE, MAX_ITEMS_PER_PAGE)
  return Number.isFinite(def) && def > 0 ? Math.min(def, MAX_ITEMS_PER_PAGE) : 10
}

const canEdit = (item) => {
  const resourceLink = getPrimaryResourceLink(item)
  if (!resourceLink) {
    return false
  }

  const isSessionDoc = resourceLink.session && resourceLink.session["@id"] === `/api/sessions/${sid}`
  const isBaseCourse = !resourceLink.session

  return (isSessionDoc && isAllowedToEdit.value) || (isBaseCourse && !sid && isCurrentTeacher.value)
}

const isSessionDocument = (item) => {
  const resourceLink = getPrimaryResourceLink(item)
  return resourceLink?.session && resourceLink.session["@id"] === `/api/sessions/${sid}`
}

const isHtmlFile = (fileData) => isHtml(fileData)

const isReplaceDialogVisible = ref(false)
const selectedReplaceFile = ref(null)
const documentToReplace = ref(null)

const hasAiImage = ref(false)
const hasAiVideo = ref(false)
const hasAiDocumentProcess = ref(false)
const hasAiTextForAnalyzer = ref(false)

const aiTextProviders = ref([])
const aiDocProcessProviders = ref([])

onMounted(async () => {
  tableLoading.value = true

  if (isCertificateMode.value) {
    // Certificate templates are intentionally stored outside the normal visible
    // Documents hierarchy. Gradebook mode must list every certificate document
    // in the current course/session context instead of only direct children.
    filters.value.loadNode = 0
    filters.value.filetype = "certificate"
    filters.value.gradebook = 1
  } else {
    filters.value.loadNode = 1
    filters.value.filetype = ["file", "folder", "video"]
  }

  let nodeId = route.params.node
  if (isEmpty(nodeId)) {
    nodeId = route.query.node
  }

  await resourceNodeStore.findResourceNode({ id: `/api/resource_nodes/${nodeId}`, cid, sid, gid })

  options.value.itemsPerPage = resolveDefaultRows(0)
  options.value.page = 1
  triggerTableLoad()

  if (isCertificateMode.value) {
    void loadCertificateManagement()
  }

  // loadAllFolders() is intentionally deferred: it recursively fetches all
  // course folders and is only needed when the move dialog is opened.
  // openMoveDialog() calls it on demand.

  void loadAiCapabilities()
  consumeAiSavedToast()
})

watch(
  () => [
    unref(cid),
    unref(sid),
    unref(gid),
    aiHelpersEnabled.value,
    imageGeneratorEnabled.value,
    videoGeneratorEnabled.value,
    contentAnalyzerEnabled.value,
  ],
  () => loadAiCapabilities(),
  { immediate: true },
)

watch(totalItems, (n) => {
  const def = Number(platformConfigStore.getSetting("display.table_default_row", 10))
  if (def === 0 && n) {
    options.value.itemsPerPage = Math.min(n, MAX_ITEMS_PER_PAGE)
    options.value.page = 1
    tableLoading.value = true
    onUpdateOptions(options.value)
  }
})

watch(
  () => [route.name, route.params.node, route.query.node, unref(cid), unref(sid), unref(gid)],
  async ([routeName]) => {
    let nodeId = route.params.node
    if (isEmpty(nodeId)) {
      nodeId = route.query.node
    }

    if (isEmpty(nodeId)) {
      return
    }

    resetTableStateForFolderChange()

    const finderParams = { id: `/api/resource_nodes/${nodeId}`, cid, sid, gid }
    await resourceNodeStore.findResourceNode(finderParams)
    if ("DocumentsList" === routeName) {
      triggerTableLoad()
    }
  },
)

const showBackButtonIfNotRootFolder = computed(() => {
  if (!resourceNode.value) {
    return false
  }

  return resourceNode.value.resourceType.title !== "courses"
})

function goToAddVariation(item) {
  const firstFile = item.resourceNode?.firstResourceFile
  if (!firstFile) {
    console.warn("[Documents] Missing firstResourceFile for document:", item?.iid)
    return
  }

  const resourceFileId = firstFile.id

  router.push({
    name: "DocumentsAddVariation",
    params: { resourceFileId, node: route.params.node },
    query: { cid, sid, gid },
  })
}

/** Saved versions of one document, or of all the documents of the course. */
function goToHistory(document = null) {
  router.push({
    name: "DocumentsHistory",
    params: { node: route.params.node },
    query: { cid, sid, gid, ...(document ? { resourceNodeId: document.resourceNode.id } : {}) },
  })
}

function back() {
  if (!resourceNode.value) {
    return
  }

  const parent = resourceNode.value.parent
  if (parent) {
    resetTableStateForFolderChange()

    const queryParams = { cid, sid, gid }
    router.push({ name: "DocumentsList", params: { node: parent.id }, query: queryParams })
  }
}

function openNew() {
  item.value = {}
  submitted.value = false
  isNewFolderDialogVisible.value = true
}

function hideNewFolderDialog() {
  isNewFolderDialogVisible.value = false
  submitted.value = false
}

function createNewFolder() {
  submitted.value = true

  if (item.value.title?.trim()) {
    if (!item.value.id) {
      item.value.filetype = "folder"
      // Course context and default visibility derived server-side from the gated session course.
      item.value.parentResourceNodeId = route.params.node

      tableLoading.value = true
      documentsService
        .createWithFormData(item.value)
        .then(() => {
          notification.showSuccessNotification(t("Saved"))
          triggerTableLoad()
        })
        .catch((error) => {
          tableLoading.value = false
          notification.showErrorNotification(error)
        })
    }

    isNewFolderDialogVisible.value = false
    item.value = {}
  }
}

function selectAll() {
  selectedItems.value = items.value
}

function showDeleteMultipleDialog() {
  isDeleteMultipleDialogVisible.value = true
}

async function toggleDocumentRecycleBin() {
  recycleBinVisible.value = !recycleBinVisible.value
  if (recycleBinVisible.value) {
    await loadDocumentRecycleBin()
  }
}

async function loadDocumentRecycleBin() {
  recycleBinLoading.value = true
  try {
    const response = await documentsService.listRecycleBin()
    recycledDocuments.value = Array.isArray(response?.items) ? response.items : []
  } catch (error) {
    console.error("[Documents] Error loading recycle bin", error)
    notification.showErrorNotification(t("Could not load recycle bin"))
  } finally {
    recycleBinLoading.value = false
  }
}

function confirmRestoreDocument(archive) {
  requireConfirmation({
    message: t("Restore this document and its contents?"),
    accept: () => restoreDocument(archive),
  })
}

function confirmPurgeDocument(archive) {
  requireConfirmation({
    message: t("Are you sure you want to delete this item?"),
    accept: () => purgeDocument(archive),
  })
}

async function restoreDocument(archive) {
  recycleBinLoading.value = true
  try {
    await documentsService.restoreRecycleBin(archive.id)
    notification.showSuccessNotification(t("Document restored"))
    await loadDocumentRecycleBin()
    triggerTableLoad()
  } catch (error) {
    console.error("[Documents] Error restoring document", error)
    notification.showErrorNotification(t("Error"))
  } finally {
    recycleBinLoading.value = false
  }
}

async function purgeDocument(archive) {
  recycleBinLoading.value = true
  try {
    await documentsService.purgeRecycleBin(archive.id)
    notification.showSuccessNotification(t("Document permanently removed"))
    await loadDocumentRecycleBin()
  } catch (error) {
    console.error("[Documents] Error purging document", error)
    notification.showErrorNotification(t("Error"))
  } finally {
    recycleBinLoading.value = false
  }
}

async function confirmDeleteItem(itemToDelete) {
  try {
    const data = await documentsService.getLpUsage(itemToDelete.iid)

    if (data.usedInLp) {
      lpListWarning.value = data.lpList.map((lp) => ({
        ...lp,
        documentTitle: itemToDelete.title,
        documentId: itemToDelete.iid,
      }))
      item.value = itemToDelete
      isDeleteWarningLpDialogVisible.value = true
    } else {
      item.value = itemToDelete
      isDeleteItemDialogVisible.value = true
    }
  } catch (error) {
    console.error("[Documents] Error checking LP usage for individual item:", error)
  }
}

async function forceDeleteItem() {
  try {
    const docIdsToDelete = [...new Set(lpListWarning.value.map((lp) => lp.documentId))]

    tableLoading.value = true
    await Promise.all(docIdsToDelete.map((iid) => documentsService.deleteDocument(iid)))

    notification.showSuccessNotification(t("Documents deleted"))
    isDeleteWarningLpDialogVisible.value = false
    item.value = {}
    unselectAll()
    triggerTableLoad()
  } catch (error) {
    console.error("[Documents] Error deleting documents forcibly:", error)
    notification.showErrorNotification(t("Error deleting document(s)"))
  }
}

function getReplaceButtonTitle(item) {
  if (item.filetype === "file") {
    return t("Replace file")
  }

  if (item.filetype === "video") {
    return t("Replace video")
  }

  return t("Replace (files or videos only)")
}

async function downloadSelectedItems() {
  if (!selectedItems.value.length) {
    notification.showErrorNotification(t("No items selected."))
    return
  }

  if (selectedItems.value.some((item) => item?.filetype === "link")) {
    notification.showErrorNotification(t("Cloud links cannot be downloaded."))

    return
  }

  isDownloading.value = true

  try {
    const blob = await documentsService.downloadSelected(selectedItems.value.map((item) => item.iid))

    const url = window.URL.createObjectURL(new Blob([blob]))
    const link = document.createElement("a")
    link.href = url
    link.setAttribute("download", "selected_documents.zip")
    document.body.appendChild(link)
    link.click()
    document.body.removeChild(link)

    notification.showSuccessNotification(t("Download started"))
  } catch (error) {
    console.error("[Documents] Error downloading selected items:", error)
    notification.showErrorNotification(t("Error downloading selected items."))
  } finally {
    isDownloading.value = false
  }
}

async function deleteMultipleItems() {
  const itemsWithoutLp = []
  const documentsWithLpMap = {}

  tableLoading.value = true
  for (const item of selectedItems.value) {
    try {
      const data = await documentsService.getLpUsage(item.iid)
      if (data.usedInLp) {
        if (!documentsWithLpMap[item.iid]) {
          documentsWithLpMap[item.iid] = {
            iid: item.iid,
            title: item.title,
            lpList: [],
          }
        }
        documentsWithLpMap[item.iid].lpList.push(...data.lpList)
      } else {
        itemsWithoutLp.push(item)
      }
    } catch (error) {
      console.error(`[Documents] Error checking LP usage for document ${item.iid}:`, error)
    }
  }

  const documentsWithLp = Object.values(documentsWithLpMap)

  let isDeleted = true

  if (itemsWithoutLp.length > 0) {
    try {
      await Promise.all(itemsWithoutLp.map((document) => documentsService.deleteDocument(document.iid)))
    } catch (e) {
      isDeleted = false
      console.error("[Documents] Error deleting documents without LP:", e)
      notification.showErrorNotification(e)
    }
  }

  if (documentsWithLp.length > 0) {
    lpListWarning.value = documentsWithLp.flatMap((doc) =>
      doc.lpList.map((lp) => ({
        ...lp,
        documentTitle: doc.title,
        documentId: doc.iid,
      })),
    )

    item.value = {}
    isDeleteWarningLpDialogVisible.value = true
  } else {
    if (isDeleted) {
      notification.showSuccessNotification(t("Documents deleted"))
    }

    unselectAll()
  }

  isDeleteMultipleDialogVisible.value = false
  triggerTableLoad()
}

function unselectAll() {
  selectedItems.value = []
}

/**
 * Deletes the document of the confirmation dialog. The list is loaded again after the deletion.
 */
async function deleteSingleItem() {
  isDeleteItemDialogVisible.value = false
  tableLoading.value = true

  try {
    await deleteItem(item)
  } catch (error) {
    tableLoading.value = false
    notification.showErrorNotification(error)
  } finally {
    item.value = {}
  }
}

function onPage(event) {
  options.value = {
    itemsPerPage: event.rows,
    page: event.page + 1,
    sortBy: event.sortField,
    sortDesc: event.sortOrder === -1,
  }

  triggerTableLoad()
}

function sortingChanged(event) {
  options.value.sortBy = event.sortField
  options.value.sortDesc = event.sortOrder === -1

  triggerTableLoad()
}

function goToNewDocument() {
  router.push({
    name: "DocumentsCreateFile",
    query: route.query,
  })
}

function goToUploadFile() {
  const query = { ...route.query }

  // In certificate-manager mode, returnTo belongs to the manager's Back button.
  // Do not pass it to the generic upload page, which would otherwise leave the
  // manager immediately after uploading and before a template can be selected.
  if (isCertificateMode.value) {
    delete query.returnTo
  }

  router.push({
    name: "DocumentsUploadFile",
    query,
  })
}

function goToNewDrawing() {
  router.push({
    name: "DocumentsSvgEditor",
    params: { node: route.params.node },
    query: route.query,
  })
}

function getDocumentExtension(doc) {
  const fileName = String(doc?.resourceNode?.firstResourceFile?.originalName || doc?.title || "")
    .trim()
    .toLowerCase()
  const parts = fileName.split(".")

  return parts.length > 1 ? String(parts.pop() || "").trim() : ""
}

function isSvgDocument(doc) {
  const mime = String(doc?.resourceNode?.firstResourceFile?.mimeType || "")
    .trim()
    .toLowerCase()

  return mime === "image/svg+xml" || getDocumentExtension(doc) === "svg"
}

function btnShowInformationOnClick(item) {
  const folderParams = route.query

  if (item) {
    folderParams.id = item["@id"]
  }

  router.push({
    name: "DocumentsShow",
    params: folderParams,
    query: folderParams,
  })
}

function btnChangeVisibilityOnClick(item) {
  const folderParams = route.query
  folderParams.id = item["@id"]

  baseService.patch(item["@id"] + `/toggle_visibility?cid=${cid}&sid=${sid}`, {}).then((data) => {
    item.resourceLinkListFromEntity = data.resourceLinkListFromEntity
  })
}

function isEditableTextDocument(item) {
  const filetype = String(item?.filetype || "")
    .trim()
    .toLowerCase()

  if (["certificate", "html"].includes(filetype)) {
    return true
  }

  if ("file" !== filetype) {
    return false
  }

  const resourceFile = item?.resourceNode?.firstResourceFile
  if (!resourceFile) {
    return false
  }

  const mime = String(resourceFile.mimeType || "")
    .split(";")[0]
    .trim()
    .toLowerCase()
  const extension = getDocumentExtension(item)
  const binaryExtensions = new Set([
    "avif",
    "bmp",
    "gif",
    "ico",
    "jpeg",
    "jpg",
    "png",
    "webp",
    "mp3",
    "ogg",
    "wav",
    "m4a",
    "mp4",
    "m4v",
    "mov",
    "webm",
    "avi",
    "pdf",
  ])

  if (
    isImage(item) ||
    resourceFile.video ||
    resourceFile.audio ||
    mime.startsWith("image/") ||
    mime.startsWith("video/") ||
    mime.startsWith("audio/") ||
    "application/pdf" === mime ||
    binaryExtensions.has(extension)
  ) {
    return false
  }

  return Boolean(resourceFile.text) || isHtml(item) || mime.startsWith("text/")
}

function btnEditOnClick(item) {
  const folderParams = {
    ...route.query,
    id: item["@id"],
  }

  if ("folder" === item.filetype || isEmpty(item.filetype)) {
    router.push({
      name: "DocumentsUpdate",
      params: { id: item["@id"] },
      query: folderParams,
    })
    return
  }

  if ("file" === item.filetype && isSvgDocument(item)) {
    router.push({
      name: "DocumentsSvgEditor",
      params: { node: route.params.node },
      query: folderParams,
    })
    return
  }

  if (isEditableTextDocument(item)) {
    router.push({
      name: "DocumentsUpdateFile",
      params: { id: item["@id"] },
      query: {
        ...folderParams,
        getFile: true,
      },
    })
    return
  }

  router.push({
    name: "DocumentsUpdate",
    params: { id: item["@id"] },
    query: folderParams,
  })
}

function showSlideShowWithFirstImage() {
  const item = items.value.find((i) => isImage(i))
  if (!item) return

  document.querySelector(`a[href='${item.contentUrl}']`)?.click()
  document.querySelector("button.fancybox-button--play")?.click()
}

async function showUsageDialog() {
  try {
    usageData.value = await documentsService.getUsage(cid, { sid, gid })
  } catch (error) {
    console.error("[Documents] Error fetching documents quota usage:", error)
    usageData.value = {
      datasets: [{ data: [100] }],
      labels: [t("Storage usage unavailable")],
    }
  }

  isFileUsageDialogVisible.value = true
}

function showRecordAudioDialog() {
  isRecordAudioDialogVisible.value = true
}

function recordedAudioSaved() {
  notification.showSuccessNotification(t("Saved"))
  isRecordAudioDialogVisible.value = false
  triggerTableLoad()
}

function recordedAudioNotSaved(error) {
  notification.showErrorNotification(t("Document not saved"))
  console.error(error)
}

/**
 * -----------------------------------------
 * MOVE: helpers + folders fetching
 * -----------------------------------------
 */
function normalizeResourceNodeId(value) {
  if (value == null) return null
  if (typeof value === "number") return value

  if (typeof value === "string") {
    const iriMatch = value.match(/\/api\/resource_nodes\/(\d+)/)
    if (iriMatch) return Number(iriMatch[1])

    if (/^\d+$/.test(value)) return Number(value)
  }

  return null
}

function getDocumentsRootNodeId() {
  let node = resourceNode.value
  const fallback = normalizeResourceNodeId(route.params.node || route.query.node)

  if (!node) {
    return fallback
  }

  if (node?.resourceType?.title === "courses") {
    return normalizeResourceNodeId(node.id) || fallback
  }

  let safety = 0
  while (node?.parent && node?.resourceType?.title !== "courses" && safety < 30) {
    node = node.parent
    safety++
  }

  return normalizeResourceNodeId(node?.id) || fallback
}

async function fetchFolders(nodeId = null) {
  const rootId = normalizeResourceNodeId(nodeId) ?? getDocumentsRootNodeId()
  const foldersList = [{ label: t("Documents"), value: rootId }]

  if (!rootId) return foldersList

  try {
    const seenNodeIds = new Set([rootId])
    const maxPages = 10
    let page = 1

    while (page <= maxPages) {
      // Query the course folder collection once per page instead of once per folder.
      const { items, nextPageParams } = await documentsService.listDocuments({
        filetype: ["folder"],
        cid: unref(cid),
        sid: unref(sid),
        gid: unref(gid),
        page,
        itemsPerPage: 200,
      })

      for (const folder of items || []) {
        if (folder.filetype !== "folder") continue

        const folderNodeId =
          normalizeResourceNodeId(folder?.resourceNode?.id) ?? normalizeResourceNodeId(folder?.resourceNodeId)
        if (!folderNodeId || seenNodeIds.has(folderNodeId)) continue

        seenNodeIds.add(folderNodeId)
        foldersList.push({
          label: String(folder.fullPath || folder.title || ""),
          value: folderNodeId,
        })
      }

      const nextPage = Number(nextPageParams?.page)
      if (!Number.isSafeInteger(nextPage) || nextPage <= page) break
      page = nextPage
    }

    return foldersList
  } catch (error) {
    console.error("[Documents] Error fetching folders:", error?.message || error)
    return foldersList
  }
}

async function loadAllFolders() {
  const rootId = getDocumentsRootNodeId()
  folders.value = await fetchFolders(rootId)
}

async function openMoveDialog(document) {
  if (isMoving.value) return
  isBulkMove.value = false
  item.value = document
  selectedFolder.value = null
  await loadAllFolders()
  isMoveDialogVisible.value = true
}

async function openMoveSelectedDialog() {
  if (isMoving.value || !selectedItems.value.length) return
  isBulkMove.value = true
  item.value = {}
  selectedFolder.value = null
  await loadAllFolders()
  isMoveDialogVisible.value = true
}

async function moveDocument() {
  try {
    const parentId = normalizeResourceNodeId(selectedFolder.value)

    if (!parentId) {
      notification.showErrorNotification(t("Select a folder"))
      return
    }

    if (isMoving.value) return
    isMoving.value = true

    const context = { cid: unref(cid), sid: unref(sid), gid: unref(gid) }

    if (isBulkMove.value) {
      const documents = selectedItems.value.filter((document) => canEdit(document))
      if (documents.length !== selectedItems.value.length) {
        notification.showErrorNotification(t("Error moving the document"))
        return
      }

      await documentsService.moveSelectedDocuments(
        documents.map((document) => document.iid),
        parentId,
        context,
      )
      unselectAll()
    } else {
      const currentParentId =
        normalizeResourceNodeId(item.value?.resourceNode?.parent?.id) ??
        normalizeResourceNodeId(item.value?.resourceNode?.parent)

      if (currentParentId && String(currentParentId) === String(parentId)) {
        notification.showErrorNotification(t("The document is already in this folder"))
        return
      }

      await documentsService.moveDocument(item.value.iid, parentId, context)
    }

    notification.showSuccessNotification(isBulkMove.value ? t("Saved") : t("Document moved successfully"))
    isMoveDialogVisible.value = false
    triggerTableLoad()
  } catch (error) {
    console.error("[Documents] Error moving document:", error.response || error)
    notification.showErrorNotification(error?.response?.data?.detail || t("Error moving the document"))
  } finally {
    isMoving.value = false
  }
}

/**
 * -----------------------------------------
 * REPLACE
 * -----------------------------------------
 */
function openReplaceDialog(document) {
  if (!canEdit(document)) {
    return
  }

  documentToReplace.value = document
  isReplaceDialogVisible.value = true
}

async function replaceDocument() {
  if (!selectedReplaceFile.value) {
    notification.showErrorNotification(t("No file selected."))
    return
  }

  if (!(documentToReplace.value.filetype === "file" || documentToReplace.value.filetype === "video")) {
    notification.showErrorNotification(t("Only files can be replaced."))
    return
  }

  const formData = new FormData()
  formData.append("file", selectedReplaceFile.value)

  try {
    await documentsService.replaceDocument(documentToReplace.value.iid, formData)

    notification.showSuccessNotification(t("File replaced"))
    isReplaceDialogVisible.value = false
    triggerTableLoad()
  } catch (error) {
    notification.showErrorNotification(t("Error replacing file."))
    console.error(error)
  }
}

/**
 * -----------------------------------------
 * CERTIFICATES
 * -----------------------------------------
 */
function getGradebookCertificateContextParams() {
  const params = {
    cid: Number(unref(cid) || 0),
    sid: Number(unref(sid) || 0),
    gid: Number(unref(gid) || 0),
    node: Number(route.params.node || route.query.node || 0),
  }
  const requestedCategoryId = Number(route.query.categoryId || 0)
  if (requestedCategoryId > 0) {
    params.categoryId = requestedCategoryId
  }

  return params
}

async function loadCertificateManagement() {
  try {
    const data = await gradebookService.getCertificates(getGradebookCertificateContextParams())
    const template = data?.category?.certificateTemplate || null

    certificateCategoryId.value = Number(data?.category?.id || 0) || null
    certificateCsrfToken.value = String(data?.csrfToken || "")
    defaultCertificateId.value = Number(template?.id || 0) || null
    defaultCertificateTitle.value = String(template?.title || "")
    certificateAttachedDocumentId.value = Number(template?.attachedDocumentId || 0) || null
    certificateTemplateFallback.value = Boolean(template?.fallback)

    // Restore the legacy first-visit behaviour (DocumentManager::generateDefaultCertificate(),
    // previously triggered as a side effect of rendering the pre-Vue gradebook table page):
    // a course/category that has never had a certificate document attached gets the
    // platform's default template duplicated into it automatically, once per page visit —
    // hasAttemptedDefaultCertificateCreation prevents retrying after a failed attempt.
    if (
      !certificateAttachedDocumentId.value &&
      certificateCategoryId.value &&
      certificateCsrfToken.value &&
      !hasAttemptedDefaultCertificateCreation.value
    ) {
      hasAttemptedDefaultCertificateCreation.value = true
      await createDefaultCertificateDocument()
    }
  } catch (error) {
    console.error("[Documents] Error loading Gradebook certificate settings:", error)
    certificateCategoryId.value = null
    certificateCsrfToken.value = ""
    defaultCertificateId.value = null
    defaultCertificateTitle.value = ""
    certificateAttachedDocumentId.value = null
    certificateTemplateFallback.value = false
  }
}

async function createDefaultCertificateDocument() {
  try {
    await gradebookService.runCertificateAction(
      {
        action: "create_default_document",
        categoryId: Number(certificateCategoryId.value),
        submittedCsrfToken: certificateCsrfToken.value,
      },
      getGradebookCertificateContextParams(),
    )
    await loadCertificateManagement()
    triggerTableLoad()
  } catch (error) {
    console.error("[Documents] Error creating the default Gradebook certificate document:", error)
  }
}

async function selectAsDefaultCertificate(certificate) {
  if (
    !isCertificateMode.value ||
    isSettingDefaultCertificate.value ||
    !certificate?.iid ||
    !certificateCategoryId.value ||
    !certificateCsrfToken.value
  ) {
    return
  }

  isSettingDefaultCertificate.value = true

  try {
    await gradebookService.runCertificateAction(
      {
        action: "set_template",
        categoryId: Number(certificateCategoryId.value),
        documentId: Number(certificate.iid),
        submittedCsrfToken: certificateCsrfToken.value,
      },
      getGradebookCertificateContextParams(),
    )
    await loadCertificateManagement()
    triggerTableLoad()
    notification.showSuccessNotification(t("Certificate set as default successfully"))
  } catch (error) {
    console.error("[Documents] Error setting Gradebook certificate template:", error)
    notification.showErrorNotification(t("Error setting certificate as default"))
  } finally {
    isSettingDefaultCertificate.value = false
  }
}

function confirmUseSystemDefaultCertificate() {
  if (!showUseSystemDefaultCertificateButton.value) {
    return
  }

  requireConfirmation({
    message: t("Use the system default certificate instead of the attached certificate?"),
    accept: useSystemDefaultCertificate,
  })
}

async function useSystemDefaultCertificate() {
  if (!showUseSystemDefaultCertificateButton.value || isSettingDefaultCertificate.value) {
    return
  }

  isSettingDefaultCertificate.value = true

  try {
    await gradebookService.runCertificateAction(
      {
        action: "use_system_template",
        categoryId: Number(certificateCategoryId.value),
        submittedCsrfToken: certificateCsrfToken.value,
      },
      getGradebookCertificateContextParams(),
    )
    await loadCertificateManagement()
    triggerTableLoad()
    notification.showSuccessNotification(t("Success"))
  } catch (error) {
    console.error("[Documents] Error restoring the system Gradebook certificate template:", error)
    notification.showErrorNotification(t("An error occurred"))
  } finally {
    isSettingDefaultCertificate.value = false
  }
}

/**
 * -----------------------------------------
 * TEMPLATE
 * -----------------------------------------
 */
const showTemplateFormModal = ref(false)
const selectedFile = ref(null)
const templateFormData = ref({
  title: "",
  thumbnail: null,
})

const currentDocumentId = ref(null)

const isDocumentTemplate = async (documentId) => {
  try {
    const data = await documentsService.isDocumentTemplate(documentId)
    return data.isTemplate
  } catch (error) {
    console.error("[Documents] Error verifying template status:", error)
    notification.showErrorNotification(t("Error submitting the form"))
    return null
  }
}

const deleteDocumentTemplate = async (documentId) => {
  try {
    await documentsService.deleteDocumentTemplate(documentId)
    triggerTableLoad()
    notification.showSuccessNotification(t("Template successfully deleted"))
  } catch (error) {
    console.error("[Documents] Error deleting template:", error)
    notification.showErrorNotification(t("Error deleting the template"))
  }
}

const getTemplateIcon = (documentId) => {
  const document = items.value.find((doc) => doc.iid === documentId)
  return document && document.template ? "template-selected" : "template-not-selected"
}

const resetTemplateForm = () => {
  submitted.value = false
  templateFormData.value.title = ""
  selectedFile.value = null
}

const closeTemplateForm = () => {
  showTemplateFormModal.value = false
  currentDocumentId.value = null
  resetTemplateForm()
}

const openTemplateForm = async (documentId) => {
  const isTemplate = await isDocumentTemplate(documentId)
  if (isTemplate === null) {
    return
  }

  if (isTemplate) {
    await deleteDocumentTemplate(documentId)
    triggerTableLoad()
  } else {
    resetTemplateForm()
    currentDocumentId.value = documentId
    showTemplateFormModal.value = true
  }
}

const submitTemplateForm = async () => {
  submitted.value = true
  templateFormData.value.title = templateFormData.value.title.trim()

  if (!templateFormData.value.title || !selectedFile.value) {
    return
  }

  try {
    const formData = new FormData()
    formData.append("title", templateFormData.value.title)
    formData.append("thumbnail", selectedFile.value)
    formData.append("refDoc", currentDocumentId.value)

    await documentsService.createDocumentTemplate(formData)

    notification.showSuccessNotification(t("Template created successfully"))
    closeTemplateForm()
    triggerTableLoad()
  } catch (error) {
    console.error("[Documents] Error submitting template form:", error)
    const data = error?.response?.data
    const detail = data?.error || data?.detail || data?.["hydra:description"]
    notification.showErrorNotification(
      [400, 409].includes(error?.response?.status) && typeof detail === "string"
        ? detail
        : t("Error submitting the form"),
    )
  }
}

/**
 * -----------------------------------------
 * AI: capabilities + provider lists (selector in modal)
 * -----------------------------------------
 */
function normalizeProviders(raw) {
  if (!raw) return []

  if (Array.isArray(raw)) {
    return raw
      .map((p) => {
        if (typeof p === "string") {
          const s = p.trim()
          return s ? { key: s, label: s } : null
        }
        if (p && typeof p === "object") {
          const key = String(p.key ?? p.name ?? "").trim()
          if (!key) return null
          const label = String(p.label ?? key).trim()
          return { key, label: label || key }
        }

        return null
      })
      .filter(Boolean)
  }

  if (raw && typeof raw === "object") {
    return Object.entries(raw)
      .map(([k, v]) => {
        const key = String(k || "").trim()
        if (!key) return null

        const label = String(v ?? key).trim()
        return { key, label: label || key }
      })
      .filter(Boolean)
  }

  return []
}

const showGenerateMediaButton = computed(() => {
  if (!isCurrentTeacher.value) return false
  if (!aiHelpersEnabled.value) return false

  const canImage = imageGeneratorEnabled.value && hasAiImage.value
  const canVideo = !isCertificateMode.value && videoGeneratorEnabled.value && hasAiVideo.value

  return canImage || canVideo
})

async function loadAiCapabilities() {
  if (!aiHelpersEnabled.value) {
    hasAiImage.value = false
    hasAiVideo.value = false
    hasAiDocumentProcess.value = false
    hasAiTextForAnalyzer.value = false
    aiTextProviders.value = []
    aiDocProcessProviders.value = []
    return
  }

  if (!imageGeneratorEnabled.value && !videoGeneratorEnabled.value && !contentAnalyzerEnabled.value) {
    hasAiImage.value = false
    hasAiVideo.value = false
    hasAiDocumentProcess.value = false
    hasAiTextForAnalyzer.value = false
    aiTextProviders.value = []
    aiDocProcessProviders.value = []
    return
  }

  try {
    const data = await aiService.getCapabilities({ cid: unref(cid), sid: unref(sid), gid: unref(gid) })

    console.warn("[AI] capabilities:", data)

    const backendHasText = !!(data?.has?.text ?? data?.text)
    const backendHasImage = !!(data?.has?.image ?? data?.image)
    const backendHasVideo = !!(data?.has?.video ?? data?.video)
    const backendHasDocProcess = !!(data?.has?.document_process ?? data?.document_process)

    hasAiImage.value = imageGeneratorEnabled.value && backendHasImage
    hasAiVideo.value = videoGeneratorEnabled.value && backendHasVideo

    aiDocProcessProviders.value = normalizeProviders(data?.types?.document_process)

    aiTextProviders.value = []
    if (isCurrentTeacher.value) {
      try {
        const res = await aiService.getTextProviders()
        aiTextProviders.value = normalizeProviders(res?.providers)
      } catch (e) {
        console.warn("[AI][Documents] Failed to load /ai/text_providers, fallback to capabilities:", e?.response || e)
        aiTextProviders.value = normalizeProviders(data?.types?.text)
      }
    }

    hasAiDocumentProcess.value =
      contentAnalyzerEnabled.value && backendHasDocProcess && aiDocProcessProviders.value.length > 0
    hasAiTextForAnalyzer.value = contentAnalyzerEnabled.value && backendHasText && aiTextProviders.value.length > 0
  } catch (e) {
    console.error("[AI] Failed to load capabilities:", e?.response || e)
    hasAiImage.value = false
    hasAiVideo.value = false
    hasAiDocumentProcess.value = false
    hasAiTextForAnalyzer.value = false
    aiTextProviders.value = []
    aiDocProcessProviders.value = []
  }
}

function goToGenerateMedia() {
  router.push({
    name: "DocumentsGenerateMedia",
    params: { node: route.params.node },
    query: { ...route.query, cid, sid, gid },
  })
}

/**
 * Detect analyzer mode from file (PDF vs TXT).
 * This must match backend logic in /ai/document_feedback.
 */
function getAnalyzerMode(doc) {
  const rf = doc?.resourceNode?.firstResourceFile
  const mime = String(rf?.mimeType || "").toLowerCase()
  const name = String(rf?.originalName || doc?.title || "").toLowerCase()

  const isHtml = mime === "text/html" || name.endsWith(".html") || name.endsWith(".htm")
  if (isHtml) return "html"

  const isPdf = mime === "application/pdf" || name.endsWith(".pdf")
  if (isPdf) return "pdf"

  const isTxt = mime.startsWith("text/plain") || name.endsWith(".txt")
  if (isTxt) return "txt"

  return ""
}

function showAiFeedbackButton(doc) {
  if (!isCurrentTeacher.value) return false
  if (!aiHelpersEnabled.value) return false
  if (!contentAnalyzerEnabled.value) return false

  const rfId = doc?.resourceNode?.firstResourceFile?.id
  if (!rfId) return false

  const ft = String(doc?.filetype || "")
  if (!["file", "video", "certificate"].includes(ft)) return false

  const mode = getAnalyzerMode(doc)
  if (!mode) return false

  if (mode === "pdf") {
    return hasAiDocumentProcess.value && aiDocProcessProviders.value.length > 0
  }

  if (mode === "html" && (ft !== "file" || Number(unref(gid) || 0) !== 0 || doc?.readonly || doc?.template))
    return false
  if (mode === "txt" || mode === "html") {
    return hasAiTextForAnalyzer.value && aiTextProviders.value.length > 0
  }

  return false
}

/**
 * -----------------------------------------
 * AI feedback modal state + provider selector
 * -----------------------------------------
 */
const isAiFeedbackDialogVisible = ref(false)
const aiFeedbackLoading = ref(false)
const aiFeedbackSaving = ref(false)
const aiFeedbackAnswer = ref("")
const aiFeedbackRecommendations = ref([])
const aiFeedbackRecommendationUrl = ref("")
const aiFeedbackHistoryUrl = computed(() => {
  const courseId = Number(unref(cid) || 0)
  const documentId = Number(aiFeedbackDoc.value?.iid || 0)
  if (!courseId || !documentId || Number(unref(gid) || 0) !== 0) return ""
  return `/ai/document-recommendations?${new URLSearchParams({ cid: courseId, sid: Number(unref(sid) || 0), gid: 0, documentId })}`
})
const aiFeedbackPrompt = ref("")
const aiFeedbackDoc = ref(null)
let aiFeedbackRequestId = 0

const aiFeedbackProvider = ref(null)

const cidReqStore = useCidReqStore()
const { course } = storeToRefs(cidReqStore)

const aiFeedbackDocTitle = computed(() => {
  return String(aiFeedbackDoc.value?.title || aiFeedbackDoc.value?.resourceNode?.title || "").trim()
})

const aiFeedbackCourseTitle = computed(() => {
  return String(course.value?.title || "").trim()
})

const aiFeedbackMode = computed(() => getAnalyzerMode(aiFeedbackDoc.value))

const aiFeedbackProviderOptions = computed(() => {
  if (aiFeedbackMode.value === "pdf") return aiDocProcessProviders.value
  if (["txt", "html"].includes(aiFeedbackMode.value)) return aiTextProviders.value
  return []
})

const aiFeedbackModeLabel = computed(() => {
  if (aiFeedbackMode.value === "pdf") return t("Mode: PDF (document processing)")
  if (aiFeedbackMode.value === "txt") return t("Mode: TXT (text processing)")
  if (aiFeedbackMode.value === "html") return t("Mode: HTML (text processing)")
  return t("Mode: unsupported")
})

function openAiFeedback(doc) {
  aiFeedbackRequestId += 1
  aiFeedbackLoading.value = false
  aiFeedbackRecommendations.value = []
  aiFeedbackRecommendationUrl.value = ""
  aiFeedbackDoc.value = doc
  aiFeedbackAnswer.value = ""

  aiFeedbackPrompt.value =
    "Please provide feedback on clarity, structure, and improvement suggestions. If needed, propose a revised version."

  aiFeedbackProvider.value = null
  isAiFeedbackDialogVisible.value = true

  void nextTick(() => {
    const opts = aiFeedbackProviderOptions.value || []
    aiFeedbackProvider.value = opts?.[0]?.key ?? null
  })
}

watch(
  () => [isAiFeedbackDialogVisible.value, aiFeedbackProviderOptions.value],
  () => {
    if (!isAiFeedbackDialogVisible.value) return

    const opts = aiFeedbackProviderOptions.value || []
    if (!opts.length) return

    const current = String(aiFeedbackProvider.value || "").trim()
    if (!current) {
      aiFeedbackProvider.value = opts[0].key
      return
    }

    const exists = opts.some((p) => p.key === current)
    if (!exists) {
      aiFeedbackProvider.value = opts[0].key
    }
  },
  { deep: true },
)

function closeAiFeedbackDialog() {
  aiFeedbackRequestId += 1
  aiFeedbackRecommendations.value = []
  aiFeedbackRecommendationUrl.value = ""
  isAiFeedbackDialogVisible.value = false
  aiFeedbackLoading.value = false
  aiFeedbackSaving.value = false
  aiFeedbackAnswer.value = ""
  aiFeedbackPrompt.value = ""
  aiFeedbackProvider.value = null
  aiFeedbackDoc.value = null
}

async function runAiFeedback() {
  if (aiFeedbackLoading.value) return

  if (!aiFeedbackDoc.value) {
    notification.showErrorNotification(t("An error occurred"))
    return
  }

  const mode = getAnalyzerMode(aiFeedbackDoc.value)
  if (!mode) {
    notification.showWarningNotification(t("Unsupported file type. Only PDF, TXT and HTML are supported."))
    return
  }

  if (!aiFeedbackPrompt.value.trim()) {
    notification.showWarningNotification(t("Please complete all fields."))
    return
  }

  const resourceFileId = aiFeedbackDoc.value?.resourceNode?.firstResourceFile?.id
  if (!resourceFileId) {
    notification.showErrorNotification(t("An error occurred"))
    return
  }

  const opts = aiFeedbackProviderOptions.value || []
  if (opts.length > 0) {
    const selected = String(aiFeedbackProvider.value || "").trim()
    if (!selected) {
      notification.showWarningNotification(t("Please complete all fields."))
      return
    }

    const exists = opts.some((p) => p.key === selected)
    if (!exists) {
      notification.showWarningNotification(t("No compatible AI providers available for this file type."))
      return
    }
  }

  aiFeedbackLoading.value = true
  aiFeedbackAnswer.value = ""
  aiFeedbackRecommendations.value = []
  aiFeedbackRecommendationUrl.value = ""
  const requestId = ++aiFeedbackRequestId

  try {
    const payload = {
      cid: unref(cid),
      sid: unref(sid),
      gid: unref(gid),
      document_iid: aiFeedbackDoc.value?.iid,
      resource_file_id: resourceFileId,
      document_title: aiFeedbackDocTitle.value,
      prompt: aiFeedbackPrompt.value,
      language: String(locale?.value || "en"),
      ai_provider: aiFeedbackProvider.value,
    }

    const data = await aiService.getDocumentFeedback(payload)
    if (requestId !== aiFeedbackRequestId) return

    if (!data?.success) {
      notification.showErrorNotification(String(data?.text || t("Generation failed.")))
      return
    }

    aiFeedbackAnswer.value = String(data?.text || "").trim()
    aiFeedbackRecommendations.value = Array.isArray(data?.recommendations)
      ? data.recommendations.filter((item) => typeof item === "string")
      : []
    const reviewUrl = String(data?.recommendation_url || "")
    if (/^\/ai\/document-recommendations\/[1-9]\d*\?/.test(reviewUrl)) {
      aiFeedbackRecommendationUrl.value = reviewUrl
    }
  } catch (e) {
    if (requestId === aiFeedbackRequestId) {
      console.error("[AI] document_feedback failed:", e?.response || e)
      notification.showErrorNotification(t("Generation failed."))
    }
  } finally {
    if (requestId === aiFeedbackRequestId) aiFeedbackLoading.value = false
  }
}

async function copyAiFeedbackToClipboard() {
  try {
    await navigator.clipboard.writeText(String(aiFeedbackAnswer.value || ""))
    notification.showSuccessNotification(t("Copied"))
  } catch (e) {
    console.error("[AI] Failed to copy to clipboard:", e)
    notification.showErrorNotification(t("Error"))
  }
}

async function saveAiFeedbackToInbox() {
  if (!aiFeedbackDoc.value || !aiFeedbackAnswer.value) {
    notification.showWarningNotification(t("Nothing to save yet."))
    return
  }

  aiFeedbackSaving.value = true
  try {
    const payload = {
      cid: unref(cid),
      sid: unref(sid),
      gid: unref(gid),
      document_iid: aiFeedbackDoc.value?.iid,
      document_title: aiFeedbackDocTitle.value,
      answer: aiFeedbackAnswer.value,
    }

    const data = await aiService.saveDocumentFeedbackToInbox(payload)

    if (!data?.success) {
      notification.showErrorNotification(String(data?.text || t("Saving failed.")))
      return
    }

    notification.showSuccessNotification(t("Saved"))
  } catch (e) {
    console.error("[AI] save_to_inbox failed:", e?.response || e)
    notification.showErrorNotification(t("Saving failed."))
  } finally {
    aiFeedbackSaving.value = false
  }
}

const usageQuotaSummary = computed(() => {
  const q = usageData.value?.quota
  if (!q) return null

  function formatQuotaMb(value) {
    const n = Number(value)

    if (!Number.isFinite(n) || n <= 0) {
      return t("Unlimited")
    }

    return `${Math.round(n)} MB`
  }

  function formatBytesAsMb(value) {
    if (value === null || value === undefined) {
      return t("Unlimited")
    }

    const n = Number(value)

    if (!Number.isFinite(n)) {
      return t("Unlimited")
    }

    const mb = Math.max(n, 0) / 1048576
    const rounded = Math.round(mb * 100) / 100

    if (Number.isInteger(rounded)) {
      return `${rounded} MB`
    }

    return `${String(rounded)
      .replace(/\.0+$/, "")
      .replace(/(\.\d*?)0+$/, "$1")} MB`
  }

  function formatPercent(value) {
    const n = Number(value)

    if (!Number.isFinite(n)) {
      return "0%"
    }

    const rounded = Math.round(n * 100) / 100

    if (Number.isInteger(rounded)) {
      return `${rounded}%`
    }

    return `${String(rounded)
      .replace(/\.0+$/, "")
      .replace(/(\.\d*?)0+$/, "$1")}%`
  }

  const usedBytes = Number(q.usedBytes ?? 0)
  const availableBytes = q.availableBytes

  return {
    limitLabel: formatQuotaMb(q.quotaMb),
    usedLabel: formatBytesAsMb(usedBytes),
    availableLabel: formatBytesAsMb(availableBytes),
    availablePercentLabel: formatPercent(q.availablePercent),
    showUpgradeCta: Boolean(q.showUpgradeCta),
  }
})

function consumeAiSavedToast() {
  if (String(route.query.ai_saved || "") !== "1") {
    return
  }

  const path = String(route.query.ai_saved_path || "").trim()
  if (path) {
    notification.showSuccessNotification(`${t("Saved")}: ${path}`)
  } else {
    notification.showSuccessNotification(t("Saved"))
  }

  const newQuery = { ...route.query }
  delete newQuery.ai_saved
  delete newQuery.ai_saved_path
  delete newQuery.ai_saved_iri

  router.replace({
    name: route.name,
    params: route.params,
    query: newQuery,
  })
}

async function copyToMyFiles(item) {
  const documentId = item?.iid

  if (!documentId) {
    notification.showErrorNotification(t("Could not copy the file to My Files"))
    return
  }

  try {
    await baseService.post(`/api/documents/${documentId}/personal_files?cid=${cid}&sid=${sid}&gid=${gid}`)

    notification.showSuccessNotification(t("File copied to My Files"))
  } catch (error) {
    console.error("[Documents] Error copying file to My Files:", error)
    notification.showErrorNotification(t("Could not copy the file to My Files"))
  }
}

const canCopyToMyFiles = computed(() => {
  const allowMyFiles = platformConfigStore.getSetting("platform.allow_my_files")
  const usersCopyFiles = platformConfigStore.getSetting("document.users_copy_files")

  console.log("[Documents] copy-to-my-files config", {
    isAuthenticated: securityStore.isAuthenticated,
    allowMyFiles,
    usersCopyFiles,
  })

  return securityStore.isAuthenticated && "true" === String(allowMyFiles) && "true" === String(usersCopyFiles)
})

function canShowCopyToMyFiles(item) {
  console.log("[Documents] copy-to-my-files row", {
    iid: item?.iid,
    title: item?.title,
    filetype: item?.filetype,
  })

  return canCopyToMyFiles.value && "file" === item?.filetype
}
</script>
