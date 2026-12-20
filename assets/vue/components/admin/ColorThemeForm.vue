<script setup>
import { computed, onMounted, ref, watch } from "vue"
import { useI18n } from "vue-i18n"
import Color from "colorjs.io"
import SectionHeader from "../layout/SectionHeader.vue"
import ColorThemeSelector from "../platform/ColorThemeSelector.vue"
import BaseColorPicker from "../basecomponents/BaseColorPicker.vue"
import BaseButton from "../basecomponents/BaseButton.vue"
import BaseCheckbox from "../basecomponents/BaseCheckbox.vue"
import BaseDialog from "../basecomponents/BaseDialog.vue"
import BaseDialogConfirmCancel from "../basecomponents/BaseDialogConfirmCancel.vue"
import BaseFileUpload from "../basecomponents/BaseFileUpload.vue"
import BaseInputText from "../basecomponents/BaseInputText.vue"
import colorThemeService from "../../services/colorThemeService"
import { useNotification } from "../../composables/notification"
import { useTheme } from "../../composables/theme"
import { usePlatformConfig } from "../../store/platformConfig"
import { useConfirmation } from "../../composables/useConfirmation"

const { showSuccessNotification, showErrorNotification } = useNotification()
const { getColorTheme, getColors, makeGradient, makeTextWithContrast, checkColorContrast } = useTheme()
const { t } = useI18n()
const { requireConfirmation } = useConfirmation()
const platformConfigStore = usePlatformConfig()
const isSavingTheme = ref(false)

function notifyWriteError(error) {
  if (error?.response?.status === 503) {
    showErrorNotification(t("The themes storage is not writable. Check its file permissions before saving."))
  } else {
    showErrorNotification(error)
  }
}

const emit = defineEmits(["selected"])

const isAdvancedMode = ref(false)
const themeSelectorEl = ref()

// v-model from selector: IRI (string)
const selectedThemeIri = ref("")
const newThemeSelected = ref(null)

// Reactive colors
let colorPrimary = getColorTheme("--color-primary-base")
let colorPrimaryGradient = getColorTheme("--color-primary-gradient")
let colorPrimaryButtonText = getColorTheme("--color-primary-button-text")
let colorPrimaryButtonAlternativeText = getColorTheme("--color-primary-button-alternative-text")

let colorSecondary = getColorTheme("--color-secondary-base")
let colorSecondaryGradient = getColorTheme("--color-secondary-gradient")
let colorSecondaryButtonText = getColorTheme("--color-secondary-button-text")

let colorTertiary = getColorTheme("--color-tertiary-base")
let colorTertiaryGradient = getColorTheme("--color-tertiary-gradient")
let colorTertiaryButtonText = getColorTheme("--color-tertiary-button-text")

let colorSuccess = getColorTheme("--color-success-base")
let colorSuccessGradient = getColorTheme("--color-success-gradient")
let colorSuccessButtonText = getColorTheme("--color-success-button-text")

let colorInfo = getColorTheme("--color-info-base")
let colorInfoGradient = getColorTheme("--color-info-gradient")
let colorInfoButtonText = getColorTheme("--color-info-button-text")

let colorWarning = getColorTheme("--color-warning-base")
let colorWarningGradient = getColorTheme("--color-warning-gradient")
let colorWarningButtonText = getColorTheme("--color-warning-button-text")

let colorDanger = getColorTheme("--color-danger-base")
let colorDangerGradient = getColorTheme("--color-danger-gradient")
let colorDangerButtonText = getColorTheme("--color-danger-button-text")

let formColor = getColorTheme("--color-form-base")

const dialogCreateVisible = ref(false)
const themeTitle = ref("")
const newThemeTitle = ref("")
const importThemeName = ref("")
const importThemeFile = ref(null)
const importFileInput = ref(null)
const importWarningVisible = ref(false)
const importTrustChecked = ref(false)
const customCssExists = ref(false)
const customCssDisabled = ref(false)
const customCssStatusLoading = ref(false)
let applyingCustomCssStatus = false
const selectedThemeId = computed(() => {
  const match = selectedThemeIri.value.match(/\/(\d+)$/)
  return match ? Number(match[1]) : 0
})

