<template>
  <SectionHeader
    :show-student-view-button="false"
    :title="t('Edit')"
    size="3"
  >
    <BaseButton
      :label="t('Back')"
      :route="backRoute"
      icon="back"
      only-icon
      type="tertiary-alternative-text"
    />
  </SectionHeader>

  <form
    v-if="item"
    novalidate
    @submit.prevent="save"
  >
    <BaseInputTextWithVuelidate
      id="personal-file-title"
      v-model="item.title"
      :label="t('Title')"
      :vuelidate-property="v$.title"
      name="title"
    />
    <EditLinks
      v-model="item"
      :show-share-with-user="true"
      links-type="users"
    />
    <BaseButton
      :disabled="isSaving"
      :label="t('Save')"
      icon="save"
      is-submit
      type="success"
    />
  </form>

  <Loading :visible="isLoading" />
</template>

<script setup>
import useVuelidate from "@vuelidate/core"
import { required } from "@vuelidate/validators"
import { computed, onMounted, ref } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute, useRouter } from "vue-router"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseInputTextWithVuelidate from "../../components/basecomponents/BaseInputTextWithVuelidate.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import Loading from "../../components/Loading.vue"
import EditLinks from "../../components/resource_links/EditLinks.vue"
import { useNotification } from "../../composables/notification"
import personalFileService from "../../services/personalfile"
import { getResourceIri } from "../../utils/resourceIri"

defineOptions({ name: "PersonalFileUpdate" })

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const { showErrorNotification, showSuccessNotification } = useNotification()

const iri = getResourceIri(route.query.id, "personal_files")
const item = ref(null)
const isLoading = ref(true)
const isSaving = ref(false)

const backRoute = computed(() =>
  iri
    ? { name: "PersonalFileShow", params: { node: route.params.node }, query: { id: iri } }
    : { name: "PersonalFileList", params: { node: route.params.node } },
)

const v$ = useVuelidate({ title: { required } }, { title: computed(() => item.value?.title) })

/**
 * Saves the title and the users with whom the file is shared, and shows the file.
 */
async function save() {
  if (!(await v$.value.$validate())) {
    return
  }

  isSaving.value = true

  try {
    await personalFileService.updateFile(iri, {
      title: item.value.title,
      resourceLinkListFromEntity: item.value.resourceLinkListFromEntity,
    })
    showSuccessNotification(t("Saved"))
    await router.push(backRoute.value)
  } catch (error) {
    showErrorNotification(error)
  } finally {
    isSaving.value = false
  }
}

onMounted(async () => {
  if (!iri) {
    await router.replace(backRoute.value)

    return
  }

  try {
    item.value = await personalFileService.findByIri(iri)
  } catch (error) {
    showErrorNotification(error)
  } finally {
    isLoading.value = false
  }
})
</script>
