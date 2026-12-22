<template>
  <section class="space-y-6">
    <BaseToolbar class="border-b border-gray-25 bg-white">
      <template #start>
        <BaseButton
          icon="back"
          :label="t('Back')"
          only-icon
          size="large"
          type="primary-text"
          class="!flex !h-12 !w-12 !items-center !justify-center !rounded-xl !p-0 [&_.p-button-icon]:!text-2xl"
          @click="cancelForm"
        />
      </template>
    </BaseToolbar>

    <div
      v-if="isLoading"
      class="rounded-xl border border-gray-20 bg-white p-6 text-center text-sm text-gray-90 shadow-sm"
      role="status"
    >
      {{ t("Loading...") }}
    </div>

    <form v-else-if="!loadFailed" class="space-y-6" novalidate @submit.prevent="savePage">
      <BaseMessage
        v-if="form.isInheritedFromCourse"
        type="info"
      >
        {{
          t(
            "This page comes from the base course. Saving it will create a version for the current session.",
          )
        }}
      </BaseMessage>

      <BaseMessage
        v-if="form.requiresLock && form.lockAcquired"
        type="warning"
      >
        {{
          t(
            "You have 20 minutes to edit this page before the editing lock expires.",
          )
        }}
      </BaseMessage>

      <BaseMessage
        v-if="!form.isNew && Number(form.assignment) === 1"
        type="warning"
      >
        {{
          t(
            "You can edit this assignment page, but learner work pages will not be modified.",
          )
        }}
      </BaseMessage>

      <BaseCard>
        <template #title>
          <div class="flex items-center gap-2">
            <BaseIcon :icon="form.isNew ? 'plus' : 'edit'" size="normal" />
            <span>{{ form.isNew ? t("Add new page") : t("Edit page") }}</span>
          </div>
        </template>

        <div class="space-y-5">
          <BaseInputText
            v-if="form.isNew"
            id="wiki_page_title"
            v-model="form.title"
            :error-text="t('Title is required')"
            :form-submitted="formSubmitted"
            :is-invalid="formSubmitted && !form.title.trim()"
            :label="t('Title')"
            name="title"
            required
          />

          <div
            v-else
            class="rounded-lg border border-gray-20 bg-gray-10 px-4 py-3"
          >
            <p
              class="text-xs font-semibold uppercase tracking-wide text-gray-90"
            >
              {{ t("Title") }}
            </p>
            <p class="mt-1 break-words text-base font-semibold text-gray-90">
              {{ form.title }}
            </p>
            <input name="title" type="hidden" :value="form.title" />
          </div>

          <BaseMessage
            v-if="Number(form.assignment) === 2 && form.assignmentOwnerName"
            type="info"
          >
            {{ t("Learner") }}: {{ form.assignmentOwnerName }}
          </BaseMessage>

          <BaseMessage type="info">
            {{
              t(
                "Use [[Page]] or [[Page|Visible text]] to create internal Wiki links.",
              )
            }}
          </BaseMessage>

          <div
            v-if="usesEtherpadEditor"
            class="space-y-3"
          >
            <div class="flex items-center gap-2">
              <BaseIcon
                icon="edit"
                size="normal"
              />
              <h2 class="text-base font-semibold text-gray-90">
                {{ t("Collaborative Wiki editor") }}
              </h2>
            </div>

            <div
              v-if="isEtherpadLoading"
              class="rounded-lg border border-gray-20 bg-gray-10 p-6 text-center text-sm text-gray-90"
              role="status"
            >
              {{ t("Connecting to Etherpad...") }}
            </div>

            <iframe
              v-else-if="etherpadEditorUrl"
              :src="etherpadEditorUrl"
              :title="t('Collaborative Wiki editor')"
              class="h-[36rem] w-full rounded-lg border border-gray-20 bg-white"
              referrerpolicy="same-origin"
            ></iframe>

            <p class="text-sm text-gray-90">
              {{ t("Save creates a new Chamilo Wiki version from the current Etherpad content.") }}
            </p>
          </div>

          <BaseTinyEditor
            v-else
            v-model="form.content"
            editor-id="wiki_page_content"
            :editor-config="editorConfig"
            :full-page="false"
            :title="t('Content')"
            use-file-manager
          />
          <input name="content" type="hidden" :value="form.content" />

          <BaseInputText
            id="wiki_page_comment"
            v-model="form.comment"
            :label="t('Comment')"
            name="comment"
          />

          <BaseSelect
            id="wiki_page_progress"
            v-model="form.progress"
            :label="t('Progress')"
            name="progress"
            option-label="label"
            option-value="value"
            :options="form.progressOptions"
          />

          <div v-if="form.categoriesEnabled" class="space-y-3">
            <div
              v-if="form.categories.length"
              class="grid gap-3 md:grid-cols-[minmax(0,1fr)_auto] md:items-end"
            >
              <BaseMultiSelect
                input-id="wiki_page_categories"
                :label="t('Categories')"
                :model-value="form.categoryIds"
                name="categories"
                option-label="label"
                option-value="id"
                :options="form.categories"
                @update:model-value="updateCategories"
              />
              <BaseButton
                v-if="form.canManageCategories"
                icon="folder-generic"
                :label="t('Manage categories')"
                only-icon
                size="small"
                type="primary-text"
                :route="getCategoryRoute()"
              />
            </div>

            <BaseMessage
              v-else
              type="info"
              :variant="form.canManageCategories ? 'card' : 'filled'"
            >
              <div class="flex flex-wrap items-center justify-between gap-3">
                <span>{{ t("No Wiki categories are available yet.") }}</span>
                <BaseButton
                  v-if="form.canManageCategories"
                  icon="folder-plus"
                  :label="t('Manage categories')"
                  type="tertiary-alternative"
                  :route="getCategoryRoute()"
                />
              </div>
            </BaseMessage>
            <input
              name="categoryIds"
              type="hidden"
              :value="form.categoryIds.join(',')"
            />
          </div>

          <BaseAdvancedSettingsButton
            v-if="showAdvancedSection"
            v-model="showAdvancedSettings"
          >
            <div class="space-y-6">
              <ResourceLanguageSelector
                v-if="resourceLanguageEnabled && form.languages.length > 1"
                id="wiki_page_language"
                v-model="form.language"
                name="language"
                :options="form.languages"
                :hide-when-single-language="false"
              />

              <template v-if="form.canConfigureAssignment">
                <div class="border-t border-gray-20 pt-6">
                  <div class="mb-4 flex items-center gap-2">
                    <BaseIcon icon="human-male-board" size="normal" />
                    <h2 class="text-lg font-semibold text-gray-90">
                      {{ t("Assignment") }}
                    </h2>
                  </div>

                  <BaseCheckbox
                    v-if="form.isNew"
                    id="wiki_create_assignment"
                    v-model="form.createAssignment"
                    :label="t('Create individual Wiki work pages for learners')"
                    name="createAssignment"
                  />

                  <BaseMessage
                    v-if="form.isNew && form.createAssignment"
                    class="mt-4"
                    type="info"
                  >
                    {{
                      t(
                        "This will create individual work pages for {0} learners.",
                        [Number(form.assignmentTargetCount || 0)],
                      )
                    }}
                  </BaseMessage>
                </div>

                <BaseTinyEditor
                  v-model="form.task"
                  editor-id="wiki_assignment_task"
                  :editor-config="assignmentEditorConfig"
                  :full-page="false"
                  :title="t('Description of the assignment')"
                  use-file-manager
                />
                <input name="task" type="hidden" :value="form.task" />

                <div class="space-y-4">
                  <p class="text-sm text-gray-90">
                    {{
                      t(
                        "Add guidance messages associated with the progress on the page",
                      )
                    }}
                  </p>

                  <div
                    v-for="index in 3"
                    :key="index"
                    class="grid gap-x-4 lg:grid-cols-[minmax(0,1fr)_16rem]"
                  >
                    <BaseTextArea
                      :id="`wiki_feedback_${index}`"
                      v-model="form[`feedback${index}`]"
                      :label="feedbackLabel(index)"
                      :name="`feedback${index}`"
                      rows="3"
                    />

                    <BaseSelect
                      :id="`wiki_feedback_progress_${index}`"
                      v-model="form[`feedbackProgress${index}`]"
                      :label="t('Progress')"
                      :name="`feedbackProgress${index}`"
                      option-label="label"
                      option-value="value"
                      :options="form.progressOptions"
                    />
                  </div>
                </div>

                <div class="grid gap-x-4 lg:grid-cols-2">
                  <div>
                    <BaseCheckbox
                      id="wiki_use_start_date"
                      v-model="useStartDate"
                      :label="t('Start date')"
                      name="useStartDate"
                    />
                    <BaseCalendar
                      v-if="useStartDate"
                      id="wiki_assignment_start_date"
                      v-model="startDateValue"
                      :error-text="assignmentValidation.startDate.$errors[0]?.$message"
                      :is-invalid="assignmentValidation.startDate.$error"
                      :label="t('Start date')"
                      show-time
                    />
                    <input
                      name="startDate"
                      type="hidden"
                      :value="serializeDate(startDateValue)"
                    />
                  </div>

                  <div>
                    <BaseCheckbox
                      id="wiki_use_end_date"
                      v-model="useEndDate"
                      :label="t('End date')"
                      name="useEndDate"
                    />
                    <BaseCalendar
                      v-if="useEndDate"
                      id="wiki_assignment_end_date"
                      v-model="endDateValue"
                      :error-text="assignmentValidation.endDate.$errors[0]?.$message"
                      :is-invalid="assignmentValidation.endDate.$error"
                      :label="t('End date')"
                      show-time
                    />
                    <input
                      name="endDate"
                      type="hidden"
                      :value="serializeDate(endDateValue)"
                    />
                  </div>
                </div>

                <BaseCheckbox
                  id="wiki_delayed_submit"
                  v-model="form.delayedSubmit"
                  :label="t('Allow delayed sending')"
                  name="delayedSubmit"
                />

                <div class="grid gap-x-4 lg:grid-cols-2">
                  <BaseInputText
                    id="wiki_max_words"
                    v-model="form.maxWords"
                    :error-text="assignmentValidation.maxWords.$errors[0]?.$message"
                    :is-invalid="assignmentValidation.maxWords.$error"
                    :label="t('Maximum number of words')"
                    form-submitted
                    min="0"
                    name="maxWords"
                    type="number"
                  />
                  <BaseInputText
                    id="wiki_max_versions"
                    v-model="form.maxVersions"
                    :error-text="assignmentValidation.maxVersions.$errors[0]?.$message"
                    :is-invalid="assignmentValidation.maxVersions.$error"
                    :label="t('Maximum number of versions')"
                    form-submitted
                    min="0"
                    name="maxVersions"
                    type="number"
                  />
                </div>
              </template>
            </div>
          </BaseAdvancedSettingsButton>
        </div>
      </BaseCard>

      <div class="flex flex-wrap justify-end gap-2">
        <BaseButton
          icon="back"
          :label="t('Cancel')"
          type="tertiary-alternative"
          @click="cancelForm"
        />
        <BaseButton
          icon="save"
          :is-loading="isSaving"
          :label="t('Save')"
          name="save"
          type="success"
          is-submit
        />
      </div>
    </form>
  </section>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from "vue";
