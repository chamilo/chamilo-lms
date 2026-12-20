<script setup>
import BaseTag from "../../components/basecomponents/BaseTag.vue"
import BaseMessage from "../../components/basecomponents/BaseMessage.vue"
import { computed, ref, onMounted } from "vue"
import { useI18n } from "vue-i18n"
import usergroupAdminService from "../../services/usergroupAdminService"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseCheckbox from "../../components/basecomponents/BaseCheckbox.vue"
import BaseDialog from "../../components/basecomponents/BaseDialog.vue"
import BaseFileUpload from "../../components/basecomponents/BaseFileUpload.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseSelect from "../../components/basecomponents/BaseSelect.vue"
import BaseTextArea from "../../components/basecomponents/BaseTextArea.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import UsergroupMembersDialog from "../../components/usergroup/UsergroupMembersDialog.vue"
import { useConfirmation } from "../../composables/useConfirmation"

const { t } = useI18n()
const { requireConfirmation } = useConfirmation()

const isLoading = ref(false)
const isSaving = ref(false)
const items = ref([])
const totalItems = ref(0)
const search = ref("")
const currentPage = ref(1)
const pageSize = ref(20)

const showDialog = ref(false)
const membersDialog = ref({ visible: false, id: null, title: "" })

function openMembersDialog(item) {
  membersDialog.value = { visible: true, id: item.id, title: item.title }
}
const isEditing = ref(false)
const errorMessage = ref("")
const successMessage = ref("")

const form = ref({
  id: null,
  title: "",
  description: "",
  groupType: 0,
  url: "",
  visibility: "1",
  allowMembersToLeaveGroup: 0,
  pictureUrl: "",
  pictureFile: null,
  deletePicture: false,
})

const visibilityOptions = computed(() => [
  { label: t("Open"), value: "1" },
  { label: t("Closed"), value: "2" },
])

// The API stores these flags as 1/0; BaseCheckbox needs a boolean.
const isSocialGroup = computed({
  get: () => 1 === Number(form.value.groupType),
  set: (value) => (form.value.groupType = value ? 1 : 0),
})

const allowMembersToLeave = computed({
  get: () => 1 === Number(form.value.allowMembersToLeaveGroup),
  set: (value) => (form.value.allowMembersToLeaveGroup = value ? 1 : 0),
})

async function loadData() {
  isLoading.value = true
  errorMessage.value = ""
  try {
    const data = await usergroupAdminService.list({
      page: currentPage.value,
      limit: pageSize.value,
      search: search.value,
    })
    items.value = data.items
    totalItems.value = data.totalItems
  } catch {
    errorMessage.value = t("An error occurred")
  } finally {
    isLoading.value = false
  }
}

function onSearch() {
  currentPage.value = 1
  loadData()
}

function onPage(event) {
  currentPage.value = event.page + 1
  pageSize.value = event.rows
  loadData()
}

function openAddDialog() {
  isEditing.value = false
  form.value = {
    id: null,
    title: "",
    description: "",
    groupType: 0,
    url: "",
    visibility: "1",
    allowMembersToLeaveGroup: 0,
    pictureUrl: "",
    pictureFile: null,
    deletePicture: false,
  }
  errorMessage.value = ""
  showDialog.value = true
}

function openEditDialog(item) {
  isEditing.value = true
  form.value = {
    id: item.id,
    title: item.title,
    description: item.description ?? "",
    groupType: item.groupType,
    url: item.url ?? "",
    visibility: item.visibility ?? "1",
    allowMembersToLeaveGroup: item.allowMembersToLeaveGroup ?? 0,
    pictureUrl: item.pictureUrl ?? "",
    pictureFile: null,
    deletePicture: false,
  }
  errorMessage.value = ""
  showDialog.value = true
}

