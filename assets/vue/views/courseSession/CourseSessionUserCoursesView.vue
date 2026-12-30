<template>
  <section class="space-y-6">
    <SectionHeader :title="user.fullname || user.username || t('Session overview')">
      <BaseButton
        :label="t('Session overview')"
        :route="buildOverviewRoute()"
        icon="back"
        only-icon
        type="tertiary-alternative-text"
      />
    </SectionHeader>

    <div
      v-if="loading"
      class="py-6 text-center text-gray-90"
    >
      {{ t("Loading") }}
    </div>

    <form
      v-else
      class="space-y-6"
      @submit.prevent="save"
    >
      <p class="text-gray-90">{{ sessionTitle }}</p>

      <BaseMessage type="warning">
        {{ t("Select the courses that this user must not be able to access in this session.") }}
      </BaseMessage>

      <div
        v-if="courses.length === 0"
        class="text-gray-90"
      >
        {{ t("No courses found") }}
      </div>

      <div v-else>
        <BaseCheckbox
          v-for="course in courses"
          :id="`avoided-course-${course.id}`"
          :key="course.id"
          v-model="avoidedCourseIds"
          :label="`${course.title} (${course.code})`"
          :value="course.id"
          name="avoided_course_ids[]"
        />
      </div>

      <div class="flex flex-wrap justify-end gap-2">
        <BaseButton
          :label="t('Cancel')"
          :route="buildOverviewRoute()"
          icon="close"
          type="tertiary-alternative"
        />
        <BaseButton
          :disabled="courses.length === 0"
          :is-loading="saving"
          :label="t('Save')"
          icon="save"
          is-submit
          type="success"
        />
      </div>
    </form>
  </section>
</template>

<script setup>
import { onMounted, ref } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute } from "vue-router"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import BaseCheckbox from "../../components/basecomponents/BaseCheckbox.vue"
import BaseMessage from "../../components/basecomponents/BaseMessage.vue"
import courseSessionService from "../../services/courseSessionService"
import { useNotification } from "../../composables/notification"

const { t } = useI18n()
const { showErrorNotification, showSuccessNotification, showWarningNotification } = useNotification()
const route = useRoute()

const sessionId = Number(route.params.sessionId)
const userId = Number(route.params.userId)
const loading = ref(false)
const saving = ref(false)
const sessionTitle = ref("")
const user = ref({})
const courses = ref([])
const avoidedCourseIds = ref([])

async function loadData() {
  loading.value = true

  try {
    const response = await courseSessionService.getUserCourses(sessionId, userId)
    sessionTitle.value = response.sessionTitle || ""
    user.value = response.user || {}
    courses.value = response.courses || []
    avoidedCourseIds.value = courses.value.filter((course) => course.avoided).map((course) => course.id)
  } catch (error) {
    console.error("[CourseSession] Failed to load user course restrictions", error)
    showErrorNotification(error?.response?.data?.detail || error?.message || t("An error occurred"))
  } finally {
    loading.value = false
  }
}

function buildOverviewRoute() {
  return { name: "CourseSessionOverview", params: { sessionId }, query: { ...route.query } }
}

async function save() {
  if (courses.value.length > 0 && avoidedCourseIds.value.length === courses.value.length) {
    showWarningNotification(
      t("A user cannot be blocked from every course in the session. Unsubscribe the user instead."),
    )
    return
  }

  saving.value = true

  try {
    const response = await courseSessionService.updateUserCourses(sessionId, userId, avoidedCourseIds.value)
    showSuccessNotification(response.message ? t(response.message) : t("Update successful"))
    await loadData()
  } catch (error) {
    console.error("[CourseSession] Failed to update user course restrictions", error)
    showErrorNotification(error?.response?.data?.detail || error?.message || t("An error occurred"))
  } finally {
    saving.value = false
  }
}

onMounted(loadData)
</script>
