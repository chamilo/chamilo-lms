<template>
  <div class="social-search p-2">
    <BaseCard class="mb-2">
      <template #header>
        <div class="px-4 py-2 -mb-2 bg-gray-15">
          <h2 class="text-h5">{{ headerTitle }}</h2>
        </div>
      </template>
      <div class="flex flex-col items-end">
        <div class="w-full flex justify-between items-center mb-2">
          <label
            class="me-2"
            for="search-query"
            >{{ t("Users, Groups") }}</label
          >
          <BaseInputText
            id="search-query"
            v-model="query"
            class="flex-grow"
            label=""
          />
        </div>
        <div class="w-full flex justify-between items-center mb-4">
          <label
            class="me-2"
            for="search-type"
            >{{ t("Type") }}</label
          >
          <BaseSelect
            id="search-type"
            v-model="searchType"
            :options="searchOptions"
            class="flex-grow"
            label=""
            optionLabel="name"
            optionValue="code"
          />
        </div>
        <BaseButton
          class="self-end"
          icon="search"
          :label="t('Search')"
          type="secondary"
          @click="handleFormSearch"
        />
      </div>
    </BaseCard>

    <BaseCard
      v-if="users.length"
      class="mb-2"
    >
      <template #header>
        <div class="px-4 py-2 -mb-2 bg-gray-15">
          <h2 class="text-h5">{{ t("Users") }}</h2>
        </div>
      </template>
      <ul>
        <li
          v-for="user in users"
          :key="user.id"
          class="flex items-center justify-between p-2 border-b-2"
        >
          <div class="flex items-center">
            <img
              :src="user.avatar"
              alt=""
              class="w-16 h-16 rounded-full me-4"
            />
            <span>{{ user.name }}</span>
            <span
              v-if="user.status === 'online'"
              class="mdi mdi-circle circle-green mx-2"
              :title="t('Online')"
            ></span>
            <span
              v-else
              class="mdi mdi-circle circle-gray mx-2"
              :title="t('Offline')"
            ></span>
            <span
              :class="getRoleIcon(user.role)"
              class="mx-2"
            ></span>
          </div>
          <div>
            <BaseButton
              v-if="user.showInvitationButton"
              class="me-2"
              icon="account"
              :label="t('Send invitation')"
              type="secondary"
              @click="openInvitationModal(user, $event)"
            />

            <BaseButton
              icon="email-outline"
              :label="t('Send message')"
              type="primary"
              @click="openMessageModal(user, $event)"
            />
          </div>
        </li>
      </ul>
    </BaseCard>

    <BaseCard
      v-if="groups.length"
      class="mb-2"
    >
      <template #header>
        <div class="px-4 py-2 -mb-2 bg-gray-15">
          <h2 class="text-h5">{{ t("Groups") }}</h2>
        </div>
      </template>
      <div class="grid md:grid-cols-2 lg:grid-cols-4 gap-4 p-4">
        <div
          v-for="group in groups"
          :key="group.id"
          class="rounded-2xl border border-gray-25 bg-white p-4 text-center shadow-sm"
        >
          <div class="flex justify-center">
            <img
              :src="group.image || defaultGroupImage"
              :alt="group.name"
              class="h-20 w-20 rounded-full object-cover"
              loading="lazy"
            />
          </div>
          <div class="mt-3 text-center">
            <h3 class="font-semibold text-gray-90">{{ group.name }}</h3>
            <p class="mt-1 text-body-2 text-gray-90">{{ group.description }}</p>
            <a :href="group.url">
              <BaseButton
                :label="t('See more')"
                class="mt-3"
                icon="link-external"
                type="secondary"
              />
            </a>
          </div>
        </div>
      </div>
    </BaseCard>

    <!-- Invitation Modal -->
    <div
      v-if="showInvitationModal"
      class="invitation-modal-overlay"
      @click.self="closeInvitationModal"
    >
      <div
        ref="invitationDialog"
        class="invitation-modal"
        role="dialog"
        aria-modal="true"
        aria-labelledby="social-invitation-dialog-title"
        @keydown="handleDialogKeydown($event, closeInvitationModal)"
      >
        <div class="invitation-modal-header">
          <h3 id="social-invitation-dialog-title">{{ t("Send invitation") }}</h3>
          <button
            class="close-button"
            type="button"
            :aria-label="t('Close')"
            @click="closeInvitationModal"
          >
            ✕
          </button>
        </div>
        <textarea
          v-model="invitationMessage"
          class="invitation-modal-textarea"
          :aria-label="t('Message')"
          :placeholder="t('Add a personal message')"
        ></textarea>
        <button
          class="invitation-modal-send"
          type="button"
          @click="sendInvitation"
        >
          {{ t("Send message") }}
        </button>
      </div>
    </div>

    <!-- Message Modal -->
    <div
      v-if="showMessageModal"
      class="message-modal-overlay"
      @click.self="closeMessageModal"
    >
      <div
        ref="messageDialog"
        class="message-modal"
        role="dialog"
        aria-modal="true"
        aria-labelledby="social-message-dialog-title"
        @keydown="handleDialogKeydown($event, closeMessageModal)"
      >
        <div class="message-modal-header">
          <h3 id="social-message-dialog-title">{{ t("Send message") }}</h3>
          <button
            class="message-modal-close"
            type="button"
            :aria-label="t('Close')"
            @click="closeMessageModal"
          >
            ✕
          </button>
        </div>
        <div class="message-modal-body">
          <div class="message-user-info">
            <img
              :src="selectedUser.avatar"
              :alt="t('User avatar')"
              class="message-user-avatar"
            />
            <span class="message-user-name">{{ selectedUser.name }}</span>
          </div>
          <input
            v-model="messageSubject"
            :placeholder="t('Subject')"
            :aria-label="t('Subject')"
            class="message-modal-input"
            type="text"
          />
          <textarea
            v-model="messageContent"
            :placeholder="t('Message')"
            :aria-label="t('Message')"
            class="message-modal-textarea"
          ></textarea>
          <button
            class="message-modal-send"
            type="button"
            @click="sendMessage"
          >
            {{ t("Send message") }}
          </button>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