async function saveForm() {
  if (!form.value.title.trim()) {
    errorMessage.value = t("Title is required")
    return
  }

  isSaving.value = true
  errorMessage.value = ""

  try {
    const payload = new FormData()
    payload.append("title", form.value.title.trim())
    payload.append("description", form.value.description)
    payload.append("groupType", String(form.value.groupType))
    payload.append("url", form.value.url)
    payload.append("visibility", form.value.visibility)
    payload.append("allowMembersToLeaveGroup", String(form.value.allowMembersToLeaveGroup))
    if (form.value.pictureFile) {
      payload.append("picture", form.value.pictureFile)
    }
    if (form.value.deletePicture) {
      payload.append("deletePicture", "1")
    }

    if (isEditing.value && form.value.id) {
      await usergroupAdminService.update(form.value.id, payload)
      successMessage.value = t("Update successful")
    } else {
      await usergroupAdminService.create(payload)
      successMessage.value = t("Item added")
    }

    showDialog.value = false
    await loadData()
    setTimeout(() => {
      successMessage.value = ""
    }, 3000)
  } catch (err) {
    if (err.response?.status === 409) {
      errorMessage.value = t("Already exists")
    } else {
      errorMessage.value = t("An error occurred")
    }
  } finally {
    isSaving.value = false
  }
}

function confirmDelete(item) {
  requireConfirmation({
    message: t("Are you sure you want to delete this item?"),
    accept: () => performDelete(item),
  })
}

async function performDelete(item) {
  try {
    await usergroupAdminService.remove(item.id)
    successMessage.value = t("Deleted")
    await loadData()
    setTimeout(() => {
      successMessage.value = ""
    }, 3000)
  } catch {
    errorMessage.value = t("An error occurred")
  }
}

function groupTypeLabel(type) {
  return 1 === type ? t("Social") : t("Class")
}

onMounted(() => {
  loadData()
})
</script>