// ------- Safe helpers (local, no setColors usage) -------
const ROOT = typeof document !== "undefined" ? document.documentElement : null

function toColorSafe(input, fallback = "#000") {
  try {
    if (input instanceof Color) return input
    if (input == null) return new Color(fallback)
    const s = String(input).trim()
    if (!s) return new Color(fallback)
    if (s.startsWith("#") || s.includes("(")) return new Color(s)
    const parts = s
      .split(/[,\s/]+/)
      .filter(Boolean)
      .map(Number)
    if (parts.length >= 3 && parts.every((n) => Number.isFinite(n))) {
      const [r, g, b, a] = parts
      const css = a != null ? `rgb(${r} ${g} ${b} / ${a})` : `rgb(${r} ${g} ${b})`
      return new Color(css)
    }
    return new Color(s)
  } catch {
    try {
      return new Color(fallback)
    } catch {
      return new Color("#000")
    }
  }
}

function colorToTriplet(color) {
  const c = toColorSafe(color).to("srgb")
  const clamp01 = (x) => Math.min(1, Math.max(0, x ?? 0))
  const r = Math.round(clamp01(c.r) * 255)
  const g = Math.round(clamp01(c.g) * 255)
  const b = Math.round(clamp01(c.b) * 255)
  return `${r} ${g} ${b}`
}

// map CSS var -> ref(Color) to keep pickers in sync
const refMap = {
  "--color-primary-base": colorPrimary,
  "--color-primary-gradient": colorPrimaryGradient,
  "--color-primary-button-text": colorPrimaryButtonText,
  "--color-primary-button-alternative-text": colorPrimaryButtonAlternativeText,

  "--color-secondary-base": colorSecondary,
  "--color-secondary-gradient": colorSecondaryGradient,
  "--color-secondary-button-text": colorSecondaryButtonText,

  "--color-tertiary-base": colorTertiary,
  "--color-tertiary-gradient": colorTertiaryGradient,
  "--color-tertiary-button-text": colorTertiaryButtonText,

  "--color-success-base": colorSuccess,
  "--color-success-gradient": colorSuccessGradient,
  "--color-success-button-text": colorSuccessButtonText,

  "--color-info-base": colorInfo,
  "--color-info-gradient": colorInfoGradient,
  "--color-info-button-text": colorInfoButtonText,

  "--color-warning-base": colorWarning,
  "--color-warning-gradient": colorWarningGradient,
  "--color-warning-button-text": colorWarningButtonText,

  "--color-danger-base": colorDanger,
  "--color-danger-gradient": colorDangerGradient,
  "--color-danger-button-text": colorDangerButtonText,

  "--color-form-base": formColor,
}

function applyOneColor(varName, valueLike) {
  if (!ROOT || !varName?.startsWith("--color-")) return
  const col = toColorSafe(valueLike)
  ROOT.style.setProperty(varName, colorToTriplet(col))
  if (refMap[varName]) {
    refMap[varName].value = col
  }
}

function safeApplyColors(varsFromTheme) {
  let incoming = varsFromTheme
  if (typeof incoming === "string") {
    try {
      incoming = JSON.parse(incoming)
    } catch {
      incoming = {}
    }
  }
  if (!incoming || typeof incoming !== "object") return
  for (const [k, v] of Object.entries(incoming)) {
    applyOneColor(k, v)
  }
}
// --------------------------------------------------------

function onChangeTheme(colorTheme) {
  newThemeSelected.value = colorTheme
  if (!colorTheme) {
    themeTitle.value = ""
    customCssExists.value = false
    customCssDisabled.value = false
    emit("selected", null)
    return
  }
  safeApplyColors(colorTheme.variables)
  themeTitle.value = colorTheme.title || ""
  emit("selected", colorTheme)
  loadCustomCssStatus(colorTheme)
}

let customCssRequest = 0

