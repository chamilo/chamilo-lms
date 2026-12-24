<template>
  <section class="space-y-6">
    <SectionHeader :title="t('Groups overview')">
      <BaseButton
        :label="t('Back to group list')"
        :route="listRoute"
        icon="back"
        only-icon
        type="tertiary-alternative-text"
      />
      <BaseButton
        :label="t('CSV export')"
        icon="file-delimited-outline"
        only-icon
        type="primary-text"
        @click="download(data.csvExportUrl)"
      />
      <BaseButton
        :label="t('Excel export')"
        icon="file-excel"
        only-icon
        type="primary-text"
        @click="download(data.xlsxExportUrl)"
      />
      <BaseButton
        :label="t('Export to PDF')"
        icon="file-pdf"
        only-icon
        type="primary-text"
        @click="download(data.pdfExportUrl)"
      />
    </SectionHeader>

    <form
      class="flex flex-wrap items-start gap-4"
      @submit.prevent="load"
    >
      <div class="w-full md:max-w-md md:flex-1">
        <BaseInputText
          id="course-group-overview-search"
          v-model="search"
          :label="t('Search')"
          name="search"
        />
      </div>
      <BaseButton
        :is-loading="loading"
        :label="t('Search')"
        icon="search"
        is-submit
        type="primary"
      />
    </form>

    <BaseTable
      :is-loading="loading"
      :text-for-empty="t('No groups found')"
      :total-items="data.groups.length"
      :values="data.groups"
      data-key="id"
    >
      <Column
        field="title"
        :header="t('Group name')"
      />
      <Column
        field="category"
        :header="t('Category')"
      >
        <template #body="{ data: item }">
          {{ item.category || "-" }}
        </template>
      </Column>
      <Column :header="t('Tutors')">
        <template #body="{ data: item }">
          {{ item.tutors.length ? item.tutors.join(", ") : "-" }}
        </template>
      </Column>
      <Column :header="t('Group members')">
        <template #body="{ data: item }">
          {{ item.members.length ? item.members.join(", ") : "-" }}
        </template>
      </Column>
    </BaseTable>
  </section>
</template>

<script setup>
import { computed, onMounted, reactive, ref } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute } from "vue-router"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import courseGroupService from "../../services/courseGroupService"
import { useRouteCourseContext } from "../../composables/useRouteCourseContext"
import { useNotification } from "../../composables/notification"

const { t } = useI18n()
const { showErrorNotification } = useNotification()
const route = useRoute()
const { cid, sid, contextQuery } = useRouteCourseContext()
const loading = ref(false)
const search = ref("")
const data = reactive({ groups: [], csvExportUrl: "", xlsxExportUrl: "", pdfExportUrl: "" })
const listRoute = computed(() => ({
  name: "CourseUserGroups",
  params: route.params,
  query: { ...contextQuery.value, gid: 0 },
}))

async function load() {
  loading.value = true
  try {
    Object.assign(data, await courseGroupService.getOverview({ cid: cid.value, sid: sid.value, search: search.value }))
  } catch (error) {
    console.error("[CourseGroup] Failed to load group overview", error)
    showErrorNotification(error?.response?.data?.detail || error?.message || t("An error occurred"))
  } finally {
    loading.value = false
  }
}

function download(url) {
  if (url) window.location.assign(url)
}

onMounted(load)
</script>
