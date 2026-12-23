<template>
  <section class="space-y-6">
    <BaseToolbar class="border-b border-gray-25 bg-white">
      <template #start>
        <div class="flex items-center gap-2">
          <BaseButton
            icon="home"
            :label="t('Home')"
            only-icon
            size="large"
            type="primary-text"
            class="!flex !h-12 !w-12 !items-center !justify-center !rounded-xl !p-0 [&_.p-button-icon]:!text-2xl"
            :route="getWikiRoute()"
          />
        </div>
      </template>
    </BaseToolbar>

    <div
      v-if="isLoading"
      class="rounded-xl border border-gray-20 bg-white p-6 text-center text-sm text-gray-90 shadow-sm"
      role="status"
    >
      {{ t("Loading...") }}
    </div>

    <section v-else-if="!loadFailed">
      <SectionHeader
        :show-student-view-button="false"
        :title="t('Wiki settings')"
        icon="settings"
        size="3"
      />

      <div class="space-y-6">
        <BaseMessage type="info">
          {{
            t(
              "These settings apply to the whole course, including its sessions and groups.",
            )
          }}
        </BaseMessage>

        <BaseMessage
          v-if="form.enabled === '0'"
          type="warning"
        >
          {{
            t(
              "Disabling Wiki blocks normal Wiki pages and actions. This settings page remains available to course teachers.",
            )
          }}
        </BaseMessage>

        <div class="grid gap-x-4 md:grid-cols-2">
          <BaseSelect
            id="wiki-enabled"
            v-model="form.enabled"
            name="enabled"
            :label="t('Enabled')"
            :options="yesNoOptions"
          />

          <BaseSelect
            id="wiki-categories-enabled"
            v-model="form.categoriesEnabled"
            name="wiki_categories_enabled"
            :label="t('Wiki categories enabled')"
            :options="yesNoOptions"
          />

          <BaseSelect
            id="wiki-html-strict-filtering"
            v-model="form.htmlStrictFiltering"
            name="wiki_html_strict_filtering"
            :label="t('Wiki html permissive filtering')"
            :options="yesNoOptions"
          />
          <p class="text-sm text-gray-50 md:col-span-2">
            {{
              t(
                "Less secure: wiki content from all users, including learners, is displayed with the permissive trusted-teacher HTML filtering, which can allow scripts. Enable only if every wiki editor is trusted.",
              )
            }}
          </p>
        </div>
      </div>

      <div class="flex flex-wrap justify-end gap-3">
        <BaseButton
          icon="back"
          :label="t('Cancel')"
          type="tertiary-alternative"
          :disabled="isSaving"
          @click="goBack"
        />
        <BaseButton
          icon="save"
          :label="t('Save settings')"
          type="success"
          :is-loading="isSaving"
          :disabled="isSaving"
          @click="saveSettings"
        />
      </div>
    </section>
  </section>
</template>

<script setup>
import { computed, onMounted, reactive, ref } from "vue";
import { useI18n } from "vue-i18n";
import SectionHeader from "../../components/layout/SectionHeader.vue";
import { useRoute, useRouter } from "vue-router";
import BaseButton from "../../components/basecomponents/BaseButton.vue";
import BaseMessage from "../../components/basecomponents/BaseMessage.vue";
import BaseSelect from "../../components/basecomponents/BaseSelect.vue";
import BaseToolbar from "../../components/basecomponents/BaseToolbar.vue";
import wikiService from "../../services/wikiService";
import { useNotification } from "../../composables/notification";

const { t } = useI18n();
const { showErrorNotification, showSuccessNotification } = useNotification();
const route = useRoute();
const router = useRouter();

const isLoading = ref(false);
const isSaving = ref(false);
const loadFailed = ref(false);
const form = reactive({
  enabled: "1",
  categoriesEnabled: "0",
  htmlStrictFiltering: "0",
});

const yesNoOptions = computed(() => [
  { label: t("Yes"), value: "1" },
  { label: t("No"), value: "0" },
]);

function getQueryValue(value) {
  return Array.isArray(value) ? value[0] : value;
}

function getSharedQuery() {
  const query = {
    cid: getQueryValue(route.query.cid),
  };
  const sid = Number(getQueryValue(route.query.sid) || 0);
  const gid = Number(getQueryValue(route.query.gid) || 0);

  if (sid > 0) {
    query.sid = sid;
  }

  if (gid > 0) {
    query.gid = gid;
  }


  return query;
}

function getContextParams() {
  return {
    ...getSharedQuery(),
    node: Number(route.params.node || 0),
  };
}

function getWikiRoute() {
  return {
    name: "WikiPage",
    params: { node: route.params.node },
    query: {
      ...getSharedQuery(),
      title: "index",
    },
  };
}

function extractError(error) {
  return (
    error?.response?.data?.detail ||
    error?.response?.data?.["hydra:description"] ||
    error?.response?.data?.error ||
    t("An error occurred")
  );
}

async function loadSettings() {
  isLoading.value = true;
  loadFailed.value = false;

  try {
    const response = await wikiService.getSettings(getContextParams());
    const settings = response?.data || response || {};

    form.enabled = settings.enabled ? "1" : "0";
    form.categoriesEnabled = settings.categoriesEnabled ? "1" : "0";
    form.htmlStrictFiltering = settings.htmlStrictFiltering ? "1" : "0";
  } catch (error) {
    console.error("Error loading Wiki settings", error);
    loadFailed.value = true;
    showErrorNotification(extractError(error));
  } finally {
    isLoading.value = false;
  }
}

async function saveSettings() {
  isSaving.value = true;

  try {
    await wikiService.updateSettings(getContextParams(), {
      enabled: form.enabled === "1",
      categoriesEnabled: form.categoriesEnabled === "1",
      htmlStrictFiltering: form.htmlStrictFiltering === "1",
    });
    showSuccessNotification(t("Wiki settings updated"));
    await loadSettings();
  } catch (error) {
    console.error("Error saving Wiki settings", error);
    showErrorNotification(extractError(error));
  } finally {
    isSaving.value = false;
  }
}

function goBack() {
  router.push(getWikiRoute());
}

onMounted(loadSettings);
</script>