async function loadCustomCssStatus(colorTheme) {
  const match = String(colorTheme?.["@id"] || "").match(/\/(\d+)$/)
  const id = match ? Number(match[1]) : 0
  const requestId = ++customCssRequest
  if (!id) {
    customCssExists.value = false
    customCssDisabled.value = false
    return
  }
  customCssStatusLoading.value = true
  applyingCustomCssStatus = true
  try {
    const status = await colorThemeService.customCssStatus(id)
    if (requestId !== customCssRequest || selectedThemeId.value !== id) return
    customCssExists.value = !!status.exists
    customCssDisabled.value = !!status.disabled
  } catch {
    if (requestId === customCssRequest && selectedThemeId.value === id) {
      customCssExists.value = false
      customCssDisabled.value = false
    }
  } finally {
    if (requestId === customCssRequest) {
      applyingCustomCssStatus = false
      customCssStatusLoading.value = false
    }
  }
}

async function onCustomCssDisabledChange(value) {
  if (applyingCustomCssStatus || !selectedThemeId.value || isSavingTheme.value) return
  const previous = !value
  isSavingTheme.value = true
  try {
    const status = await colorThemeService.setCustomCssDisabled(selectedThemeId.value, value)
    applyingCustomCssStatus = true
    customCssDisabled.value = !!status.disabled
    applyingCustomCssStatus = false
    showSuccessNotification(t("Custom CSS setting saved"))
  } catch (error) {
    applyingCustomCssStatus = true
    customCssDisabled.value = previous
    applyingCustomCssStatus = false
    notifyWriteError(error)
  } finally {
    isSavingTheme.value = false
  }
}

onMounted(() => {
  themeSelectorEl.value?.loadThemes()
})

async function onClickSelectColorTheme() {
  if (!selectedThemeIri.value || isSavingTheme.value) return
  const selectedIri = selectedThemeIri.value
  isSavingTheme.value = true
  try {
    await colorThemeService.changePlatformColorTheme(selectedIri)
    // Updating platform config may remount this component and clear its child ref.
    await themeSelectorEl.value?.loadThemes(selectedIri)
    await platformConfigStore.initialize()
    showSuccessNotification(t("Theme selected as current"))
  } catch (error) {
    notifyWriteError(error)
  } finally {
    isSavingTheme.value = false
  }
}

async function onClickUpdate() {
  if (!selectedThemeIri.value || isSavingTheme.value) return
  isSavingTheme.value = true
  try {
    const updatedTheme = await colorThemeService.update({
      iri: selectedThemeIri.value,
      title: newThemeSelected.value?.title || themeTitle.value,
      colors: getColors(),
    })
    await themeSelectorEl.value?.loadThemes(updatedTheme["@id"])
    showSuccessNotification(t("Color updated"))
  } catch (error) {
    notifyWriteError(error)
  } finally {
    isSavingTheme.value = false
  }
}

function openCreateDialog() {
  newThemeTitle.value = ""
  dialogCreateVisible.value = true
}

async function onClickCreate() {
  if (!newThemeTitle.value?.trim() || isSavingTheme.value) return
  isSavingTheme.value = true
  try {
    const created = await colorThemeService.create({
      title: newThemeTitle.value.trim(),
      colors: getColors(),
    })
    await themeSelectorEl.value?.loadThemes(created["@id"])
    showSuccessNotification(t("Color theme created"))
    dialogCreateVisible.value = false
    newThemeTitle.value = ""
  } catch (error) {
    notifyWriteError(error)
  } finally {
    isSavingTheme.value = false
  }
}

/**
 * Keep the picked theme archive for the import.
 * @param {File} file - The picked ZIP file.
 */
function onImportFileChange(file) {
  importThemeFile.value = file || null
}

function findZipEndOfCentralDirectory(bytes) {
  const min = Math.max(0, bytes.length - 22 - 65535)
  for (let offset = bytes.length - 22; offset >= min; offset -= 1) {
    if (
      bytes[offset] === 0x50 &&
      bytes[offset + 1] === 0x4b &&
      bytes[offset + 2] === 0x05 &&
      bytes[offset + 3] === 0x06
    ) {
      return {
        size: bytes[offset + 12] | (bytes[offset + 13] << 8) | (bytes[offset + 14] << 16) | (bytes[offset + 15] << 24),
        start: bytes[offset + 16] | (bytes[offset + 17] << 8) | (bytes[offset + 18] << 16) | (bytes[offset + 19] << 24),
      }
    }
  }
  return null
}

