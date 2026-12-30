<template>
  <div>
    <div class="discussions-header relative">
      <BaseButton
        :label="t('Create thread')"
        class="create-thread-btn absolute end-0"
        icon="add-topic"
        type="success"
        @click="openCreateThreadDialog"
      />
    </div>
    <div
      v-for="discussion in discussions"
      :key="discussion.id"
    >
      <div
        class="discussion-item"
        @click="selectDiscussion(discussion)"
      >
        <div class="discussion-content">
          <div class="discussion-title">{{ discussion.title }}</div>
          <div class="discussion-details">
            <i class="mdi mdi-message-reply-text icon"></i>
            <span>{{ discussion.repliesCount }} {{ t("Replies") }}</span>
            <i class="mdi mdi-clock-outline icon"></i>
            <span>{{ t("Created") }} {{ relativeDatetime(discussion.sendDate) }}</span>
          </div>
        </div>
        <div class="discussion-author">
          <div class="author-avatar">
            <img
              v-if="discussion.sender.illustrationUrl"
              :src="discussion.sender.illustrationUrl"
              :alt="t('Author avatar')"
            />
            <i
              v-else
              class="mdi mdi-account-circle-outline"
            ></i>
          </div>
          <div class="author-name mt-4">{{ discussion.sender.username }}</div>
        </div>
      </div>
    </div>
  </div>

  <Dialog
    v-model:visible="showCreateThreadDialog"
    closable
    :header="t('Create thread')"
    modal
  >
    <form @submit.prevent="handleSubmit">
      <BaseInputText
        id="title"
        v-model="title"
        :is-invalid="titleError"
        :label="t('Title')"
      />
      <BaseTinyEditor
        v-model="message"
        editor-id="messageEditor"
        :title="t('Message')"
      />
      <BaseFileUploadMultiple
        v-model="files"
        accept="image/png, image/jpeg"
        :label="t('Add files')"
      />
      <BaseButton
        class="mt-8"
        icon="save"
        :is-loading="isSending"
        :label="t('Send message')"
        type="button"
        @click="handleSubmit"
      />
    </form>
  </Dialog>
</template>

<script setup>
import { onMounted, reactive, ref, toRefs } from "vue"
import { useRoute, useRouter } from "vue-router"
import socialService from "../../services/socialService"
import usergroupService from "../../services/usergroupService"
import { useI18n } from "vue-i18n"
import { useFormatDate } from "../../composables/formatDate"
import { useSocialInfo } from "../../composables/useSocialInfo"
import { useNotification } from "../../composables/notification"
import BaseButton from "../basecomponents/BaseButton.vue"
import BaseInputText from "../basecomponents/BaseInputText.vue"
import BaseFileUploadMultiple from "../basecomponents/BaseFileUploadMultiple.vue"
import BaseTinyEditor from "../basecomponents/BaseTinyEditor.vue"

const route = useRoute()
const discussions = ref([])
const groupId = ref(route.params.group_id)
const { t } = useI18n()
const { relativeDatetime } = useFormatDate()
const { user } = useSocialInfo()
const { showSuccessNotification, showErrorNotification } = useNotification()
const router = useRouter()

function selectDiscussion(discussion) {
  router.push({
    name: "UserGroupDiscussions",
    params: {
      group_id: groupId.value,
      discussion_id: discussion.id,
    },
  })
}

const state = reactive({
  showCreateThreadDialog: false,
  title: "",
  message: "",
  files: [],
  titleError: false,
  isSending: false,
})
const { showCreateThreadDialog, title, message, files, titleError, isSending } = toRefs(state)

function openCreateThreadDialog() {
  title.value = ""
  message.value = ""
  files.value = []
  titleError.value = false
  showCreateThreadDialog.value = true
}

async function handleSubmit() {
  if (isSending.value) {
    return
  }
  if (title.value.trim() === "") {
    titleError.value = true
    return
  }

  const filesArray = files.value
  const formData = new FormData()
  formData.append("action", "add_message_group")
  formData.append("title", title.value)
  formData.append("content", message.value)
  formData.append("userId", user.value.id)
  formData.append("groupId", groupId.value)
  for (let i = 0; i < filesArray.length; i++) {
    formData.append("files[]", filesArray[i])
  }

  isSending.value = true
  try {
    await socialService.groupAction(formData)
    showCreateThreadDialog.value = false
    showSuccessNotification(t("Message Sent"))
    await loadDiscussions()
  } catch (error) {
    showErrorNotification(error)
  } finally {
    isSending.value = false
  }
}

async function loadDiscussions() {
  if (groupId.value) {
    try {
      const { items } = await usergroupService.getMessages(groupId.value)
      discussions.value = items
    } catch (error) {
      console.error("Error fetching discussions:", error)
      discussions.value = []
    }
  }
}

onMounted(loadDiscussions)
</script>
