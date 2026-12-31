<template>
  <div class="invite-friends-container invite-friends">
    <div class="invite-friends-header">
      <h2>{{ t("Invite friends to group") }}</h2>
    </div>
    <div
      v-if="canInviteAnyUser"
      class="mt-4"
    >
      <BaseAutocomplete
        id="invite-users"
        v-model="searchedUser"
        :label="t('Search users')"
        :search="findUsers"
        option-label="name"
        @item-select="selectFoundUser"
      />
    </div>
    <div class="invite-friends-body">
      <div class="friends-list">
        <div class="list-header">
          <h3>{{ t("Available friends") }}</h3>
        </div>
        <div class="list-content">
          <div
            v-if="
              isLoaded &&
              !canInviteAnyUser &&
              0 === availableFriends.length + selectedFriends.length + invitedFriends.length
            "
            class="p-4 text-center text-gray-90"
          >
            <p class="mb-2">{{ t("No friends found") }}</p>
            <BaseAppLink :to="{ name: 'UserRelUserAdd' }">{{ t("Add friends") }}</BaseAppLink>
          </div>
          <div
            v-for="friend in availableFriends"
            :key="friend.id"
            :data-testid="`available-friend-${friend.id}`"
            class="friend-entry"
          >
            <div class="friend-info">
              <img
                :src="friend.avatar"
                alt="avatar"
                class="friend-avatar"
              />
              <span class="friend-name">{{ friend.name }}</span>
            </div>
            <button
              class="invite-btn"
              @click="selectFriend(friend)"
            >
              +
            </button>
          </div>
        </div>
      </div>
      <div class="selected-friends-list">
        <div class="list-header">
          <h3>{{ t("Selected friends") }}</h3>
        </div>
        <div class="list-content">
          <div
            v-for="friend in selectedFriends"
            :key="friend.id"
            class="friend-entry"
          >
            <div class="friend-info">
              <img
                :src="friend.avatar"
                alt="avatar"
                class="friend-avatar"
              />
              <span class="friend-name">{{ friend.name }}</span>
            </div>
            <button
              class="remove-btn"
              @click="removeFriend(friend)"
            >
              -
            </button>
          </div>
        </div>
      </div>
    </div>
    <div class="invite-friends-footer">
      <button
        class="send-invites-btn disabled:cursor-not-allowed disabled:opacity-50"
        :disabled="0 === selectedFriends.length"
        type="button"
        @click="sendInvitations"
      >
        {{ t("Send invitation") }}
      </button>
    </div>
    <div class="invited-friends-list mt-4">
      <div class="list-header">
        <h3>{{ t("Users already invited") }}</h3>
      </div>
      <div class="invited-users-grid mt-4">
        <div
          v-for="user in invitedFriends"
          :key="user.id"
          :data-testid="`invited-friend-${user.id}`"
          class="user-card"
        >
          <img
            :src="user.avatar"
            alt="avatar"
            class="user-avatar"
          />
          <span class="user-name">{{ user.name }}</span>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
import { onMounted, ref } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute } from "vue-router"
import BaseAutocomplete from "../../components/basecomponents/BaseAutocomplete.vue"
import { useNotification } from "../../composables/notification"
import socialService from "../../services/socialService"
import { useSecurityStore } from "../../store/securityStore"

const { t } = useI18n()
const route = useRoute()
const securityStore = useSecurityStore()
const { showSuccessNotification, showErrorNotification } = useNotification()
const isLoaded = ref(false)
const availableFriends = ref([])
const selectedFriends = ref([])
const invitedFriends = ref([])
// The platform can let the moderators invite users who are not their friends.
const canInviteAnyUser = ref(false)
const searchedUser = ref("")
const findUsers = async (query) => {
  const { users } = await socialService.findInvitableUsers(route.params.group_id, query)
  const selected = selectedFriends.value.map((friend) => friend.id)

  return users.filter((user) => !selected.includes(user.id))
}
const selectFoundUser = ({ value }) => {
  searchedUser.value = ""
  selectFriend(value)
}
const selectFriend = (friend) => {
  availableFriends.value = availableFriends.value.filter((f) => f.id !== friend.id)
  selectedFriends.value.push(friend)
}
const removeFriend = (friend) => {
  selectedFriends.value = selectedFriends.value.filter((f) => f.id !== friend.id)
  availableFriends.value.push(friend)
}
const loadAvailableFriends = async () => {
  const groupId = route.params.group_id
  const userId = securityStore.user.id
  try {
    const data = await socialService.getInviteFriends(userId, groupId)
    availableFriends.value = data.friends
    canInviteAnyUser.value = data.canInviteAnyUser
    isLoaded.value = true
  } catch (error) {
    console.error("Error loading available friends:", error)
  }
}
onMounted(() => {
  loadAvailableFriends()
  loadInvitedFriends()
})
const sendInvitations = async () => {
  const groupId = route.params.group_id
  const userIds = selectedFriends.value.map((friend) => friend.id)
  try {
    await socialService.addUsersToGroup(groupId, userIds)
    showSuccessNotification(t("Invitation sent successfully."))
    selectedFriends.value = []
    loadInvitedFriends()
  } catch (error) {
    console.error("Error adding users to group:", error)
    showErrorNotification(t("An error occurred while sending the invitation."))
  }
}
const loadInvitedFriends = async () => {
  const groupId = route.params.group_id
  try {
    const data = await socialService.getInvitedUsers(groupId)
    invitedFriends.value = data.invitedUsers
  } catch (error) {
    console.error("Error loading invited friends:", error)
  }
}
</script>
