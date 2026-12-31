<template>
  <div class="group-item flex items-center p-4 bg-white shadow-md rounded-md mb-4">
    <img
      v-if="group.pictureUrl"
      :src="group.pictureUrl"
      :alt="t('Group image')"
      class="w-16 h-16 rounded-full me-4"
    />
    <i
      v-else
      aria-hidden="true"
      class="mdi mdi-account-group-outline text-4xl text-gray-90 me-4"
    ></i>
    <div class="group-details flex-1">
      <BaseAppLink
        :url="`/resources/usergroups/show/${group.id}`"
        class="text-lg font-semibold text-primary hover:underline"
      >
        {{ group.title }}
      </BaseAppLink>
      <BaseIcon
        v-if="ADMIN === group.currentUserRole"
        :title="t('Admin')"
        class="ms-2"
        icon="star"
        size="small"
      />
      <BaseIcon
        v-else-if="MODERATOR === group.currentUserRole"
        :title="t('Moderator')"
        class="ms-2"
        icon="account-key"
        size="small"
      />
      <div class="group-info text-gray-90">
        <span class="group-member-count">
          {{ group.memberCount }} {{ 1 === group.memberCount ? t("Member") : t("Members") }}
        </span>
        <span class="group-description">{{ makeExcerpt(group.description, 100) }}</span>
      </div>
    </div>
    <BaseButton
      v-if="undefined === (group.currentUserRole ?? undefined)"
      :is-loading="isJoining"
      :label="t('Join group')"
      icon="join-group"
      type="primary"
      @click="join"
    />
  </div>
</template>

<script setup>
import { ref } from "vue"
import { useI18n } from "vue-i18n"
import { useRouter } from "vue-router"
import BaseAppLink from "../basecomponents/BaseAppLink.vue"
import BaseButton from "../basecomponents/BaseButton.vue"
import BaseIcon from "../basecomponents/BaseIcon.vue"
import { useNotification } from "../../composables/notification"
import socialService from "../../services/socialService"
import { useSecurityStore } from "../../store/securityStore"
import { makeExcerpt } from "../../utils/htmlText"

const ADMIN = 1
const MODERATOR = 5
const OPEN = 1

const props = defineProps({
  group: { type: Object, required: true },
})

const { t } = useI18n()
const router = useRouter()
const securityStore = useSecurityStore()
const { showSuccessNotification, showErrorNotification } = useNotification()
const isJoining = ref(false)

async function join() {
  isJoining.value = true
  try {
    await socialService.joinGroup(securityStore.user.id, props.group.id)
    // The moderators of a closed group answer the request.
    showSuccessNotification(
      OPEN === Number(props.group.visibility) ? t("User is subscribed to this group") : t("Invitation sent"),
    )
    await router.push({ name: "UserGroupShow", params: { group_id: props.group.id } })
  } catch (error) {
    showErrorNotification(error)
  } finally {
    isJoining.value = false
  }
}
</script>
