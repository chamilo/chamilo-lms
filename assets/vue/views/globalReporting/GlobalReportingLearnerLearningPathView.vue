<template>
  <section class="space-y-6">
    <SectionHeader
      :title="t('Learnpath details')"
      :show-student-view-button="false"
    >
      <BaseButton
        :label="t('Back')"
        icon="back"
        only-icon
        type="primary-text"
        :route="learnerReportRoute(route)"
      />
      <BaseButton
        v-if="report"
        :label="t('Print')"
        icon="file-text"
        only-icon
        type="primary-text"
        @click="print"
      />
    </SectionHeader>

    <BaseMessage
      v-if="errorMessage"
      type="danger"
    >
      {{ errorMessage }}
    </BaseMessage>

    <template v-else-if="report">
      <p>
        {{ t("Course") }}: <strong>{{ report.courseTitle }}</strong> - {{ t("Learning path") }}:
        <strong>{{ report.lpTitle }}</strong>
      </p>
      <LpReportingLearnerDetail :report="report" />
    </template>
  </section>
</template>

<script setup>
import { onMounted, ref } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute } from "vue-router"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseMessage from "../../components/basecomponents/BaseMessage.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import LpReportingLearnerDetail from "../../components/lp/LpReportingLearnerDetail.vue"
import globalReportingService from "../../services/globalReportingService"
import { learnerReportRoute } from "../../utils/sessionReportingNavigation"

const { t } = useI18n()
const route = useRoute()

const report = ref(null)
const errorMessage = ref("")

function print() {
  window.print()
}

onMounted(async () => {
  try {
    report.value = await globalReportingService.getLearnerLearningPath(route.params.userId, route.params.lpId, {
      courseId: route.query.courseId,
      sessionId: route.query.sessionId,
    })
  } catch (error) {
    errorMessage.value = t(error?.response?.data?.detail || "An error occurred")
  }
})
</script>
