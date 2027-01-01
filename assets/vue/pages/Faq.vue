<template>
  <!-- List of pages of category "faq" -->
  <div class="container mx-auto flex gap-8">
    <div
      v-if="pages.length"
      class="flex-1"
    >
      <PageCardList :pages="pages" />
    </div>
  </div>
</template>

<script setup>
import { ref } from "vue"
import { useI18n } from "vue-i18n"
import PageCardList from "../components/page/PageCardList"
import pageService from "../services/pageService"

const { locale } = useI18n()

const pages = ref([])

/**
 * Loads the enabled pages of the category "faq" for the current language.
 * @returns {Promise<void>}
 */
async function findAllPages() {
  const { items } = await pageService.findAll({
    "category.title": "faq",
    enabled: "1",
    locale: [locale.value, "all"],
  })

  pages.value = items
}

findAllPages()
</script>
