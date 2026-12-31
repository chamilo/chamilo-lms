<template>
  <section class="space-y-6">
    <SectionHeader
      :show-student-view-button="false"
      :title="t('Certificate')"
    >
      <BaseButton
        :label="t('Back')"
        :route="gradebookRoute"
        icon="back"
        only-icon
        size="normal"
        type="tertiary-alternative-text"
      />
      <BaseButton
        v-if="certificates?.canManage && certificates?.settings?.customCertificateFallback"
        :label="t('Attach certificate')"
        :to-url="certificates.customCertificateTemplateUrl"
        icon="gradebook"
        only-icon
        size="normal"
        type="secondary-text"
      />
      <BaseButton
        v-else-if="certificates?.canManage"
        :label="t('Attach certificate')"
        :route="certificateTemplatesRoute"
        icon="gradebook"
        only-icon
        size="normal"
        type="secondary-text"
      />
      <BaseButton
        v-if="
          certificates?.canManage &&
          hasAttachedCertificateTemplate &&
          !certificates?.settings?.customCertificateFallback
        "
        :disabled="isRunningAction"
        :is-loading="isRunningAction && currentAction === 'use_system_template'"
        :label="t('Use system default certificate')"
        icon="restore"
        only-icon
        size="normal"
        type="secondary-text"
        @click="confirmUseSystemDefaultCertificate"
      />
      <BaseButton
        v-if="certificates?.canManage && certificates?.settings?.customCertificateFallback"
        :label="t('Generate certificates')"
        :to-url="certificates.customCertificateFallbackUrl"
        icon="gradebook"
        only-icon
        size="normal"
        type="success"
      />
      <BaseButton
        v-else-if="certificates?.canManage"
        :disabled="isRunningAction"
        :is-loading="isRunningAction && currentAction === 'generate_all'"
        :label="t('Generate certificates')"
        icon="gradebook"
        only-icon
        size="normal"
        type="success"
        @click="generateAll"
      />
      <BaseButton
        v-if="certificates?.canManage"
        :disabled="isRunningAction"
        :label="t('Delete all certificates')"
        icon="delete"
        only-icon
        size="normal"
        type="danger-text"
        @click="confirmDeleteAll"
      />
      <BaseButton
        v-if="certificates?.canManage && hasGeneratedCertificates"
        :disabled="isRunningAction"
        :label="t('Send certificate notification to all users')"
        icon="send"
        only-icon
        size="normal"
        type="primary-text"
        @click="openNotificationDialog"
      />
      <BaseButton
        v-if="
          certificates?.canManage &&
          hasGeneratedCertificates &&
          !certificates?.settings?.hideExport &&
          !certificates?.settings?.customCertificateFallback
        "
        :label="t('Export all certificates to PDF')"
        :to-url="gradebookService.buildCertificateExportUrl(exportContextParams)"
        icon="file-pdf"
        only-icon
        size="normal"
        type="primary-text"
      />
      <BaseButton
        v-if="certificates?.canManage && hasGeneratedCertificates && !certificates?.settings?.hideExport"
        :label="t('Certificates report')"
        :to-url="gradebookService.buildCertificateExportUrl(exportContextParams, 'report.csv')"
        icon="file-delimited-outline"
        only-icon
        size="normal"
        type="primary-text"
      />
      <BaseButton
        v-if="certificates?.canManage"
        :label="t('Expiring certificates')"
        :route="expirationsRoute"
        icon="calendar-clock"
        only-icon
        size="normal"
        type="secondary-text"
      />
    </SectionHeader>

    <div>
      <div class="flex flex-col gap-4 md:flex-row md:items-end md:justify-between">
        <div>
          <p
            v-if="categorySubtitle"
            class="mt-1 text-sm text-gray-90"
          >
            {{ categorySubtitle }}
          </p>
          <p
            v-if="certificates?.canManage && !certificates?.settings?.customCertificateFallback"
            class="mt-1 text-sm text-gray-90"
          >
            <span class="font-semibold">{{ t("Default certificate") }}:</span>
            {{ certificates?.category?.certificateTemplate?.title || t("No data available") }}
          </p>
          <BaseMessage
            v-if="certificates?.canManage && certificates?.category?.certificateTemplate?.fallback"
            class="mt-2"
            role="status"
            type="warning"
          >
            <span class="font-semibold">{{ t("Warning") }}:</span>
            {{ t("The attached certificate is unavailable. The system default certificate will be used.") }}
          </BaseMessage>
        </div>

        <div
          v-if="certificates?.canManage && certificates?.settings?.filterByOfficialCode"
          class="w-full md:w-72"
        >
          <BaseSelect
            id="gradebook-certificate-official-code"
            v-model="officialCode"
            :label="t('Code')"
            name="gradebook_certificate_official_code"
            :options="officialCodeOptions"
            option-label="label"
            option-value="value"
          />
        </div>
      </div>
    </div>

    <BaseMessage
      v-if="certificates?.canManage && certificates?.category?.weightWarning"
      role="alert"
      type="warning"
    >
      <span class="font-semibold">{{ t("Warning") }}:</span>
      {{
        t(
          "The sum of all activity weights must be equal to the total weight indicated in your assessment settings, otherwise the learners will not be able to reach the sufficient score to achieve their certification.",
        )
      }}
      {{ t("Weight") }}: {{ formatNumber(certificates.category.resourceWeight) }} /
      {{ formatNumber(certificates.category.weight) }}
    </BaseMessage>

    <div
      v-if="isLoading"
      class="rounded-xl border border-gray-20 bg-white p-6 text-center text-sm text-gray-90 shadow-sm"
      role="status"
    >
      {{ t("Loading...") }}
    </div>

    <BaseTable
      v-else
      :is-loading="isLoading"
      :text-for-empty="t('No results found')"
      :total-items="learners.length"
      :values="learners"
      data-key="id"
    >
      <Column :header="t('Learner')">
        <template #body="{ data }">
          <div class="font-semibold text-gray-90">
            {{ data.user?.fullName || "-" }}
          </div>
          <div class="text-xs text-gray-90">
            {{ data.user?.username || "-" }}
          </div>
        </template>
      </Column>

      <Column :header="t('Score')">
        <template #body="{ data }">
          <span>{{ formatNumber(data.score) }}%</span>
        </template>
      </Column>

      <Column :header="t('Date')">
        <template #body="{ data }">
          {{ formatDate(data.certificate?.issuedAt) }}
        </template>
      </Column>

      <Column :header="t('Expiry date')">
        <template #body="{ data }">
          <div class="flex items-center gap-1">
            <span>{{
              data.certificate?.expiryDate ? formatDateOnly(data.certificate.expiryDate) : t("Never expires")
            }}</span>
            <BaseButton
              v-if="certificates?.canManage && data.certificate && !data.certificate.expiryLocked"
              :label="t('Edit expiry date')"
              icon="pencil"
              only-icon
              size="small"
              type="secondary-text"
              @click="openExpiryDialog(data)"
            />
          </div>
        </template>
      </Column>

      <Column
        v-if="showCredentialStatusColumn"
        :header="t('Signed credential')"
      >
        <template #body="{ data }">
          <BaseTag
            v-if="data.certificate"
            :label="credentialStatus(data.certificate).label"
            :type="credentialStatus(data.certificate).type"
          />
          <span
            v-else
            class="text-gray-90"
            >—</span
          >
        </template>
      </Column>

      <Column :header="t('Actions')">
        <template #body="{ data }">
          <div class="flex flex-wrap items-center gap-2">
            <!-- Certificate actions: original file, not the signed credential. -->
            <div
              class="flex items-center gap-1"
              role="group"
              :aria-label="t('Certificate')"
            >
              <BaseButton
                v-if="data.certificate?.viewUrl"
                :label="t('View certificate')"
                icon="preview"
                only-icon
                size="small"
                type="primary-text"
                @click="openCertificatePreview(data)"
              />
              <BaseButton
                v-if="data.certificate?.downloadUrl"
                :label="t('Download certificate')"
                :to-url="data.certificate.downloadUrl"
                icon="download"
                only-icon
                size="small"
                type="primary-text"
              />
            </div>

            <!-- Digital credential actions: these never delete the original certificate. -->
            <div
              v-if="certificates?.settings?.credentialActionsEnabled || data.certificate?.credentialUrl"
              class="flex flex-wrap items-center gap-1 border-s border-gray-20 ps-2"
              role="group"
              :aria-label="t('Signed credential')"
            >
              <BaseButton
                v-if="
                  certificates?.settings?.credentialActionsEnabled &&
                  data.certificate?.consentForCredential &&
                  (!data.certificate.credentialUrl || data.certificate.credentialRevoked)
                "
                :label="t('Issue signed credential')"
                icon="shield-star"
                only-icon
                size="small"
                type="secondary-text"
                :disabled="isRunningAction"
                @click="confirmCredentialAction(data, 'issue')"
              />
              <BaseButton
                v-if="data.certificate?.credentialUrl"
                :label="t('Verify credential')"
                icon="shield-check"
                only-icon
                size="small"
                type="primary-text"
                :to-url="data.certificate.credentialUrl"
              />
              <BaseButton
                v-if="
                  certificates?.settings?.credentialActionsEnabled &&
                  data.certificate?.consentForCredential &&
                  data.certificate?.credentialUrl &&
                  !data.certificate.credentialRevoked &&
                  !data.certificate.credentialTxHash
                "
                :label="t('Anchor on Sepolia testnet')"
                icon="link-add"
                only-icon
                size="small"
                type="secondary-text"
                :disabled="isRunningAction"
                @click="confirmCredentialAction(data, 'anchor')"
              />
              <BaseButton
                v-if="
                  certificates?.settings?.credentialActionsEnabled &&
                  data.certificate?.consentForCredential &&
                  data.certificate?.credentialUrl &&
                  !data.certificate.credentialRevoked &&
                  !data.certificate.credentialTxHash
                "
                :label="t('Confirm existing Sepolia transaction')"
                icon="check"
                only-icon
                size="small"
                type="secondary-text"
                :disabled="isRunningAction"
                @click="openAnchorRetry(data)"
              />
              <BaseButton
                v-if="
                  certificates?.settings?.credentialActionsEnabled &&
                  data.certificate?.credentialUrl &&
                  !data.certificate.credentialRevoked
                "
                :label="t('Revoke signed credential')"
                icon="xmark"
                only-icon
                size="small"
                type="danger-text"
                :disabled="isRunningAction"
                @click="confirmCredentialAction(data, 'revoke')"
              />
            </div>

            <div
              v-if="certificates?.canManage && data.certificate"
              class="border-s border-gray-20 ps-2"
              role="group"
              :aria-label="t('Delete certificate')"
            >
              <BaseButton
                :disabled="isRunningAction"
                :label="t('Delete certificate')"
                icon="delete"
                only-icon
                size="small"
                type="danger-text"
                @click="confirmDeleteOne(data)"
              />
            </div>
          </div>
        </template>
      </Column>
    </BaseTable>

    <BaseDialog
      v-model:is-visible="isPreviewDialogVisible"
      :title="previewDialogTitle"
      header-icon="preview"
    >
      <div class="overflow-hidden rounded-lg border border-gray-20 bg-white">
        <iframe
          v-if="previewFrameUrl"
          :src="previewFrameUrl"
          :title="previewDialogTitle"
          class="h-[75vh] w-[80vw] max-w-[1200px]"
          referrerpolicy="same-origin"
          sandbox="allow-same-origin"
        />
      </div>
    </BaseDialog>

    <BaseDialog
      v-model:is-visible="isAnchorRetryVisible"
      :title="t('Confirm an existing Sepolia transaction')"
      header-icon="check"
    >
      <BaseInputText
        v-model="retryAnchorHash"
        name="certificate_sepolia_transaction_hash"
        :label="t('Sepolia transaction hash')"
      />
      <template #footer>
        <BaseButton
          :label="t('Verify transaction')"
          icon="check"
          type="primary"
          :disabled="isRunningAction || !/^0x[0-9a-fA-F]{64}$/.test(retryAnchorHash)"
          @click="retryAnchorConfirmation"
        />
      </template>
    </BaseDialog>

    <BaseDialog
      v-model:is-visible="isNotificationDialogVisible"
      :title="t('Certificate notification')"
      header-icon="send"
    >
      <div class="flex flex-col gap-4">
        <BaseTinyEditor
          v-model="notificationMessage"
          :full-page="false"
          :title="t('Message')"
          compact-toolbar
          editor-id="gradebook-certificate-notification-message"
        />
        <div class="rounded-lg bg-gray-10 p-3 text-xs text-gray-90">
          <div class="mb-1 font-semibold">{{ t("Tags") }}</div>
          <div class="flex flex-wrap gap-x-3 gap-y-1">
            <code
              v-for="tag in notificationTags"
              :key="tag"
              >{{ tag }}</code
            >
          </div>
        </div>
      </div>
      <template #footer>
        <BaseButton
          :disabled="isRunningAction || !hasNotificationText"
          :is-loading="isRunningAction && currentAction === 'notify_all'"
          :label="t('Send message')"
          icon="send"
          type="success"
          @click="sendNotifications"
        />
      </template>
    </BaseDialog>

    <BaseDialog
      v-model:is-visible="isExpiryDialogVisible"
      :title="t('Edit expiry date')"
      header-icon="pencil"
    >
      <BaseCalendar
        id="gradebook-certificate-expiry-date"
        v-model="expiryDateForm"
        :label="t('Expiry date')"
        name="gradebook_certificate_expiry_date"
      />
      <template #footer>
        <BaseButton
          :disabled="isRunningAction"
          :is-loading="isRunningAction && currentAction === 'set_expiry_date'"
          :label="t('Save')"
          type="success"
          @click="saveExpiryDate"
        />
      </template>
    </BaseDialog>
  </section>