<template>
  <div class="flex flex-col gap-8">
    <SectionHeader :title="t('Classes')">
      <BaseButton
        :label="t('Export')"
        icon="file-export"
        type="primary"
        :to-url="'/admin/usergroups-data/export'"
      />
      <BaseButton
        :label="t('Import classes')"
        icon="file-upload"
        type="success"
        :route="{ name: 'AdminUsergroupImport' }"
      />
      <BaseButton
        :label="t('Import users')"
        icon="join-group"
        type="success"
        :route="{ name: 'AdminUsergroupUserImport' }"
      />
      <BaseButton
        :label="t('Add a class')"
        icon="plus"
        type="success"
        @click="openAddDialog"
      />
    </SectionHeader>

    <BaseMessage
      v-if="successMessage"
      type="success"
      variant="light"
    >
      {{ successMessage }}
    </BaseMessage>
    <BaseMessage
      v-if="errorMessage && !showDialog"
      type="danger"
      variant="light"
    >
      {{ errorMessage }}
    </BaseMessage>

    <form
      class="flex gap-4 items-end"
      @submit.prevent="onSearch"
    >
      <div class="flex-1 max-w-md">
        <BaseInputText
          id="usergroup-search"
          v-model="search"
          :label="t('Search classes')"
          name="search"
        />
      </div>
      <BaseButton
        :label="t('Search')"
        icon="search"
        is-submit
      />
    </form>

    <BaseTable
      :values="items"
      :total-items="totalItems"
      :is-loading="isLoading"
      :lazy="true"
      :rows="pageSize"
      @page="onPage"
    >
      <Column
        field="title"
        :header="t('Title')"
        sortable
      />
      <Column :header="t('Users')">
        <template #body="{ data }">
          <div class="flex items-center gap-1">
            <BaseAppLink
              :to="{ name: 'AdminUsergroupUsers', params: { id: data.id } }"
              class="table-link"
            >
              {{ data.userCount }}
            </BaseAppLink>
            <BaseButton
              v-if="data.userCount > 0"
              :label="t('Class members')"
              icon="account-group"
              only-icon
              size="small"
              type="primary-text"
              @click="openMembersDialog(data)"
            />
          </div>
        </template>
      </Column>
      <Column
        field="courseCount"
        :header="t('Courses')"
      />
      <Column
        field="sessionCount"
        :header="t('Course sessions')"
      />
      <Column :header="t('Type')">
        <template #body="{ data }">
          <BaseTag
            :label="groupTypeLabel(data.groupType)"
            :type="1 === data.groupType ? 'success' : 'info'"
            variant="light"
          />
        </template>
      </Column>
      <Column :header="t('Actions')">
        <template #body="{ data }">
          <div class="flex items-center gap-1">
            <BaseButton
              :label="t('Subscribe users to class')"
              icon="join-group"
              only-icon
              size="small"
              type="success"
              :route="{ name: 'AdminUsergroupAddUsers', params: { id: data.id } }"
            />
            <BaseButton
              :label="t('Subscribe class to courses')"
              icon="courses"
              only-icon
              size="small"
              type="success"
              :route="{ name: 'AdminUsergroupAddCourses', params: { id: data.id } }"
            />
            <BaseButton
              :label="t('Subscribe class to sessions')"
              icon="sessions"
              only-icon
              size="small"
              type="success"
              :route="{ name: 'AdminUsergroupAddSessions', params: { id: data.id } }"
            />
            <BaseButton
              :label="t('Preview class members and courses')"
              icon="list"
              only-icon
              size="small"
              type="primary"
              :route="{ name: 'AdminUsergroupPreview', params: { id: data.id } }"
            />
            <BaseButton
              :label="t('Edit')"
              icon="pencil"
              only-icon
              size="small"
              type="secondary-text"
              @click="openEditDialog(data)"
            />
            <BaseButton
              :label="t('Delete')"
              icon="delete"
              only-icon
              size="small"
              type="danger-text"
              @click="confirmDelete(data)"
            />
          </div>
        </template>
      </Column>
    </BaseTable>

    <UsergroupMembersDialog
      v-model:is-visible="membersDialog.visible"
      :title="membersDialog.title"
      :usergroup-id="membersDialog.id"
    />

    <BaseDialog
      v-model:is-visible="showDialog"
      :title="isEditing ? t('Edit') : t('Add a class')"
      :style="{ width: '32rem' }"
    >
      <div class="flex flex-col gap-4">
        <BaseMessage
          v-if="errorMessage"
          type="danger"
          variant="light"
        >
          {{ errorMessage }}
        </BaseMessage>

        <BaseInputText
          id="usergroup-title"
          v-model="form.title"
          :label="t('Title')"
          maxlength="255"
          name="title"
          show-required-marker
        />

        <BaseTextArea
          id="usergroup-description"
          v-model="form.description"
          label="Description"
          name="description"
          rows="3"
        />

        <BaseInputText
          id="usergroup-url"
          v-model="form.url"
          :label="t('URL')"
          name="url"
        />

        <BaseSelect
          id="usergroup-visibility"
          v-model="form.visibility"
          :label="t('Group permissions')"
          :options="visibilityOptions"
          name="visibility"
        />

        <BaseCheckbox
          id="usergroup-group-type"
          v-model="isSocialGroup"
          :label="t('Social group')"
          name="groupType"
        />

        <BaseCheckbox
          id="usergroup-allow-leave"
          v-model="allowMembersToLeave"
          :label="t('Allow members to leave group')"
          name="allowMembersToLeaveGroup"
        />

        <div
          v-if="isEditing && form.pictureUrl && !form.deletePicture"
          class="flex items-center gap-3"
        >
          <img
            :src="form.pictureUrl"
            class="w-16 h-16 rounded object-cover border border-gray-25"
            alt=""
          />
          <BaseCheckbox
            id="usergroup-delete-picture"
            v-model="form.deletePicture"
            :label="t('Remove picture')"
            name="deletePicture"
          />
        </div>

        <BaseFileUpload
          id="usergroup-picture"
          :field-label="t('Picture')"
          :label="t('Choose file')"
          accept="image/*"
          name="picture"
          size="small"
          @file-selected="(file) => (form.pictureFile = file)"
        />
      </div>

      <template #footer>
        <BaseButton
          :label="isEditing ? t('Save') : t('Add')"
          :is-loading="isSaving"
          :type="isEditing ? 'secondary' : 'success'"
          icon="save"
          @click="saveForm"
        />
      </template>
    </BaseDialog>
  </div>
</template>
