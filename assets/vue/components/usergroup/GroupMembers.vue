<template>
  <div class="group-members">
    <div
      v-if="groupInfo.isModerator || securityStore.isAdmin"
      class="edit-members"
    >
      <BaseButton
        class="edit-members-btn"
        :aria-pressed="isEditing"
        :icon="isEditing ? 'close' : 'edit'"
        :label="isEditing ? t('Close') : t('Edit members list')"
        type="primary"
        @click="isEditing = !isEditing"
      />
    </div>
    <div class="members-grid">
      <div
        v-for="member in members"
        :key="member.id"
        class="member-card"
      >
        <div class="member-avatar">
          <img
            v-if="member.avatar"
            :src="member.avatar"
            :alt="t('Avatar')"
          />
          <i
            v-else
            class="mdi mdi-account-circle-outline"
          ></i>
        </div>
        <div class="member-name">
          <BaseAppLink
            :to="{ path: '/social', query: { uid: member.id } }"
            class="table-link"
            >{{ member.name }}</BaseAppLink
          >
          <i
            v-if="member.isAdmin"
            class="mdi mdi-star-outline admin-icon"
          ></i>
        </div>
        <div
          v-if="member.role"
          class="member-role"
        >
          {{ member.role }}
        </div>
        <div
          v-if="isEditing"
          class="mt-2 flex justify-center gap-2"
        >
          <BaseButton
            v-if="READER === member.relationType && canChangeModerators"
            :label="t('Add as moderator')"
            icon="account-key"
            only-icon
            size="small"
            type="secondary-text"
            @click="change(member, 'set_moderator')"
          />
          <BaseButton
            v-if="MODERATOR === member.relationType && canChangeModerators"
            :label="t('Remove moderator')"
            icon="account-cancel"
            only-icon
            size="small"
            type="secondary-text"
            @click="change(member, 'remove_moderator')"
          />
          <BaseButton
            v-if="READER === member.relationType"
            :label="t('Delete from group')"
            icon="user-delete"
            only-icon
            size="small"
            type="danger-text"
            @click="confirmRemove(member)"
          />
        </div>
      </div>
    </div>
    <Paginator
      v-if="totalMembers > MEMBERS_PER_PAGE"
      :first="(page - 1) * MEMBERS_PER_PAGE"
      :rows="MEMBERS_PER_PAGE"
      :total-records="totalMembers"
      template="FirstPageLink PrevPageLink PageLinks NextPageLink LastPageLink"
      @page="changePage"
    />
  </div>
</template>

<script setup>
import { computed, onMounted, ref } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute } from "vue-router"
import Paginator from "primevue/paginator"
import BaseAppLink from "../basecomponents/BaseAppLink.vue"
import BaseButton from "../basecomponents/BaseButton.vue"
import usergroupService from "../../services/usergroupService"
import socialService from "../../services/socialService"
import { useNotification } from "../../composables/notification"
import { useConfirmation } from "../../composables/useConfirmation"
import { useSocialInfo } from "../../composables/useSocialInfo"
import { useSecurityStore } from "../../store/securityStore"

const READER = 2
const MODERATOR = 5
const MEMBERS_PER_PAGE = 24

const { t } = useI18n()
const route = useRoute()
const members = ref([])
const totalMembers = ref(0)
const page = ref(1)
const groupId = ref(route.params.group_id)
const { groupInfo } = useSocialInfo()
const securityStore = useSecurityStore()
const { showSuccessNotification, showErrorNotification } = useNotification()
const { requireConfirmation } = useConfirmation()
const isEditing = ref(false)
const canChangeModerators = computed(() => 1 === groupInfo.value.role || securityStore.isAdmin)
const successMessages = {
  remove: "The user has been deleted",
  set_moderator: "User updated to moderator",
  remove_moderator: "User updated to reader",
}
const roleLabels = {
  1: t("Administrator"),
  5: t("Moderator"),
  7: t("Human Resources Manager"),
}
const fetchMembers = async (groupId) => {
  if (groupId.value) {
    try {
      const { items, totalItems } = await usergroupService.getMembers(groupId.value, {
        page: page.value,
        itemsPerPage: MEMBERS_PER_PAGE,
      })

      // The last member of the last page was removed.
      if (0 === items.length && page.value > 1) {
        page.value--

        return fetchMembers(groupId)
      }

      totalMembers.value = totalItems
      members.value = items.map((member) => ({
        id: member.id,
        relationType: member.relationType,
        name: [member.firstname, member.lastname].filter(Boolean).join(" ") || member.username,
        role: roleLabels[member.relationType] || "",
        avatar: member.pictureUri,
        isAdmin: member.relationType === 1,
      }))
    } catch (error) {
      console.error("Error fetching group members:", error)
      members.value = []
    }
  }
}

/**
 * Shows another page of members.
 * @param {{page: number}} event PrimeVue page event, with a zero-based page
 */
const changePage = (event) => {
  page.value = event.page + 1
  fetchMembers(groupId)
}

const change = async (member, action) => {
  try {
    await socialService.changeGroupMember(groupId.value, member.id, action)
    showSuccessNotification(t(successMessages[action]))
  } catch (error) {
    showErrorNotification(error)
  }
  await fetchMembers(groupId)
}

const confirmRemove = (member) => {
  requireConfirmation({
    title: t("Delete from group"),
    message: `${member.name}: ${t("Please confirm your choice")}`,
    accept: () => change(member, "remove"),
  })
}

onMounted(() => {
  if (groupId.value) {
    fetchMembers(groupId)
  }
})
</script>
