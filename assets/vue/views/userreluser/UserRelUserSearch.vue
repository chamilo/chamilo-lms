<template>
  <SectionHeader :title="t('Search users for friends')">
    <BaseButton
      :label="t('Go to friends list')"
      icon="back"
      only-icon
      type="tertiary-alternative-text"
      @click="goToBack"
    />
  </SectionHeader>
  <form
    class="flex items-start gap-4"
    @submit.prevent="executeSearch"
  >
    <div class="flex-1">
      <BaseInputText
        id="friend-search"
        v-model="searchQuery"
        :label="t('Search')"
        name="search"
      />
    </div>
    <BaseButton
      :is-loading="isLoadingSelect"
      :label="t('Search')"
      icon="search"
      is-submit
      type="primary"
    />
  </form>
  <ul class="divide-y divide-gray-25">
    <li
      v-for="user in foundUsers"
      :key="user.id"
      class="flex flex-wrap items-center gap-4 py-3"
    >
      <BaseUserAvatar
        :alt="user.username"
        :image-url="user.illustrationUrl"
      />
      <span class="flex-1 font-semibold text-gray-90">{{ user.username }}</span>
      <BaseButton
        :label="t('Send invitation')"
        icon="user-add"
        size="small"
        type="success"
        @click="addFriend(user)"
      />
      <a
        :data-title="t('Send message')"
        :href="`/main/inc/ajax/user_manager.ajax.php?a=get_user_popup&user_id=${user.id}`"
        :title="t('Send message')"
        class="ajax inline-flex items-center gap-2 text-primary hover:underline"
      >
        <BaseIcon
          icon="email-outline"
          size="small"
        />
        {{ t("Send message") }}
      </a>
    </li>
  </ul>
</template>

<script setup>
import { onMounted, ref } from "vue"
import { useRouter } from "vue-router"
import { useI18n } from "vue-i18n"
import { useNotification } from "../../composables/notification"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseUserAvatar from "../../components/basecomponents/BaseUserAvatar.vue"
import BaseIcon from "../../components/basecomponents/BaseIcon.vue"
import userRelUserService from "../../services/userRelUserService"
import userService from "../../services/userService"
import { useSecurityStore } from "../../store/securityStore"

const securityStore = useSecurityStore()
const router = useRouter()
const { t } = useI18n()
const { showSuccessNotification, showErrorNotification } = useNotification()
const isLoadingSelect = ref(false)
const foundUsers = ref([])
const friendsList = ref([])
const searchQuery = ref("")
const executeSearch = async () => {
  if (searchQuery.value.trim().length > 0) {
    await router.push({ name: "UserRelUserSearch", query: { search: searchQuery.value } })
    await fetchFriendsList()
    await asyncFind(searchQuery.value)
  } else {
    showErrorNotification(t("Please enter a search query"))
  }
}
const isFriend = (user) => {
  return friendsList.value.some((friend) => friend.id === user.id)
}

async function fetchFriendsList() {
  try {
    const friendshipList = await userRelUserService.getFriendList(securityStore.user["@id"])

    friendsList.value = friendshipList.map((friendship) => friendship.friend.id).concat(securityStore.user.id)
  } catch (error) {
    showErrorNotification(t("Error fetching friends list"))
    console.error("Error fetching friends list:", error)
  }
}

const asyncFind = async (query) => {
  if (query.length < 3) return
  isLoadingSelect.value = true
  try {
    const { items } = await userService.findBySearchTerm(query)

    foundUsers.value = items.filter((foundUser) => !friendsList.value.includes(foundUser.id))
  } catch (error) {
    showErrorNotification(t("Error fetching users"))
  } finally {
    isLoadingSelect.value = false
  }
}
const addFriend = async (friend) => {
  try {
    await userRelUserService.sendFriendRequest(securityStore.user["@id"], friend["@id"])
    showSuccessNotification(t("Friend request sent successfully"))
    await fetchFriendsList()
    const searchQuery = router.currentRoute.value.query.search
    if (searchQuery) {
      await asyncFind(searchQuery)
    }
  } catch (error) {
    showErrorNotification(t("Failed to send friend request"))
    console.error("Error adding friend:", error)
  }
}
const goToBack = () => {
  router.push({ name: "UserRelUserList" })
}
onMounted(async () => {
  const urlSearchQuery = router.currentRoute.value.query.search
  if (urlSearchQuery && searchQuery.value.trim().length === 0) {
    searchQuery.value = urlSearchQuery
    await fetchFriendsList()
    await asyncFind(searchQuery.value)
  }
})
</script>