</template>

<script setup>
import { computed, onMounted, ref, watch } from "vue"
import { useI18n } from "vue-i18n"
import { useNotification } from "../../composables/notification"
import { useRoute } from "vue-router"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseCalendar from "../../components/basecomponents/BaseCalendar.vue"
import BaseDialog from "../../components/basecomponents/BaseDialog.vue"
import BaseMessage from "../../components/basecomponents/BaseMessage.vue"
import BaseSelect from "../../components/basecomponents/BaseSelect.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import BaseTag from "../../components/basecomponents/BaseTag.vue"
import BaseTinyEditor from "../../components/basecomponents/BaseTinyEditor.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import { useConfirmation } from "../../composables/useConfirmation"
import gradebookService from "../../services/gradebookService"

const { t } = useI18n()
const { showErrorNotification, showSuccessNotification } = useNotification()
const route = useRoute()
const { requireConfirmation } = useConfirmation()

// A fixed, non-internal recipient lets MetaMask attach certificate fingerprint data.
// No ether is transferred. Keep in sync with GradebookCertificateSepoliaVerifier.
const SEPOLIA_ANCHOR_RECEIVER = "0x000000000000000000000000000000000000dEaD"

const certificates = ref(null)
const officialCode = ref("")
const isLoading = ref(false)
const isRunningAction = ref(false)
const currentAction = ref("")
const isNotificationDialogVisible = ref(false)
const isPreviewDialogVisible = ref(false)
const isExpiryDialogVisible = ref(false)
const isAnchorRetryVisible = ref(false)
const retryAnchorRow = ref(null)
const retryAnchorHash = ref("")
const expiryDateForm = ref(null)
const expiryDialogRow = ref(null)
const previewUrl = ref("")
const previewLearnerName = ref("")
const previewCacheKey = ref(0)
const notificationMessage = ref("((user_first_name)),")
const notificationTags = [
  "((course_title))",
  "((user_first_name))",
  "((user_last_name))",
  "((author_first_name))",
  "((author_last_name))",
  "((score))",
  "((portal_name))",
  "((certificate_link))",
]

