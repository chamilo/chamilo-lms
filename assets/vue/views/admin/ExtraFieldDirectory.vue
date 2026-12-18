<script setup>
import { onMounted, ref } from "vue"
import { useI18n } from "vue-i18n"
import Column from "primevue/column"
import Message from "primevue/message"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import baseService from "../../services/baseService"

const { t } = useI18n()
const rows = ref([])
const loading = ref(false)
const error = ref("")
const routes = {
  user: "AdminUserExtraFields",
  course: "AdminCourseExtraFields",
  session: "AdminSessionExtraFields",
}

async function load() {
  loading.value = true
  error.value = ""
  try {
    const { types } = await baseService.get(
      "/admin/extra-field-directory-data",
      { cid: 0, sid: 0, gid: 0 },
      { skipCourseContext: true },
    )
    rows.value = types.map((type) => ({ type }))
  } catch (exception) {
    error.value = t(exception?.response?.data?.error || "An error occurred. Please try again.")
  } finally {
    loading.value = false
  }
}

onMounted(load)
</script>

<template>
  <div class="flex flex-col gap-4">
    <SectionHeader
      :title="t('Extra fields')"
      :show-student-view-button="false"
    >
      <BaseButton
        :label="t('Back')"
        icon="back"
        type="tertiary-alternative-text"
        :route="{ name: 'AdminPlatformSection' }"
        only-icon
        size="small"
      />
    </SectionHeader>
    <Message
      v-if="error"
      severity="error"
      :closable="false"
      >{{ error }}</Message
    >
    <BaseTable
      :values="rows"
      :total-items="rows.length"
      :is-loading="loading"
      data-key="type"
      :text-for-empty="t('No data available')"
    >
      <Column
        field="type"
        :header="t('Type')"
        sortable
      />
      <Column :header="t('Detail')">
        <template #body="{ data }">
          <BaseButton
            v-if="routes[data.type]"
            :label="t('List')"
            icon="list"
            type="primary-text"
            :route="{ name: routes[data.type] }"
            only-icon
            size="small"
          />
          <BaseButton
            v-else
            :label="t('List')"
            icon="list"
            type="primary-text"
            :to-url="`/main/admin/extra_fields.php?type=${encodeURIComponent(data.type)}`"
            only-icon
            size="small"
          />
        </template>
      </Column>
    </BaseTable>
  </div>
</template>
