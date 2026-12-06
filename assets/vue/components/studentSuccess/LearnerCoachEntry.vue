<template>
  <div
    v-if="available"
    class="flex flex-wrap items-center gap-2"
  >
    <BaseButton
      v-if="!teacher"
      :label="t('My learning coach')"
      icon="robot"
      type="primary"
      :route="{ name: 'StudentSuccessLearner', query: { cid: courseId, sid: sessionId, gid: 0 } }"
    />
    <BaseButton
      v-else-if="!prepared"
      :label="t('Prepare this course for learner analyses')"
      icon="robot"
      type="primary"
      :disabled="busy"
      @click="prepare"
    />
    <p
      v-if="teacher && prepared"
      class="text-sm"
    >
      {{ t("This course is prepared for learner analyses.") }}
    </p>
    <p
      v-if="busy"
      role="status"
      aria-live="polite"
    >
      {{ t("Loading") }}
    </p>
    <p
      v-if="error"
      role="alert"
    >
      {{ t("The analysis could not be completed. Please try again later.") }}
    </p>
  </div>
</template>

<script setup>
import { ref, watch, onBeforeUnmount } from "vue"
import { useI18n } from "vue-i18n"
import BaseButton from "../basecomponents/BaseButton.vue"
import learnerCoachService from "../../services/learnerCoachService"

const props = defineProps({
  courseId: { type: Number, required: true },
  sessionId: { type: Number, default: 0 },
  studentView: { type: Boolean, default: false },
})
const { t } = useI18n()
const available = ref(false)
const teacher = ref(false)
const prepared = ref(false)
const busy = ref(false)
const error = ref(false)
let generation = 0

async function load() {
  const token = ++generation
  available.value = false
  teacher.value = false
  prepared.value = false
  busy.value = false
  error.value = false
  try {
    const status = await learnerCoachService.entryStatus(props.courseId, props.sessionId, props.studentView)
    if (token === generation) {
      teacher.value = status.teacher === true
      available.value = status.enabled === true
      prepared.value = status.courseAnalysisAvailable === true
    }
  } catch {
    // Do not advertise an unavailable action.
  }
}

async function prepare() {
  if (!available.value || !teacher.value || busy.value) return

  const token = generation
  busy.value = true
  error.value = false
  try {
    const data = await learnerCoachService.prepare(props.courseId, props.sessionId)
    if (token === generation) prepared.value = data.courseAnalysisAvailable === true
  } catch {
    if (token === generation) error.value = true
  } finally {
    if (token === generation) busy.value = false
  }
}
watch(() => [props.courseId, props.sessionId, props.studentView], load, { immediate: true })
onBeforeUnmount(() => {
  ++generation
})
</script>
