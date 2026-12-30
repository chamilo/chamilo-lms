<template>
  <div class="flex w-full flex-col gap-6">
    <SectionHeader
      :show-student-view-button="false"
      :title="t('Create an interactive learning app')"
    >
      <BaseButton
        :label="t('Back')"
        icon="back"
        only-icon
        type="tertiary-alternative-text"
        @click="cancel"
      />
    </SectionHeader>

    <div
      v-if="loading"
      class="animate-pulse rounded-2xl border border-gray-25 bg-white p-8"
    >
      <div class="mb-4 h-8 w-1/3 rounded bg-gray-15" />
      <div class="h-44 rounded bg-gray-15" />
    </div>

    <BaseMessage
      v-else-if="loadError"
      type="danger"
    >
      {{ t("An error occurred") }}
    </BaseMessage>

    <BaseMessage
      v-else-if="!configuration.enabled"
      type="warning"
    >
      {{ t("AI Toolbox") }}: {{ t("Disabled") }}
    </BaseMessage>

    <BaseMessage
      v-else-if="configuration.providers.length === 0"
      type="warning"
    >
      {{ t("No AI text providers configured.") }}
    </BaseMessage>

    <form
      v-else
      class="mx-auto flex w-full max-w-6xl flex-col gap-5"
      @submit.prevent="generate"
    >
      <BaseMessage
        v-if="generationError"
        type="danger"
      >
        {{ generationError }}
      </BaseMessage>
      <p class="text-gray-90">
        {{
          t(
            "Describe the activity. Chamilo will generate a versioned SCORM application with progress and score tracking.",
          )
        }}
      </p>

      <div class="grid grid-cols-1 gap-5 lg:grid-cols-[minmax(0,2fr)_minmax(18rem,1fr)]">
        <div class="flex flex-col gap-5">
          <section>
            <SectionHeader
              :show-student-view-button="false"
              :title="t('Application')"
              size="3"
            />
            <div class="flex flex-col gap-5">
              <BaseInputText
                id="toolbox-title"
                v-model="form.title"
                name="toolbox_title"
                :error-text="t('Required field')"
                :form-submitted="formSubmitted"
                :is-invalid="titleInvalid"
                :label="t('Title')"
                maxlength="255"
                required
              />

              <BaseTextArea
                id="toolbox-description"
                v-model="form.description"
                name="toolbox_description"
                label="Description"
                :rows="3"
              />

              <BaseTextArea
                id="toolbox-prompt"
                v-model="form.prompt"
                name="toolbox_prompt"
                :error-text="t('Required field')"
                :form-submitted="formSubmitted"
                :is-invalid="promptInvalid"
                label="What should the application do?"
                :rows="10"
                required
              />

              <div
                v-if="configuration.providers.length === 1"
                class="rounded-xl border border-gray-25 bg-gray-10 p-3 text-body-2 text-gray-90"
              >
                <div class="text-caption text-gray-90">{{ t("AI provider") }}</div>
                <div class="mt-1 font-semibold text-gray-90">{{ configuration.providers[0].label }}</div>
              </div>
              <BaseSelect
                v-else-if="configuration.providers.length > 1"
                id="toolbox-provider"
                v-model="form.provider"
                name="toolbox_provider"
                :is-invalid="providerInvalid"
                :label="t('AI provider')"
                :message-text="providerInvalid ? t('Required field') : null"
                :options="configuration.providers"
                option-label="label"
                option-value="value"
              />
            </div>
          </section>

          <div class="flex flex-wrap justify-end gap-3">
            <BaseButton
              :disabled="generating"
              :label="t('Cancel')"
              icon="close"
              type="tertiary-alternative"
              @click="cancel"
            />
            <BaseButton
              id="generate-toolbox-app"
              name="generate_toolbox_app"
              :disabled="generating"
              icon="robot"
              :is-loading="generating"
              is-submit
              :label="generating ? t('Please wait, this could take a while...') : t('Generate')"
              type="primary"
            />
          </div>
        </div>

        <aside class="h-fit lg:sticky lg:top-4">
          <SectionHeader
            :show-student-view-button="false"
            :title="t('How it works')"
            size="3"
          />
          <div class="flex flex-col gap-4 text-body-2 text-gray-90">
            <div class="flex gap-3">
              <BaseIcon
                class="mt-0.5 shrink-0 text-primary"
                icon="robot"
              />
              <div>
                <strong class="block text-gray-90">{{ t("AI generation") }}</strong>
                <span>{{ t("The app is generated from your instructions and stored as version 1.") }}</span>
              </div>
            </div>
            <div class="flex gap-3">
              <BaseIcon
                class="mt-0.5 shrink-0 text-primary"
                icon="play-box-outline"
              />
              <div>
                <strong class="block text-gray-90">SCORM 1.2</strong>
                <span>{{ t("Learner progress, score and resume data are reported to Chamilo.") }}</span>
              </div>
            </div>
            <div class="flex gap-3">
              <BaseIcon
                class="mt-0.5 shrink-0 text-primary"
                icon="restore"
              />
              <div>
                <strong class="block text-gray-90">{{ t("Versions") }}</strong>
                <span>{{ t("Future improvements create new versions without deleting previous ones.") }}</span>
              </div>
            </div>
          </div>

          <div class="mt-5 rounded-xl border border-gray-25 bg-gray-15 p-4 text-caption leading-5 text-gray-90">
            <strong class="block text-gray-90">{{ t("Tip") }}</strong>
            {{
              t(
                "Include the learning objective, rules, levels, scoring and what should happen when the learner finishes.",
              )
            }}
          </div>
        </aside>
      </div>
    </form>
  </div>
