<template>
  <MessageForm
    v-if="replyMessage"
    :content="replyMessage.content"
    :receivers-cc="replyMessage.receiversCc"
    :receivers-to="replyMessage.receiversTo"
    :title="replyMessage.title"
    @submit="onReplyMessageForm"
  />
  <Loading :visible="isLoading" />
</template>

<script setup>
import { ref } from "vue"
import MessageForm from "../../components/message/Form.vue"
import Loading from "../../components/Loading.vue"
import { useRoute, useRouter } from "vue-router"
import { MESSAGE_TYPE_INBOX } from "../../constants/entity/message"
import { useI18n } from "vue-i18n"
import { useSecurityStore } from "../../store/securityStore"
import { useNotification } from "../../composables/notification"
import { useFormatDate } from "../../composables/formatDate"
import { messageService } from "../../services/message"
import userService from "../../services/userService"
import { getResourceIri } from "../../utils/resourceIri"

const securityStore = useSecurityStore()
const route = useRoute()
const router = useRouter()

const { t } = useI18n()
const notification = useNotification()

const { abbreviatedDatetime } = useFormatDate()

let replyAll = "1" === route.query.all

const originalMessage = ref(null)
const originalSenderInfo = ref(null)

function filterReceiver(messageRelUser) {
  // Dont' add original sender.
  if (originalMessage.value.sender["@id"] === messageRelUser.receiver["@id"]) {
    return false
  }

  // Don't add the current user.
  if (securityStore.user["@id"] === messageRelUser.receiver["@id"]) {
    return false
  }

  return true
}

const isLoading = ref(true)

const replyMessage = ref({})

/**
 * Loads the message of the URL and its sender, and prepares the reply.
 * @returns {Promise<void>}
 */
async function loadOriginalMessage() {
  const iri = getResourceIri(route.query.id, "messages")

  if (!iri) {
    await router.replace({ name: "MessageList" })

    return
  }

  try {
    originalMessage.value = await messageService.find(iri)
    originalSenderInfo.value = await userService.find(originalMessage.value.sender["@id"])

    setReplyMessage()
  } catch (e) {
    notification.showErrorNotification(e)
  } finally {
    isLoading.value = false
  }
}

loadOriginalMessage()

function setReplyMessage() {
  const sendDate = abbreviatedDatetime(originalMessage.value.sendDate)
  const senderFullName = originalSenderInfo.value.fullName
  const sendeEmail = originalSenderInfo.value.email

  const replyHeader = t("Email reply header", [
    sendDate,
    senderFullName,
    `<a href="mailto:${sendeEmail}">${sendeEmail}</a>`,
  ])

  replyMessage.value = {
    receiversTo: [],
    receiversCc: [],
    msgType: MESSAGE_TYPE_INBOX,
    title: t("Re:") + " " + originalMessage.value.title,
    content: `<br /><br /><hr /><blockquote>${replyHeader}<hr />${originalMessage.value.content}</blockquote>`,
    attachments: [],
  }

  if (replyAll) {
    replyMessage.value.receiversTo = originalMessage.value.receiversTo
      .filter(filterReceiver)
      .map((messageRelUser) => messageRelUser.receiver)

    replyMessage.value.receiversCc = originalMessage.value.receiversCc
      .filter(filterReceiver)
      .map((messageRelUser) => messageRelUser.receiver)
  }

  replyMessage.value.receiversTo.push(originalMessage.value.sender)
}

async function onReplyMessageForm(messageToSend) {
  isLoading.value = true

  try {
    await messageService.create(messageToSend)

    notification.showSuccessNotification(t("Message sent successfully."))

    await router.push({
      name: "MessageList",
    })
  } catch (e) {
    notification.showErrorNotification(e)
  } finally {
    isLoading.value = false
  }
}
</script>