import useVuelidate from "@vuelidate/core";
import { helpers } from "@vuelidate/validators";
import { useI18n } from "vue-i18n";
import { useRoute, useRouter } from "vue-router";
import BaseAdvancedSettingsButton from "../../components/basecomponents/BaseAdvancedSettingsButton.vue";
import BaseButton from "../../components/basecomponents/BaseButton.vue";
import BaseCalendar from "../../components/basecomponents/BaseCalendar.vue";
import BaseCard from "../../components/basecomponents/BaseCard.vue";
import BaseCheckbox from "../../components/basecomponents/BaseCheckbox.vue";
import BaseIcon from "../../components/basecomponents/BaseIcon.vue";
import BaseInputText from "../../components/basecomponents/BaseInputText.vue";
import BaseMessage from "../../components/basecomponents/BaseMessage.vue";
import BaseMultiSelect from "../../components/basecomponents/BaseMultiSelect.vue";
import BaseSelect from "../../components/basecomponents/BaseSelect.vue";
import BaseTextArea from "../../components/basecomponents/BaseTextArea.vue";
import BaseTinyEditor from "../../components/basecomponents/BaseTinyEditor.vue";
import BaseToolbar from "../../components/basecomponents/BaseToolbar.vue";
import ResourceLanguageSelector from "../../components/resources/ResourceLanguageSelector.vue";
import { useResourceLanguageVisibility } from "../../composables/useResourceLanguageVisibility";
import wikiService from "../../services/wikiService";
import { useNotification } from "../../composables/notification";