const learners = computed(() =>
  (certificates.value?.learners || []).map((row) => ({
    ...row,
    id: Number(row.user?.id || 0),
  })),
)
const hasNotificationText = computed(
  () =>
    /<img/i.test(notificationMessage.value) ||
    "" !==
      notificationMessage.value
        .replace(/<[^>]*>/g, "")
        .replace(/&nbsp;/g, " ")
        .trim(),
)
const hasGeneratedCertificates = computed(() => learners.value.some((row) => Boolean(row.certificate)))
const hasAttachedCertificateTemplate = computed(
  () => Number(certificates.value?.category?.certificateTemplate?.attachedDocumentId || 0) > 0,
)
const previewDialogTitle = computed(() => {
  const learnerName = previewLearnerName.value.trim()

  return learnerName ? `${t("Certificate")} - ${learnerName}` : t("Certificate")
})
const previewFrameUrl = computed(() => {
  if (!previewUrl.value) {
    return ""
  }

  return `${previewUrl.value}?preview=${previewCacheKey.value}`
})
const categorySubtitle = computed(() => {
  const categoryId = Number(getQueryValue(route.query.categoryId) || 0)
  if (categoryId <= 0) {
    return ""
  }

  return String(certificates.value?.category?.title || "").trim()
})
// Display a meaningful, non-interactive status so users do not need to guess from icons.
// The API deliberately omits credential details for non-admin users; do not infer
// a credential's state from a missing property in that context.
const showCredentialStatusColumn = computed(
  () =>
    Boolean(certificates.value?.settings?.credentialActionsEnabled) ||
    (certificates.value?.learners || []).some((row) => Boolean(row?.certificate?.credentialUrl)),
)

