<template>
  <div class="flex flex-col gap-8">
    <SectionHeader
      :title="t('Skills ranking')"
      :show-student-view-button="false"
    />

    <BaseTable
      :values="rows"
      :is-loading="isLoading"
      :text-for-empty="t('No data available')"
    >
      <Column
        :header="t('Photo')"
        field="avatarUrl"
      >
        <template #body="{ data }">
          <img
            :src="data.avatarUrl"
            :alt="data.firstname + ' ' + data.lastname"
            class="w-8 h-8 rounded-full object-cover"
          />
        </template>
      </Column>
      <Column
        :header="t('First name')"
        field="firstname"
        sortable
      />
      <Column
        :header="t('Last name')"
        field="lastname"
        sortable
      />
      <Column
        :header="t('Skills acquired')"
        field="skillsAcquired"
        sortable
        class="text-center"
      />
      <Column
        :header="t('Currently learning')"
        field="currentlyLearning"
        sortable
        class="text-center"
      />
      <Column
        :header="t('Rank')"
        field="rank"
        sortable
        class="text-center"
      />
    </BaseTable>
  </div>
</template>

<script setup>
import { onMounted, ref } from "vue"
import { useI18n } from "vue-i18n"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import baseService from "../../services/baseService"

const { t } = useI18n()

const rows = ref([])
const isLoading = ref(true)

async function load() {
  isLoading.value = true
  try {
    rows.value = await baseService.get("/skill/ranking-data")
  } catch (e) {
    console.error(e)
  } finally {
    isLoading.value = false
  }
}

onMounted(load)
</script>
