<template>
  <BaseButton
    icon="search"
    :label="t('Try and find some friends')"
    size="normal"
    type="success"
    @click="goToSearch"
  />
  <div>
    <InvitationList
      :invitations="receivedInvitations"
      :title="t('Received invitations')"
      @accept="acceptInvitation"
      @deny="denyInvitation"
    />
    <InvitationList
      :invitations="sentInvitations"
      :title="t('Sent invitations')"
    />
    <InvitationList
      :invitations="pendingInvitations"
      :title="t('Pending group invitations')"
      is-group
      @accept="acceptGroupInvitation"
      @deny="denyGroupInvitation"
    />
  </div>
</template>

<script setup>
import { inject, ref, watch } from "vue"
import { useI18n } from "vue-i18n"
import { useRouter } from "vue-router"
import InvitationList from "../../components/userreluser/InvitationList.vue"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import socialService from "../../services/socialService"

const { t } = useI18n()
const receivedInvitations = ref([])
const sentInvitations = ref([])
const pendingInvitations = ref([])
const router = useRouter()
const user = inject("social-user")

function goToSearch() {
  router.push({ name: "SocialSearch" })
}

const fetchInvitations = async (userId) => {
  if (!userId) return
  try {
    const data = await socialService.fetchInvitations(userId)
    receivedInvitations.value = data.receivedInvitations
    sentInvitations.value = data.sentInvitations
    pendingInvitations.value = data.pendingGroupInvitations
  } catch (error) {
    console.error("Error fetching invitations:", error)
  }
}

// The user arrives later than this page when it is opened from a link.
watch(() => user.value?.id, fetchInvitations, { immediate: true })

const acceptInvitation = async (invitationId) => {
  try {
    await socialService.acceptInvitation(user.value.id, invitationId)
    console.log("Invitation accepted successfully")
    await fetchInvitations(user.value.id)
  } catch (error) {
    console.error("Error accepting invitation:", error)
  }
}

const denyInvitation = async (invitationId) => {
  try {
    await socialService.denyInvitation(user.value.id, invitationId)
    console.log("Invitation denied successfully")
    await fetchInvitations(user.value.id)
  } catch (error) {
    console.error("Error denying invitation:", error)
  }
}

const acceptGroupInvitation = async (groupId) => {
  try {
    await socialService.acceptGroupInvitation(user.value.id, groupId)
    console.log("Group invitation accepted successfully")
    await fetchInvitations(user.value.id)
  } catch (error) {
    console.error("Error accepting group invitation:", error)
  }
}

const denyGroupInvitation = async (groupId) => {
  try {
    await socialService.denyGroupInvitation(user.value.id, groupId)
    console.log("Group invitation denied successfully")
    await fetchInvitations(user.value.id)
  } catch (error) {
    console.error("Error denying group invitation:", error)
  }
}
</script>
