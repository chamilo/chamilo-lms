<template>
  <SectionHeader :title="t('Assignments')" />

  <BaseToolbar>
    <template #start>
      <BaseButton
        v-if="isTeacherUI"
        icon="folder-plus"
        size="normal"
        @click="goToNewAssignment"
        type="tertiary-alternative"
        :label="t('Create Assignment')"
        :onlyIcon="true"
      />
      <BaseButton
        v-if="isTeacherUI"
        icon="account"
        size="normal"
        @click="openProgressDialog"
        type="tertiary-alternative"
        :label="t('Student progress')"
        :onlyIcon="true"
      />
    </template>
  </BaseToolbar>

  <component
    :is="componentToShow"
    :isAllowedToEdit="isAllowedToEdit"
    @select-assignment="onSelectAssignment"
  />

  <BaseDialog
    v-model:is-visible="isDialogVisible"
    :title="t('Student progress')"
    :style="{ width: '40rem' }"
    :close-label="t('Close')"
  >
    <BaseTable
      :is-loading="loadingProgress"
      :text-for-empty="loadingProgress ? t('Loading...') : t('No data available')"
      :total-items="studentProgress.length"
      :values="studentProgress"
      data-key="id"
    >
      <Column :header="t('Learners')">
        <template #body="{ data }">{{ data.firstname }} {{ data.lastname }}</template>
      </Column>
      <Column :header="t('Assignments')">
        <template #body="{ data }">{{ data.submissions }} / {{ data.totalAssignments }}</template>
      </Column>
    </BaseTable>
  </BaseDialog>
</template>

<script setup>
import TeacherAssignmentList from "../../components/assignments/TeacherAssignmentList.vue"
import StudentAssignmentList from "../../components/assignments/StudentAssignmentList.vue"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import BaseToolbar from "../../components/basecomponents/BaseToolbar.vue"
import BaseDialog from "../../components/basecomponents/BaseDialog.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import { useI18n } from "vue-i18n"
import { useRoute, useRouter } from "vue-router"
import { ref, computed } from "vue"
import { useSecurityStore } from "../../store/securityStore"
import { usePlatformConfig } from "../../store/platformConfig"
import { useIsAllowedToEdit } from "../../composables/userPermissions"
import { useNotification } from "../../composables/notification"
import assignmentService from "../../services/assignmentService"

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const securityStore = useSecurityStore()
const platformConfigStore = usePlatformConfig()
const { showErrorNotification } = useNotification()

const { isAllowedToEdit } = useIsAllowedToEdit({ tutor: true, coach: true, sessionCoach: true })

const isTeacherUI = computed(
  () => (securityStore.isCourseAdmin || securityStore.isTeacher) && !platformConfigStore.isStudentViewActive,
)

const componentToShow = computed(() => (isTeacherUI.value ? TeacherAssignmentList : StudentAssignmentList))

const selectedAssignmentId = ref(null)
const isDialogVisible = ref(false)
const loadingProgress = ref(false)
const studentProgress = ref([])

function goToNewAssignment() {
  router.push({
    name: "AssignmentsCreate",
    query: route.query,
  })
}

function onSelectAssignment(assignmentId) {
  selectedAssignmentId.value = assignmentId
}

async function openProgressDialog() {
  if (!isTeacherUI.value) return

  try {
    isDialogVisible.value = true
    loadingProgress.value = true

    const result = await assignmentService.getStudentProgress(route.query)
    studentProgress.value = Array.isArray(result["hydra:member"]) ? result["hydra:member"] : []
  } catch (error) {
    isDialogVisible.value = false
    showErrorNotification(error)
  } finally {
    loadingProgress.value = false
  }
}
</script>