function credentialStatus(certificate) {
  if (certificate?.credentialUrl) {
    if (certificate.credentialRevoked) {
      return { label: t("Revoked"), type: "danger" }
    }
    if (certificate.credentialTxHash) {
      return { label: t("Anchored"), type: "success" }
    }
    return { label: t("Issued"), type: "info" }
  }
  if (certificate?.consentForCredential) {
    return { label: t("Not issued"), type: "neutral" }
  }
  return { label: t("Consent required"), type: "neutral" }
}

const officialCodeOptions = computed(() => [
  { label: t("All"), value: "" },
  ...(certificates.value?.officialCodeOptions || []),
])

const gradebookRoute = computed(() => ({
  name: "GradebookList",
  params: { node: route.params.node },
  query: cleanQuery(route.query),
}))

const certificateTemplatesRoute = computed(() => {
  const query = {
    ...cleanQuery(route.query),
    returnGid: Number(getQueryValue(route.query.gid) || 0),
    gid: 0,
    filetype: "certificate",
    gradebook: 1,
    returnTo: "GradebookCertificates",
  }
  const categoryId = Number(certificates.value?.category?.id || getQueryValue(route.query.categoryId) || 0)
  if (categoryId > 0) {
    query.categoryId = categoryId
  }

  return {
    name: "DocumentsList",
    params: { node: route.params.node },
    query,
  }
})