async function zipHasCustomCss(file) {
  const bytes = new Uint8Array(await file.arrayBuffer())
  const directory = findZipEndOfCentralDirectory(bytes)
  if (!directory) return false
  const decoder = new TextDecoder()
  let offset = directory.start
  const end = Math.min(bytes.length, directory.start + directory.size)
  while (offset + 46 <= end) {
    if (
      bytes[offset] !== 0x50 ||
      bytes[offset + 1] !== 0x4b ||
      bytes[offset + 2] !== 0x01 ||
      bytes[offset + 3] !== 0x02
    ) {
      break
    }
    const nameLength = bytes[offset + 28] | (bytes[offset + 29] << 8)
    const extraLength = bytes[offset + 30] | (bytes[offset + 31] << 8)
    const commentLength = bytes[offset + 32] | (bytes[offset + 33] << 8)
    const nameStart = offset + 46
    const name = decoder.decode(bytes.subarray(nameStart, nameStart + nameLength))
    if (name === "custom.css") return true
    offset = nameStart + nameLength + extraLength + commentLength
  }
  return false
}

async function onImportTheme() {
  if (!importThemeFile.value || !importThemeName.value.trim() || isSavingTheme.value) return
  if (!importThemeFile.value.name.toLowerCase().endsWith(".zip") || importThemeFile.value.size > 10 * 1024 * 1024) {
    showErrorNotification(t("Select a ZIP file smaller than 10 MB."))
    return
  }
  let hasCustomCss = false
  try {
    hasCustomCss = await zipHasCustomCss(importThemeFile.value)
  } catch {
    hasCustomCss = false
  }
  if (hasCustomCss) {
    importTrustChecked.value = false
    importWarningVisible.value = true
    return
  }
  await submitImport(false)
}

async function confirmCustomCssImport() {
  if (!importTrustChecked.value || isSavingTheme.value) return
  importWarningVisible.value = false
  await submitImport(true)
}

async function submitImport(trustCustomCss) {
  isSavingTheme.value = true
  try {
    const created = await colorThemeService.importPackage(
      importThemeFile.value,
      importThemeName.value.trim(),
      trustCustomCss,
    )
    await themeSelectorEl.value?.loadThemes(created.iri)
    importThemeFile.value = null
    importThemeName.value = ""
    importTrustChecked.value = false
    importFileInput.value?.clear()
    showSuccessNotification(t("Color theme imported"))
  } catch (error) {
    if (error?.response?.data?.code === "custom_css_confirmation_required") {
      importTrustChecked.value = false
      importWarningVisible.value = true
      return
    }
    notifyWriteError(error)
  } finally {
    isSavingTheme.value = false
  }
}

async function onRenameTheme() {
  if (!selectedThemeId.value || !themeTitle.value.trim() || isSavingTheme.value) return
  isSavingTheme.value = true
  try {
    await colorThemeService.renamePackage(selectedThemeId.value, themeTitle.value.trim())
    await themeSelectorEl.value?.loadThemes(selectedThemeIri.value)
    showSuccessNotification(t("Theme renamed"))
  } catch (error) {
    notifyWriteError(error)
  } finally {
    isSavingTheme.value = false
  }
}

function onDeleteTheme() {
  if (!selectedThemeId.value || isSavingTheme.value) return
  const id = selectedThemeId.value
  requireConfirmation({
    title: t("Delete color theme"),
    message: t("Delete this theme permanently? This is only possible when it is not in use."),
    accept: async () => {
      isSavingTheme.value = true
      try {
        await colorThemeService.deletePackage(id)
        await themeSelectorEl.value?.loadThemes()
        showSuccessNotification(t("Theme deleted"))
      } catch (error) {
        notifyWriteError(error)
      } finally {
        isSavingTheme.value = false
      }
    },
  })
}

