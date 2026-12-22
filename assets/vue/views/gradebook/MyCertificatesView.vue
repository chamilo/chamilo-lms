<template>
  <section class="space-y-6">
    <div class="flex flex-wrap items-center justify-between gap-4 rounded-xl border border-gray-20 bg-white p-4 shadow-sm">
      <div>
        <h1 class="text-xl font-semibold text-gray-90">{{ t("My certificates") }}</h1>
      </div>

      <BaseButton
        v-if="certificates?.allowSearch && certificates?.searchUrl"
        :label="t('Search certificates')"
        :to-url="certificates.searchUrl"
        icon="search"
        type="primary"
      />
    </div>

    <div
      v-if="isLoading"
      class="rounded-xl border border-gray-20 bg-white p-6 text-center text-sm text-gray-90 shadow-sm"
      role="status"
    >
      {{ t("Loading...") }}
    </div>

    <template v-else>
      <div class="rounded-xl border border-gray-20 bg-white p-4 text-sm text-gray-90 shadow-sm">
        {{ t("Publication consent allows an administrator to issue a signed certificate credential and optionally anchor its SHA-256 fingerprint on the Sepolia testnet. No name or personal data is sent on-chain. You can withdraw consent at any time.") }}
      </div>
      <section class="space-y-3">
        <h2 class="text-lg font-semibold text-gray-90">{{ t("Courses") }}</h2>
        <BaseTable
          :text-for-empty="t('No results found')"
          :total-items="courseCertificates.length"
          :values="courseCertificates"
          data-key="id"
        >
          <Column :header="t('Course')">
            <template #body="{ data }">
              <div class="font-semibold text-gray-90">{{ data.course?.title || "-" }}</div>
              <div class="text-xs text-gray-90">{{ data.course?.code || "" }}</div>
            </template>
          </Column>
          <Column :header="t('Score')">
            <template #body="{ data }">{{ formatNumber(data.score) }}%</template>
          </Column>
          <Column :header="t('Date')">
            <template #body="{ data }">{{ formatDate(data.issuedAt) }}</template>
          </Column>
          <Column :header="t('Publication consent')">
            <template #body="{ data }">
              <div v-if="data.certificate" class="flex items-center gap-2">
                <span class="text-xs text-gray-90">
                  {{ data.certificate.publicationApprovedAt ? t("Approved") : t("Not approved") }}
                  <span v-if="data.certificate.publicationApprovedAt" class="block">
                    {{ formatDate(data.certificate.publicationApprovedAt) }}
                  </span>
                </span>
                <BaseButton
                  :label="data.certificate.publicationApprovedAt ? t('Withdraw consent') : t('Approve publication')"
                  :icon="data.certificate.publicationApprovedAt ? 'delete' : 'pencil'"
                  only-icon
                  size="small"
                  :type="data.certificate.publicationApprovedAt ? 'danger-text' : 'secondary-text'"
                  :disabled="isUpdatingConsent"
                  :data-testid="`certificate-consent-${data.id}`"
                  @click="confirmPublicationConsent(data)"
                />
                <BaseAppLink
                  v-if="data.certificate.credentialVerificationUrl"
                  :url="data.certificate.credentialVerificationUrl"
                  class="table-link"
                  :data-testid="`certificate-credential-${data.id}`"
                  target="_blank"
                  rel="noopener noreferrer"
                >{{ t("Verify") }}</BaseAppLink>
              </div>
            </template>
          </Column>
          <Column
            v-if="showVisibility"
            :header="t('Visibility')"
          >
            <template #body="{ data }">
              <div
                v-if="data.certificate?.viewUrl && (data.certificate.canPublish || data.certificate.publish)"
                class="flex items-center gap-2"
              >
                <span class="text-xs text-gray-90">
                  {{ data.certificate.publish ? t("Public") : t("Private") }}
                </span>
                <BaseButton
                  :label="data.certificate.publish ? t('Make private') : t('Make public')"
                  :icon="data.certificate.publish ? 'unlock' : 'lock'"
                  only-icon
                  size="small"
                  type="secondary-text"
                  :disabled="isUpdatingVisibility"
                  :data-testid="`certificate-visibility-${data.id}`"
                  @click="confirmVisibility(data)"
                />
                <BaseButton
                  v-if="data.certificate.publish"
                  :label="t('Copy link')"
                  icon="link"
                  only-icon
                  size="small"
                  type="primary-text"
                  @click="copyLink(data.certificate.viewUrl)"
                />
              </div>
            </template>
          </Column>
          <Column :header="t('Actions')">
            <template #body="{ data }">
              <div class="flex justify-end gap-1">
                <BaseButton
                  v-if="data.certificate?.viewUrl"
                  :label="t('View')"
                  :to-url="data.certificate.viewUrl"
                  icon="eye-on"
                  only-icon
                  size="small"
                  type="primary-text"
                />
                <BaseButton
                  v-if="data.certificate?.downloadUrl"
                  :label="t('Download')"
                  :to-url="data.certificate.downloadUrl"
                  icon="download"
                  only-icon
                  size="small"
                  type="primary-text"
                />
              </div>
            </template>
          </Column>
        </BaseTable>
      </section>

      <section class="space-y-3">
        <h2 class="text-lg font-semibold text-gray-90">{{ t("Course sessions") }}</h2>
        <BaseTable
          :text-for-empty="t('No results found')"
          :total-items="sessionCertificates.length"
          :values="sessionCertificates"
          data-key="id"
        >
          <Column :header="t('Session')">
            <template #body="{ data }">{{ data.session?.title || "-" }}</template>
          </Column>
          <Column :header="t('Course')">
            <template #body="{ data }">
              <div class="font-semibold text-gray-90">{{ data.course?.title || "-" }}</div>
              <div class="text-xs text-gray-90">{{ data.course?.code || "" }}</div>
            </template>
          </Column>
          <Column :header="t('Score')">
            <template #body="{ data }">{{ formatNumber(data.score) }}%</template>
          </Column>
          <Column :header="t('Date')">
            <template #body="{ data }">{{ formatDate(data.issuedAt) }}</template>
          </Column>
          <Column :header="t('Publication consent')">
            <template #body="{ data }">
              <div v-if="data.certificate" class="flex items-center gap-2">
                <span class="text-xs text-gray-90">
                  {{ data.certificate.publicationApprovedAt ? t("Approved") : t("Not approved") }}
                  <span v-if="data.certificate.publicationApprovedAt" class="block">
                    {{ formatDate(data.certificate.publicationApprovedAt) }}
                  </span>
                </span>
                <BaseButton
                  :label="data.certificate.publicationApprovedAt ? t('Withdraw consent') : t('Approve publication')"
                  :icon="data.certificate.publicationApprovedAt ? 'delete' : 'pencil'"
                  only-icon
                  size="small"
                  :type="data.certificate.publicationApprovedAt ? 'danger-text' : 'secondary-text'"
                  :disabled="isUpdatingConsent"
                  :data-testid="`certificate-consent-${data.id}`"
                  @click="confirmPublicationConsent(data)"
                />
                <BaseAppLink
                  v-if="data.certificate.credentialVerificationUrl"
                  :url="data.certificate.credentialVerificationUrl"
                  class="table-link"
                  :data-testid="`certificate-credential-${data.id}`"
                  target="_blank"
                  rel="noopener noreferrer"
                >{{ t("Verify") }}</BaseAppLink>
              </div>
            </template>
          </Column>
          <Column
            v-if="showVisibility"
            :header="t('Visibility')"
          >
            <template #body="{ data }">
              <div
                v-if="data.certificate?.viewUrl && (data.certificate.canPublish || data.certificate.publish)"
                class="flex items-center gap-2"
              >
                <span class="text-xs text-gray-90">
                  {{ data.certificate.publish ? t("Public") : t("Private") }}
                </span>
                <BaseButton
                  :label="data.certificate.publish ? t('Make private') : t('Make public')"
                  :icon="data.certificate.publish ? 'unlock' : 'lock'"
                  only-icon
                  size="small"
                  type="secondary-text"
                  :disabled="isUpdatingVisibility"
                  :data-testid="`certificate-visibility-${data.id}`"
                  @click="confirmVisibility(data)"
                />
                <BaseButton
                  v-if="data.certificate.publish"
                  :label="t('Copy link')"
                  icon="link"
                  only-icon
                  size="small"
                  type="primary-text"
                  @click="copyLink(data.certificate.viewUrl)"
                />
              </div>
            </template>
          </Column>
          <Column :header="t('Actions')">
            <template #body="{ data }">
              <div class="flex justify-end gap-1">
                <BaseButton
                  v-if="data.certificate?.viewUrl"
                  :label="t('View')"
                  :to-url="data.certificate.viewUrl"
                  icon="eye-on"
                  only-icon
                  size="small"
                  type="primary-text"
                />
                <BaseButton
                  v-if="data.certificate?.downloadUrl"
                  :label="t('Download')"
                  :to-url="data.certificate.downloadUrl"
                  icon="download"
                  only-icon
                  size="small"
                  type="primary-text"
                />
              </div>
            </template>
          </Column>
        </BaseTable>
      </section>
    </template>
  </section>
