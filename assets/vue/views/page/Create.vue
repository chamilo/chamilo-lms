<template>
  <div>
    <PageForm
      v-model="item"
      @submit="create"
    />
    <Loading :visible="isLoading" />
  </div>
</template>

<script setup>
import { ref } from "vue"
import { useSecurityStore } from "../../store/securityStore"

import PageForm from "../../components/page/Form.vue"
import Loading from "../../components/Loading.vue"

import { useDatatableCreate } from "../../composables/datatableCreate"
import { useNotification } from "../../composables/notification"

const securityStore = useSecurityStore()

const { isLoading, createItem, onCreated } = useDatatableCreate("Page")

const { showErrorNotification } = useNotification()

const item = ref({
  enabled: true,
  creator: securityStore.user["@id"],
  url: "/api/access_urls/" + window.access_url_id,
})

/**
 * Creates the page and goes back to the list of pages.
 * @param {Object} page
 * @returns {Promise<void>}
 */
async function create(page) {
  try {
    onCreated(await createItem(page))
  } catch (error) {
    showErrorNotification(error)
  }
}
</script>