</template>

<script setup>
import { computed, onMounted, reactive, ref } from "vue"
import { storeToRefs } from "pinia"
import { useI18n } from "vue-i18n"
import { useRoute, useRouter } from "vue-router"
import { useCidReqStore } from "../../store/cidReq"
import toolboxService from "../../services/toolboxService"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseIcon from "../../components/basecomponents/BaseIcon.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseSelect from "../../components/basecomponents/BaseSelect.vue"
import BaseTextArea from "../../components/basecomponents/BaseTextArea.vue"
import BaseMessage from "../../components/basecomponents/BaseMessage.vue"
import { useNotification } from "../../composables/notification"

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const { course, session } = storeToRefs(useCidReqStore())
const { showSuccessNotification, showErrorNotification } = useNotification()

const loading = ref(true)
const loadError = ref(false)
const generating = ref(false)
const generationError = ref("")
const formSubmitted = ref(false)
const configuration = reactive({ enabled: false, canCreate: false, providers: [] })
const form = reactive({ title: "", description: "", prompt: "", provider: "" })

const context = computed(() => ({
  cid: course.value?.id ?? Number(route.query.cid ?? 0),
  sid: session.value?.id ?? Number(route.query.sid ?? 0),
  gid: Number(route.query.gid ?? 0),
}))

const titleInvalid = computed(() => formSubmitted.value && form.title.trim() === "")
const promptInvalid = computed(() => formSubmitted.value && form.prompt.trim() === "")
const providerInvalid = computed(
  () => formSubmitted.value && configuration.providers.length > 1 && form.provider.trim() === "",
)

onMounted(loadConfiguration)

async function loadConfiguration() {
  loading.value = true
  loadError.value = false
  try {
    const data = await toolboxService.getItems(context.value)
    configuration.enabled = data?.enabled === true
    configuration.canCreate = data?.canCreate === true
    configuration.providers = Array.isArray(data?.providers) ? data.providers : []
    if (!configuration.providers.some((provider) => provider.value === form.provider)) {
      form.provider = configuration.providers[0]?.value ?? ""
    }
  } catch (error) {
    loadError.value = true
    showErrorNotification(error)
  } finally {
    loading.value = false
  }
}

async function generate() {
  formSubmitted.value = true
  if (titleInvalid.value || promptInvalid.value || providerInvalid.value) return
  if (!configuration.canCreate) {
    showErrorNotification(t("You are not allowed to create content in this context."))
    return
  }

  generationError.value = ""
  generating.value = true
  const startedAt = Date.now()
  try {
    const item = await toolboxService.createItem(context.value, {
      title: form.title.trim(),
      description: form.description.trim(),
      prompt: form.prompt.trim(),
      provider: form.provider || null,
    })
    showSuccessNotification(t("The application was generated successfully."))
    await router.push({
      name: "ToolboxDetail",
      params: { node: route.params.node, itemId: item.id },
      query: route.query,
    })
  } catch (error) {
    generationError.value = extractGenerationError(error, Date.now() - startedAt)
    showErrorNotification(error)
  } finally {
    generating.value = false
  }
}

function extractGenerationError(error, elapsedMs = 0) {
  const status = Number(error?.response?.status ?? 0)
  if (status === 504) {
    const elapsedSeconds = Math.max(1, Math.round(elapsedMs / 1000))

    return `The web server stopped AI generation after about ${elapsedSeconds} seconds (HTTP 504). This is a server/gateway timeout and can be different from the AI provider timeout.`
  }

  const data = error?.response?.data

  return (
    data?.["hydra:description"] ||
    data?.detail ||
    data?.message ||
    (typeof data?.error === "string" ? data.error : "") ||
    error?.message ||
    t("An error occurred")
  )
}

function cancel() {
  router.push({ name: "ToolboxList", params: { node: route.params.node }, query: route.query })
}
</script>
