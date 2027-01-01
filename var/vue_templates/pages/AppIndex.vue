<script setup>
import { ref } from "vue"
import { useI18n } from "vue-i18n"
import SystemAnnouncementCardList from "../../../assets/vue/components/systemannouncement/SystemAnnouncementCardList.vue"
import PageCardList from "../../../assets/vue/components/page/PageCardList.vue"
import pageService from "../../../assets/vue/services/pageService"

const { locale } = useI18n()

const pages = ref([])

/**
 * Loads the enabled pages of the category "index" for the current language.
 * @returns {Promise<void>}
 */
async function findAllPages() {
  const { items } = await pageService.findAll({
    "category.title": "index",
    enabled: "1",
    locale: locale.value,
  })

  pages.value = items
}

findAllPages()
</script>

<template>
  <div class="container mx-auto flex flex-columm md:flex-row gap-8">
    <div class="flex-1 md:w-8/12 lg:order-0">
      <SystemAnnouncementCardList />

      <PageCardList :pages="pages" />
    </div>
  </div>
</template>