const { t } = useI18n();
const { showErrorNotification, showWarningNotification } = useNotification();
const route = useRoute();
const router = useRouter();
const { resourceLanguageEnabled } = useResourceLanguageVisibility();

const isLoading = ref(false);
const isSaving = ref(false);
const formSubmitted = ref(false);
const loadFailed = ref(false);
const etherpadEditorUrl = ref("")
const isEtherpadLoading = ref(false)
const showAdvancedSettings = ref(false);
const isLeavingAfterSave = ref(false);
const useStartDate = ref(false);
const useEndDate = ref(false);
const startDateValue = ref(null);
const endDateValue = ref(null);

const form = ref(createEmptyForm());

/**
 * Checks that a limit field holds a non-negative integer (empty means no limit).
 */
const isNonNegativeInteger = (value) => {
  const number = Number(value || 0);

  return Number.isInteger(number) && number >= 0;
};

// The assignment fields exist only for users who can configure the assignment.
const assignmentRules = computed(() => {
  const active = Boolean(form.value.canConfigureAssignment);

  return {
    startDate: {
      valid: helpers.withMessage(
        t("The start date is invalid"),
        (value) => !active || !useStartDate.value || value instanceof Date,
      ),
    },
    endDate: {
      valid: helpers.withMessage(
        t("The end date is invalid"),
        (value) => !active || !useEndDate.value || value instanceof Date,
      ),
      afterStart: helpers.withMessage(
        t("The end date cannot be before the start date"),
        (value) =>
          !active ||
          !useStartDate.value ||
          !useEndDate.value ||
          !(startDateValue.value instanceof Date) ||
          !(value instanceof Date) ||
          startDateValue.value.getTime() <= value.getTime(),
      ),
    },
    maxWords: {
      nonNegativeInteger: helpers.withMessage(
        t("The maximum number of words must be a non-negative integer"),
        (value) => !active || isNonNegativeInteger(value),
      ),
    },
    maxVersions: {
      nonNegativeInteger: helpers.withMessage(
        t("The maximum number of versions must be a non-negative integer"),
        (value) => !active || isNonNegativeInteger(value),
      ),
    },
  };
});

