<template>
  <div class="friends-invitations">
    <BaseCard
      class="bg-white mt-4"
      plain
    >
      <template #header>
        <div class="px-4 py-2 bg-gray-15 border-b border-gray-25">
          <h2 class="text-xl font-semibold">{{ title }}</h2>
        </div>
      </template>
      <hr class="my-4" />
      <div
        v-if="invitations && invitations.length > 0"
        class="space-y-4"
      >
        <div
          v-for="invitation in invitations"
          :key="invitation.id"
          class="flex items-center p-4 border rounded-lg shadow-sm bg-white"
        >
          <img
            :src="invitation.itemPicture"
            :alt="t('Item picture')"
            class="w-16 h-16 rounded-full"
          />
          <div class="ms-4 flex-grow">
            <h4 class="text-lg font-semibold">
              <BaseAppLink
                :to="
                  isGroup
                    ? { name: 'UserGroupShow', params: { group_id: invitation.itemId } }
                    : { name: 'SocialWall', query: { uid: invitation.itemId } }
                "
                class="text-primary hover:underline"
              >
                {{ invitation.itemName }}
              </BaseAppLink>
            </h4>
            <p class="text-gray-90">{{ invitation.content }}</p>
            <span class="text-body-2 text-gray-90">{{ invitation.date }}</span>
          </div>
          <div class="flex space-x-2">
            <BaseButton
              v-if="invitation.canAccept"
              class="ms-2"
              icon="check"
              :label="t('Accept')"
              type="success"
              @click="emitEvent('accept', invitation.itemId)"
            />
            <BaseButton
              v-if="invitation.canDeny"
              class="ms-2"
              icon="close"
              :label="t('Deny')"
              type="danger"
              @click="emitEvent('deny', invitation.itemId)"
            />
          </div>
        </div>
      </div>
      <div
        v-else
        class="p-4 text-center text-gray-90"
      >
        <p>{{ t("No invitations or records found") }}</p>
      </div>
    </BaseCard>
  </div>
</template>

<script setup>
import BaseCard from "../basecomponents/BaseCard.vue"
import BaseButton from "../basecomponents/BaseButton.vue"
import { useI18n } from "vue-i18n"

const { t } = useI18n()
const props = defineProps({
  invitations: Array,
  title: String,
  isGroup: Boolean,
})
const emit = defineEmits(["accept", "deny"])

function emitEvent(event, id) {
  emit(event, id)
}
</script>
