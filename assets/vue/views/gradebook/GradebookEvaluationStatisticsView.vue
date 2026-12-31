<template>
  <section class="space-y-6">
    <SectionHeader
      :show-student-view-button="false"
      :title="t('Statistics')"
    >
      <BaseButton
        :label="t('Back')"
        :route="backRoute"
        icon="back"
        only-icon
        size="normal"
        type="tertiary-alternative-text"
      />
    </SectionHeader>

    <div
      v-if="isLoading"
      class="rounded-xl border border-gray-20 bg-white p-6 text-center text-sm text-gray-90 shadow-sm"
      role="status"
    >
      {{ t("Loading...") }}
    </div>

    <template v-else-if="data">
      <p class="text-sm text-gray-90">
        <strong>{{ data.evaluation?.title || t("Assessment") }}</strong>
        - {{ t("Maximum score") }}: {{ data.evaluation?.maxScore }}
        <template v-if="null !== data.evaluation?.averageScore">
          - {{ t("Average") }}: {{ data.evaluation.averageScore }}
        </template>
      </p>

      <BaseMessage
        v-if="!data.customEnabled || data.rows.length === 0"
        type="danger"
      >
        {{ t("Please enable Skills ranking") }}
      </BaseMessage>

      <BaseTable
        v-else
        :is-loading="isLoading"
        :text-for-empty="t('No data available')"
        :total-items="data.rows.length"
        :values="data.rows"
        data-key="label"
      >
        <Column
          :header="t('Skills ranking')"
          field="label"
        />
        <Column :header="t('Percentage')">
          <template #body="{ data: row }">
            <progress
              class="h-3 w-full min-w-48"
              :value="Math.max(0, Math.min(100, Number(row.barPercent || 0)))"
              max="100"
            />
          </template>
        </Column>
        <Column
          :header="t('Number of users')"
          field="count"
        />
      </BaseTable>
    </template>
  </section>
</template>

<script setup>
import { computed, onMounted, ref } from "vue"
import { useI18n } from "vue-i18n"
import { useNotification } from "../../composables/notification"
import { useRoute } from "vue-router"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseMessage from "../../components/basecomponents/BaseMessage.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import gradebookService from "../../services/gradebookService"

const { t } = useI18n()
const { showErrorNotification } = useNotification()
const route = useRoute()

const data = ref(null)
const isLoading = ref(false)

const backRoute = computed(() => ({
  name: "GradebookEvaluationResults",
  params: {
    node: route.params.node,
    evaluationId: route.params.evaluationId,
  },
  query: { ...route.query },
}))

function getQueryValue(value) {
  return Array.isArray(value) ? value[0] : value
}

function getContextParams() {
  return {
    cid: getQueryValue(route.query.cid),
    sid: getQueryValue(route.query.sid),
    gid: getQueryValue(route.query.gid),
    node: route.params.node,
    evaluationId: Number(route.params.evaluationId || 0),
  }
}

async function loadData() {
  isLoading.value = true

  try {
    data.value = await gradebookService.getEvaluationStatistics(getContextParams())
  } catch (error) {
    console.error("Failed to load Gradebook evaluation statistics:", error)
    showErrorNotification(error?.response?.data?.detail || error?.message || t("An error occurred"))
  } finally {
    isLoading.value = false
  }
}

onMounted(loadData)
</script>
