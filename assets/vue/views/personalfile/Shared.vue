<template>
  <SectionHeader
    :show-student-view-button="false"
    :title="t('Shared files')"
    size="3"
  >
    <BaseButton
      :label="t('Back')"
      :route="{ name: 'PersonalFileList', params: { node: route.params.node } }"
      icon="back"
      only-icon
      type="tertiary-alternative-text"
    />
  </SectionHeader>

  <BaseTable
    v-model:rows="pageSize"
    v-model:sort-field="sortField"
    v-model:sort-order="sortOrder"
    :is-loading="isLoading"
    :text-for-empty="t('No data available')"
    :total-items="totalItems"
    :values="files"
    data-key="@id"
    lazy
    @page="onPage"
    @sort="onSort"
  >
    <Column
      :header="t('Title')"
      field="resourceNode.title"
      sortable
    >
      <template #body="{ data }">
        <ResourceFileLink
          v-if="data.resourceNode.firstResourceFile"
          :resource="data"
        />
        <template v-else>
          <BaseIcon icon="folder-generic" />
          {{ data.resourceNode.title }}
        </template>
      </template>
    </Column>
    <Column
      :header="t('Size')"
      field="resourceNode.firstResourceFile.size"
      sortable
    >
      <template #body="{ data }">
        {{ data.resourceNode.firstResourceFile ? prettyBytes(data.resourceNode.firstResourceFile.size) : "" }}
      </template>
    </Column>
    <Column
      :header="t('Modified')"
      field="resourceNode.updatedAt"
      sortable
    >
      <template #body="{ data }">
        {{ relativeDatetime(data.resourceNode.updatedAt) }}
      </template>
    </Column>
    <Column>
      <template #body="{ data }">
        <div class="flex justify-end">
          <BaseButton
            :label="t('Details')"
            :route="{ name: 'PersonalFileShow', params: { node: route.params.node }, query: { id: data['@id'] } }"
            icon="information"
            only-icon
            size="small"
            type="primary-text"
          />
        </div>
      </template>
    </Column>
  </BaseTable>
</template>

<script setup>
import prettyBytes from "pretty-bytes"
import { onMounted, ref } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute } from "vue-router"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseIcon from "../../components/basecomponents/BaseIcon.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import ResourceFileLink from "../../components/documents/ResourceFileLink.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import { useFormatDate } from "../../composables/formatDate"
import { useNotification } from "../../composables/notification"
import personalFileService from "../../services/personalfile"

defineOptions({ name: "PersonalFileShared" })

const { t } = useI18n()
const route = useRoute()
const { relativeDatetime } = useFormatDate()
const { showErrorNotification } = useNotification()

const files = ref([])
const totalItems = ref(0)
const isLoading = ref(false)
const page = ref(1)
const pageSize = ref(20)
const sortField = ref("resourceNode.title")
const sortOrder = ref(1)

/**
 * Loads the current page of the files that other users share with the current user.
 */
async function load() {
  isLoading.value = true

  try {
    const result = await personalFileService.list({
      shared: 1,
      page: page.value,
      itemsPerPage: pageSize.value,
      [`order[${sortField.value}]`]: -1 === sortOrder.value ? "desc" : "asc",
    })

    files.value = result.items
    totalItems.value = result.totalItems
  } catch (error) {
    showErrorNotification(error)
  } finally {
    isLoading.value = false
  }
}

/**
 * @param {{page: number, rows: number}} event
 */
function onPage(event) {
  page.value = event.page + 1
  pageSize.value = event.rows
  load()
}

/**
 * Goes back to the first page with the new order.
 */
function onSort() {
  page.value = 1
  load()
}

onMounted(load)
</script>
