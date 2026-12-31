<template>
  <div>
    <SectionHeader
      :show-student-view-button="false"
      :title="t('Edit assignment')"
    >
      <BaseButton
        :label="t('Back')"
        icon="back"
        only-icon
        type="tertiary-alternative-text"
        @click="goBack"
      />
    </SectionHeader>

    <AssignmentsForm
      v-if="!loadFailed"
      :default-assignment="assignment"
      :is-form-loading="isFormLoading"
      @submit="onSubmit"
    />
  </div>
</template>

<script setup>
import { ref, onMounted } from "vue"
import { useRoute, useRouter } from "vue-router"
import { useI18n } from "vue-i18n"
import AssignmentsForm from "../../components/assignments/AssignmentsForm.vue"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import assignmentService from "../../services/assignmentService"
import { useNotification } from "../../composables/notification"
import { getCourseContext } from "../../utils/courseContext"

const route = useRoute()
const router = useRouter()
const { t } = useI18n()
const notification = useNotification()
const { cid, sid, gid } = getCourseContext()

const assignment = ref(null)
const isFormLoading = ref(true)
const loadFailed = ref(false)

function normalizeRouteId(raw) {
  if (raw === null || raw === undefined) return ""
  return typeof raw === "string" ? decodeURIComponent(raw) : String(raw)
}

function extractNumericId(idOrIri) {
  const s = normalizeRouteId(idOrIri)
  const last = s.split("/").filter(Boolean).pop()
  const n = Number(last)
  return Number.isFinite(n) ? n : null
}

const assignmentIdRaw = route.params.id
const assignmentId = extractNumericId(assignmentIdRaw)

const learningPathId = Number(route.query.lp_id || 0)
const isLearningPathContext = "learnpath" === String(route.query.origin || "").toLowerCase() && learningPathId > 0

function buildLearningPathBuilderRoute() {
  const query = { ...route.query }
  delete query.action
  delete query.create
  delete query.content
  delete query.lpItemId

  return {
    name: "LpBuilder",
    params: {
      node: Number(route.query.node || route.params.node || 0),
      lpId: learningPathId,
    },
    query,
  }
}

function buildCidParams() {
  return {
    cid,
    ...(sid ? { sid } : {}),
    ...(gid ? { gid } : {}),
  }
}

onMounted(async () => {
  try {
    assignment.value = await assignmentService.getAssignmentMetadata(assignmentId, cid, sid, gid)
  } catch (e) {
    loadFailed.value = true
    notification.showErrorNotification(e)
  } finally {
    isFormLoading.value = false
  }
})

async function onSubmit(publicationStudent, extraFiles) {
  isFormLoading.value = true

  try {
    await assignmentService.updatePublication(assignmentId, publicationStudent, buildCidParams())
    await assignmentService.saveExtraFiles(assignmentId, extraFiles)

    notification.showSuccessNotification(t("Assignment updated"))
    goBack()
  } catch (e) {
    notification.showErrorNotification(e)
  } finally {
    isFormLoading.value = false
  }
}

function goBack() {
  if (isLearningPathContext) {
    return router.push(buildLearningPathBuilderRoute())
  }

  if (route.query.from === "AssignmentDetail") {
    router.push({
      name: "AssignmentDetail",
      params: {
        id: assignmentId,
        node: route.query.node,
      },
      query: buildCidParams(),
    })
    return
  }

  router.push({
    name: "AssignmentsList",
    query: buildCidParams(),
  })
}
</script>
