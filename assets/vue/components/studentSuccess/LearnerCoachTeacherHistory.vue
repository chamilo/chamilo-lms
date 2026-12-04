<template>
  <BaseDialog v-model:is-visible="visible" :title="t('Learner-requested analyses')" :close-label="t('Close')">
    <p v-if="loading" role="status">{{ t("Loading") }}</p>
    <Message v-if="error" severity="warn" :closable="false">{{ t("Personal analyses are not enabled in this course.") }}</Message>
    <p v-if="!loading && !error && !items.length">{{ t("No results found") }}</p>
    <div class="flex max-w-3xl flex-col gap-3">
      <LearnerCoachResult v-for="item in items" :key="item.id" :item="item" />
    </div>
    <div class="mt-4 flex gap-2">
      <BaseButton :label="t('Previous')" type="secondary" :disabled="loading || page <= 1" @click="page--" />
      <BaseButton :label="t('Next')" type="secondary" :disabled="loading || !hasNext" @click="page++" />
    </div>
  </BaseDialog>
</template>

<script setup>
import { ref, watch } from "vue"
import { useI18n } from "vue-i18n"
import Message from "primevue/message"
import BaseDialog from "../basecomponents/BaseDialog.vue"
import BaseButton from "../basecomponents/BaseButton.vue"
import LearnerCoachResult from "./LearnerCoachResult.vue"
import learnerCoachService from "../../services/learnerCoachService"

const props = defineProps({ courseId: { type: Number, required: true }, sessionId: { type: Number, default: 0 }, userId: { type: Number, default: 0 } })
const visible = defineModel("visible", { type: Boolean, required: true })
const { t } = useI18n()
const items = ref([])
const loading = ref(false)
const error = ref(false)
const page = ref(1)
const hasNext = ref(false)
let generation = 0
watch(() => [visible.value, props.courseId, props.sessionId, props.userId], () => { page.value = 1 })
watch(() => [visible.value, props.courseId, props.sessionId, props.userId, page.value], async () => {
  const token = ++generation
  items.value = []
  hasNext.value = false
  loading.value = false
  error.value = false
  if (!visible.value || !props.userId) return
  loading.value = true
  try {
    const data = await learnerCoachService.teacherHistory(props.courseId, props.sessionId, props.userId, page.value)
    if (token === generation) {
      items.value = data.items
      hasNext.value = data.hasNext
    }
  } catch {
    if (token === generation) error.value = true
  } finally {
    if (token === generation) loading.value = false
  }
}, { immediate: true })
</script>
