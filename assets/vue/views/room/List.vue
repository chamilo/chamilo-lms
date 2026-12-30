<template>
  <div>
    <div
      v-if="isLoading"
      class="text-center py-8"
    >
      <i class="mdi mdi-loading mdi-spin mdi-24px" />
    </div>

    <div v-else-if="items.length === 0">
      <p class="text-gray-90 py-4">{{ t("No rooms have been created yet") }}</p>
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
      <Column :header="t('Branch')">
        <template #body="slotProps">
          {{ slotProps.data.branch?.title || "-" }}
        </template>
      </Column>
      <Column :header="t('Floor number')">
        <template #body="slotProps">
          {{ slotProps.data.floorNumber ?? "-" }}
        </template>
      </Column>
      <Column :header="t('Capacity')">
        <template #body="slotProps">
          {{ slotProps.data.capacity ?? "-" }}
        </template>
      </Column>
      <Column :header="t('Courses')">
        <template #body="slotProps">
          <BaseButton
            v-if="slotProps.data.courseCount > 0"
            :label="String(slotProps.data.courseCount)"
            icon="courses"
            size="small"
            type="primary-text"
            @click="showCourses(slotProps.data)"
          />
          <span v-else>0</span>
        </template>
      </Column>
      <Column :exportable="false">
        <template #body="slotProps">
          <div class="text-end space-x-2 rtl:space-x-reverse">
            <BaseButton
              :label="t('Occupation')"
              icon="calendar-clock"
              only-icon
              size="small"
              type="primary-text"
              @click="goToOccupation(slotProps.data)"
            />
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

    <Dialog
      v-model:visible="coursesDialog"
      :modal="true"
      :style="{ width: '550px' }"
      :header="coursesDialogTitle"
    >
      <div
        v-if="isLoadingCourses"
        class="text-center py-4"
      >
        <i class="mdi mdi-loading mdi-spin mdi-24px" />
      </div>
      <ul
        v-else-if="coursesList.length > 0"
        class="list-none p-0 m-0"
      >
        <li
          v-for="course in coursesList"
          :key="course.id"
          class="py-2 border-b border-gray-25 last:border-0"
        >
          <BaseAppLink
            :to="{ name: 'CourseHome', params: { id: course.id } }"
            class="text-primary hover:underline"
          >
            {{ course.title }}
            <span
              v-if="course.code"
              class="text-gray-90 text-body-2 ms-1"
              >({{ course.code }})</span
            >
          </BaseAppLink>
        </li>
      </ul>
    </Dialog>
  </div>
</template>

<script setup>
import { inject, onMounted, ref } from "vue"
import { useRouter } from "vue-router"
import { useI18n } from "vue-i18n"
import { useNotification } from "../../composables/notification"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import roomService from "../../services/roomService"
import baseService from "../../services/baseService"

const { t } = useI18n()
const router = useRouter()
const { showSuccessNotification, showErrorNotification } = useNotification()
const layoutMenuItems = inject("layoutMenuItems")

const items = ref([])
const isLoading = ref(true)
const deleteDialog = ref(false)
const itemToDelete = ref(null)
const coursesDialog = ref(false)
const coursesDialogTitle = ref("")
const coursesList = ref([])
const isLoadingCourses = ref(false)

async function loadItems() {
  isLoading.value = true
  try {
    items.value = await roomService.fetchWithCounts()
  } catch (e) {
    console.error(e)
  } finally {
    isLoading.value = false
  }
}

function goToEdit(item) {
  router.push({
    name: "RoomUpdate",
    query: { id: `/api/rooms/${item.id}` },
  })
}

function goToOccupation(item) {
  router.push({
    name: "RoomOccupation",
    params: { id: item.id },
  })
}

async function showCourses(item) {
  coursesDialogTitle.value = t("Courses linked to {0}", [item.title])
  coursesList.value = []
  coursesDialog.value = true
  isLoadingCourses.value = true
  try {
    coursesList.value = await roomService.getCourses(item.id)
  } catch (e) {
    console.error(e)
  } finally {
    isLoadingCourses.value = false
  }
}

function confirmDelete(item) {
  itemToDelete.value = item
  deleteDialog.value = true
}

async function performDelete() {
  deleteDialog.value = false
  try {
    await baseService.delete(`/api/rooms/${itemToDelete.value.id}`)
    showSuccessNotification(t("Deleted"))
    await loadItems()
  } catch (e) {
    showErrorNotification(e?.response?.status === 500 ? t("Cannot delete room with courses attached") : e)
  }
}

onMounted(() => {
  layoutMenuItems.value = [
    {
      label: t("New room"),
      url: router.resolve({ name: "RoomCreate" }).href,
    },
  ]
  loadItems()
})
</script>
