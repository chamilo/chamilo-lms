<template>
  <section class="space-y-6">
    <SectionHeader
      :title="t('Message tracking')"
      :show-student-view-button="false"
    >
      <BaseButton
        :label="t('Back')"
        icon="back"
        only-icon
        type="primary-text"
        :route="learnerReportRoute(route)"
      />
    </SectionHeader>

    <BaseMessage
      v-if="errorMessage"
      type="danger"
    >
      {{ errorMessage }}
    </BaseMessage>

    <template v-else-if="conversation">
      <h2 class="text-lg font-semibold">
        {{ t("Messages exchange between {0} and {1}", [conversation.contact, conversation.user]) }}
      </h2>
      <p v-if="!conversation.messages.length">{{ t("No results found") }}</p>
      <Panel
        v-for="message in conversation.messages"
        :key="message.id"
        toggleable
        collapsed
      >
        <template #header>
          <span class="font-semibold text-gray-90">
            {{ message.title || t("Untitled") }} - {{ t("From") }}: {{ message.sender }}
          </span>
        </template>
        <template #icons>
          <span class="me-2 text-caption text-gray-90">{{ relativeDatetime(isoDate(message)) }}</span>
        </template>
        <div
          class="text-body-2 text-gray-90"
          v-html="sanitizeHtml(message.content)"
        />
        <p class="mt-3 text-caption text-gray-90">{{ abbreviatedDatetime(isoDate(message)) }}</p>
      </Panel>
    </template>
  </section>
</template>

<script setup>
import { onMounted, ref } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute } from "vue-router"
import Panel from "primevue/panel"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseMessage from "../../components/basecomponents/BaseMessage.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import { useFormatDate } from "../../composables/formatDate"
import globalReportingService from "../../services/globalReportingService"
import { sanitizeHtml } from "../../utils/sanitizeHtml"
import { learnerReportRoute } from "../../utils/sessionReportingNavigation"

const { t } = useI18n()
const route = useRoute()
const { abbreviatedDatetime, relativeDatetime } = useFormatDate()

const conversation = ref(null)
const errorMessage = ref("")

// The API sends UTC dates as "Y-m-d H:i:s".
function isoDate(message) {
  return message.sendDate.replace(" ", "T")
}

onMounted(async () => {
  try {
    conversation.value = await globalReportingService.getLearnerConversation(
      route.params.userId,
      route.params.contactId,
      { sid: route.query.sessionId },
    )
  } catch (error) {
    errorMessage.value = t(error?.response?.data?.detail || "An error occurred")
  }
})
</script>
