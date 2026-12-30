<template>
  <div class="space-y-4">
    <SectionHeader :title="t('Terms and Conditions')">
      <BaseButton
        :label="t('Edit Terms and Conditions')"
        icon="edit"
        type="secondary"
        @click="editTerms"
      />
    </SectionHeader>

    <BaseMessage type="warning">
      {{ t('You should create the "Term and Conditions" for all the available languages') }}
    </BaseMessage>

    <BaseTable
      :is-loading="isLoading"
      :values="terms"
    >
      <Column
        field="version"
        :header="t('Version')"
      ></Column>
      <Column
        field="language"
        :header="t('Language')"
      ></Column>

      <Column :header="t('Content')">
        <template #body="slotProps">
          <div
            dir="auto"
            v-html="sanitizeHtml(slotProps.data.content)"
          ></div>
        </template>
      </Column>

      <Column
        field="changes"
        :header="t('Changes')"
      ></Column>
      <Column
        field="typeLabel"
        :header="t('Type')"
      ></Column>
      <Column
        field="date"
        :header="t('Date')"
      >
        <template #body="slotProps">
          {{ formatDate(slotProps.data.date) }}
        </template>
      </Column>
    </BaseTable>
  </div>
</template>

<script setup>
import { onMounted, ref } from "vue"
import Column from "primevue/column"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import BaseMessage from "../../components/basecomponents/BaseMessage.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import { useI18n } from "vue-i18n"
import { useRouter } from "vue-router"
import languageService from "../../services/languageService"
import legalService from "../../services/legalService"
import { sanitizeHtml } from "../../utils/sanitizeHtml"

const { t } = useI18n()
const router = useRouter()
const terms = ref([])
const isLoading = ref(false)

async function fetchLanguageName(languageId) {
  try {
    const response = await languageService.find("/api/languages/" + languageId)
    if (response.ok) {
      const languageData = await response.json()
      return languageData.originalName
    }
  } catch (error) {
    console.error("Error loading language details:", error)
  }
  return null
}

onMounted(async () => {
  isLoading.value = true
  try {
    const { items } = await legalService.findAllType0()
    terms.value = await Promise.all(
      items.map(async (term) => {
        const languageName = await fetchLanguageName(term.languageId)
        return {
          ...term,
          language: languageName,
          typeLabel: getTypeLabel(term.type),
        }
      }),
    )
  } catch (error) {
    console.error("Error loading legal terms:", error)
  } finally {
    isLoading.value = false
  }
})

function getTypeLabel(typeValue) {
  const typeMap = {
    0: t("HTML"),
    1: t("Page Link"),
  }
  return typeMap[typeValue] || "Unknown"
}

function formatDate(timestamp) {
  const date = new Date(timestamp * 1000)
  const day = date.getDate().toString().padStart(2, "0")
  const month = (date.getMonth() + 1).toString().padStart(2, "0")
  const year = date.getFullYear()
  const hours = date.getHours().toString().padStart(2, "0")
  const minutes = date.getMinutes().toString().padStart(2, "0")
  const seconds = date.getSeconds().toString().padStart(2, "0")
  return `${day}/${month}/${year} ${hours}:${minutes}:${seconds}`
}

function editTerms() {
  router.push({ name: "TermsConditionsEdit" })
}
</script>