const assignmentValidation = useVuelidate(assignmentRules, {
  startDate: startDateValue,
  endDate: endDateValue,
  maxWords: computed(() => form.value.maxWords),
  maxVersions: computed(() => form.value.maxVersions),
});

const usesEtherpadEditor = computed(() => !form.value.isNew && Boolean(form.value.settings?.etherpadEnabled))

const editorConfig = computed(() => ({
  height: 360,
  paste_as_text: Boolean(form.value.settings?.forcePasteAsPlainText),
}));

const assignmentEditorConfig = computed(() => ({
  height: 240,
  paste_as_text: Boolean(form.value.settings?.forcePasteAsPlainText),
}));

const showAdvancedSection = computed(
  () =>
    (resourceLanguageEnabled.value && form.value.languages.length > 1) || form.value.canConfigureAssignment,
);

function createEmptyForm() {
  return {
    iid: null,
    pageId: null,
    reflink: "",
    title: "",
    content: "<p>&nbsp;</p>",
    comment: "",
    progress: 0,
    language: "",
    baseVersion: 0,
    version: 0,
    assignment: 0,
    createAssignment: false,
    canConfigureAssignment: false,
    assignmentTargetCount: 0,
    assignmentOwnerName: "",
    task: "",
    feedback1: "",
    feedback2: "",
    feedback3: "",
    feedbackProgress1: 0,
    feedbackProgress2: 0,
    feedbackProgress3: 0,
    startDate: null,
    endDate: null,
    delayedSubmit: false,
    maxWords: "0",
    maxVersions: "0",
    isNew: true,
    isInheritedFromCourse: false,
    canManage: false,
    categoriesEnabled: false,
    canManageCategories: false,
    categoryIds: [],
    categories: [],
    requiresLock: false,
    lockAcquired: false,
    lockTimeoutMinutes: 20,
    languages: [],
    progressOptions: [],
    settings: {},
  };
}

function getQueryValue(value) {
  return Array.isArray(value) ? value[0] : value;
}

function getContextParams() {
  const params = {
    cid: Number(getQueryValue(route.query.cid) || 0),
    node: Number(route.params.node || 0),
  };
  const sid = Number(getQueryValue(route.query.sid) || 0);
  const gid = Number(getQueryValue(route.query.gid) || 0);

  if (sid > 0) {
    params.sid = sid;
  }

  if (gid > 0) {
    params.gid = gid;
  }


  return params;
}

