<template>
  <div>
    <SectionHeader
      :show-student-view-button="false"
      :title="t('New folder')"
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
      id="catTitle"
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
        :label="t('Create category')"
        icon="save"
        type="success"
        @click="save"
      />
    </div>
  </div>
</template>

<script setup>
import { ref, computed } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute, useRouter } from "vue-router"

import service from "../../services/dropbox"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const area = route.query.area === "received" ? "received" : "sent"
const name = ref("")
const submitted = ref(false)

const backTo = computed(() => ({ name: area === "sent" ? "DropboxListSent" : "DropboxListReceived", params: route.params }))

async function save(){
  submitted.value = true
  if (!name.value.trim()) return
  await service.createCategory({ title: name.value.trim(), area })
  router.push(backTo.value)
}
</script>
