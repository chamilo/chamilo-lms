<template>
  <div>
    <SectionHeader :title="t('Create thread')" />

    <BaseToolbar class="mb-4">
      <BaseButton
        :label="t('Back to threads')"
        :route="{ name: 'ForumThreadList', params: { node: parentId, forumId }, query: route.query }"
        icon="back"
        only-icon
        size="small"
        type="tertiary-alternative"
      />
    </BaseToolbar>

    <BaseMessage
      v-if="forumAvailabilityMessage"
      class="mb-4"
      type="warning"
    >
      {{ forumAvailabilityMessage }}
    </BaseMessage>

    <form
      novalidate
      @submit.prevent="submitThread"
    >
      <div class="flex flex-col gap-4">
        <BaseInputTextWithVuelidate
          id="forum-thread-title"
          v-model="form.title"
          :label="t('Thread title')"
          :vuelidate-property="v$.title"
          name="thread_title"
        />

        <BaseTinyEditor
          v-model="form.text"
          :error-text="v$.text.$errors[0]?.$message"
          :is-invalid="v$.text.$error"
          :title="t('Message')"
          show-required-marker
          editor-id="forum-thread-message"
        />

        <BaseAdvancedSettingsButton v-model="advancedSettingsVisible">
          <div class="flex flex-col gap-4">
            <BaseCheckbox
              v-if="isAllowedToEdit"
              id="forum-thread-sticky"
              v-model="form.threadSticky"
              :label="t('Sticky thread')"
              name="thread_sticky"
            />

            <BaseCheckbox
              v-if="isAllowedToEdit"
              id="forum-thread-grade-enabled"
              v-model="form.gradebookEnabled"
              :label="t('Grade this thread')"
              name="thread_qualify_gradebook"
            />

            <div
              v-if="isAllowedToEdit && form.gradebookEnabled"
              class="grid gap-4 md:grid-cols-2"
            >
              <BaseSelect
                v-if="1 !== gradebookCategoryOptions.length"
                id="forum-thread-gradebook-category"
                v-model="form.gradebookCategoryId"
                :is-invalid="v$.gradebookCategoryId.$error"
                :label="t('Select assessment')"
                :message-text="v$.gradebookCategoryId.$errors[0]?.$message"
                :options="gradebookCategoryOptions"
                name="category_id"
              />

              <BaseInputText
                id="forum-thread-grade-title"
                v-model="form.threadTitleQualify"
                :label="t('Column header in Competences Report')"
                name="calification_notebook_title"
              />

              <BaseInputText
                id="forum-thread-grade-max"
                v-model="form.threadQualifyMax"
                :error-text="v$.threadQualifyMax.$errors[0]?.$message"
                :is-invalid="v$.threadQualifyMax.$error"
                :label="t('Maximum score')"
                name="numeric_calification"
                form-submitted
                show-required-marker
                type="number"
              />

              <BaseInputText
                id="forum-thread-grade-weight"
                v-model="form.threadWeight"
                :error-text="v$.threadWeight.$errors[0]?.$message"
                :is-invalid="v$.threadWeight.$error"
                :label="t('Weight in Report')"
                name="weight_calification"
                form-submitted
                show-required-marker
                type="number"
              />
            </div>

            <BaseCheckbox
              v-if="isAllowedToEdit && form.gradebookEnabled"
              id="forum-thread-peer-qualify"
              v-model="form.threadPeerQualify"
              :label="t('Thread scored by peers')"
              name="thread_peer_qualify"
            />

            <BaseCheckbox
              v-if="showPostNotification"
              id="forum-thread-post-notification"
              v-model="form.postNotification"
              :label="t('Notify me by e-mail when somebody replies')"
              name="post_notification"
            />

            <BaseFileUploadMultiple
              v-if="allowAttachments"
              v-model="form.attachments"
              :label="t('Attach files')"
              name="thread_attachments"
              size="small"
            />
            <p
              v-else-if="forum"
              class="text-caption text-gray-90"
            >
              {{ t("Attachments are disabled for this forum") }}
            </p>
          </div>
        </BaseAdvancedSettingsButton>

        <div class="flex flex-wrap justify-end gap-2">
          <BaseButton
            :label="t('Cancel')"
            icon="back"
            :route="{ name: 'ForumThreadList', params: { node: parentId, forumId }, query: route.query }"
            type="tertiary-alternative"
          />
          <BaseButton
            :disabled="isSubmitting || !canSubmitThread"
            :is-loading="isSubmitting"
            :is-submit="true"
            :label="isSubmitting ? t('Saving') : t('Create thread')"
            icon="add-topic"
            type="success"
          />
        </div>
      </div>
    </form>
  </div>
