<template>
  <div class="flex flex-col gap-4">
    <SectionHeader
      :title="t('Edit a course request')"
      :show-student-view-button="false"
    >
      <BaseButton
        :label="t('Back')"
        :route="backRoute"
        icon="back"
        only-icon
        size="small"
        type="tertiary-alternative-text"
        :disabled="busy"
      />
    </SectionHeader>
    <p
      v-if="loading"
      role="status"
    >
      {{ t("Loading...") }}
    </p>
    <Message
      v-if="failed"
      severity="error"
      :closable="false"
      >{{ t("An error occurred") }}</Message
    >
    <Message
      v-if="data?.enabled === false"
      severity="warn"
      :closable="false"
    >
      {{ disabledMessage }}
      <a
        class="text-primary underline"
        href="/admin/settings/search_settings?keyword=course_validation"
        >{{ t("Courses validation") }}</a
      >
    </Message>
    <form
      v-if="item"
      ref="form"
      class="flex flex-col gap-4"
      @submit.prevent="perform('save')"
    >
      <Message
        v-if="data.categoryUnavailable && item.categoryId === -1"
        severity="warn"
        :closable="false"
        >{{ t("Invalid course category.") }}</Message
      >
      <BaseInputText
        id="course-request-title"
        v-model="item.title"
        name="title"
        :label="t('Course name')"
        :disabled="busy || uncertain"
        required
        maxlength="250"
      />
      <BaseSelect
        id="course-request-category"
        v-model="item.categoryId"
        name="categoryId"
        :label="t('Category')"
        :options="data.categories"
        :disabled="busy || uncertain"
        filter
      />
      <BaseInputText
        id="course-request-code"
        v-model="item.code"
        name="code"
        :label="t('Course code')"
        :disabled="busy || uncertain"
        required
        maxlength="40"
      />
      <BaseInputText
        id="course-request-trainer"
        :model-value="item.trainer"
        name="trainer"
        :label="t('Trainer')"
        disabled
      />
      <BaseTextArea
        id="course-request-description"
        v-model="item.description"
        name="description"
        :label="t('Description')"
        :disabled="busy || uncertain"
        required
        rows="4"
        maxlength="10000"
      />
      <BaseTextArea
        id="course-request-objectives"
        v-model="item.objectives"
        name="objectives"
        :label="t('Objectives')"
        :disabled="busy || uncertain"
        required
        rows="4"
        maxlength="10000"
      />
      <BaseTextArea
        id="course-request-audience"
        v-model="item.audience"
        name="audience"
        :label="t('Target audience')"
        :disabled="busy || uncertain"
        required
        rows="4"
        maxlength="10000"
      />
      <BaseSelect
        id="course-request-language"
        v-model="item.language"
        name="language"
        :label="t('Language')"
        :options="data.languages"
        :disabled="busy || uncertain"
        required
        filter
      />
      <BaseCheckbox
        id="course-request-demo"
        v-model="item.demo"
        name="demo"
        :label="t('Fill with demo content')"
        :disabled="busy || uncertain"
      />
      <div class="flex flex-wrap justify-end gap-2">
        <BaseButton
          :label="t('Cancel')"
          :route="backRoute"
          icon="close"
          type="tertiary-alternative"
          :disabled="busy"
        />
        <BaseButton
          :label="t('Save')"
          icon="save"
          type="secondary"
          is-submit
          :disabled="busy || uncertain"
        />
        <BaseButton
          v-if="item.status !== 1"
          :label="t('Accept')"
          icon="check"
          type="success"
          :disabled="busy || uncertain"
          @click="confirmAction('accept')"
        />
        <BaseButton
          v-if="item.status === 0"
          :label="t('Reject')"
          icon="close"
          type="danger"
          :disabled="busy || uncertain"
          @click="confirmAction('reject')"
        />
        <BaseButton
          v-if="item.status !== 1 && item.info === 0"
          :label="t('Ask for additional information')"
          icon="information"
          type="primary"
          :disabled="busy || uncertain"
          @click="confirmAction('info')"
        />
      </div>
      <Message
        v-if="uncertain"
        severity="warn"
        :closable="false"
      >
        {{ t("An error occurred") }}
        <BaseButton
          :label="t('Refresh')"
          icon="refresh"
          type="primary"
          @click="load"
        />
      </Message>
    </form>
  </div>
</template>

<script setup>
import { computed, ref, watch } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute, useRouter } from "vue-router"
import Message from "primevue/message"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseCheckbox from "../../components/basecomponents/BaseCheckbox.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseSelect from "../../components/basecomponents/BaseSelect.vue"
import BaseTextArea from "../../components/basecomponents/BaseTextArea.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import { useConfirmation } from "../../composables/useConfirmation"
import { useNotification } from "../../composables/notification"
import baseService from "../../services/baseService"

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const { requireConfirmation } = useConfirmation()
const { showSuccessNotification, showErrorNotification } = useNotification()
const context = { cid: 0, sid: 0, gid: 0 }
const requestConfig = { skipCourseContext: true }
const names = ["AdminCourseRequestsPending", "AdminCourseRequestsAccepted", "AdminCourseRequestsRejected"]
const labels = {
  accept: "Accept this course",
  reject: "Reject this course request",
  info: "Ask for additional information",
}
const disabledMessage = computed(() =>
  t(
    'The "Course validation" feature is not enabled at the moment. In order to use this feature, please, enable it by using the  %s setting.',
  ).replace("%s", t("Courses validation")),
)
const data = ref(null)
const item = ref(null)
const form = ref(null)
const loading = ref(false)
const failed = ref(false)
const busy = ref(false)
const uncertain = ref(false)
const backRoute = computed(() => ({ name: names[item.value?.status] || names[0] }))
let loadSequence = 0
async function load() {
  const sequence = ++loadSequence
  loading.value = true
  failed.value = false
  item.value = null
  data.value = null
  try {
    const result = await baseService.get(`/admin/course-request-data/${route.params.id}`, context, requestConfig)
    if (sequence !== loadSequence) return
    data.value = result
    item.value = result.item || null
    uncertain.value = false
  } catch (error) {
    if (sequence !== loadSequence) return
    failed.value = true
    showErrorNotification(error)
  } finally {
    if (sequence === loadSequence) loading.value = false
  }
}
function confirmAction(action) {
  if (!form.value?.reportValidity() || busy.value || uncertain.value) return
  const current = item.value
  requireConfirmation({
    message: `${t(labels[action])}: ${current.code}?`,
    accept: () => {
      if (item.value === current) return perform(action)
    },
  })
}
async function perform(action) {
  if (busy.value || uncertain.value || !item.value || !form.value?.reportValidity()) return
  busy.value = true
  const current = item.value
  const payload = new URLSearchParams({
    action,
    status: String(current.status),
    edit: "1",
    code: current.code,
    title: current.title,
    categoryId: String(current.categoryId),
    language: current.language,
    description: current.description,
    objectives: current.objectives,
    audience: current.audience,
    demo: current.demo ? "1" : "0",
  })
  payload.append("ids[]", String(current.id))
  try {
    const result = await baseService.post(
      "/admin/course-request-data/action",
      payload,
      {},
      { ...requestConfig, params: context },
    )
    showSuccessNotification(result.message)
    await router.push(backRoute.value)
  } catch (error) {
    // Save+action may have persisted edits even if the later action failed.
    // Require a fresh read after conflict or an uncertain network/server result.
    uncertain.value = !error?.response || error.response.status === 409 || error.response.status >= 500
    showErrorNotification(error)
  } finally {
    busy.value = false
  }
}
watch(() => route.params.id, load, { immediate: true })
</script>
