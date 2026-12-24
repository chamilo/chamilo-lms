<template>
  <section>
    <SectionHeader :title="t('Confidential report')">
      <BaseButton
        :label="t('Back')"
        :route="{ name: 'WelfareList', query: { view: detail?.isOwner ? 'mine' : 'investigations' } }"
        icon="back"
        only-icon
        type="tertiary-alternative-text"
      />
    </SectionHeader>

    <BaseMessage
      v-if="errorMessage"
      type="danger"
    >
      {{ errorMessage }}
    </BaseMessage>

    <div
      v-if="detail"
      class="grid items-start gap-8 lg:grid-cols-12"
    >
      <div class="min-w-0 space-y-6 lg:col-span-8 xl:col-span-9">
        <section class="min-w-0">
          <SectionHeader
            :show-student-view-button="false"
            :title="detail.subject"
            size="3"
          />
          <p class="whitespace-pre-wrap break-words leading-relaxed">{{ detail.body }}</p>
        </section>

        <section class="min-w-0">
          <SectionHeader
            :show-student-view-button="false"
            :title="t('Confidential conversation')"
            size="3"
          />
          <p class="mb-4 text-caption">
            {{
              t(
                "Investigators can communicate through this conversation without seeing the reporter's identity unless contact sharing is enabled.",
              )
            }}
          </p>

          <div class="space-y-3">
            <article
              v-for="message in detail.messages"
              :key="message.id"
              :class="{ 'bg-gray-15': message.authorKind === 'investigator' }"
              class="min-w-0 rounded-lg border border-gray-25 p-3"
            >
              <div class="mb-2 flex flex-wrap items-center justify-between gap-2 text-caption">
                <BaseTag
                  :label="message.authorKind === 'reporter' ? t('Reporter') : t('Investigator')"
                  :type="message.authorKind === 'reporter' ? 'neutral' : 'info'"
                />
                <span class="break-all">{{ message.createdAt }}</span>
              </div>
              <p class="whitespace-pre-wrap break-words">{{ message.body }}</p>
            </article>
          </div>

          <form
            class="mt-6"
            @submit.prevent="reply"
          >
            <BaseTextArea
              id="welfare-reply"
              v-model="replyText"
              label="Write a message"
              maxlength="10000"
              name="reply"
              rows="3"
            />
            <div
              v-if="detail.attachmentsEnabled"
              class="mb-5"
            >
              <BaseFileUploadMultiple
                v-model="files"
                :label="t('Additional evidence (optional)')"
                accept="image/jpeg,image/png,image/webp,audio/mpeg,audio/ogg,audio/wav,video/mp4,video/webm"
                name="attachments[]"
              />
              <small class="mt-2 block">
                {{ t("Up to three files, maximum 8 MiB each; ten files per report.") }}
              </small>
            </div>
            <BaseButton
              :is-loading="sending"
              :label="t('Send message')"
              icon="send"
              is-submit
              type="success"
            />
          </form>
        </section>
      </div>

      <aside class="min-w-0 space-y-6 lg:col-span-4 xl:col-span-3">
        <section class="min-w-0">
          <SectionHeader
            :show-student-view-button="false"
            :title="t('Details')"
            size="3"
          />
          <dl class="space-y-3">
            <div>
              <dt class="font-semibold">{{ t("Reported user") }}</dt>
              <dd class="break-words">{{ detail.targetName }}</dd>
            </div>
            <div>
              <dt class="font-semibold">{{ t("Created") }}</dt>
              <dd class="break-words">{{ detail.createdAt }}</dd>
            </div>
            <div v-if="detail.contact">
              <dt class="font-semibold">{{ t("Contact shared voluntarily") }}</dt>
              <dd class="break-words">{{ detail.contact.name }}</dd>
              <dd class="break-all">{{ detail.contact.email }}</dd>
            </div>
          </dl>

          <div
            v-if="detail.isOwner"
            class="mt-4"
          >
            <BaseCheckbox
              id="welfare-share-contact"
              v-model="shareContact"
              :label="t('Allow investigators to see my name and email for this report')"
              name="share_contact"
            />
            <BaseButton
              :is-loading="savingContact"
              :label="t('Save')"
              icon="save"
              type="success"
              @click="saveContact"
            />
          </div>
        </section>

        <section
          v-if="detail.attachments.length"
          class="min-w-0"
        >
          <SectionHeader
            :show-student-view-button="false"
            :title="t('Evidence')"
            size="3"
          />
          <ul class="space-y-2">
            <li
              v-for="attachment in detail.attachments"
              :key="attachment.id"
              class="min-w-0"
            >
              <BaseButton
                :disabled="downloadingEvidenceId === attachment.id"
                :label="`${attachment.filename} (${Math.ceil(attachment.size / 1024)} KB)`"
                class="max-w-full break-all"
                icon="download"
                size="small"
                type="primary-text"
                @click="downloadEvidence(attachment)"
              />
            </li>
          </ul>
        </section>
      </aside>
    </div>
  </section>