</template>

<script setup>
import { computed, onMounted, ref } from "vue"
import { useI18n } from "vue-i18n"
import { useNotification } from "../../composables/notification"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import gradebookService from "../../services/gradebookService"
import { useConfirmation } from "../../composables/useConfirmation"

const { t } = useI18n()
const { showErrorNotification, showSuccessNotification } = useNotification()
const { requireConfirmation } = useConfirmation()
const certificates = ref(null)
const isLoading = ref(false)
const isUpdatingConsent = ref(false)
const isUpdatingVisibility = ref(false)

const courseCertificates = computed(() => certificates.value?.courseCertificates || [])
const sessionCertificates = computed(() => certificates.value?.sessionCertificates || [])
const showVisibility = computed(() =>
  [...courseCertificates.value, ...sessionCertificates.value].some(
    ({ certificate }) => certificate?.canPublish || certificate?.publish,
  ),
)

async function loadCertificates() {
  isLoading.value = true

  try {
    certificates.value = await gradebookService.getMyCertificates()
  } catch (error) {
    showErrorNotification(getErrorMessage(error))
  } finally {
    isLoading.value = false
  }
}

function confirmPublicationConsent(row) {
  if (!row?.certificate || isUpdatingConsent.value) {
    return
  }

  const approve = !row.certificate.publicationApprovedAt
  requireConfirmation({
    message: approve
      ? t("I authorize a signed, publicly verifiable credential showing my name, course, score and issue date. An administrator may also publish only its SHA-256 fingerprint on the Sepolia testnet. The fingerprint is permanent, even if I withdraw later. Continue?")
      : t("Withdraw the publication approval for this certificate?"),
    accept: () => updatePublicationConsent(row.id, approve),
  })
}

