<template>
  <BaseCard plain>
    <div class="p-4 text-center">
      <img
        :src="groupInfo.image || defaultGroupImage"
        :alt="groupInfo.title"
        class="mx-auto mb-4 h-24 w-24 rounded-full object-cover"
        loading="lazy"
      />
      <hr />
      <BaseButton
        v-if="groupInfo.isModerator"
        :label="t('Edit this group')"
        class="mt-4"
        icon="edit"
        type="primary"
        @click="showEditGroupDialog = true"
      />
    </div>
  </BaseCard>

  <GroupFormDialog
    v-if="groupInfo.isModerator"
    v-model:visible="showEditGroupDialog"
    :group="groupInfo"
    @saved="reload"
  />
</template>

<script setup>
import { inject, ref } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute, useRouter } from "vue-router"
import BaseCard from "../basecomponents/BaseCard.vue"
import BaseButton from "../basecomponents/BaseButton.vue"
import GroupFormDialog from "../usergroup/GroupFormDialog.vue"

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const groupInfo = inject("group-info")

const showEditGroupDialog = ref("1" === route.query.edit)
const defaultGroupImage = "/img/icons/64/group_na.png"

/**
 * The page of the group and this card read the group on their own: load both again.
 */
function reload(id) {
  window.location.assign(router.resolve({ name: "UserGroupShow", params: { group_id: id } }).href)
}
</script>
