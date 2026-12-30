<template>
  <div v-if="cat">
    <SectionHeader
      :show-student-view-button="false"
      :title="t('Rename folder')"
      size="3"
    >
      <BaseButton
        :label="t('Back')"
        :route="backTo"
        icon="back"
        only-icon
        type="tertiary-alternative-text"
      />
    </SectionHeader>

    <BaseInputText
      id="catTitle2"
      v-model="name"
      :error-text="t('This field is required')"
      :form-submitted="submitted"
      :is-invalid="submitted && !name.trim()"
      :label="t('Category name')"
      name="title"
    />

    <div class="flex justify-end gap-2">
      <BaseButton
        :label="t('Cancel')"
        :route="backTo"
        icon="close"
        type="tertiary-alternative"
      />
      <BaseButton
        :label="t('Save')"
        icon="save"
        type="success"
        @click="save"
      />
    </div>
  </div>
  <p
    v-else
    class="text-gray-90"
  >
    {{ t("Not found") }}
  </p>
</template>

<script setup>
import { ref, computed, onMounted } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute, useRouter } from "vue-router"
import service from "../../services/dropbox"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const cat = ref(null)
const name = ref("")
const submitted = ref(false)

const backTo = computed(() => ({ name: cat.value?.area === "received" ? "DropboxListReceived" : "DropboxListSent", params: route.params }))

onMounted(async () => {
  const all = (await service.listCategories({ area: "sent" })).concat(await service.listCategories({ area: "received" }))
  cat.value = all.find(c => c.id === Number(route.params.id))
  name.value = cat.value?.title || ""
})

async function save(){
  submitted.value = true
  if (!name.value.trim()) return
  await service.updateCategory({ id: route.params.id, title: name.value.trim() })
  router.push(backTo.value)
}
</script>
