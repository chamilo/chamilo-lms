<template>
  <div data-testid="assignment-others">
    <SectionHeader
      :show-student-view-button="false"
      :title="assignment?.title || t('Others')"
    >
      <BaseButton
        :label="t('Back')"
        icon="back"
        only-icon
        type="tertiary-alternative-text"
        @click="router.push({ name: 'AssignmentsList', params: { node: route.params.node }, query: courseQuery })"
      />
    </SectionHeader>

    <div
      v-if="assignment?.description"
      class="prose mb-4 max-w-none text-gray-90"
      dir="auto"
      v-html="assignment.description"
    />

    <BaseTable
      v-model:rows="itemsPerPage"
      :is-loading="loading"
      :sort-field="sort.field"
      :sort-order="sort.order"
      :total-items="total"
      :values="submissions"
      data-key="id"
      lazy
      @page="onPage"
      @sort="onSort"
    >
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
        :header="t('Title')"
        field="title"
        sortable
      />
      <Column
        v-if="assignment?.maximumScore > 0"
        :header="t('Score')"
        field="score"
        sortable
      >
        <template #body="{ data }">
          <span v-if="data.score === null">-</span>
          <span v-else>{{ data.score }} / {{ assignment.maximumScore }}</span>
        </template>
      </Column>
      <Column
        :header="t('Date')"
        field="sentDate"
        sortable
      >
        <template #body="{ data }">
          <BaseTag
            v-if="data.late"
            :label="t('Expired')"
            type="danger"
          />
          {{ abbreviatedDatetime(data.sentDate) }}
        </template>
      </Column>
      <Column
        v-if="assignment?.maximumScore > 0"
        :header="t('Status')"
        field="reviewed"
        sortable
      >
        <template #body="{ data }">
          <BaseTag
            :label="data.reviewed ? t('Reviewed') : t('Not reviewed')"
            :type="data.reviewed ? 'success' : 'warning'"
          />
        </template>
      </Column>
      <Column :header="t('Actions')">
        <template #body="{ data }">
          <div class="flex gap-2">
            <BaseButton
              :label="t('View')"
              icon="eye-on"
              only-icon
              size="small"
              type="primary-text"
              @click="openSubmission(data)"
            />
            <BaseButton
              v-if="data.hasFile"
              :label="t('Download')"
              :to-url="assignmentService.getSubmissionDownloadUrl(data.id)"
              icon="download"
              only-icon
              size="small"
              type="primary-text"
            />
          </div>
        </template>
      </Column>
    </BaseTable>

    <CorrectAndRateModal
      v-if="openedSubmission"
      v-model="dialogVisible"
      :item="openedSubmission"
      @comment-sent="loadSubmissions"
    />
  </div>
</template>

<script setup>
import { nextTick, ref, watch } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute, useRouter } from "vue-router"
import Column from "primevue/column"
import CorrectAndRateModal from "../../components/assignments/CorrectAndRateModal.vue"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import BaseTag from "../../components/basecomponents/BaseTag.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import { useFormatDate } from "../../composables/formatDate"
import { useNotification } from "../../composables/notification"
import assignmentService from "../../services/assignmentService"
import { getCourseContext } from "../../utils/courseContext"

// What the other learners handed in, when the course shows the new submissions to everybody.
const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const { abbreviatedDatetime } = useFormatDate()
const { showErrorNotification } = useNotification()

const { cid, sid, gid } = getCourseContext()
const courseQuery = { cid, sid: sid || 0, gid: gid || 0 }
const assignmentId = Number(route.params.id)

const assignment = ref(null)
const submissions = ref([])
const total = ref(0)
const loading = ref(false)
const page = ref(1)
const itemsPerPage = ref(null)
const sort = ref({ field: "firstname", order: 1 })
const openedSubmission = ref(null)
const dialogVisible = ref(false)

async function loadSubmissions() {
  loading.value = true
  try {
    const response = await assignmentService.getSubmissionsOfOthers(assignmentId, {
      page: page.value,
      itemsPerPage: itemsPerPage.value,
      sort: sort.value.field,
      direction: sort.value.order === -1 ? "desc" : "asc",
    })
    assignment.value = response.assignment
    submissions.value = response.items
    total.value = response.total
  } catch (error) {
    showErrorNotification(error)
  } finally {
    loading.value = false
  }
}

function onPage(event) {
  page.value = event.page + 1
  itemsPerPage.value = event.rows
}

function onSort(event) {
  page.value = 1
  sort.value = { field: event.sortField || "firstname", order: event.sortOrder || 1 }
}

async function openSubmission({ id }) {
  try {
    openedSubmission.value = await assignmentService.getPublication(id, courseQuery)
    // The dialog loads its content when it goes from closed to open.
    await nextTick()
    dialogVisible.value = true
  } catch (error) {
    showErrorNotification(error)
  }
}

// The table sets its number of rows once it is ready.
watch(
  [page, itemsPerPage, sort],
  () => {
    if (itemsPerPage.value) loadSubmissions()
  },
  { immediate: true },
)
</script>
