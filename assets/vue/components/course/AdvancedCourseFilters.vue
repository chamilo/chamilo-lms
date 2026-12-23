<template>
  <form
    class="grid items-start gap-x-4 md:grid-cols-4"
    @submit.prevent="apply"
  >
    <div>
      <BaseInputText
        v-if="allowTitle"
        id="search_by_title"
        v-model="model.title"
        :label="t('Title')"
      />

      <CourseCategorySelect
        v-model="model.categories"
        action="catalogue"
      />
    </div>

    <template
      v-for="f in fields"
      :key="f.variable"
    >
      <BaseSelect
        v-if="isSelect(f)"
        :id="`extra-${f.variable}`"
        v-model="model.extra[f.variable]"
        :label="f.title"
        :options="toDropdown(f.options)"
        allow-clear
      />

      <BaseMultiSelect
        v-else-if="isMulti(f)"
        v-model="model.extra[f.variable]"
        :input-id="`extra-${f.variable}`"
        :label="f.title"
        :options="toDropdown(f.options)"
        option-label="label"
        option-value="value"
      />

      <BaseRadioButtons
        v-else-if="isRadio(f)"
        v-model="model.extra[f.variable]"
        :name="`extra-${f.variable}`"
        :options="toDropdown(f.options)"
        :title="f.title"
      />

      <div v-else-if="isCheckbox(f)">
        <template v-if="hasOptions(f)">
          <span class="mb-1 block">{{ f.title }}</span>
          <BaseCheckbox
            v-for="opt in toDropdown(f.options)"
            :id="f.variable + opt.value"
            :key="opt.value"
            v-model="model.extra[f.variable]"
            :label="opt.label"
            :name="f.variable"
          />
        </template>
        <BaseCheckbox
          v-else
          :id="f.variable"
          v-model="model.extra[f.variable]"
          :label="f.title"
          :name="f.variable"
        />
      </div>

      <BaseCalendar
        v-else-if="isDate(f) || isDateTime(f)"
        :id="`extra-${f.variable}`"
        v-model="model.extra[f.variable]"
        :label="f.title"
        :show-time="isDateTime(f)"
      />

      <!-- SELECT + TEXT -->
      <div
        v-else-if="isSelectWithText(f)"
        class="grid grid-cols-2 gap-x-4 md:col-span-2"
      >
        <BaseSelect
          :id="`extra-${f.variable}`"
          v-model="model.extra[f.variable]"
          :label="f.title"
          :options="toDropdown(level1(f))"
          allow-clear
          option-value="id"
        />
        <BaseInputText
          :id="`extra-${f.variable}-second`"
          v-model="model.extra[`${f.variable}_second`]"
          :label="t('Enter a value here')"
        />
      </div>

      <!-- DOUBLE SELECT -->
      <div
        v-else-if="isDouble(f)"
        class="grid grid-cols-2 gap-x-4 md:col-span-2"
      >
        <BaseSelect
          :id="`extra-${f.variable}`"
          v-model="model.extra[f.variable]"
          :label="f.title"
          :options="toDropdown(level1(f))"
          allow-clear
          option-value="id"
          @change="onDoubleChange(f)"
        />
        <BaseSelect
          :id="`extra-${f.variable}-second`"
          v-model="model.extra[`${f.variable}_second`]"
          :label="`${f.title} (2)`"
          :options="toDropdown(level2(f, model.extra[f.variable]))"
          allow-clear
          option-value="id"
          :disabled="!model.extra[f.variable]"
        />
      </div>

      <!-- TRIPLE SELECT -->
      <div
        v-else-if="isTriple(f)"
        class="grid grid-cols-3 gap-x-4 md:col-span-2"
      >
        <BaseSelect
          :id="`extra-${f.variable}`"
          v-model="model.extra[f.variable]"
          :label="f.title"
          :options="toDropdown(level1(f))"
          allow-clear
          option-value="id"
          @change="onTripleL1Change(f)"
        />
        <BaseSelect
          :id="`extra-${f.variable}-second`"
          v-model="model.extra[`${f.variable}_second`]"
          :label="`${f.title} (2)`"
          :options="toDropdown(level2(f, model.extra[f.variable]))"
          allow-clear
          option-value="id"
          :disabled="!model.extra[f.variable]"
          @change="onTripleL2Change(f)"
        />
        <BaseSelect
          :id="`extra-${f.variable}-third`"
          v-model="model.extra[`${f.variable}_third`]"
          :label="`${f.title} (3)`"
          :options="toDropdown(level3(f, model.extra[`${f.variable}_second`]))"
          allow-clear
          option-value="id"
          :disabled="!model.extra[`${f.variable}_second`]"
        />
      </div>

      <!-- TAGS -->
      <div v-else-if="isTag(f)">
        <span class="mb-1 block">{{ f.title }}</span>
        <Chips
          v-model="model.extra[f.variable]"
          :placeholder="t('Add tags')"
        />
      </div>

      <!-- TEXT / INTEGER / FLOAT / DURATION  -->
      <BaseInputText
        v-else
        :id="`extra-${f.variable}`"
        v-model="model.extra[f.variable]"
        :label="f.title"
      />
    </template>

    <div class="md:col-span-4 flex flex-wrap gap-2 justify-end">
      <BaseButton
        :label="t('Clear')"
        icon="clear-all"
        type="tertiary-alternative"
        @click="clear"
      />
      <BaseButton
        :label="t('Apply advanced filters')"
        icon="filter"
        is-submit
        type="primary"
      />
    </div>
  </form>
