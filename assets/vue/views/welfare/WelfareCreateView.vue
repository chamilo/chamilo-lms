<template>
  <section>
    <SectionHeader :title="t('New confidential report')">
      <BaseButton
        :label="t('Back')"
        :route="{ name: 'WelfareList' }"
        icon="back"
        only-icon
        type="tertiary-alternative-text"
      />
    </SectionHeader>

    <BaseMessage
      class="mb-5"
      type="warning"
    >
      {{
        t(
          "Your identity is protected from investigators by default, but avoid including identifying details in the report text or attachments. This is not an emergency service.",
        )
      }}
    </BaseMessage>

    <form @submit.prevent="submit">
      <BaseAutocomplete
        id="welfare-target"
        v-model="target"
        :error-text="t('This field is required')"
        :is-invalid="submitted && !targetUserId"
        :label="t('Find the user involved')"
        :search="searchTargets"
        option-label="label"
      />
      <BaseInputText
        id="welfare-subject"
        v-model="subject"
        :error-text="t('This field is required')"
        :form-submitted="submitted"
        :is-invalid="submitted && isSubjectInvalid"
        :label="t('Subject')"
        maxlength="160"
        minlength="3"
        name="subject"
        show-required-marker
      />
      <BaseTextArea
        id="welfare-body"
        v-model="body"
        :error-text="t('This field is required')"
        :is-invalid="submitted && isBodyInvalid"
        label="Describe the situation"
        maxlength="10000"
        minlength="10"
        name="body"
        rows="8"
      />
      <div
        v-if="attachmentsEnabled"
        class="mb-5"
      >
        <BaseFileUploadMultiple
          v-model="files"
          :label="t('Evidence (optional)')"
          accept="image/jpeg,image/png,image/webp,audio/mpeg,audio/ogg,audio/wav,video/mp4,video/webm"
          name="attachments[]"
        />
        <small class="mt-2 block">
          {{ t("Up to three files, maximum 8 MiB each. Images, audio or short videos.") }}
        </small>
      </div>
      <BaseCheckbox
        id="welfare-share-contact"
        v-model="shareContact"
        :label="
          t(
            'I agree that authorized investigators may see my name and email for this specific report. I can withdraw this permission later.',
          )
        "
        name="share_contact"
      />
      <BaseButton
        :is-loading="saving"
        :label="t('Send confidential report')"
        icon="send"
        is-submit
        type="success"
      />
    </form>
  </section>
</template>

<script setup>
import { computed, onMounted, ref } from "vue"
import { useI18n } from "vue-i18n"
import { useRouter } from "vue-router"
import BaseAutocomplete from "../../components/basecomponents/BaseAutocomplete.vue"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseCheckbox from "../../components/basecomponents/BaseCheckbox.vue"
import BaseFileUploadMultiple from "../../components/basecomponents/BaseFileUploadMultiple.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseMessage from "../../components/basecomponents/BaseMessage.vue"
import BaseTextArea from "../../components/basecomponents/BaseTextArea.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import { useNotification } from "../../composables/notification"
import welfareService from "../../services/welfareService"

const { t } = useI18n()
const router = useRouter()
const { showErrorNotification } = useNotification()
const target = ref(null)
const subject = ref("")
const body = ref("")
const shareContact = ref(false)
const files = ref([])
const attachmentsEnabled = ref(false)
const saving = ref(false)
const submitted = ref(false)

const targetUserId = computed(() => Number(target.value?.id || 0))
const isSubjectInvalid = computed(() => subject.value.trim().length < 3)
const isBodyInvalid = computed(() => body.value.trim().length < 10)

/**
 * Search the users that can be reported.
 *
 * @param {string} query Text typed by the reporter
 * @returns {Promise<Array>}
 */
async function searchTargets(query) {
  const term = String(query || "").trim()
  if (term.length < 3) {
    return []
  }

  try {
    return (await welfareService.targets(term)).items || []
  } catch {
    showErrorNotification(t("Could not search users"))
    return []
  }
}

/**
 * Validate the form and send the report.
 */
async function submit() {
  submitted.value = true
  if (saving.value || !targetUserId.value || isSubjectInvalid.value || isBodyInvalid.value) return
  if (files.value.length > 3 || files.value.some((file) => file.size > 8388608)) {
    showErrorNotification(t("Up to three files, maximum 8 MiB each."))
    return
  }
  const payload = new FormData()
  payload.append("targetUserId", String(targetUserId.value))
  payload.append("subject", subject.value)
  payload.append("body", body.value)
  payload.append("shareContact", shareContact.value ? "1" : "0")
  files.value.forEach((file) => payload.append("attachments[]", file))
  saving.value = true
  try {
    const result = await welfareService.create(payload)
    await router.replace({ name: "WelfareDetail", params: { reference: result.reference } })
  } catch {
    showErrorNotification(t("The confidential report could not be saved."))
  } finally {
    saving.value = false
  }
}
onMounted(async () => {
  try {
    const config = await welfareService.list()
    attachmentsEnabled.value = config.attachmentsEnabled === true
  } catch {
    attachmentsEnabled.value = false
  }
})
</script>