async function updatePublicationConsent(certificateId, approve) {
  isUpdatingConsent.value = true

  try {
    await gradebookService.setCertificatePublicationConsent(certificateId, approve)
    await loadCertificates()
    showSuccessNotification(approve ? t("Publication approval recorded") : t("Publication approval withdrawn"))
  } catch (error) {
    showErrorNotification(getErrorMessage(error))
  } finally {
    isUpdatingConsent.value = false
  }
}

function confirmVisibility(row) {
  const publish = !row.certificate.publish
  requireConfirmation({
    message: publish
      ? t(
          "Anyone with the link will be able to open this certificate without logging in. It may also appear in the public certificate search. Continue?",
        )
      : t("Make this certificate private? Its public link will stop working."),
    accept: () => updateVisibility(row.id, publish),
  })
}

async function updateVisibility(certificateId, publish) {
  isUpdatingVisibility.value = true

  try {
    await gradebookService.setCertificateVisibility(certificateId, publish)
    await loadCertificates()
    showSuccessNotification(publish ? t("The certificate is now public") : t("The certificate is now private"))
  } catch (error) {
    showErrorNotification(getErrorMessage(error))
  } finally {
    isUpdatingVisibility.value = false
  }
}

async function copyLink(viewUrl) {
  const link = new URL(viewUrl, window.location.origin).href

  try {
    await navigator.clipboard.writeText(link)
    showSuccessNotification(t("Link copied"))
  } catch {
    // The clipboard is not available on sites without HTTPS.
    window.prompt(t("Copy link"), link)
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

  return new Intl.DateTimeFormat(undefined, { dateStyle: "medium" }).format(date)
}

function getErrorMessage(error) {
  return error?.response?.data?.detail || error?.response?.data?.message || error?.message || t("Error")
}

onMounted(loadCertificates)
</script>
