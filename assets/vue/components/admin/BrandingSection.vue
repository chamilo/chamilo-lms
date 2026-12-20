<template>
  <div class="grid grid-cols-1 md:grid-cols-2 gap-8">
    <BaseMessage
      type="info"
      variant="light"
      class="md:col-span-2 mb-2"
    >
      {{ t("You are editing logos for visual theme") }} <code>{{ slug }}</code
      >.
    </BaseMessage>

    <!-- Header logo -->
    <div class="p-6 rounded-2xl shadow-sm border border-gray-20 bg-white space-y-6">
      <div>
        <h5 class="font-semibold text-base">{{ t("Header logo") }}</h5>
        <p class="text-xs opacity-70 mt-1">
          {{
            isSvgEnabled ? t("Preferred: SVG. PNG max size: {0}px.", ["190×60"]) : t("PNG max size: {0}px.", ["190×60"])
          }}
        </p>
      </div>

      <section class="rounded-xl border border-gray-20 bg-gray-20 p-4">
        <div class="text-[11px] font-medium uppercase tracking-wide opacity-70 mb-3">
          {{ t("Effective preview") }}
        </div>
        <div class="flex items-center gap-4">
          <img
            :key="headerImgKey"
            :src="headerPreviewUrl"
            alt="Header logo"
            class="h-auto max-h-[50px] max-w-[190px] w-auto object-contain"
            @error="onImgError"
          />
          <span
            v-if="!hasHeaderCustom"
            class="text-xs opacity-70"
          >
            {{ t("Using default theme logo") }}
          </span>
        </div>
      </section>

      <BaseDivider />

      <section class="space-y-3">
        <div class="text-[11px] uppercase tracking-wide opacity-70 mb-1">
          {{ t("Files in current theme") }}: <code>{{ slug }}</code>
        </div>

        <!-- Shown whenever an SVG exists, even with SVG uploads disabled: the SVG is served before the PNG,
             so an SVG shipped with the theme hid an uploaded PNG and could not be removed from here.
             v-show sits on a wrapper because Tailwind is configured with important: "flex" would win over display: none. -->
        <div v-show="isSvgEnabled || headerSvgExists === true">
          <div class="flex items-center justify-between gap-3">
            <span class="inline-flex items-center rounded-full border border-gray-25 px-2 py-0.5 text-[11px] uppercase"
              >SVG</span
            >
            <img
              :key="'h-s-' + cacheBust"
              :src="headerSvgStrict"
              class="h-6 object-contain"
              alt="Header SVG"
              @load="markExists('headerSvg', true)"
              @error="markExists('headerSvg', false)"
            />
            <span
              v-if="headerSvgExists === false"
              class="text-xs opacity-60"
              >{{ t("No SVG uploaded") }}</span
            >
            <BaseButton
              v-if="headerSvgExists === true"
              :is-loading="isSaving"
              :label="t('Remove SVG')"
              class="ms-auto"
              icon="delete"
              size="small"
              type="danger"
              @click="removeFile('header_svg')"
            />
          </div>
        </div>

        <div class="flex items-center justify-between gap-3">
          <span class="inline-flex items-center rounded-full border border-gray-25 px-2 py-0.5 text-[11px] uppercase"
            >PNG</span
          >
          <img
            :key="'h-p-' + cacheBust"
            :src="headerPngStrict"
            class="h-6 object-contain"
            alt="Header PNG"
            @load="markExists('headerPng', true)"
            @error="markExists('headerPng', false)"
          />
          <span
            v-if="headerPngExists === false"
            class="text-xs opacity-60"
            >{{ t("No PNG uploaded") }}</span
          >
          <BaseButton
            v-if="headerPngExists === true"
            :is-loading="isSaving"
            :label="t('Remove PNG')"
            class="ms-auto"
            icon="delete"
            size="small"
            type="danger"
            @click="removeFile('header_png')"
          />
        </div>
      </section>

      <BaseDivider />

      <section class="grid grid-cols-1 gap-3">
        <div v-if="isSvgEnabled">
          <BaseFileUpload
            id="branding-headerSvg"
            :ref="(el) => (uploadFields.headerSvg = el)"
            accept=".svg,image/svg+xml"
            :label="t('Upload SVG logo to platform header')"
            name="headerSvg"
            @file-selected="(file) => onPick(file, 'headerSvg')"
            @file-removed="files.headerSvg = null"
          />
        </div>
        <div>
          <BaseFileUpload
            id="branding-headerPng"
            :ref="(el) => (uploadFields.headerPng = el)"
            accept="image/png"
            :label="t('Upload PNG logo to platform header ({0})', ['≤190×60'])"
            name="headerPng"
            @file-selected="(file) => onPick(file, 'headerPng', { maxW: 190, maxH: 60 })"
            @file-removed="files.headerPng = null"
          />
        </div>
      </section>

      <div class="flex items-center gap-2">
        <BaseButton
          :is-loading="isSaving"
          :label="t('Save header logo')"
          icon="save"
          type="success"
          @click="uploadHeader"
        />
      </div>
    </div>

    <!-- Email logo -->
    <div class="p-6 rounded-2xl shadow-sm border border-gray-20 bg-white space-y-6">
      <div>
        <h5 class="font-semibold text-base">{{ t("Email logo") }}</h5>
        <p class="text-xs opacity-70 mt-1">
          {{
            isSvgEnabled
              ? t("Preferred: SVG. PNG recommended width: {0}px.", ["540"])
              : t("PNG recommended width: {0}px.", ["540"])
          }}
        </p>
      </div>

      <section class="rounded-xl border border-gray-20 bg-gray-20 p-4">
        <div class="text-[11px] font-medium uppercase tracking-wide opacity-70 mb-3">
          {{ t("Effective preview") }}
        </div>
        <div class="flex items-center gap-4">
          <img
            :key="emailImgKey"
            :src="emailPreviewUrl"
            alt="Email logo"
            class="h-10 object-contain"
            @error="onImgError"
          />
          <span
            v-if="!hasEmailCustom"
            class="text-xs opacity-70"
          >
            {{ t("Using default theme logo") }}
          </span>
        </div>
      </section>

      <BaseDivider />

      <section class="space-y-3">
        <div class="text-[11px] uppercase tracking-wide opacity-70 mb-1">
          {{ t("Files in current theme") }}: <code>{{ slug }}</code>
        </div>

        <div v-show="isSvgEnabled || emailSvgExists === true">
          <div class="flex items-center justify-between gap-3">
            <span class="inline-flex items-center rounded-full border border-gray-25 px-2 py-0.5 text-[11px] uppercase"
              >SVG</span
            >
            <img
              :key="'e-s-' + cacheBust"
              :src="emailSvgStrict"
              class="h-6 object-contain"
              alt="Email SVG"
              @load="markExists('emailSvg', true)"
              @error="markExists('emailSvg', false)"
            />
            <span
              v-if="emailSvgExists === false"
              class="text-xs opacity-60"
              >{{ t("No SVG uploaded") }}</span
            >
            <BaseButton
              v-if="emailSvgExists === true"
              :is-loading="isSaving"
              :label="t('Remove SVG')"
              class="ms-auto"
              icon="delete"
              size="small"
              type="danger"
              @click="removeFile('email_svg')"
            />
          </div>
        </div>

        <div class="flex items-center justify-between gap-3">
          <span class="inline-flex items-center rounded-full border border-gray-25 px-2 py-0.5 text-[11px] uppercase"
            >PNG</span
          >
          <img
            :key="'e-p-' + cacheBust"
            :src="emailPngStrict"
            class="h-6 object-contain"
            alt="Email PNG"
            @load="markExists('emailPng', true)"
            @error="markExists('emailPng', false)"
          />
          <span
            v-if="emailPngExists === false"
            class="text-xs opacity-60"
            >{{ t("No PNG uploaded") }}</span
          >
          <BaseButton
            v-if="emailPngExists === true"
            :is-loading="isSaving"
            :label="t('Remove PNG')"
            class="ms-auto"
            icon="delete"
            size="small"
            type="danger"
            @click="removeFile('email_png')"
          />
        </div>
      </section>

      <BaseDivider />

      <section class="grid grid-cols-1 gap-3">
        <div v-if="isSvgEnabled">
          <BaseFileUpload
            id="branding-emailSvg"
            :ref="(el) => (uploadFields.emailSvg = el)"
            accept=".svg,image/svg+xml"
            :label="t('Upload SVG logo for e-mails')"
            name="emailSvg"
            @file-selected="(file) => onPick(file, 'emailSvg')"
            @file-removed="files.emailSvg = null"
          />
        </div>
        <div>
          <BaseFileUpload
            id="branding-emailPng"
            :ref="(el) => (uploadFields.emailPng = el)"
            accept="image/png"
            :label="t('Upload PNG logo for e-mails (~{0}px width)', ['540'])"
            name="emailPng"
            @file-selected="(file) => onPick(file, 'emailPng', { recommendW: 540 })"
            @file-removed="files.emailPng = null"
          />
        </div>
      </section>

      <div class="flex items-center gap-2">
        <BaseButton
          :is-loading="isSaving"
          :label="t('Save email logo')"
          icon="save"
          type="success"
          @click="uploadEmail"
        />
      </div>
    </div>
  </div>