function getFormParams() {
  const params = getContextParams();
  const pageId = Number(route.params.pageId || 0);
  const title = String(getQueryValue(route.query.title) || "");

  if (pageId > 0) {
    params.pageId = pageId;
  }

  if (title) {
    params.title = title;
  }

  return params;
}

function getCategoryRoute() {
  const query = { ...getContextParams() };
  delete query.node;

  return {
    name: "WikiCategories",
    params: { node: route.params.node },
    query,
  };
}

function updateCategories(value) {
  form.value.categoryIds = Array.isArray(value)
    ? value.map(Number).filter((categoryId) => categoryId > 0)
    : [];
}

function getPageRoute(reflink = "index") {
  const query = {
    cid: getQueryValue(route.query.cid),
    title: reflink || "index",
  };
  const sid = Number(getQueryValue(route.query.sid) || 0);
  const gid = Number(getQueryValue(route.query.gid) || 0);

  if (sid > 0) {
    query.sid = sid;
  }

  if (gid > 0) {
    query.gid = gid;
  }


  return {
    name: "WikiPage",
    params: { node: route.params.node },
    query,
  };
}

function getErrorMessage(error) {
  return (
    error?.response?.data?.detail ||
    error?.response?.data?.["hydra:description"] ||
    error?.response?.data?.error ||
    t("An error occurred")
  );
}

function parseDate(value) {
  if (!value) {
    return null;
  }

  const date = new Date(value);

  return Number.isNaN(date.getTime()) ? null : date;
}

function serializeDate(value) {
  return value instanceof Date && !Number.isNaN(value.getTime())
    ? value.toISOString()
    : "";
}

function feedbackLabel(index) {
  // BaseTextArea translates its label.
  const labels = ["First message", "Second message", "Third message"];

  return labels[index - 1];
}

function hasAssignmentConfiguration() {
  return (
    Boolean(form.value.createAssignment) ||
    Boolean(form.value.task?.trim()) ||
    Boolean(form.value.feedback1?.trim()) ||
    Boolean(form.value.feedback2?.trim()) ||
    Boolean(form.value.feedback3?.trim()) ||
    Number(form.value.feedbackProgress1 || 0) > 0 ||
    Number(form.value.feedbackProgress2 || 0) > 0 ||
    Number(form.value.feedbackProgress3 || 0) > 0 ||
    useStartDate.value ||
    useEndDate.value ||
    Boolean(form.value.delayedSubmit) ||
    Number(form.value.maxWords || 0) > 0 ||
    Number(form.value.maxVersions || 0) > 0
  );
}

async function startEtherpadSession() {
  if (!usesEtherpadEditor.value || !form.value.pageId) {
    return
  }

  isEtherpadLoading.value = true
  etherpadEditorUrl.value = ""

  try {
    const response = await wikiService.startEtherpadSession(form.value.pageId, getContextParams())
    const editorUrl = String(response?.editorUrl || "").trim()
    if (!editorUrl) {
      throw new Error("Etherpad editor URL is missing")
    }
    etherpadEditorUrl.value = editorUrl
  } catch (error) {
    console.error("Error starting Etherpad Wiki editor", error)
    showErrorNotification(getErrorMessage(error))
  } finally {
    isEtherpadLoading.value = false
  }
}

async function acquireLock() {
  if (!form.value.requiresLock || !form.value.pageId) {
    return;
  }

  const response = await wikiService.acquireLock(
    form.value.pageId,
    getContextParams(),
  );
  form.value.lockAcquired = Boolean(response.lockAcquired);
}

async function releaseLock() {
  if (
    !form.value.requiresLock ||
    !form.value.lockAcquired ||
    !form.value.pageId
  ) {
    return;
  }

  try {
    await wikiService.releaseLock(form.value.pageId, getContextParams());
  } catch (error) {
    console.error("Error releasing Wiki page lock", error);
  } finally {
    form.value.lockAcquired = false;
  }
}