// ---- contrast watchers ----
const colorPrimaryButtonTextError = ref("")
watch(colorPrimaryButtonText, (nv) => (colorPrimaryButtonTextError.value = checkColorContrast(new Color("white"), nv)))
const colorPrimaryButtonAlternativeTextError = ref("")
watch(
  colorPrimaryButtonAlternativeText,
  (nv) => (colorPrimaryButtonAlternativeTextError.value = checkColorContrast(colorPrimary.value, nv)),
)
const colorSecondaryButtonTextError = ref("")
watch(
  colorSecondaryButtonText,
  (nv) => (colorSecondaryButtonTextError.value = checkColorContrast(colorSecondary.value, nv)),
)
const colorTertiaryButtonTextError = ref("")
watch(
  colorTertiaryButtonText,
  (nv) => (colorTertiaryButtonTextError.value = checkColorContrast(colorTertiary.value, nv)),
)
const colorSuccessButtonTextError = ref("")
watch(colorSuccessButtonText, (nv) => (colorSuccessButtonTextError.value = checkColorContrast(colorSuccess.value, nv)))
const colorInfoButtonTextError = ref("")
watch(colorInfoButtonText, (nv) => (colorInfoButtonTextError.value = checkColorContrast(colorInfo.value, nv)))
const colorWarningButtonTextError = ref("")
watch(colorWarningButtonText, (nv) => (colorWarningButtonTextError.value = checkColorContrast(colorWarning.value, nv)))
const colorDangerButtonTextError = ref("")
watch(colorDangerButtonText, (nv) => (colorDangerButtonTextError.value = checkColorContrast(new Color("white"), nv)))

watch(colorPrimary, (nv) => {
  colorPrimaryGradient.value = makeGradient(nv)
  colorPrimaryButtonText.value = nv
  colorPrimaryButtonAlternativeText.value = makeTextWithContrast(nv)
  colorPrimaryButtonAlternativeTextError.value = checkColorContrast(nv, colorPrimaryButtonText.value)
})
watch(colorSecondary, (nv) => {
  colorSecondaryGradient.value = makeGradient(nv)
  colorSecondaryButtonText.value = makeTextWithContrast(nv)
  colorSecondaryButtonTextError.value = checkColorContrast(nv, colorSecondaryButtonText.value)
})
watch(colorTertiary, (nv) => {
  colorTertiaryButtonText.value = nv
  colorTertiaryGradient.value = makeGradient(nv)
})
watch(colorSuccess, (nv) => {
  colorSuccessGradient.value = makeGradient(nv)
  colorSuccessButtonText.value = makeTextWithContrast(nv)
  colorSuccessButtonTextError.value = checkColorContrast(nv, colorSuccessButtonText.value)
})
watch(colorInfo, (nv) => {
  colorInfoGradient.value = makeGradient(nv)
  colorInfoButtonText.value = makeTextWithContrast(nv)
  colorInfoButtonTextError.value = checkColorContrast(nv, colorInfoButtonText.value)
})
watch(colorWarning, (nv) => {
  colorWarningGradient.value = makeGradient(nv)
  colorWarningButtonText.value = makeTextWithContrast(nv)
  colorWarningButtonTextError.value = checkColorContrast(nv, colorWarningButtonText.value)
})
watch(colorDanger, (nv) => {
  colorDangerGradient.value = makeGradient(nv)
  colorDangerButtonText.value = makeTextWithContrast(nv)
})
</script>