</template>

<script setup>
import BaseMessage from "../basecomponents/BaseMessage.vue"
import { ref, computed, watch } from "vue"
import { useI18n } from "vue-i18n"
import BaseDivider from "../basecomponents/BaseDivider.vue"
import themeLogoService from "../../services/themeLogoService"
import BaseButton from "../basecomponents/BaseButton.vue"
import BaseFileUpload from "../basecomponents/BaseFileUpload.vue"
import { usePlatformConfig } from "../../store/platformConfig"

const platformConfigStore = usePlatformConfig()

const isSvgEnabled = computed(() => "true" === platformConfigStore.getSetting("editor.enabled_support_svg"))

const props = defineProps({
  slug: { type: String, required: true },
})

const { t } = useI18n()
const DEFAULT_THEME = "chamilo"

// cache bust
const cacheBust = ref(Date.now())
watch(
  () => props.slug,
  () => {
    bust()
  },
)

const headerImgKey = ref(0)
const emailImgKey = ref(0)
const headerSvgExists = ref(null)
const headerPngExists = ref(null)
const emailSvgExists = ref(null)
const emailPngExists = ref(null)

const u = (name, path, { strict = false } = {}) => {
  const base = `/themes/${encodeURIComponent(name)}/${path}`
  const qs = []
  if (strict) qs.push("strict=1")
  qs.push(`t=${cacheBust.value}`)
  return `${base}?${qs.join("&")}`
}