</template>

<script setup>
import { onMounted, ref, computed } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute } from "vue-router"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseCheckbox from "../../components/basecomponents/BaseCheckbox.vue"
import BaseFileUploadMultiple from "../../components/basecomponents/BaseFileUploadMultiple.vue"
import BaseMessage from "../../components/basecomponents/BaseMessage.vue"
import BaseTag from "../../components/basecomponents/BaseTag.vue"
import BaseTextArea from "../../components/basecomponents/BaseTextArea.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import { useNotification } from "../../composables/notification"
import welfareService from "../../services/welfareService"

const { t } = useI18n()
const route = useRoute()
const { showErrorNotification } = useNotification()
const reference = computed(() => String(route.params.reference || ""))
const detail = ref(null)
const replyText = ref("")
const files = ref([])
const shareContact = ref(false)
const errorMessage = ref("")
const sending = ref(false)
const savingContact = ref(false)
const downloadingEvidenceId = ref(null)

async function load() {
  errorMessage.value = ""
  try {
    detail.value = await welfareService.detail(reference.value)
    shareContact.value = detail.value.shareContact === true
  } catch {
    detail.value = null
    errorMessage.value = t("This confidential report is not available.")
  }
}

async function reply() {
  if (sending.value || (!replyText.value.trim() && !files.value.length)) return
  if (files.value.length > 3 || files.value.some((file) => file.size > 8388608)) {
    showErrorNotification(t("Up to three files, maximum 8 MiB each."))
    return
  }
  const payload = new FormData()
  payload.append("body", replyText.value)
  files.value.forEach((file) => payload.append("attachments[]", file))
  sending.value = true
  try {
    await welfareService.reply(reference.value, payload)
    replyText.value = ""
    files.value = []
    await load()
  } catch {
    showErrorNotification(t("Your message could not be saved."))
  } finally {
    sending.value = false
  }
}

async function saveContact() {
  savingContact.value = true
  try {
    await welfareService.changeContact(reference.value, shareContact.value)
    await load()
  } catch {
    showErrorNotification(t("Contact sharing could not be updated."))
  } finally {
    savingContact.value = false
  }
}

async function downloadEvidence(attachment) {
  if (downloadingEvidenceId.value !== null) return
  downloadingEvidenceId.value = attachment.id
  try {
    const response = await welfareService.downloadEvidence(reference.value, attachment.id)
    const blob = response.data instanceof Blob ? response.data : new Blob([response.data])
    const url = URL.createObjectURL(blob)
    const link = document.createElement("a")
    link.href = url
    link.download = attachment.filename || "confidential-evidence"
    document.body.appendChild(link)
    link.click()
    link.remove()
    // Let the browser open the file-save dialog before dropping the object URL.
    window.setTimeout(() => URL.revokeObjectURL(url), 30000)
  } catch {
    showErrorNotification(t("Evidence could not be downloaded."))
  } finally {
    downloadingEvidenceId.value = null
  }
}

onMounted(load)
</script>