const expirationsRoute = computed(() => {
  const query = { ...cleanQuery(route.query) }
  const categoryId = Number(certificates.value?.category?.id || getQueryValue(route.query.categoryId) || 0)
  if (categoryId > 0) {
    query.categoryId = categoryId
  }

  return {
    name: "GradebookCertificateExpirations",
    params: { node: route.params.node },
    query,
  }
})

const exportContextParams = computed(() => getContextParams())

function getQueryValue(value) {
  return Array.isArray(value) ? value[0] : value
}

function cleanQuery(query) {
  const output = { ...query }
  delete output.officialCode

  return output
}

function getContextParams() {
  const params = {
    cid: getQueryValue(route.query.cid),
    sid: getQueryValue(route.query.sid),
    gid: getQueryValue(route.query.gid),
    node: route.params.node,
  }
  const categoryId = Number(getQueryValue(route.query.categoryId) || 0)
  if (categoryId > 0) {
    params.categoryId = categoryId
  }
  if (officialCode.value) {
    params.officialCode = officialCode.value
  }

  return params
}

async function loadCertificates() {
  isLoading.value = true

  try {
    certificates.value = await gradebookService.getCertificates(getContextParams())
  } catch (error) {
    showErrorNotification(getErrorMessage(error))
  } finally {
    isLoading.value = false
  }
}

async function runAction(action, userId = null, extra = {}) {
  if (!certificates.value?.csrfToken) {
    return
  }

  isRunningAction.value = true
  currentAction.value = action

  try {
    const result = await gradebookService.runCertificateAction(
      {
        action,
        categoryId: Number(certificates.value?.category?.id || 0),
        userId: userId ? Number(userId) : null,
        officialCode: officialCode.value || "",
        notificationMessage: action === "notify_all" ? notificationMessage.value : "",
        submittedCsrfToken: certificates.value.csrfToken,
        ...extra,
      },
      getContextParams(),
    )
    showSuccessNotification(
      action === "generate_all" ? t("Certificates generated: {0}", [result.affected]) : t("Success"),
    )
    await loadCertificates()

    return true
  } catch (error) {
    showErrorNotification(getErrorMessage(error))

    return false
  } finally {
    isRunningAction.value = false
    currentAction.value = ""
  }
}

