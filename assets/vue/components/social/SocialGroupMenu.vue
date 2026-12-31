<template>
  <BaseCard class="social-side-menu mt-4">
    <template #header>
      <div class="px-4 py-2 -mb-2 bg-gray-15">
        <h2 class="text-h5">{{ t("Social group") }}</h2>
      </div>
    </template>
    <hr class="-mt-2 mb-4 -mx-4" />
    <ul
      v-if="groupInfo.isMember"
      class="menu-list"
    >
      <li class="menu-item">
        <BaseAppLink to="/social">
          <i
            aria-hidden="true"
            class="mdi mdi-home"
          ></i>
          {{ t("Home") }}
        </BaseAppLink>
      </li>
      <li
        v-if="canModerate"
        class="menu-item"
      >
        <BaseAppLink :to="{ name: 'UserGroupWaitingList', params: { group_id: groupInfo.id } }">
          <i
            aria-hidden="true"
            class="mdi mdi-account-multiple-outline"
          ></i>
          {{ t("Waiting list") }}
        </BaseAppLink>
      </li>
      <li
        v-if="canModerate"
        class="menu-item"
      >
        <BaseAppLink :to="{ name: 'UserGroupInvite', params: { group_id: groupInfo.id } }">
          <i
            aria-hidden="true"
            class="mdi mdi-account-plus"
          ></i>
          {{ t("Invite friends") }}
        </BaseAppLink>
      </li>
      <li
        v-if="groupInfo.isAllowedToLeave"
        class="menu-item"
      >
        <button @click="leaveGroup">
          <i
            aria-hidden="true"
            class="mdi mdi-exit-to-app"
          ></i>
          {{ t("Leave group") }}
        </button>
      </li>
    </ul>
    <ul v-else>
      <li class="menu-item">
        <BaseAppLink to="/social">
          <i
            aria-hidden="true"
            class="mdi mdi-home"
          ></i>
          {{ t("Home") }}
        </BaseAppLink>
      </li>
    </ul>
  </BaseCard>
</template>

<script setup>
import BaseCard from "../basecomponents/BaseCard.vue"
import { useRoute, useRouter } from "vue-router"
import { computed } from "vue"
import { useI18n } from "vue-i18n"
import { useSecurityStore } from "../../store/securityStore"
import socialService from "../../services/socialService"
import { useNotification } from "../../composables/notification"
import { useSocialInfo } from "../../composables/useSocialInfo"

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const securityStore = useSecurityStore()
const notification = useNotification()

const { user, groupInfo, isGroup, loadGroup, isLoading } = useSocialInfo()
// Group administrators (1) and moderators (5) answer the requests to join.
const canModerate = computed(() => securityStore.isAdmin || [1, 5].includes(groupInfo.value.role))
const leaveGroup = async () => {
  try {
    const data = await socialService.groupAction({
      userId: user.value.id,
      groupId: groupInfo.value.id,
      action: "leave",
    })
    if (data.success) {
      notification.showSuccessNotification(t("You have left the group successfully"))
      router.push("/social")
    }
  } catch (error) {
    console.error("Error leaving the group:", error)
  }
}
const isActive = (path, filterType = null) => {
  const pathMatch = route.path.startsWith(path)
  const hasQueryParams = Object.keys(route.query).length > 0
  const filterMatch = filterType ? route.query.filterType === filterType && hasQueryParams : !hasQueryParams
  return pathMatch && filterMatch
}
</script>
