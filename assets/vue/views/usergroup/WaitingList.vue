<template>
  <SectionHeader :title="t('Waiting list')" />

  <BaseTable
    :is-loading="isLoading"
    :values="users"
    :text-for-empty="t('There are no users in the waiting list')"
    data-key="id"
  >
    <Column :header="t('Name')">
      <template #body="{ data }">
        <div class="flex items-center gap-2">
          <img
            :src="data.avatar"
            alt=""
            class="h-8 w-8 rounded-full"
          />
          <span>{{ data.fullName }}</span>
        </div>
      </template>
    </Column>
    <Column
      :header="t('Username')"
      field="username"
    />
    <Column :header="t('Actions')">
      <template #body="{ data }">
        <div class="flex gap-2">
          <BaseButton
            :label="t('Add as simple user')"
            icon="user-add"
            only-icon
            size="small"
            type="success-text"
            @click="answer(data, 'accept')"
          />
          <BaseButton
            v-if="canAddModerators"
            :label="t('Add as moderator')"
            icon="account-key"
            only-icon
            size="small"
            type="secondary-text"
            @click="answer(data, 'set_moderator')"
          />
          <BaseButton
            :label="t('Deny access')"
            icon="account-cancel"
            only-icon
            size="small"
            type="danger-text"
            @click="confirmDeny(data)"
          />
        </div>
      </template>
    </Column>
  </BaseTable>
</template>

<script setup>
import { onMounted, ref } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute } from "vue-router"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import { useNotification } from "../../composables/notification"
import { useConfirmation } from "../../composables/useConfirmation"
import socialService from "../../services/socialService"

const { t } = useI18n()
const route = useRoute()
const { showSuccessNotification, showErrorNotification } = useNotification()
const { requireConfirmation } = useConfirmation()

const users = ref([])
const canAddModerators = ref(false)
const isLoading = ref(true)

const successMessages = {
  accept: "The user has been added",
  set_moderator: "User updated to moderator",
  deny: "The user has been deleted",
}

async function load() {
  isLoading.value = true
  try {
    const data = await socialService.getGroupWaitingList(route.params.group_id)
    users.value = data.users
    canAddModerators.value = data.canAddModerators
  } catch (error) {
    users.value = []
    showErrorNotification(error)
  } finally {
    isLoading.value = false
  }
}

async function answer(user, action) {
  try {
    await socialService.answerGroupJoinRequest(route.params.group_id, user.id, action)
    showSuccessNotification(t(successMessages[action]))
  } catch (error) {
    showErrorNotification(error)
  }
  await load()
}

function confirmDeny(user) {
  requireConfirmation({
    message: t("Please confirm your choice"),
    accept: () => answer(user, "deny"),
  })
}

onMounted(load)
</script>