function openAnchorRetry(row) {
  retryAnchorRow.value = row
  retryAnchorHash.value = ""
  isAnchorRetryVisible.value = true
}

async function retryAnchorConfirmation() {
  const id = Number(retryAnchorRow.value?.certificate?.id || 0)
  if (!id || !/^0x[0-9a-fA-F]{64}$/.test(retryAnchorHash.value)) return
  isAnchorRetryVisible.value = false
  isRunningAction.value = true
  try {
    await gradebookService.runCertificateCredentialAction({
      certificateId: id,
      action: "confirm_anchor",
      txHash: retryAnchorHash.value,
    })
    showSuccessNotification(t("Sepolia transaction confirmed and verified"))
    await loadCertificates()
  } catch (error) {
    showErrorNotification(getErrorMessage(error))
  } finally {
    isRunningAction.value = false
  }
}

function confirmCredentialAction(row, action) {
  const certificateId = Number(row?.certificate?.id || 0)
  if (certificateId <= 0 || isRunningAction.value) return
  requireConfirmation({
    message:
      action === "anchor"
        ? t(
            "The Sepolia testnet wallet will ask you to sign a transaction. Only the certificate fingerprint will be anchored. Proceed?",
          )
        : action === "revoke"
          ? t(
              "Revoke this signed credential? Any blockchain transaction remains permanent, but the verification page will report revocation.",
            )
          : t(
              "Issue a signed certificate credential for this learner? This makes the approved personal details verifiable with a private link.",
            ),
    accept: () => runCredentialAction(certificateId, action, row.certificate),
  })
}

async function runCredentialAction(certificateId, action, certificate) {
  let submittedTxHash = null
  isRunningAction.value = true
  currentAction.value = `credential_${action}`
  try {
    if (action === "anchor") {
      if (!window.ethereum?.request) {
        throw new Error(t("An EVM-compatible browser wallet is required for Sepolia."))
      }
      const chainId = String(await window.ethereum.request({ method: "eth_chainId" })).toLowerCase()
      if (chainId !== "0xaa36a7") {
        throw new Error(t("Select Sepolia testnet (chain ID 11155111) in your wallet."))
      }
      const accounts = await window.ethereum.request({ method: "eth_requestAccounts" })
      const sender = accounts?.[0]
      const data = String(certificate?.credentialAnchorData || "")
      if (!/^0x[0-9a-fA-F]+$/.test(data) || !/^0x[0-9a-fA-F]{40}$/.test(sender || "")) {
        throw new Error(t("Invalid wallet address or certificate fingerprint."))
      }
      submittedTxHash = await window.ethereum.request({
        method: "eth_sendTransaction",
        params: [{ from: sender, to: SEPOLIA_ANCHOR_RECEIVER, value: "0x0", data }],
      })
      const txHash = submittedTxHash
      // A wallet returns before the transaction is mined. Wait for a receipt.
      let receipt = null
      for (let attempt = 0; attempt < 15; attempt++) {
        receipt = await window.ethereum.request({
          method: "eth_getTransactionReceipt",
          params: [txHash],
        })
        if (receipt?.blockNumber) break
        await new Promise((resolve) => setTimeout(resolve, 4000))
      }
      if (!receipt?.blockNumber) {
        throw new Error(
          `${t("Transaction pending")}: ${txHash}. ${t("Use Confirm existing Sepolia transaction later.")}`,
        )
      }
      await gradebookService.runCertificateCredentialAction({ certificateId, action: "confirm_anchor", txHash })
      showSuccessNotification(t("Sepolia transaction confirmed and verified"))
    } else {
      await gradebookService.runCertificateCredentialAction({ certificateId, action })
      showSuccessNotification(action === "issue" ? t("Signed credential issued") : t("Credential revoked"))
    }
    await loadCertificates()
  } catch (error) {
    let message = getErrorMessage(error)
    if (action === "anchor" && submittedTxHash) {
      message += ` ${t("Transaction hash")}: ${submittedTxHash}. ${t("Use Confirm existing Sepolia transaction later.")}`
    }
    showErrorNotification(message)
  } finally {
    isRunningAction.value = false
    currentAction.value = ""
  }
}

function isSafeCertificatePreviewUrl(value) {
  return /^\/certificates\/[A-Za-z0-9_-]+\.html$/.test(value)
}