</template>

<script setup>
import { computed, onMounted, reactive, ref, watch } from "vue"
import useVuelidate from "@vuelidate/core"
import { helpers, required } from "@vuelidate/validators"
import { useI18n } from "vue-i18n"
import { useRoute, useRouter } from "vue-router"
import BaseAdvancedSettingsButton from "../../components/basecomponents/BaseAdvancedSettingsButton.vue"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseCheckbox from "../../components/basecomponents/BaseCheckbox.vue"
import BaseFileUploadMultiple from "../../components/basecomponents/BaseFileUploadMultiple.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseInputTextWithVuelidate from "../../components/basecomponents/BaseInputTextWithVuelidate.vue"
import BaseMessage from "../../components/basecomponents/BaseMessage.vue"
import BaseSelect from "../../components/basecomponents/BaseSelect.vue"
import BaseTinyEditor from "../../components/basecomponents/BaseTinyEditor.vue"
import BaseToolbar from "../../components/basecomponents/BaseToolbar.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import { useNotification } from "../../composables/notification"
import { useCourseSettings } from "../../store/courseSettingStore"
import { useIsAllowedToEdit } from "../../composables/userPermissions"
import forumService from "../../services/forumService"

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const notifications = useNotification()
const courseSettingsStore = useCourseSettings()
const { isAllowedToEdit } = useIsAllowedToEdit({ coach: true, sessionCoach: true })

const forum = ref(null)
const gradebookCategories = ref([])
const showPostNotification = computed(() => !courseSettingsStore.isSettingEnabled("hide_forum_notifications"))
const isSubmitting = ref(false)
const advancedSettingsVisible = ref(false)
const form = reactive({
  title: "",
  text: "",
  threadSticky: false,
  postNotification: false,
  attachments: [],
  gradebookEnabled: false,
  gradebookCategoryId: null,
  threadTitleQualify: "",
  threadQualifyMax: "",
  threadWeight: "",
  threadPeerQualify: false,
})

const parentId = computed(() => Number(route.params.node || 0))
const forumId = computed(() => Number(route.params.forumId || 0))
const cid = computed(() => Number(route.query.cid || 0))
const sid = computed(() => Number(route.query.sid || 0))
const gid = computed(() => Number(route.query.gid || 0))
const baseQuery = computed(() => ({
  cid: cid.value || null,
  sid: sid.value || null,
  gid: gid.value || null,
}))
const allowAttachments = computed(() => 1 === Number(forum.value?.allowAttachments || 0))
const gradebookCategoryOptions = computed(() =>
  gradebookCategories.value.map((category) => ({
    label: category.title,
    value: Number(category.id || 0),
  })),
)
const forumAvailabilityStatus = computed(() => getForumAvailabilityStatus(forum.value))
const forumAvailabilityMessage = computed(() => {
  if ("not_started" === forumAvailabilityStatus.value) {
    return t("The forum is not open yet.")
  }

  if ("closed" === forumAvailabilityStatus.value) {
    return t("The forum is closed.")
  }

  if (!isAllowedToEdit.value && 0 !== Number(forum.value?.locked || 0)) {
    return t("The forum is locked.")
  }

  if (!isAllowedToEdit.value && (forum.value?.questionAnswer || 1 !== Number(forum.value?.allowNewThreads || 0))) {
    return t("New threads are not allowed in this forum.")
  }

  return ""
})
const canSubmitThread = computed(
  () =>
    isAllowedToEdit.value ||
    (!forum.value?.questionAnswer &&
      "open" === forumAvailabilityStatus.value &&
      0 === Number(forum.value?.locked || 0) &&
      1 === Number(forum.value?.allowNewThreads || 0)),
)

// The grading fields exist only when the thread is graded.
const rules = computed(() => ({
  title: { required: helpers.withMessage(t("Title is required"), required) },
  text: {
    required: helpers.withMessage(t("Message is required"), (value) => stripTags(value).trim().length > 0),
  },
  gradebookCategoryId: {
    selected: helpers.withMessage(t("Select assessment"), (value) => !form.gradebookEnabled || Boolean(value)),
  },
  threadQualifyMax: {
    positive: helpers.withMessage(
      t("Maximum score is required"),
      (value) => !form.gradebookEnabled || Number(value) > 0,
    ),
  },
  threadWeight: {
    positive: helpers.withMessage(t("Weight is required"), (value) => !form.gradebookEnabled || Number(value) > 0),
  },
}))
const v$ = useVuelidate(rules, form)