async function loadForm() {
  isLoading.value = true;
  loadFailed.value = false;

  try {
    const response = await wikiService.getForm(getFormParams());
    form.value = {
      ...createEmptyForm(),
      ...response,
      progress: Number(response.progress || 0),
      feedbackProgress1: Number(response.feedbackProgress1 || 0),
      feedbackProgress2: Number(response.feedbackProgress2 || 0),
      feedbackProgress3: Number(response.feedbackProgress3 || 0),
      maxWords: String(Math.max(0, Number(response.maxWords || 0))),
      maxVersions: String(Math.max(0, Number(response.maxVersions || 0))),
      progressOptions: Array.isArray(response.progressOptions)
        ? response.progressOptions
        : [],
      languages: Array.isArray(response.languages) ? response.languages : [],
      categoryIds: Array.isArray(response.categoryIds)
        ? response.categoryIds
            .map(Number)
            .filter((categoryId) => categoryId > 0)
        : [],
      categories: Array.isArray(response.categories) ? response.categories : [],
    };
    startDateValue.value = parseDate(response.startDate);
    endDateValue.value = parseDate(response.endDate);
    useStartDate.value = startDateValue.value instanceof Date;
    useEndDate.value = endDateValue.value instanceof Date;
    showAdvancedSettings.value = hasAssignmentConfiguration();
    assignmentValidation.value.$reset();
    if (usesEtherpadEditor.value) {
      await startEtherpadSession()
    } else {
      await acquireLock()
    }
  } catch (error) {
    console.error("Error loading Wiki page form", error);
    loadFailed.value = true;
    showErrorNotification(getErrorMessage(error));
  } finally {
    isLoading.value = false;
  }
}

async function savePage() {
  formSubmitted.value = true;

  if (form.value.isNew && !form.value.title.trim()) {
    return;
  }

  if (!(await assignmentValidation.value.$validate())) {
    // The invalid fields are inside the advanced settings.
    showAdvancedSettings.value = true;
    return;
  }

  if (
    form.value.requiresLock &&
    !form.value.lockAcquired &&
    !form.value.canManage
  ) {
    showWarningNotification(
      t("The Wiki page edition lock is required before saving."),
    );
    return;
  }

  if (usesEtherpadEditor.value && !etherpadEditorUrl.value) {
    showWarningNotification(t("The collaborative editor could not be loaded."))
    return
  }

  isSaving.value = true

  try {
    if (usesEtherpadEditor.value) {
      const snapshot = await wikiService.snapshotEtherpad(form.value.pageId, getContextParams())
      if (typeof snapshot?.content !== "string") {
        throw new Error("Etherpad snapshot content is missing")
      }
      form.value.content = snapshot.content
    }

    const payload = {
      pageId: form.value.pageId,
      reflink: form.value.reflink,
      title: form.value.title,
      content: form.value.content,
      comment: form.value.comment,
      progress: Number(form.value.progress || 0),
      language: form.value.language,
      baseVersion: Number(form.value.baseVersion || 0),
      createAssignment: Boolean(form.value.createAssignment),
      task: form.value.task || "",
      feedback1: form.value.feedback1 || "",
      feedback2: form.value.feedback2 || "",
      feedback3: form.value.feedback3 || "",
      feedbackProgress1: Number(form.value.feedbackProgress1 || 0),
      feedbackProgress2: Number(form.value.feedbackProgress2 || 0),
      feedbackProgress3: Number(form.value.feedbackProgress3 || 0),
      startDate: useStartDate.value ? serializeDate(startDateValue.value) : null,
      endDate: useEndDate.value ? serializeDate(endDateValue.value) : null,
      delayedSubmit: Boolean(form.value.delayedSubmit),
      maxWords: Math.max(0, Number(form.value.maxWords || 0)),
      maxVersions: Math.max(0, Number(form.value.maxVersions || 0)),
      categoryIds: Array.isArray(form.value.categoryIds)
        ? form.value.categoryIds.map(Number).filter((categoryId) => categoryId > 0)
        : [],
    }

    const response = form.value.isNew
      ? await wikiService.createPage(getContextParams(), payload)
      : await wikiService.updatePage(
          form.value.pageId,
          getContextParams(),
          payload,
        );

    isLeavingAfterSave.value = true;
    form.value.lockAcquired = false;
    await router.push(
      getPageRoute(response.reflink || form.value.reflink || form.value.title),
    );
  } catch (error) {
    console.error("Error saving Wiki page", error);
    showErrorNotification(getErrorMessage(error));
  } finally {
    isSaving.value = false;
  }
}

async function cancelForm() {
  await releaseLock();
  await router.push(getPageRoute(form.value.reflink || "index"));
}

onMounted(loadForm);

onBeforeUnmount(() => {
  if (!isLeavingAfterSave.value) {
    void releaseLock();
  }
});
</script>
