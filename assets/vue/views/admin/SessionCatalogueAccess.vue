<script setup>
import { computed, onMounted, ref, watch } from "vue"
import { useI18n } from "vue-i18n"
import Message from "primevue/message"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseCheckbox from "../../components/basecomponents/BaseCheckbox.vue"
import BaseMultiSelect from "../../components/basecomponents/BaseMultiSelect.vue"
import LayoutFormButtons from "../../components/layout/LayoutFormButtons.vue"
import { useConfirmation } from "../../composables/useConfirmation"
import baseService from "../../services/baseService"

const props = defineProps({ sessionId: { type: Number, required: true } })
const emit = defineEmits(["dirty", "busy"])
const { t } = useI18n()
const { requireConfirmation } = useConfirmation()
const context = { cid: 0, sid: 0, gid: 0 }
const config = { skipCourseContext: true }
const endpoint = `/admin/session-catalogue-access-data/${props.sessionId}`
const data = ref(null)
const selected = ref([])
const replaceUnrestricted = ref(false)
const loading = ref(false)
const saving = ref(false)
const uncertain = ref(false)
const error = ref("")
const success = ref(false)
const dirty = computed(
  () =>
    Boolean(data.value) &&
    (replaceUnrestricted.value ||
      selected.value.length !== data.value.assigned.length ||
      selected.value.some((id) => !data.value.assigned.includes(id))),
)
const canSave = computed(() => dirty.value && (!data.value.unrestricted || replaceUnrestricted.value))
watch(dirty, (value) => emit("dirty", value))
watch(saving, (value) => emit("busy", value))
function setData(response) {
  data.value = response
  selected.value = [...response.assigned]
  replaceUnrestricted.value = false
}
async function load() {
  loading.value = true
  error.value = ""
  uncertain.value = false
  success.value = false
  try {
    setData(await baseService.get(endpoint, context, config))
  } catch (exception) {
    data.value = null
    error.value = t(exception?.response?.data?.error || "Error")
  } finally {
    loading.value = false
  }
}
function confirmSave() {
  if (!canSave.value || saving.value || uncertain.value) return
  requireConfirmation({ message: t("Please confirm your choice"), accept: save })
}
async function save() {
  if (!canSave.value || saving.value || uncertain.value) return
  saving.value = true
  error.value = ""
  success.value = false
  try {
    const response = await baseService.post(
      endpoint,
      { ids: [...selected.value], revision: data.value.revision, replaceUnrestricted: replaceUnrestricted.value },
      {},
      { ...config, params: context },
    )
    setData(response)
    success.value = true
  } catch (exception) {
    error.value = t(exception?.response?.data?.error || "Error")
    uncertain.value = !exception?.response || exception.response.status === 409 || exception.response.status >= 500
  } finally {
    saving.value = false
  }
}
onMounted(load)
</script>

<template>
  <div class="flex flex-col gap-4">
    <p
      v-if="loading"
      role="status"
    >
      {{ t("Loading...") }}
    </p>
    <Message
      v-if="error"
      severity="error"
      :closable="false"
      >{{ error }}</Message
    >
    <Message
      v-if="success"
      severity="success"
      :closable="false"
      >{{ t("Saved.") }}</Message
    >
    <template v-if="data">
      <h2 class="text-lg font-semibold">{{ data.title }}</h2>
      <Message
        severity="info"
        :closable="false"
      >
        {{
          t(
            "Select classes for which this session will be visible for subscription in the catalogue. Subscription rules still apply apart from it being visible in the catalogue.",
          )
        }}
      </Message>
      <form
        class="flex flex-col gap-4"
        @submit.prevent="confirmSave"
      >
        <div :inert="saving || uncertain">
          <Message
            v-if="data.unrestricted"
            severity="warn"
            :closable="false"
          >
            {{ t("This session has an unrestricted catalogue rule.") }}
          </Message>
          <BaseCheckbox
            v-if="data.unrestricted"
            id="replace_unrestricted"
            v-model="replaceUnrestricted"
            name="replace_unrestricted"
            :label="t('Replace the unrestricted catalogue rule')"
          />
          <BaseMultiSelect
            v-model="selected"
            input-id="selected_usergroups"
            :label="t('User groups list')"
            :options="data.groups"
            option-label="label"
            option-value="id"
            filter
            :is-loading="saving"
          />
        </div>
        <LayoutFormButtons>
          <BaseButton
            :label="t('Reset')"
            icon="close"
            type="tertiary-alternative"
            :disabled="saving || uncertain || !dirty"
            @click="setData(data)"
          />
          <BaseButton
            v-if="uncertain"
            :label="t('Reload')"
            icon="back"
            type="primary"
            :disabled="saving"
            @click="load"
          />
          <BaseButton
            id="session-catalogue-save"
            :label="t('Save')"
            icon="save"
            type="success"
            is-submit
            :disabled="saving || uncertain || !canSave"
            :is-loading="saving"
          />
        </LayoutFormButtons>
      </form>
    </template>
  </div>
</template>