</template>

<script setup>
import { reactive, watch } from "vue"
import { useI18n } from "vue-i18n"
import Chips from "primevue/chips"
import BaseButton from "../basecomponents/BaseButton.vue"
import BaseCalendar from "../basecomponents/BaseCalendar.vue"
import BaseCheckbox from "../basecomponents/BaseCheckbox.vue"
import BaseInputText from "../basecomponents/BaseInputText.vue"
import BaseMultiSelect from "../basecomponents/BaseMultiSelect.vue"
import BaseRadioButtons from "../basecomponents/BaseRadioButtons.vue"
import BaseSelect from "../basecomponents/BaseSelect.vue"
import CourseCategorySelect from "../coursecategory/CourseCategorySelect.vue"

const { t } = useI18n()

const TYPE = {
  TEXT: 1,
  TEXTAREA: 2,
  RADIO: 3,
  SELECT: 4,
  SELECT_MULTI: 5,
  DATE: 6,
  DATETIME: 7,
  DOUBLE: 8,
  DIVIDER: 9,
  TAG: 10,
  TIMEZONE: 11,
  SOCIAL: 12,
  CHECKBOX: 13,
  MOBILE: 14,
  INTEGER: 15,
  FILE_IMAGE: 16,
  FLOAT: 17,
  FILE: 18,
  VIDEO_URL: 19,
  LETTERS_ONLY: 20,
  ALPHANUM: 21,
  LETTERS_SPACE: 22,
  ALPHANUM_SPACE: 23,
  GEO: 24,
  GEO_COORD: 25,
  SELECT_WITH_TEXT: 26,
  TRIPLE: 27,
  DURATION: 28,
}

// Props
const props = defineProps({
  fields: { type: Array, default: () => [] },
  allowTitle: { type: Boolean, default: true },
  initialTitle: { type: String, default: "" },
  initialCategories: { type: Array, default: () => [] },
})
const emit = defineEmits(["apply", "clear"])

const model = reactive({
  title: "",
  categories: [],
  extra: {},
})

const isSelect = (f) => f.value_type === TYPE.SELECT
const isMulti = (f) => f.value_type === TYPE.SELECT_MULTI
const isRadio = (f) => f.value_type === TYPE.RADIO
const isCheckbox = (f) => f.value_type === TYPE.CHECKBOX
const isDate = (f) => f.value_type === TYPE.DATE
const isDateTime = (f) => f.value_type === TYPE.DATETIME
const isDouble = (f) => f.value_type === TYPE.DOUBLE
const isTriple = (f) => f.value_type === TYPE.TRIPLE
const isSelectWithText = (f) => f.value_type === TYPE.SELECT_WITH_TEXT
const isTag = (f) => f.value_type === TYPE.TAG
const hasOptions = (f) => Array.isArray(f.options) && f.options.length > 0

const toDropdown = (opts) =>
  (opts || []).map((o) => ({
    id: o.id,
    label: o.label,
    value: o.value ?? o.id,
    parent: o.parent ?? 0,
  }))

const level1 = (f) => (f.options || []).filter((o) => Number(o.parent) === 0)
const level2 = (f, parentId) => (f.options || []).filter((o) => String(o.parent) === String(parentId))
const level3 = (f, parentId) => (f.options || []).filter((o) => String(o.parent) === String(parentId))

function syncInitialValues() {
  model.title = props.initialTitle || ""
  model.categories = Array.isArray(props.initialCategories) ? [...props.initialCategories] : []
}

watch(
  () => [props.initialTitle, props.initialCategories],
  () => {
    syncInitialValues()
  },
  { immediate: true, deep: true },
)

function onDoubleChange(f) {
  model.extra[`${f.variable}_second`] = ""
}

function onTripleL1Change(f) {
  model.extra[`${f.variable}_second`] = ""
  model.extra[`${f.variable}_third`] = ""
}

function onTripleL2Change(f) {
  model.extra[`${f.variable}_third`] = ""
}

function clear() {
  model.title = ""
  model.categories = []
  model.extra = {}
  emit("clear")
}

function apply() {
  const payload = {
    title: "",
    categories: [],
    extraFields: [],
    extraFieldValues: [],
  }

  payload.title = model.title.trim()
  payload.categories = model.categories

  for (let [key, value] of Object.entries(model.extra)) {
    const fieldInfo = props.fields.find((f) => f.variable === key)

    if (!fieldInfo) {
      continue
    }

    if (isCheckbox(fieldInfo)) {
      if (true === value) {
        value = "1"
      } else {
        key = undefined
        value = undefined
      }
    }

    payload.extraFields.push(key)
    payload.extraFieldValues.push(value)
  }

  emit("apply", payload)
}
</script>
