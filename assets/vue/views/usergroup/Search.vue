<template>
  <div class="search-container social-groups">
    <div class="search-header">
      <h2>{{ t("Results and feedback") }} {{ searchTerm }}</h2>
      <div class="p-inputgroup">
        <BaseInputText
          v-model="searchTerm"
          :placeholder="t('Search')"
          class="search-term-input"
          :label="t('Search term ...')"
        />
        <BaseButton
          icon="mdi mdi-magnify"
          :label="t('Search')"
          type="button"
          @click="performSearch"
        />
      </div>
    </div>
    <div class="p-grid search-results">
      <div
        v-for="group in searchResults"
        :key="group.id"
        class="p-col-12 p-md-4"
      >
        <div class="group-card">
          <div class="group-image">
            <i
              v-if="!group.pictureUrl"
              class="mdi mdi-account-group large-icon"
            ></i>
            <img
              v-else
              :src="group.pictureUrl"
              :alt="t('Group')"
            />
          </div>
          <div class="group-details">
            <h4 class="group-title">{{ group.title }}</h4>
            <p class="group-description">{{ makeExcerpt(group.description, 100) }}</p>
            <a
              :href="`/resources/usergroups/show/${extractGroupId(group)}`"
              class="group-title"
              >{{ t("See more") }}</a
            >
          </div>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
import { onMounted, ref } from "vue"
import { useI18n } from "vue-i18n"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import usergroupService from "../../services/usergroupService"
import { useRoute } from "vue-router"
import { makeExcerpt } from "../../utils/htmlText"

const { t } = useI18n()
const route = useRoute()
const searchTerm = ref("")
const searchResults = ref([])
onMounted(() => {
  if (route.query.q) {
    searchTerm.value = route.query.q
    performSearch()
  }
})
const performSearch = async () => {
  try {
    const { items } = await usergroupService.search(searchTerm.value)
    searchResults.value = items
  } catch (error) {
    console.error("Error performing search:", error)
    searchResults.value = []
  }
}
const extractGroupId = (group) => {
  const match = group["@id"].match(/\/api\/usergroup\/(\d+)/)
  return match ? match[1] : null
}
</script>
