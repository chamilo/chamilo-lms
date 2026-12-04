<template>
  <div class="flex flex-col gap-4">
    <SectionHeader :title="t('Learner analysis usage')" />
    <p>{{ t("Daily usage for the current portal (UTC). Token totals may include conservative estimates for pending or unreported requests.") }}</p>
    <Message v-if="error" severity="warn" :closable="false">{{ t("An error occurred") }}</Message>
    <div class="flex flex-wrap items-end gap-3">
      <label>{{ t("From") }} <input v-model="from" type="date" name="from" class="block rounded border border-gray-25 p-2" /></label>
      <label>{{ t("To") }} <input v-model="to" type="date" name="to" class="block rounded border border-gray-25 p-2" /></label>
      <BaseButton :label="t('Search')" type="primary" :disabled="loading" @click="load" />
    </div>
    <Message v-if="truncated" severity="info" :closable="false">{{ t("Too many results. Select a shorter date range.") }}</Message>
    <BaseTable :values="items" :is-loading="loading">
      <Column field="day" :header="t('Date')" />
      <Column field="courseTitle" :header="t('Course')" />
      <Column field="requests" :header="t('Requests')" />
      <Column field="completed" :header="t('Completed')" />
      <Column field="failed" :header="t('Failed')" />
      <Column field="rejected" :header="t('Rejected')" />
      <Column field="pending" :header="t('Pending')" />
      <Column field="tokens" :header="t('Tokens')" />
      <Column field="estimated" :header="t('Estimated requests')" />
      <Column field="learners" :header="t('Learners')" />
    </BaseTable>
  </div>
</template>

<script setup>
import { onMounted, ref } from "vue"
import { useI18n } from "vue-i18n"
import Column from "primevue/column"
import Message from "primevue/message"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import learnerCoachService from "../../services/learnerCoachService"

const { t } = useI18n()
const to = ref(new Date().toISOString().slice(0, 10))
const from = ref(new Date(Date.now() - 29 * 86400000).toISOString().slice(0, 10))
const items = ref([])
const loading = ref(false)
const error = ref(false)
const truncated = ref(false)
async function load() {
  if (loading.value) return
  loading.value = true
  error.value = false
  items.value = []
  try {
    const data = await learnerCoachService.usage({ from: from.value, to: to.value })
    items.value = data.items
    truncated.value = data.truncated
  } catch {
    error.value = true
  } finally {
    loading.value = false
  }
}
onMounted(load)
</script>
