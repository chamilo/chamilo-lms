<template>
  <section>
    <SectionHeader :title="investigationView ? t('Confidential investigations') : t('My confidential reports')">
      <BaseButton
        v-if="!investigationView"
        :label="t('New confidential report')"
        :route="{ name: 'WelfareCreate' }"
        icon="plus"
        type="success"
      />
    </SectionHeader>

    <p class="mb-4">
      {{
        t(
          "Only authorized investigators can review eligible reports. Reporter identities stay confidential by default.",
        )
      }}
    </p>

    <BaseMessage
      v-if="errorMessage"
      class="mb-4"
      type="danger"
    >
      {{ errorMessage }}
    </BaseMessage>

    <BaseTable
      v-if="!investigationView"
      :values="myReports"
      :is-loading="loading"
      :text-for-empty="t('No results found')"
      data-key="reference"
    >
      <Column
        field="subject"
        :header="t('Subject')"
      />
      <Column
        field="targetName"
        :header="t('Reported user')"
      />
      <Column
        field="createdAt"
        :header="t('Created')"
      />
      <Column :header="t('Actions')">
        <template #body="{ data }">
          <BaseButton
            icon="preview"
            only-icon
            :label="t('View')"
            :route="{ name: 'WelfareDetail', params: { reference: data.reference } }"
            type="primary-text"
            size="small"
          />
        </template>
      </Column>
    </BaseTable>

    <BaseMessage
      v-if="canInvestigate && investigationView && notificationEnabled && investigations.length > 0"
      class="mb-4"
      type="warning"
    >
      {{ t("There are eligible confidential reports awaiting review.") }}
    </BaseMessage>

    <section v-if="canInvestigate && investigationView">
      <SectionHeader
        :show-student-view-button="false"
        :title="t('Eligible investigations')"
        size="3"
      />
      <p class="mb-4">
        {{
          t("A case appears here only after at least {min} different users report the same person.", {
            min: minReporters,
          })
        }}
      </p>
      <BaseTable
        :values="investigations"
        :text-for-empty="t('No results found')"
        data-key="targetId"
      >
        <Column
          field="targetName"
          :header="t('Reported user')"
        />
        <Column
          field="reporters"
          :header="t('Distinct reporters')"
        />
        <Column
          field="reports"
          :header="t('Reports')"
        />
        <Column :header="t('Actions')">
          <template #body="{ data }">
            <BaseButton
              icon="preview"
              only-icon
              :label="t('View')"
              type="primary-text"
              size="small"
              @click="loadTargetReports(data.targetId)"
            />
          </template>
        </Column>
      </BaseTable>

      <div
        v-if="selectedTargetId !== null"
        class="mt-6"
      >
        <SectionHeader
          :show-student-view-button="false"
          :title="t('Reports for selected user')"
          size="4"
        />
        <BaseTable
          :values="selectedReports"
          :text-for-empty="t('No results found')"
          data-key="reference"
        >
          <Column
            field="subject"
            :header="t('Subject')"
          />
          <Column
            field="createdAt"
            :header="t('Created')"
          />
          <Column :header="t('Actions')">
            <template #body="{ data }">
              <BaseButton
                icon="preview"
                only-icon
                :label="t('View')"
                :route="{ name: 'WelfareDetail', params: { reference: data.reference } }"
                type="primary-text"
                size="small"
              />
            </template>
          </Column>
        </BaseTable>
      </div>
    </section>
  </section>
</template>

<script setup>
import { onMounted, ref, computed, watch } from "vue"
import { useRoute } from "vue-router"
import { useI18n } from "vue-i18n"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseMessage from "../../components/basecomponents/BaseMessage.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import { useNotification } from "../../composables/notification"
import welfareService from "../../services/welfareService"

const { t } = useI18n()
const route = useRoute()
const { showErrorNotification } = useNotification()
const investigationView = computed(() => route.query.view === "investigations")
const minReporters = ref(2)
const notificationEnabled = ref(false)
const myReports = ref([])
const investigations = ref([])
const selectedReports = ref([])
const selectedTargetId = ref(null)
const canInvestigate = ref(false)
const loading = ref(false)
const errorMessage = ref("")

async function load() {
  loading.value = true
  errorMessage.value = ""
  try {
    const result = await welfareService.list()
    myReports.value = result.mine || []
    canInvestigate.value = result.canInvestigate === true
    minReporters.value = result.minimumDistinctReporters || 2
    notificationEnabled.value = result.notificationEnabled === true
    if (canInvestigate.value && investigationView.value) {
      const cases = await welfareService.investigations()
      investigations.value = cases.items || []
    }
  } catch {
    errorMessage.value = t("Confidential reporting is currently unavailable.")
  } finally {
    loading.value = false
  }
}

async function loadTargetReports(id) {
  selectedTargetId.value = id
  selectedReports.value = []
  try {
    selectedReports.value = (await welfareService.targetReports(id)).items || []
  } catch {
    showErrorNotification(t("The investigation could not be loaded."))
  }
}

onMounted(load)
watch(() => route.query.view, load)
</script>
