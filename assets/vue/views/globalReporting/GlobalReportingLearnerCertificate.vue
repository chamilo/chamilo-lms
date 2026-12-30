<template>
  <article class="rounded-lg border border-gray-25 bg-white p-4 shadow-sm">
    <div class="flex items-start gap-3">
      <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-support-1 text-primary">
        <BaseIcon icon="certificate-selected" />
      </span>
      <div class="min-w-0 flex-1">
        <h2 class="text-body-2 font-semibold text-gray-90">{{ t("Certificate") }}</h2>
        <BaseButton
          class="mt-3"
          data-testid="learner-certificate-generate"
          :label="t('Generate')"
          icon="certificate-selected"
          size="small"
          type="success"
          :is-loading="generating"
          @click="generate"
        />
      </div>
    </div>
  </article>
</template>

<script setup>
import { ref } from "vue"
import { useI18n } from "vue-i18n"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseIcon from "../../components/basecomponents/BaseIcon.vue"
import { useNotification } from "../../composables/notification"
import globalReportingService from "../../services/globalReportingService"

// Generates again the general certificate of a learner and downloads it.
const props = defineProps({
  userId: { type: Number, required: true },
})

const { t } = useI18n()
const { showErrorNotification } = useNotification()
const generating = ref(false)

async function generate() {
  generating.value = true

  try {
    const url = window.URL.createObjectURL(await globalReportingService.generateLearnerCertificate(props.userId))
    const anchor = document.createElement("a")
    anchor.href = url
    anchor.download = `${t("Certificates")}.pdf`
    document.body.appendChild(anchor)
    anchor.click()
    anchor.remove()
    window.URL.revokeObjectURL(url)
  } catch {
    // The error comes as a blob too, without a message to read.
    showErrorNotification(t("An error occurred"))
  } finally {
    generating.value = false
  }
}
</script>
