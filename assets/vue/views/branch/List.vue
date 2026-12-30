<template>
  <div>
    <div
      v-if="isLoading"
      class="text-center py-8"
    >
      <i class="mdi mdi-loading mdi-spin mdi-24px" />
    </div>

    <div v-else-if="items.length === 0">
      <p class="text-gray-90 py-4">{{ t("No branches have been created yet") }}</p>
    </div>

    <BaseTable
      v-else
      :values="items"
      :is-loading="isLoading"
    >
      <Column
        :header="t('Title')"
        field="title"
      />
      <Column
        :header="t('Rooms')"
        field="roomCount"
      />
      <Column :exportable="false">
        <template #body="slotProps">
          <div class="text-end space-x-2 rtl:space-x-reverse">
            <BaseButton
              :label="t('Edit')"
              icon="pencil"
              only-icon
              size="small"
              type="secondary-text"
              @click="goToEdit(slotProps.data)"
            />
            <BaseButton
              :label="t('Delete')"
              icon="delete"
              only-icon
              size="small"
              type="danger-text"
              @click="confirmDelete(slotProps.data)"
            />
          </div>
        </template>
      </Column>
    </BaseTable>

    <Dialog
      v-model:visible="deleteDialog"
      :modal="true"
      :style="{ width: '450px' }"
      :header="t('Confirm')"
    >
      <div class="confirmation-content">
        <i
          class="mdi mdi-alert-circle-outline me-2"
          style="font-size: 2rem"
        />
        <span>{{ t("Are you sure you want to delete this item?") }}</span>
      </div>
      <template #footer>
        <Button
          :label="t('No')"
          class="p-button-outlined p-button-plain"
          icon="mdi mdi-close"
          @click="deleteDialog = false"
        />
        <Button
          :label="t('Yes')"
          class="p-button-secondary"
          icon="mdi mdi-check"
          @click="performDelete"
        />
      </template>
    </Dialog>
  </div>
</template>

<script setup>
import { inject, onMounted, ref } from "vue"
import { useRouter } from "vue-router"
import { useI18n } from "vue-i18n"
import { useNotification } from "../../composables/notification"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import branchService from "../../services/branchService"
import baseService from "../../services/baseService"

const { t } = useI18n()
const router = useRouter()
const { showSuccessNotification, showErrorNotification } = useNotification()
const layoutMenuItems = inject("layoutMenuItems")

const items = ref([])
const isLoading = ref(true)
const deleteDialog = ref(false)
const itemToDelete = ref(null)

async function loadItems() {
  isLoading.value = true
  try {
    items.value = await branchService.fetchWithCounts()
  } catch (e) {
    console.error(e)
  } finally {
    isLoading.value = false
  }
}

function goToEdit(item) {
  router.push({
    name: "BranchUpdate",
    query: { id: `/api/branches/${item.id}` },
  })
}

function confirmDelete(item) {
  itemToDelete.value = item
  deleteDialog.value = true
}

async function performDelete() {
  deleteDialog.value = false
  try {
    await baseService.delete(`/api/branches/${itemToDelete.value.id}`)
    showSuccessNotification(t("Deleted"))
    await loadItems()
  } catch (e) {
    showErrorNotification(e?.response?.status === 500 ? t("Cannot delete branch with rooms attached") : e)
  }
}

onMounted(() => {
  layoutMenuItems.value = [
    {
      label: t("New branch"),
      url: router.resolve({ name: "BranchCreate" }).href,
    },
  ]
  loadItems()
})
</script>