const headerSvgStrict = computed(() => u(props.slug, "images/header-logo.svg", { strict: true }))
const headerPngStrict = computed(() => u(props.slug, "images/header-logo.png", { strict: true }))
const emailSvgStrict = computed(() => u(props.slug, "images/email-logo.svg", { strict: true }))
const emailPngStrict = computed(() => u(props.slug, "images/email-logo.png", { strict: true }))

const headerSvgDefault = computed(() => u(DEFAULT_THEME, "images/header-logo.svg"))
const headerPngDefault = computed(() => u(DEFAULT_THEME, "images/header-logo.png"))
const emailSvgDefault = computed(() => u(DEFAULT_THEME, "images/email-logo.svg"))
const emailPngDefault = computed(() => u(DEFAULT_THEME, "images/email-logo.png"))

const headerPreviewUrl = computed(() => headerSvgStrict.value)
const emailPreviewUrl = computed(() => emailSvgStrict.value)

// existence flags
const hasHeaderCustom = computed(() => headerSvgExists.value === true || headerPngExists.value === true)
const hasEmailCustom = computed(() => emailSvgExists.value === true || emailPngExists.value === true)

function onImgError(e) {
  const src = e.target.src || ""
  // HEADER fallbacks
  if (src.includes("header-logo.svg") && src.includes("strict=1")) {
    e.target.src = headerPngStrict.value
    return
  }
  if (src.includes("header-logo.png") && src.includes("strict=1")) {
    e.target.src = headerSvgDefault.value
    return
  }
  if (src.includes("header-logo.svg") && !src.includes("strict=1")) {
    e.target.src = headerPngDefault.value
    return
  }
  // EMAIL fallbacks
  if (src.includes("email-logo.svg") && src.includes("strict=1")) {
    e.target.src = emailPngStrict.value
    return
  }
  if (src.includes("email-logo.png") && src.includes("strict=1")) {
    e.target.src = emailSvgDefault.value
    return
  }
  if (src.includes("email-logo.svg") && !src.includes("strict=1")) {
    e.target.src = emailPngDefault.value
    return
  }
  e.target.style.display = "none"
}