function openCertificatePreview(row) {
  const url = String(row?.certificate?.viewUrl || "").trim()

  if (!isSafeCertificatePreviewUrl(url)) {
    showErrorNotification(t("An error occurred"))
    return
  }

  previewUrl.value = url
  previewLearnerName.value = String(row?.user?.fullName || "").trim()
  previewCacheKey.value = Date.now()
  isPreviewDialogVisible.value = true
}

function openNotificationDialog() {
  notificationMessage.value = notificationMessage.value || "((user_first_name)),"
  isNotificationDialogVisible.value = true
}

async function sendNotifications() {
  if (!hasNotificationText.value) {
    return
  }

  if (await runAction("notify_all")) {
    isNotificationDialogVisible.value = false
  }
}

function generateAll() {
  runAction("generate_all")
}

function confirmUseSystemDefaultCertificate() {
  if (!hasAttachedCertificateTemplate.value) {
    return
  }

  requireConfirmation({
    message: t("Use the system default certificate instead of the attached certificate?"),
    accept: () => runAction("use_system_template"),
  })
}

function confirmDeleteOne(row) {
  if (!row?.user?.id || !row.certificate) {
    return
  }

  requireConfirmation({
    message: t("Are you sure you want to delete this item?"),
    accept: () => runAction("delete", row.user.id),
  })
}

function confirmDeleteAll() {
  requireConfirmation({
    title: t("Delete all certificates"),
    message: `${t("Are you sure you want to delete")}?`,
    accept: () => runAction("delete_all"),
  })
}

function parseDateOnly(value) {
  if (!value) {
    return null
  }

  const [year, month, day] = String(value)
    .split("-")
    .map((part) => Number(part))
  if (!year || !month || !day) {
    return null
  }

  return new Date(year, month - 1, day)
}

function formatDateOnlyForSubmit(date) {
  if (!(date instanceof Date) || Number.isNaN(date.getTime())) {
    return ""
  }

  const year = date.getFullYear()
  const month = String(date.getMonth() + 1).padStart(2, "0")
  const day = String(date.getDate()).padStart(2, "0")

  return `${year}-${month}-${day}`
}

function openExpiryDialog(row) {
  if (!row?.user?.id) {
    return
  }

  expiryDialogRow.value = row
  expiryDateForm.value = parseDateOnly(row.certificate?.expiryDate)
  isExpiryDialogVisible.value = true
}

async function saveExpiryDate() {
  const row = expiryDialogRow.value
  if (!row?.user?.id) {
    return
  }

  const saved = await runAction("set_expiry_date", row.user.id, {
    expiryDate: formatDateOnlyForSubmit(expiryDateForm.value),
  })
  if (saved) {
    isExpiryDialogVisible.value = false
  }
}

function formatNumber(value) {
  const number = Number(value)
  if (!Number.isFinite(number)) {
    return "0"
  }

  return new Intl.NumberFormat(undefined, { maximumFractionDigits: 2 }).format(number)
}

function formatDate(value) {
  if (!value) {
    return "-"
  }

  const date = new Date(value)
  if (Number.isNaN(date.getTime())) {
    return "-"
  }

  return new Intl.DateTimeFormat(undefined, {
    dateStyle: "medium",
    timeStyle: "short",
  }).format(date)
}

function formatDateOnly(value) {
  const date = parseDateOnly(value)
  if (!date) {
    return "-"
  }

  return new Intl.DateTimeFormat(undefined, { dateStyle: "medium" }).format(date)
}

function getErrorMessage(error) {
  return error?.response?.data?.detail || error?.response?.data?.message || error?.message || t("An error occurred")
}

watch(isPreviewDialogVisible, (isVisible) => {
  if (isVisible) {
    return
  }

  previewUrl.value = ""
  previewLearnerName.value = ""
  previewCacheKey.value = 0
})

watch(isExpiryDialogVisible, (isVisible) => {
  if (isVisible) {
    return
  }

  expiryDialogRow.value = null
  expiryDateForm.value = null
})

watch(officialCode, async () => {
  if (!certificates.value?.canManage || !certificates.value?.settings?.filterByOfficialCode) {
    return
  }

  await loadCertificates()
})

onMounted(loadCertificates)
</script>
