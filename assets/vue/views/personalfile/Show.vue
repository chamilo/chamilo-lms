<template>
  <SectionHeader
    :show-student-view-button="false"
    :title="item?.title ?? t('File')"
    size="3"
  >
    <BaseButton
      :label="t('Back')"
      :route="listRoute"
      icon="back"
      only-icon
      type="tertiary-alternative-text"
    />
    <template v-if="canEdit">
      <BaseButton
        :label="t('Edit')"
        :route="{ name: 'PersonalFileUpdate', params: { node: route.params.node }, query: { id: item['@id'] } }"
        icon="edit"
        only-icon
        type="secondary-text"
      />
      <BaseButton
        :label="t('Delete')"
        icon="delete"
        only-icon
        type="danger-text"
        @click="confirmDelete"
      />
    </template>
  </SectionHeader>

  <div
    v-if="item"
    class="flex flex-col gap-4 md:flex-row"
  >
    <div class="flex justify-center md:w-1/2">
      <img
        v-if="file?.image"
        :alt="item.title"
        :src="item.contentUrl"
        class="max-w-full"
      />
      <video
        v-else-if="file?.video"
        class="max-w-full"
        controls
      >
        <source :src="item.contentUrl" />
      </video>
      <BaseIcon
        v-else
        :icon="file ? 'file-generic' : 'folder-generic'"
        size="big"
      />
    </div>

    <div class="flex flex-col gap-4 md:w-1/2">
      <dl class="flex flex-col gap-4">
        <div
          v-for="{ label, value } in details"
          :key="label"
        >
          <dt class="text-caption text-gray-90">{{ label }}</dt>
          <dd>{{ value || "-" }}</dd>
        </div>
      </dl>

      <div v-if="file">
        <BaseButton
          :label="t('Download file')"
          :to-url="item.downloadUrl"
          icon="download"
          type="primary"
        />
      </div>

      <ShowLinks :item="item" />
    </div>
  </div>

  <Loading :visible="isLoading" />
</template>

<script setup>
import { computed, onMounted, ref } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute, useRouter } from "vue-router"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseIcon from "../../components/basecomponents/BaseIcon.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import Loading from "../../components/Loading.vue"
import ShowLinks from "../../components/resource_links/ShowLinks.vue"
import { useFormatDate } from "../../composables/formatDate"
import { useNotification } from "../../composables/notification"
import { useConfirmation } from "../../composables/useConfirmation"
import personalFileService from "../../services/personalfile"
import { useSecurityStore } from "../../store/securityStore"
import { getResourceIri } from "../../utils/resourceIri"

defineOptions({ name: "PersonalFileShow" })

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const { relativeDatetime } = useFormatDate()
const { showErrorNotification, showSuccessNotification } = useNotification()
const { requireConfirmation } = useConfirmation()
const securityStore = useSecurityStore()

const item = ref(null)
const isLoading = ref(true)

const listRoute = computed(() => ({ name: "PersonalFileList", params: { node: route.params.node } }))
const file = computed(() => item.value?.resourceNode.firstResourceFile)

// The API checks the same rule: a user with whom the file is shared can only read it.
const canEdit = computed(
  () =>
    null !== item.value &&
    (securityStore.isAdmin || item.value.resourceNode.creator?.["@id"] === securityStore.user?.["@id"]),
)

const details = computed(() => [
  { label: t("Author"), value: item.value.resourceNode.creator?.username },
  { label: t("Comment"), value: item.value.comment },
  { label: t("Created at"), value: relativeDatetime(item.value.resourceNode.createdAt) },
  { label: t("Updated at"), value: relativeDatetime(item.value.resourceNode.updatedAt) },
])

/**
 * Asks for confirmation, deletes the file and goes back to the list.
 */
function confirmDelete() {
  requireConfirmation({
    message: t("Are you sure you want to delete {0}?", [item.value.title]),
    accept: async () => {
      try {
        await personalFileService.deleteFile(item.value["@id"])
        showSuccessNotification(t("Deleted"))
        await router.push(listRoute.value)
      } catch (error) {
        showErrorNotification(error)
      }
    },
  })
}

onMounted(async () => {
  const iri = getResourceIri(route.query.id, "personal_files")

  if (!iri) {
    await router.replace(listRoute.value)

    return
  }

  try {
    item.value = await personalFileService.findByIri(iri)
  } catch (error) {
    showErrorNotification(error)
  } finally {
    isLoading.value = false
  }
})
</script>