<template>
  <ColorThemeSelector
    ref="themeSelectorEl"
    v-model="selectedThemeIri"
    @change="onChangeTheme"
  />

  <SectionHeader
    :title="t('Modify color theme')"
    size="6"
  >
    <BaseButton
      :label="isAdvancedMode ? t('Hide advanced mode') : t('Show advanced mode')"
      icon="cog"
      type="tertiary-alternative"
      @click="isAdvancedMode = !isAdvancedMode"
    />
  </SectionHeader>

  <p class="text-sm text-gray-90 mb-3">
    {{ t("Selecting a color theme only previews its colors. Click 'Select as current theme' to activate it.") }}
  </p>

  <form class="admin-colors__form-fields">
    <!-- Advanced mode -->
    <div v-show="isAdvancedMode">
      <div class="field-group">
        <BaseColorPicker
          v-model="colorPrimary"
          :label="t('Primary color')"
        />
        <BaseColorPicker
          v-model="colorPrimaryGradient"
          :label="t('Primary color hover/background')"
        />
        <BaseColorPicker
          v-model="colorPrimaryButtonText"
          :error="colorPrimaryButtonTextError"
          :label="t('Primary color button text')"
        />
        <BaseColorPicker
          v-model="colorPrimaryButtonAlternativeText"
          :error="colorPrimaryButtonAlternativeTextError"
          :label="t('Primary color button alternative text')"
        />
      </div>

      <div class="field-group">
        <BaseColorPicker
          v-model="colorSecondary"
          :label="t('Secondary color')"
        />
        <BaseColorPicker
          v-model="colorSecondaryGradient"
          :label="t('Secondary color hover/background')"
        />
        <BaseColorPicker
          v-model="colorSecondaryButtonText"
          :error="colorSecondaryButtonTextError"
          :label="t('Secondary color button text')"
        />
      </div>

      <div class="field-group">
        <BaseColorPicker
          v-model="colorTertiary"
          :label="t('Tertiary color')"
        />
        <BaseColorPicker
          v-model="colorTertiaryGradient"
          :label="t('Tertiary color hover/background')"
        />
      </div>

      <div class="field-group">
        <BaseColorPicker
          v-model="colorSuccess"
          :label="t('Success color')"
        />
        <BaseColorPicker
          v-model="colorSuccessGradient"
          :label="t('Success color hover/background')"
        />
        <BaseColorPicker
          v-model="colorSuccessButtonText"
          :error="colorSuccessButtonTextError"
          :label="t('Success color button text')"
        />
      </div>

      <div class="field-group">
        <BaseColorPicker
          v-model="colorInfo"
          :label="t('Info color')"
        />
        <BaseColorPicker
          v-model="colorInfoGradient"
          :label="t('Info color hover/background')"
        />
        <BaseColorPicker
          v-model="colorInfoButtonText"
          :error="colorInfoButtonTextError"
          :label="t('Info color button text')"
        />
      </div>

      <div class="field-group">
        <BaseColorPicker
          v-model="colorWarning"
          :label="t('Warning color')"
        />
        <BaseColorPicker
          v-model="colorWarningGradient"
          :label="t('Warning color hover/background')"
        />
        <BaseColorPicker
          v-model="colorWarningButtonText"
          :error="colorWarningButtonTextError"
          :label="t('Warning color button text')"
        />
      </div>

      <div class="field-group">
        <BaseColorPicker
          v-model="colorDanger"
          :label="t('Danger color')"
        />
        <BaseColorPicker
          v-model="colorDangerGradient"
          :label="t('Danger color hover/background')"
        />
      </div>

      <div class="field-group">
        <BaseColorPicker
          v-model="formColor"
          :label="t('Form outline color')"
        />
      </div>
    </div>

    <!-- Simple mode -->
    <div v-show="!isAdvancedMode">
      <div class="field-group">
        <BaseColorPicker
          v-model="colorPrimary"
          :label="t('Primary color')"
        />
        <BaseColorPicker
          v-model="colorSecondary"
          :label="t('Secondary color')"
        />
        <BaseColorPicker
          v-model="colorTertiary"
          :label="t('Tertiary color')"
        />
      </div>

      <div class="field-group">
        <BaseColorPicker
          v-model="colorSuccess"
          :label="t('Success color')"
        />
        <BaseColorPicker
          v-model="colorInfo"
          :label="t('Info color')"
        />
        <BaseColorPicker
          v-model="colorWarning"
          :label="t('Warning color')"
        />
        <BaseColorPicker
          v-model="colorDanger"
          :label="t('Danger color')"
        />
      </div>

      <div class="field-group">
        <BaseColorPicker
          v-model="formColor"
          :label="t('Form outline color')"
        />
      </div>
    </div>

    <div class="field-group mt-4">
      <BaseInputText
        id="color-theme-rename"
        v-model="themeTitle"
        name="themeName"
        :label="t('Theme title')"
      />
      <div class="flex flex-wrap items-center gap-2 mt-2">
        <BaseButton
          :disabled="!selectedThemeId || !themeTitle.trim() || isSavingTheme"
          :label="t('Rename theme')"
          name="gh3793-rename"
          icon="pencil"
          @click="onRenameTheme"
        />
        <a
          v-if="selectedThemeId"
          :href="colorThemeService.exportUrl(selectedThemeId)"
          data-testid="gh3793-export"
          :title="t('Export theme ZIP')"
          class="inline-flex items-center rounded-md border border-gray-25 px-3 py-2 text-sm text-primary hover:underline"
        >
          {{ t("Export theme ZIP") }}
        </a>
        <BaseButton
          :disabled="!selectedThemeId || isSavingTheme"
          :label="t('Delete theme')"
          name="gh3793-delete"
          icon="delete"
          type="danger"
          @click="onDeleteTheme"
        />
      </div>
      <div
        v-if="customCssExists || customCssDisabled"
        class="mt-3"
      >
        <BaseCheckbox
          id="disable-custom-css"
          v-model="customCssDisabled"
          name="disableCustomCss"
          :label="t('Disable custom CSS')"
          :disabled="isSavingTheme || customCssStatusLoading"
          @update:model-value="onCustomCssDisabledChange"
        />
      </div>
    </div>

    <div class="field-group mt-4 rounded-md border border-gray-25 p-4 space-y-3">
      <p class="font-medium">{{ t("Import color theme ZIP") }}</p>
      <BaseInputText
        id="color-theme-import-name"
        v-model="importThemeName"
        name="importThemeName"
        :label="t('New theme name')"
      />
      <BaseFileUpload
        id="theme-archive"
        ref="importFileInput"
        accept=".zip,application/zip"
        :label="t('Choose file')"
        name="themeArchive"
        @file-selected="onImportFileChange"
        @file-removed="onImportFileChange(null)"
      />
      <BaseButton
        :disabled="!importThemeName.trim() || !importThemeFile || isSavingTheme"
        :label="t('Import theme ZIP')"
        name="gh3793-import"
        icon="import"
        @click="onImportTheme"
      />
    </div>

    <div class="field-group justify-end mt-2">
      <BaseButton
        :disabled="!selectedThemeIri || isSavingTheme"
        :label="t('Select as current theme')"
        icon="check"
        type="success"
        @click="onClickSelectColorTheme"
      />
      <BaseButton
        :disabled="!selectedThemeIri || isSavingTheme"
        :label="t('Save')"
        icon="save"
        type="success"
        @click="onClickUpdate"
      />
      <BaseButton
        :disabled="isSavingTheme"
        :label="t('Save as new theme')"
        icon="save"
        type="success"
        @click="openCreateDialog"
      />
    </div>
  </form>

  <BaseDialog
    v-model:is-visible="importWarningVisible"
    :title="t('This theme contains custom CSS')"
    :style="{ width: '42rem' }"
  >
    <div class="space-y-3 text-sm">
      <p>
        {{
          t(
            "Custom CSS can change how any page of the platform looks, for every user, including the login page. A malicious theme could use it to hide or fake buttons, links or messages, for example to trick users into entering their password on a fake form, or to make administration pages unusable. Such changes can be limited to specific pages, roles or devices, so they may not show up in a quick preview.",
          )
        }}
      </p>
      <p>
        {{
          t(
            "Chamilo removes external resources and known dangerous instructions from this file, but cannot detect misleading visual changes.",
          )
        }}
      </p>
      <p>
        {{
          t(
            "Only import themes from a source you trust. The theme is added as inactive: preview it on several pages before making it the current theme. If a theme breaks the interface, you can disable its custom CSS from Administration > System > Colors, or by adding ?nocustomcss=1 to any page URL as an administrator.",
          )
        }}
      </p>
      <BaseCheckbox
        id="trust-theme-source"
        v-model="importTrustChecked"
        name="trustThemeSource"
        :label="t('I trust the source of this theme')"
      />
    </div>
    <template #footer>
      <BaseButton
        :label="t('Cancel')"
        icon="close"
        type="plain"
        @click="importWarningVisible = false"
      />
      <BaseButton
        :disabled="!importTrustChecked || isSavingTheme"
        :label="t('Import theme ZIP')"
        name="confirmCustomCssImport"
        icon="import"
        type="success"
        @click="confirmCustomCssImport"
      />
    </template>
  </BaseDialog>

  <BaseDialogConfirmCancel
    v-model:is-visible="dialogCreateVisible"
    :cancel-label="t('Cancel')"
    :confirm-label="t('Save')"
    :title="t('New color theme')"
    @confirm-clicked="onClickCreate"
    @cancel-clicked="() => (dialogCreateVisible.value = false)"
  >
    <BaseInputText
      id="sample-title"
      v-model="newThemeTitle"
      :label="t('Title')"
    />
  </BaseDialogConfirmCancel>
</template>