import { computed, nextTick, ref, watch } from "vue"
import BaseCard from "../../components/basecomponents/BaseCard.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseSelect from "../../components/basecomponents/BaseSelect.vue"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import { useI18n } from "vue-i18n"
import { useNotification } from "../../composables/notification"
import { useSocialInfo } from "../../composables/useSocialInfo"
import { useRoute } from "vue-router"
import baseService from "../../services/baseService"

const route = useRoute()
const query = ref("")
const searchType = ref("user")
const searchPerformed = ref(false)
const { t } = useI18n()
const notification = useNotification()
const selectedUser = ref(null)
const showInvitationModal = ref(false)
const showMessageModal = ref(false)
const invitationDialog = ref(null)
const messageDialog = ref(null)
let modalTrigger = null
const messageSubject = ref("")
const messageContent = ref("")
const invitationMessage = ref("")
const { user } = useSocialInfo()
const searchOptions = [
  { name: "User", code: "user" },
  { name: "Group", code: "group" },
]
const users = ref([])
const groups = ref([])
const defaultGroupImage = "/img/icons/64/group_na.png"
const getRoleIcon = (role) => {
  switch (role) {
    case "student":
      return "mdi mdi-school"
    case "teacher":
      return "mdi mdi-account-outline"
    case "admin":
      return "mdi mdi-briefcase-check"
    default:
      return "mdi mdi-account"
  }
}
const headerTitle = computed(() => {
  return searchPerformed.value ? `${t("Results and feedback")} "${query.value}"` : t("Search")
})
const performSearch = async () => {
  try {
    if (query.value.trim() === "") {
      notification.showWarningNotification(t("Please enter a search term."))
      return
    }
    searchPerformed.value = true
    await nextTick()
    const data = await baseService.get("/social-network/search", { query: query.value, type: searchType.value })
    if (searchType.value === "user") {
      users.value = data.results.map((item) => ({
        ...item,
        showInvitationButton: item.canInvite === true && item.id !== user.value.id,
      }))
      groups.value = []
    } else if (searchType.value === "group") {
      groups.value = data.results
      users.value = []
    }
  } catch (error) {
    console.error("There has been a problem with your fetch operation:", error)
  }
}
const rememberModalTrigger = (event) => {
  modalTrigger = event.currentTarget
}
const restoreModalFocus = () => {
  const trigger = modalTrigger
  modalTrigger = null
  nextTick(() => {
    if (trigger?.isConnected) {
      trigger.focus()
    } else {
      document.getElementById("search-query")?.focus()
    }
  })
}
const handleDialogKeydown = (event, closeDialog) => {
  if (event.key === "Escape") {
    event.preventDefault()
    event.stopPropagation()
    closeDialog()
    return
  }
  if (event.key !== "Tab") {
    return
  }

  const focusableElements = Array.from(
    event.currentTarget.querySelectorAll("button:not(:disabled), input:not(:disabled), textarea:not(:disabled)"),
  ).filter((element) => element.getClientRects().length > 0)
  const first = focusableElements[0]
  const last = focusableElements[focusableElements.length - 1]
  if (event.shiftKey && document.activeElement === first) {
    event.preventDefault()
    last?.focus()
  } else if (!event.shiftKey && document.activeElement === last) {
    event.preventDefault()
    first?.focus()
  }
}
const openMessageModal = async (user, event) => {
  rememberModalTrigger(event)
  selectedUser.value = user
  showMessageModal.value = true
  await nextTick()
  messageDialog.value?.querySelector(".message-modal-input")?.focus()
}
const closeMessageModal = () => {
  showMessageModal.value = false
  messageSubject.value = ""
  messageContent.value = ""
  restoreModalFocus()
}
const openInvitationModal = async (user, event) => {
  rememberModalTrigger(event)
  selectedUser.value = user
  showInvitationModal.value = true
  await nextTick()
  invitationDialog.value?.querySelector(".invitation-modal-textarea")?.focus()
}
const closeInvitationModal = () => {
  showInvitationModal.value = false
  invitationMessage.value = ""
  restoreModalFocus()
}
const sendInvitation = async () => {
  if (!selectedUser.value) {
    notification.showErrorNotification(t("No user selected."))
    return
  }

  const invitationData = {
    userId: user.value.id,
    targetUserId: selectedUser.value.id,
    action: "send_invitation",
    subject: "",
    content: invitationMessage.value,
  }
  try {
    const result = await baseService.post("/social-network/user-action", invitationData)
    if (result.success) {
      notification.showSuccessNotification(t("Invitation sent successfully."))
      users.value = users.value.filter((user) => user.id !== selectedUser.value.id)
      selectedUser.value = null
    } else {
      notification.showErrorNotification(result.error)
    }
  } catch (error) {
    notification.showErrorNotification(t("An error occurred while sending the invitation."))
    console.error("Error sending invitation:", error)
  }

  closeInvitationModal()
}
const sendMessage = async () => {
  if (!selectedUser.value) {
    notification.showErrorNotification(t("No user selected."))
    return
  }

  const messageData = {
    userId: user.value.id,
    targetUserId: selectedUser.value.id,
    action: "send_message",
    subject: messageSubject.value,
    content: messageContent.value,
  }
  try {
    const result = await baseService.post("/social-network/user-action", messageData)
    if (result.success) {
      notification.showSuccessNotification(t("Message sent successfully."))
    } else {
      notification.showErrorNotification(t("Failed to send message."))
    }
  } catch (error) {
    notification.showErrorNotification(t("An error occurred while sending the message."))
    console.error("Error sending message:", error)
  }

  closeMessageModal()
}

watch(
  route,
  (currentRoute) => {
    query.value = currentRoute.query.query || ""
    searchType.value = currentRoute.query.type || "user"
    if (query.value) {
      performSearch()
    }
  },
  { immediate: true },
)
const handleFormSearch = async () => {
  if (!query.value.trim()) {
    notification.showWarningNotification(t("Please enter a search term."))
    return
  }

  await performSearch()
}
</script>
