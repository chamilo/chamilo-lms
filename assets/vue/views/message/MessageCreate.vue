<template>
  <MessageForm
    :content="message.content"
    :receivers-to="message.receiversTo"
    :title="message.title"
    @submit="onSubmit"
  />
  <Loading :visible="isLoading || isLoadingUser" />
</template>

<script setup>
import MessageForm from "../../components/message/Form.vue"
import Loading from "../../components/Loading.vue"
import { onMounted, ref } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute, useRouter } from "vue-router"
import userService from "../../services/userService"
import { useNotification } from "../../composables/notification"
import { capitalize } from "lodash"
import { useSecurityStore } from "../../store/securityStore"
import { messageService } from "../../services/message"

const securityStore = useSecurityStore()
const router = useRouter()
const route = useRoute()
const { t } = useI18n()

const notification = useNotification()

const message = ref({
  title: "",
  content: "",
  receiversTo: [],
})

const isLoading = ref(false)

const onSubmit = async (messageToSend) => {
  if (!messageToSend.receivers || messageToSend.receivers.length === 0) {
    notification.showErrorNotification(t("You must add at least one recipient."))
    return
  }

  isLoading.value = true

  try {
    await messageService.create(messageToSend)
    notification.showSuccessNotification(t("Message sent successfully."))
  } catch (error) {
    notification.showErrorNotification(error.message || "Error sending message.")
  } finally {
    isLoading.value = false
  }

  await router.push({
    name: "MessageList",
    query: Object.fromEntries(Object.entries(route.query).filter(([key]) => key !== "send_to_users")),
  })
}

const isLoadingUser = ref(false)

onMounted(async () => {
  if (route.query.send_to_users !== undefined) {
    const selection = route.query.send_to_users
    if (typeof selection !== "string" || !/^[1-9][0-9]{0,9}(,[1-9][0-9]{0,9}){0,99}$/.test(selection)) {
      notification.showErrorNotification(t("Not validated"))
      return
    }

    isLoadingUser.value = true
    try {
      const ids = [...new Set(selection.split(","))]
      const users = []
      // Limit concurrent requests and leave the form empty if any recipient cannot be loaded.
      for (let i = 0; i < ids.length; i += 10) {
        const batch = await Promise.all(ids.slice(i, i + 10).map((id) => userService.findById(id)))
        users.push(...batch)
      }
      if (users.some((user) => !user?.["@id"] || (!user.fullName && !user.username))) {
        throw new Error("Invalid recipient")
      }
      message.value.receiversTo = users.map((user) => ({ ...user, fullName: user.fullName || user.username }))
    } catch {
      notification.showErrorNotification(t("Not validated"))
    } finally {
      isLoadingUser.value = false
    }
    return
  }

  if (route.query.send_to_user) {
    isLoadingUser.value = true

    try {
      let user = await userService.findById(route.query.send_to_user)
      message.value.receiversTo = [user]

      if (route.query.prefill) {
        const prefill = capitalize(route.query.prefill)

        message.value.title = t(prefill + "Title")
        message.value.content = t(prefill + "Content", [
          user.firstname,
          securityStore.user.firstname,
          securityStore.user.firstname,
        ])
      }
    } catch (error) {
      notification.showErrorNotification(error)
    } finally {
      isLoadingUser.value = false
    }
  }
})
</script>