function getForumAvailabilityStatus(item) {
  if (!item) {
    return "open"
  }

  if (["open", "closed", "not_started"].includes(String(item.availabilityStatus || ""))) {
    return item.availabilityStatus
  }

  const now = Date.now()
  const startTime = item.startTime ? new Date(item.startTime).getTime() : 0
  if (startTime && startTime > now) {
    return "not_started"
  }

  const endTime = item.endTime ? new Date(item.endTime).getTime() : 0
  if (endTime && endTime < now) {
    return "closed"
  }

  return "open"
}

function stripTags(value) {
  const element = document.createElement("div")
  element.innerHTML = value || ""

  return element.textContent || element.innerText || ""
}

async function loadGradingOptions() {
  if (!isAllowedToEdit.value) {
    gradebookCategories.value = []

    return
  }

  try {
    const gradingOptions = await forumService.getGradingOptions(baseQuery.value)
    gradebookCategories.value = gradingOptions.categories || []
    if (!form.gradebookCategoryId && gradebookCategoryOptions.value.length) {
      form.gradebookCategoryId = gradebookCategoryOptions.value[0].value
    }
  } catch (error) {
    console.error("Error loading forum grading options:", error)
    gradebookCategories.value = []
    notifications.showErrorNotification(t("Could not retrieve thread grading"))
  }
}

async function loadInitialData() {
  try {
    forum.value = await forumService.getForum(forumId.value, baseQuery.value)
  } catch (error) {
    console.error("Error fetching forum:", error)
    notifications.showErrorNotification(t("Could not retrieve forums"))

    return
  }

  if (!showPostNotification.value) {
    form.postNotification = false
  }
  await loadGradingOptions()
}

async function submitThread() {
  if (!(await v$.value.$validate())) {
    // The grading fields are inside the advanced settings.
    if (v$.value.gradebookCategoryId.$error || v$.value.threadQualifyMax.$error || v$.value.threadWeight.$error) {
      advancedSettingsVisible.value = true
    }

    return
  }

  if (!canSubmitThread.value) {
    notifications.showWarningNotification(forumAvailabilityMessage.value || t("New threads are not allowed in this forum."))

    return
  }

  isSubmitting.value = true

  try {
    const response = await forumService.createThread(baseQuery.value, {
      forumId: forumId.value,
      title: form.title.trim(),
      text: form.text.trim(),
      threadSticky: isAllowedToEdit.value && form.threadSticky,
      postNotification: showPostNotification.value && form.postNotification,
      attachments: allowAttachments.value ? form.attachments : [],
      gradebookEnabled: isAllowedToEdit.value && form.gradebookEnabled,
      gradebookCategoryId: form.gradebookEnabled ? Number(form.gradebookCategoryId || 0) : null,
      threadTitleQualify: form.threadTitleQualify.trim(),
      threadQualifyMax: form.gradebookEnabled ? Number(form.threadQualifyMax || 0) : 0,
      threadWeight: form.gradebookEnabled ? Number(form.threadWeight || 0) : 0,
      threadPeerQualify: form.gradebookEnabled && form.threadPeerQualify,
    })

    if (response.requiresApproval) {
      notifications.showInfoNotification(t("Your message has to be approved before people can view it."))
      await router.push({ name: "ForumThreadList", params: { node: parentId.value, forumId: forumId.value }, query: route.query })

      return
    }

    notifications.showSuccessNotification(t("Thread created"))
    await router.push({
      name: "ForumPostList",
      params: { node: parentId.value, forumId: forumId.value, threadId: response.threadId },
      query: route.query,
    })
  } catch (error) {
    console.error("Error creating forum thread:", error)
    notifications.showErrorNotification(t("Could not create thread"))
    await loadInitialData()
  } finally {
    isSubmitting.value = false
  }
}

watch(
  isAllowedToEdit,
  async (allowed) => {
    if (allowed && 0 === gradebookCategories.value.length) {
      await loadGradingOptions()
    }
  },
)

onMounted(loadInitialData)
</script>