function markExists(which, value) {
  if (which === "headerSvg") headerSvgExists.value = value
  if (which === "headerPng") headerPngExists.value = value
  if (which === "emailSvg") emailSvgExists.value = value
  if (which === "emailPng") emailPngExists.value = value
}

const files = ref({ headerSvg: null, headerPng: null, emailSvg: null, emailPng: null })
const isSaving = ref(false)

// The file fields, by key, to empty a field when its file is rejected.
const uploadFields = {}

/**
 * Check a picked logo and keep it for the upload.
 * @param {File} f - The picked file.
 * @param {string} key - The logo: headerSvg, headerPng, emailSvg or emailPng.
 * @param {Object} opts - Size limits of the PNG logos.
 */
function onPick(f, key, opts = {}) {
  if (key.endsWith("Png") && f.type !== "image/png") {
    alert(t("PNG format required"))
    uploadFields[key]?.clear()
    return
  }
  if (key.endsWith("Svg") && !(f.type === "image/svg+xml" || f.name.toLowerCase().endsWith(".svg"))) {
    alert(t("SVG format required"))
    uploadFields[key]?.clear()
    return
  }
  if (key === "headerPng" || key === "emailPng") {
    const img = new Image()
    img.onload = () => {
      if (key === "headerPng" && (img.width > 190 || img.height > 60)) {
        alert(t("Header PNG must be ≤ {0}px.", ["190×60"]))
        uploadFields[key]?.clear()
        return
      }
      if (key === "emailPng" && opts.recommendW && img.width !== opts.recommendW) {
        console.warn(`Email PNG width is ${img.width}, recommended ${opts.recommendW}px`)
      }
      files.value[key] = f
    }
    img.src = URL.createObjectURL(f)
    return
  }
  files.value[key] = f
}

// The server answers 201 even when it refuses a file, with the outcome of each file in "results":
// without this, a refused logo left the page unchanged with no explanation.
function alertRejectedLogos(response) {
  const messages = Object.entries(response?.results || {})
    .filter(([, result]) => "uploaded" !== result && "skipped" !== result)
    .map(([field, result]) => {
      if ("invalid_dimensions_header_png" === result) {
        return t("Header PNG must be ≤ {0}px.", ["190×60"])
      }
      if ("invalid_mime" === result || "invalid_image" === result) {
        return field.endsWith("_svg") ? t("SVG format required") : t("PNG format required")
      }

      return t("Upload failed")
    })

  if (messages.length > 0) {
    alert([...new Set(messages)].join("\n"))
  }
}

async function uploadHeader() {
  if (!files.value.headerSvg && !files.value.headerPng) {
    alert(t("Select at least one file"))
    return
  }
  try {
    isSaving.value = true
    const response = await themeLogoService.upload(props.slug, {
      headerSvg: files.value.headerSvg,
      headerPng: files.value.headerPng,
    })
    alertRejectedLogos(response)
    clearLocal("header")
    bust()
  } catch (e) {
    alert(e?.message || t("Upload failed"))
  } finally {
    isSaving.value = false
  }
}

async function uploadEmail() {
  if (!files.value.emailSvg && !files.value.emailPng) {
    alert(t("Select at least one file"))
    return
  }
  try {
    isSaving.value = true
    const response = await themeLogoService.upload(props.slug, {
      emailSvg: files.value.emailSvg,
      emailPng: files.value.emailPng,
    })
    alertRejectedLogos(response)
    clearLocal("email")
    bust()
  } catch (e) {
    alert(e?.message || t("Upload failed"))
  } finally {
    isSaving.value = false
  }
}

async function removeFile(type) {
  try {
    isSaving.value = true
    await themeLogoService.remove(props.slug, type)
    bust()
  } catch (e) {
    alert(e?.message || t("Deletion failed"))
  } finally {
    isSaving.value = false
  }
}

function clearLocal(which) {
  if (which === "header") {
    files.value.headerSvg = null
    files.value.headerPng = null
  }
  if (which === "email") {
    files.value.emailSvg = null
    files.value.emailPng = null
  }
}

function bust() {
  cacheBust.value = Date.now()
  headerImgKey.value++
  emailImgKey.value++
  headerSvgExists.value = headerPngExists.value = null
  emailSvgExists.value = emailPngExists.value = null
}
</script>
