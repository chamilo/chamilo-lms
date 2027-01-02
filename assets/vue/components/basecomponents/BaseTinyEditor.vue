<template>
  <div
    class="field"
    data-chamilo-editor="BaseTinyEditor"
  >
    <FloatLabel variant="on">
      <div
        :class="[
          'html-editor-container',
          {
            'html-editor-container--filled': hasContent,
            'html-editor-container--focused': isFocused,
            'p-invalid': isInvalid,
          },
        ]"
      >
        <TinyEditor
          :id="editorId"
          v-model="modelValue"
          :init="editorConfig"
          :required="required"
        />
      </div>
      <label
        v-if="title"
        :for="editorId"
      >
        {{ title }}
        <span
          v-if="showRequiredMarker"
          aria-hidden="true"
          class="form_required"
        >
          *
        </span>
      </label>
    </FloatLabel>
    <small
      v-if="isInvalid && errorText"
      class="p-error"
      role="alert"
      v-text="errorText"
    />
    <small
      v-else-if="helpText"
      v-text="helpText"
    />
  </div>
</template>

<script setup>
import { computed, onBeforeUnmount, ref } from "vue"
import TinyEditor from "../../components/Editor"
import { buildGeoGebraEmbed, preserveGeoGebraIframeSandbox } from "../../utils/geogebraEmbed"
import api from "../../config/api"
import { useRoute, useRouter } from "vue-router"
import { useCidReqStore } from "../../store/cidReq"
import { storeToRefs } from "pinia"
import { useSecurityStore } from "../../store/securityStore"
import { usePlatformConfig } from "../../store/platformConfig"
import { getCourseContext } from "../../utils/courseContext"
import FloatLabel from "primevue/floatlabel"
import { useLocale } from "../../composables/locale"
import { useI18n } from "vue-i18n"

const { t } = useI18n()

const modelValue = defineModel({ type: String, required: true })

/* Reactive UI state */
const isFocused = ref(false)

/* Props */
const props = defineProps({
  editorId: { type: String, required: true },
  required: { type: Boolean, default: false },
  showRequiredMarker: { type: Boolean, default: false },
  title: { type: String, default: "", required: true },
  editorConfig: { type: Object, default: () => ({}) },
  helpText: { type: String, default: "" },
  isInvalid: { type: Boolean, default: false },
  errorText: { type: String, default: "" },
  // If true: use Chamilo file manager; if false: use system file picker.
  useFileManager: { type: Boolean, default: false },
  // When true, includes TinyMCE "fullpage" plugin/button.
  fullPage: { type: Boolean, default: true },
  // Keep translate_html enabled by default, but allow language-specific editors to opt out.
  enableTranslateHtml: { type: Boolean, default: true },
  // Set it to false when readers never get the image maps of this content (Security::remove_XSS()).
  enableImageMap: { type: Boolean, default: true },
  allowGeogebra: { type: Boolean, default: false },
  // Short toolbar (basic formatting, lists, link and a fullscreen button); the full one appears in fullscreen.
  compactToolbar: { type: Boolean, default: false },
})

/* Derived UI flags */
const hasContent = computed(() => String(modelValue?.value ?? "").trim().length > 0)

/* Routing / stores */
const router = useRouter()
const route = useRoute()
const parentResourceNodeId = ref(0)

const securityStore = useSecurityStore()
const platformConfigStore = usePlatformConfig()
const cidReqStore = useCidReqStore()
const { course } = storeToRefs(cidReqStore)

function toBool(value) {
  if (typeof value === "boolean") {
    return value
  }

  return ["1", "true", "yes", "on"].includes(
    String(value ?? "")
      .trim()
      .toLowerCase(),
  )
}

function resolveParentNodeId() {
  const courseNodeId = Number(course.value?.resourceNode?.id || 0)
  const userNodeId = Number(securityStore.user?.resourceNode?.id || 0)

  // Route override (kept): if URL has a node param, respect it
  const routeNode = route?.params?.node ? Number(route.params.node) : 0
  const routeId = route?.params?.id ? Number(route.params.id) : 0

  return routeNode || routeId || courseNodeId || userNodeId || 0
}

/**
 * Personal-files image uploads must always target the authenticated user's
 * personal resource root — never a course or route node. Parenting under a
 * course triggers ResourceListener's "cannot add a file to another user" check.
 */
function resolvePersonalParentNodeId() {
  return Number(securityStore.user?.resourceNode?.id || 0)
}

/**
 * Teachers store the images of a course in its documents, so that learners can see them. The files of
 * the personal space are only visible to their owner.
 */
function resolveCourseDocumentsNodeId() {
  const { cid } = getCourseContext()
  if (!cid || cid !== Number(course.value?.id || 0) || !securityStore.isCurrentTeacher) {
    return 0
  }

  return Number(course.value?.resourceNode?.id || 0)
}

parentResourceNodeId.value = resolveParentNodeId()

/* Language resolution */
const supportedLanguages = {
  ar: "ar.js",
  de: "de.js",
  en: "en.js",
  es: "es.js",
  fr_FR: "fr_FR.js",
  it: "it.js",
  nl: "nl.js",
  pt_PT: "pt_PT.js",
  ru: "ru.js",
  zh_CN: "zh_CN.js",
}
const { appLocale } = useLocale()

function getLanguageConfig(locale) {
  const defaultLang = "en"
  const url = "/libs/editor/langs/"
  const iso = String(locale || "").split("_")[0] || defaultLang
  let file = supportedLanguages[iso]
  let lang = iso

  if (!file) {
    const regional = Object.entries(supportedLanguages).find(([key]) => key.startsWith(iso))
    if (regional) {
      file = regional[1]
      lang = regional[0]
    } else {
      file = `${defaultLang}.js`
      lang = defaultLang
    }
  }

  // Refresh the catalogs updated for the translatehtml UI without disabling browser caching.
  const revision = ["es", "fr_FR"].includes(lang) ? "?v=translatehtml_i18n_20261125_1" : ""

  return { language: lang, language_url: `${url}${file}${revision}` }
}
const languageConfig = getLanguageConfig(appLocale.value)
const editorDirectionality = document.documentElement.dir === "rtl" ? "rtl" : "ltr"

const base = (typeof window !== "undefined" ? window.CHAMILO_TINYMCE_BASE_CONFIG : {}) || {}

const RESPONSIVE_IMAGE_CLASS = "ch-img-responsive"
const TINYMCE_CONTENT_SPACING_RULE = [
  "body.mce-content-body",
  "{ padding: 8px 12px !important; box-sizing: border-box; }",
  "body.mce-content-body > :first-child",
  "{ margin-top: 0; }",
].join(" ")

const TINYMCE_FIREFOX_FOCUS_RULE = [
  "html:focus,",
  "html:focus-visible,",
  "body.mce-content-body:focus,",
  "body.mce-content-body:focus-visible",
  "{ outline: none !important; box-shadow: none !important; }",
].join(" ")
const HOOK_GUARD_KEY = "__chamiloBaseTinyEditorHooksAttached"
const EDITOR_IMAGE_ALLOWED_EXTENSIONS = ["jpg", "jpeg", "png", "gif", "webp", "bmp"]

function normalizeImageClassListItem(item) {
  if (!item) return null

  if (typeof item === "string") {
    const v = item.trim()
    if (!v) return null
    return { title: v, value: v }
  }

  if (typeof item === "object") {
    const title = String(item.title ?? "").trim()
    const value = String(item.value ?? "").trim()

    const fallbackTitle = String(item.text ?? item.name ?? "").trim()
    const fallbackValue = String(item.class ?? "").trim()

    const finalValue = value || fallbackValue
    const finalTitle = title || fallbackTitle || finalValue

    if (!finalValue && !finalTitle) return null

    return {
      title: finalTitle || finalValue,
      value: finalValue,
    }
  }

  return null
}

function buildImageClassList(baseList) {
  const list = Array.isArray(baseList) ? baseList : []
  const normalized = []

  for (const item of list) {
    const n = normalizeImageClassListItem(item)
    if (!n) continue

    const key = `${n.value}::${n.title}`
    if (normalized.some((x) => `${x.value}::${x.title}` === key)) continue

    normalized.push(n)
  }

  if (!normalized.some((i) => String(i.value) === "")) {
    normalized.unshift({ title: t("None"), value: "" })
  }

  if (!normalized.some((i) => String(i.value) === RESPONSIVE_IMAGE_CLASS)) {
    normalized.push({ title: t("Responsive"), value: RESPONSIVE_IMAGE_CLASS })
  }

  return normalized
}

function ensureTinyContentStyles(contentStyleRaw) {
  const contentStyle = String(contentStyleRaw ?? "")

  const baseWrapperRule = " .tiny-content { font-family: Arial, Helvetica, sans-serif; }"
  const responsiveRule = ` .tiny-content img.${RESPONSIVE_IMAGE_CLASS} { max-width: 100%; height: auto; }`

  let out = contentStyle

  if (!out.includes(" .tiny-content {") && !out.includes(".tiny-content{")) {
    out += baseWrapperRule
  }
  if (!out.includes(`img.${RESPONSIVE_IMAGE_CLASS}`)) {
    out += responsiveRule
  }
  if (!out.includes("body.mce-content-body") || !out.includes("padding: 8px 12px")) {
    out += ` ${TINYMCE_CONTENT_SPACING_RULE}`
  }
  if (!out.includes("body.mce-content-body:focus")) {
    out += ` ${TINYMCE_FIREFOX_FOCUS_RULE}`
  }

  return out
}

function ensureExtendedValidElements(raw) {
  const add = "img[class|style|src|alt|title|width|height|usemap]"
  const s = String(raw ?? "").trim()
  if (!s) return add
  if (s.includes("img[")) return s
  return `${s},${add}`
}

function applyResponsiveInlineStyles(htmlRaw) {
  const html = String(htmlRaw ?? "")
  if (!html.trim()) return html
  if (!html.includes(RESPONSIVE_IMAGE_CLASS)) return html

  try {
    const doc = new DOMParser().parseFromString(`<div id="__root">${html}</div>`, "text/html")
    const root = doc.getElementById("__root")
    if (!root) return html

    const imgs = root.querySelectorAll(`img.${RESPONSIVE_IMAGE_CLASS}`)
    imgs.forEach((img) => {
      const style = String(img.getAttribute("style") || "").trim()
      const hasMaxWidth = /max-width\s*:/i.test(style)
      const hasHeightAuto = /height\s*:\s*auto/i.test(style)

      if (hasMaxWidth && hasHeightAuto) return

      let next = style
      if (next && !next.endsWith(";")) next += ";"

      if (!hasMaxWidth) next += "max-width:100%;"
      if (!hasHeightAuto) next += "height:auto;"

      img.setAttribute("style", next)
    })

    return root.innerHTML
  } catch {
    return html
  }
}

function getFileExtension(name) {
  const value = String(name || "").toLowerCase()
  const parts = value.split(".")
  return parts.length > 1 ? parts.pop() : ""
}

function isAllowedEditorImage(blobInfo) {
  const blob = blobInfo?.blob?.()
  const mime = String(blob?.type || "").toLowerCase()
  const ext = getFileExtension(blobInfo?.filename?.() || "")

  if (mime.startsWith("image/") && mime !== "image/svg+xml" && mime !== "image/svg") {
    return true
  }

  return EDITOR_IMAGE_ALLOWED_EXTENSIONS.includes(ext)
}

function buildAbsoluteUrl(url) {
  const raw = String(url || "").trim()

  if (!raw) {
    return ""
  }

  try {
    return new URL(raw, window.location.origin).href
  } catch {
    return raw
  }
}

function resolveUploadedImageUrl(data) {
  const candidates = [
    data?.contentUrl,
    data?.resourceNode?.contentUrl,
    data?.resourceNode?.firstResourceFile?.contentUrl,
    data?.url,
  ]

  const found = candidates.find((value) => String(value || "").trim() !== "")

  return found ? buildAbsoluteUrl(found) : ""
}

const WORKSPACE_FULLSCREEN_STYLE_PROPERTIES = [
  "position",
  "top",
  "left",
  "right",
  "bottom",
  "width",
  "height",
  "max-width",
  "max-height",
  "margin",
  "border-radius",
  "background-color",
  "z-index",
]

const WORKSPACE_FULLSCREEN_BODY_CLASS = "chamilo-tiny-workspace-fullscreen"

function captureInlineStyles(element, properties) {
  return properties.reduce((styles, property) => {
    styles[property] = {
      value: element.style.getPropertyValue(property),
      priority: element.style.getPropertyPriority(property),
    }

    return styles
  }, {})
}

function restoreInlineStyles(element, styles) {
  if (!element || !styles) {
    return
  }

  Object.entries(styles).forEach(([property, saved]) => {
    if (saved.value) {
      element.style.setProperty(property, saved.value, saved.priority || "")
    } else {
      element.style.removeProperty(property)
    }
  })
}

function getWorkspaceFullscreenBounds() {
  const viewportWidth = document.documentElement.clientWidth || window.innerWidth
  const viewportHeight = document.documentElement.clientHeight || window.innerHeight
  const topbar = document.querySelector(".app-topbar")
  const sidebar = document.querySelector(".app-sidebar")
  const topbarRect = topbar?.getBoundingClientRect()
  const top = Math.max(0, Math.round(topbarRect?.bottom || 0))
  const isSmallScreen = window.matchMedia("(max-width: 639px)").matches
  const direction = document.documentElement.dir === "rtl" ? "rtl" : "ltr"

  let left = 0
  let width = viewportWidth

  if (!isSmallScreen && sidebar instanceof HTMLElement && window.getComputedStyle(sidebar).display !== "none") {
    const sidebarRect = sidebar.getBoundingClientRect()

    if (sidebarRect.width > 0) {
      if (direction === "rtl") {
        width = Math.max(0, Math.round(sidebarRect.left))
      } else {
        left = Math.max(0, Math.round(sidebarRect.right))
        width = Math.max(0, viewportWidth - left)
      }
    }
  }

  return {
    top,
    left,
    width,
    height: Math.max(0, viewportHeight - top),
  }
}

/**
 * Top-left corner of the box that `position: fixed` is measured from for this element.
 *
 * It is the viewport, unless an ancestor has a transform, perspective, filter or similar: such an ancestor
 * becomes the containing block of fixed descendants. A PrimeVue dialog is one (it is centred and animated
 * with a transform), so an editor fullscreen inside a dialog would otherwise open offset by the dialog's own
 * position.
 *
 * @param {HTMLElement} element
 * @returns {{top: number, left: number}}
 */
function getFixedContainingBlockOrigin(element) {
  for (
    let ancestor = element.parentElement;
    ancestor && ancestor !== document.body;
    ancestor = ancestor.parentElement
  ) {
    const style = window.getComputedStyle(ancestor)
    const createsContainingBlock =
      "none" !== style.transform ||
      "none" !== style.perspective ||
      "none" !== style.filter ||
      ("none" !== style.backdropFilter && "" !== style.backdropFilter) ||
      /transform|perspective|filter/.test(style.willChange) ||
      /paint|layout|strict|content/.test(style.contain)

    if (createsContainingBlock) {
      const rect = ancestor.getBoundingClientRect()

      return { top: rect.top, left: rect.left }
    }
  }

  return { top: 0, left: 0 }
}

function applyWorkspaceFullscreen(editor) {
  const container = editor?.getContainer?.()

  if (!(container instanceof HTMLElement) || !container.classList.contains("tox-fullscreen")) {
    return
  }

  const bounds = getWorkspaceFullscreenBounds()
  const origin = getFixedContainingBlockOrigin(container)
  const setImportant = (property, value) => container.style.setProperty(property, value, "important")

  setImportant("position", "fixed")
  setImportant("top", `${bounds.top - origin.top}px`)
  setImportant("left", `${bounds.left - origin.left}px`)
  setImportant("right", "auto")
  setImportant("bottom", "auto")
  setImportant("width", `${bounds.width}px`)
  setImportant("height", `${bounds.height}px`)
  setImportant("max-width", "none")
  setImportant("max-height", "none")
  setImportant("margin", "0")
  setImportant("border-radius", "0")
  setImportant("background-color", "#fff")
  setImportant("z-index", "1200")
}

function attachWorkspaceFullscreen(editor) {
  let originalStyles = null
  let fullscreenActive = false
  let reapplyTimer = 0

  const scheduleApply = () => {
    if (!fullscreenActive) {
      return
    }

    window.clearTimeout(reapplyTimer)
    window.requestAnimationFrame(() => applyWorkspaceFullscreen(editor))
    reapplyTimer = window.setTimeout(() => applyWorkspaceFullscreen(editor), 100)
  }

  const handleBeforeExecCommand = (event) => {
    if (String(event?.command || "").toLowerCase() !== "mcefullscreen") {
      return
    }

    if (!editor?.plugins?.fullscreen?.isFullscreen?.()) {
      const container = editor?.getContainer?.()
      if (container instanceof HTMLElement) {
        originalStyles = captureInlineStyles(container, WORKSPACE_FULLSCREEN_STYLE_PROPERTIES)
      }
    }
  }

  const handleFullscreenStateChanged = (event) => {
    fullscreenActive = Boolean(event?.state)
    document.body.classList.toggle(WORKSPACE_FULLSCREEN_BODY_CLASS, fullscreenActive)

    if (fullscreenActive) {
      scheduleApply()
      return
    }

    window.clearTimeout(reapplyTimer)
    const container = editor?.getContainer?.()
    if (container instanceof HTMLElement) {
      restoreInlineStyles(container, originalStyles)
    }
    originalStyles = null
  }

  const handleResize = () => scheduleApply()
  const handleRemove = () => {
    window.clearTimeout(reapplyTimer)
    document.body.classList.remove(WORKSPACE_FULLSCREEN_BODY_CLASS)
    window.removeEventListener("resize", handleResize)
  }

  editor.on("BeforeExecCommand", handleBeforeExecCommand)
  editor.on("FullscreenStateChanged", handleFullscreenStateChanged)
  editor.on("remove", handleRemove)
  window.addEventListener("resize", handleResize)
}

function attachChamiloHooks(editor) {
  try {
    if (editor && editor[HOOK_GUARD_KEY]) return
    if (editor) editor[HOOK_GUARD_KEY] = true
  } catch {
    // Ignore
  }

  editor.on("init", () => {
    try {
      window.__chamiloTinyEditorLoaded = true
      window.__chamiloTinyEditorAppliedConfig = {
        image_advtab: editor?.settings?.image_advtab,
        image_class_list: editor?.settings?.image_class_list,
        extended_valid_elements: editor?.settings?.extended_valid_elements,
      }
    } catch {
      // Ignore
    }
  })

  attachWorkspaceFullscreen(editor)

  editor.on("focus", () => {
    isFocused.value = true
  })

  editor.on("blur", () => {
    isFocused.value = false
  })

  editor.on("GetContent", (e) => {
    const html = String(e?.content ?? "")
    if (!html.trim()) return

    let out = html

    const hasWrapper = /^\s*<div[^>]+class=["'][^"']*\btiny-content\b[^"']*["'][^>]*>/i.test(out)
    if (!hasWrapper) {
      out = `<div class="tiny-content">${out}</div>`
    }

    out = applyResponsiveInlineStyles(out)
    e.content = out
  })
}

const allowSvgInEditor = computed(() => {
  return toBool(platformConfigStore.getSetting("editor.enabled_support_svg"))
})

const editorFeatureFlags = computed(() => ({
  isLearner: securityStore.isStudent === true,
  disableCopyPaste: toBool(platformConfigStore.getSetting("platform.disable_copy_paste")),
  blockCopyPasteForStudents: toBool(platformConfigStore.getSetting("editor.block_copy_paste_for_students")),
  youtubeForStudents: toBool(platformConfigStore.getSetting("editor.youtube_for_students")),
  enabledInsertHtml: toBool(platformConfigStore.getSetting("editor.enabled_insertHtml")),
  enableIframeInclusion: toBool(platformConfigStore.getSetting("editor.enable_iframe_inclusion")),
  enabledSupportSvg: allowSvgInEditor.value,
}))

const showGeogebra = computed(
  () =>
    props.allowGeogebra &&
    securityStore.isCurrentTeacher &&
    editorFeatureFlags.value.enabledInsertHtml &&
    editorFeatureFlags.value.enableIframeInclusion,
)

const GEOGEBRA_ICON = `<svg width="24" height="24" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg">
  <path d="M4 18L9 7L20 15L4 18Z" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linejoin="round"/>
  <circle cx="4" cy="18" r="2" fill="#6366F1"/><circle cx="9" cy="7" r="2" fill="#6366F1"/>
  <circle cx="20" cy="15" r="2" fill="#6366F1"/>
</svg>`

function registerGeogebraButton(editor) {
  editor.ui.registry.addIcon("chamiloGeogebra", GEOGEBRA_ICON)
  editor.ui.registry.addButton("chamiloGeogebra", {
    icon: "chamiloGeogebra",
    text: "GeoGebra",
    tooltip: t("Insert GeoGebra"),
    onAction: () => openGeogebraDialog(editor),
  })
}

function openGeogebraDialog(editor) {
  if (!showGeogebra.value) return

  editor.focus()
  const bookmark = editor.selection.getBookmark(2, true)
  editor.windowManager.open({
    title: t("Insert GeoGebra"),
    body: {
      type: "panel",
      items: [{ type: "input", name: "url", label: t("GeoGebra material URL") }],
    },
    buttons: [
      { type: "cancel", text: t("Cancel") },
      { type: "submit", text: t("Insert GeoGebra"), primary: true },
    ],
    onSubmit(dialog) {
      const html = buildGeoGebraEmbed(dialog.getData().url)
      if (!html) {
        editor.windowManager.alert(t("Enter a valid GeoGebra material URL."))
        return
      }

      dialog.close()
      editor.focus()
      editor.selection.moveToBookmark(bookmark)
      editor.undoManager.transact(() => editor.insertContent(html))
      editor.fire("change")
      modelValue.value = editor.getContent()
    },
  })
}

const translateHtmlEnabled = computed(() => {
  return props.enableTranslateHtml && toBool(platformConfigStore.getSetting("editor.translate_html"))
})

const mathJaxEnabled = computed(() => {
  return toBool(platformConfigStore.getSetting("editor.enabled_mathjax"))
})

const enableUploadImageInEditor = computed(() => {
  return (
    securityStore.isAuthenticated === true &&
    toBool(platformConfigStore.getSetting("editor.enable_uploadimage_editor")) &&
    resolvePersonalParentNodeId() > 0
  )
})

async function uploadEditorImage(blobInfo, progress) {
  if (!enableUploadImageInEditor.value) {
    throw new Error("Image upload is disabled in this editor.")
  }

  if (!isAllowedEditorImage(blobInfo)) {
    throw new Error("Only JPG, PNG, GIF, WEBP and BMP images are allowed.")
  }

  const filename = blobInfo?.filename?.() || `editor-image-${Date.now()}.png`
  // Do not reuse resolveParentNodeId() here: that prefers course/route nodes and
  // ResourceListener rejects PersonalFile parents outside the user's tree.
  const courseNodeId = resolveCourseDocumentsNodeId()
  const nodeId = courseNodeId || resolvePersonalParentNodeId()

  if (nodeId <= 0) {
    throw new Error("A valid personal resource node is required for image upload.")
  }

  const formData = new FormData()
  formData.append("uploadFile", blobInfo.blob(), filename)
  formData.append("title", filename)
  formData.append("filetype", "file")
  formData.append("parentResourceNodeId", String(nodeId))
  formData.append("parentResourceNode", `/api/resource_nodes/${nodeId}`)
  formData.append("resourceNode.parent", String(nodeId))

  const response = await api.post(courseNodeId ? "/api/documents" : "/api/personal_files", formData, {
    onUploadProgress: (event) => {
      if (typeof progress === "function" && event?.total) {
        progress(Math.round((event.loaded * 100) / event.total))
      }
    },
  })

  const uploadedUrl = resolveUploadedImageUrl(response?.data)

  if (!uploadedUrl) {
    throw new Error("Uploaded image URL is missing in the server response.")
  }

  return uploadedUrl
}

const defaultEditorConfig = {
  ...base,
  skin: false,
  branding: false,
  relative_urls: false,
  height: base.height ?? 500,
  toolbar_mode: base.toolbar_mode ?? "sliding",
  autosave_ask_before_unload: true,
  content_css: Array.isArray(base.content_css)
    ? [...base.content_css, "/build/css/editor_content.css"]
    : ["/build/css/editor_content.css"],
  language: languageConfig.language,
  language_url: languageConfig.language_url,
  directionality: editorDirectionality,
  image_advtab: true,
  image_class_list: buildImageClassList(base.image_class_list),
  extended_valid_elements: ensureExtendedValidElements(base.extended_valid_elements),
  content_style: ensureTinyContentStyles(base.content_style ?? ""),
  body_class: "tiny-content",
}

if (props.fullPage) {
  const basePlugins = String(base.plugins || "")
    .split(/\s+/)
    .filter(Boolean)
  const mergedPlugins = Array.from(new Set([...basePlugins, "fullpage"]))
  defaultEditorConfig.plugins = mergedPlugins.join(" ")
  defaultEditorConfig.toolbar = (base.toolbar ? base.toolbar + " | " : "") + "fullpage"
}

const effectiveUseFileManager = computed(() => {
  if (props.useFileManager === true) return true
  return Number(parentResourceNodeId.value || 0) > 0
})

function isSvgUrl(url) {
  const value = String(url || "")
    .trim()
    .toLowerCase()

  if (!value) {
    return false
  }

  return value.includes("data:image/svg+xml") || /\.svg(?:\?|#|$)/i.test(value)
}

function notifySvgBlocked() {
  try {
    window.tinymce?.activeEditor?.notificationManager.open({
      text: "SVG files are disabled in this editor.",
      type: "warning",
      timeout: 2500,
    })
  } catch {
    // Ignore
  }
}

function resolvePickedUrl(url) {
  const pickedUrl = String(url || "").trim()

  if (!pickedUrl) {
    return ""
  }

  if (!allowSvgInEditor.value && isSvgUrl(pickedUrl)) {
    notifySvgBlocked()

    return ""
  }

  return pickedUrl
}

function removeToolbarItems(toolbar, removedItems) {
  const blocked = new Set(
    removedItems
      .map((item) =>
        String(item || "")
          .trim()
          .toLowerCase(),
      )
      .filter(Boolean),
  )

  const cleanupToolbar = (toolbarValue) =>
    String(toolbarValue || "")
      .split("|")
      .map((group) =>
        group
          .split(/\s+/)
          .map((item) => item.trim())
          .filter((item) => item && !blocked.has(item.toLowerCase()))
          .join(" "),
      )
      .filter(Boolean)
      .join(" | ")

  if (Array.isArray(toolbar)) {
    return toolbar.map((toolbarValue) => cleanupToolbar(toolbarValue)).filter(Boolean)
  }

  return cleanupToolbar(toolbar)
}

function normalizeTinyPluginList(rawPlugins) {
  const values = Array.isArray(rawPlugins) ? rawPlugins : [rawPlugins]

  return values
    .flatMap((value) => String(value || "").split(/\s+/))
    .map((value) => value.trim())
    .filter(Boolean)
}

function mergeTinyPlugins(rawPlugins, additionalPlugins) {
  return Array.from(new Set([...normalizeTinyPluginList(rawPlugins), ...additionalPlugins])).join(" ")
}

function toolbarContainsItem(toolbar, item) {
  const rows = Array.isArray(toolbar) ? toolbar : [toolbar]
  const expected = String(item || "")
    .trim()
    .toLowerCase()

  return rows.some((row) =>
    String(row || "")
      .split(/[|\s]+/)
      .map((value) => value.trim().toLowerCase())
      .filter(Boolean)
      .includes(expected),
  )
}

function appendToolbarItem(toolbar, item) {
  if (toolbarContainsItem(toolbar, item)) {
    return toolbar
  }

  if (Array.isArray(toolbar)) {
    const rows = [...toolbar]

    if (rows.length === 0) {
      return [item]
    }

    const lastIndex = rows.length - 1
    const currentRow = String(rows[lastIndex] || "").trim()
    rows[lastIndex] = currentRow ? `${currentRow} | ${item}` : item

    return rows
  }

  const currentToolbar = String(toolbar || "").trim()

  return currentToolbar ? `${currentToolbar} | ${item}` : item
}

function positiveContextId(value) {
  const parsed = Number.parseInt(String(value ?? "0"), 10)

  return Number.isInteger(parsed) && parsed > 0 ? parsed : 0
}

// Compact layout: the first groups stay visible, the rest (EXTRA) only shows once the editor is fullscreen.
const COMPACT_TOOLBAR = "bold italic underline | bullist numlist | link | fullscreen"
const COMPACT_TOOLBAR_GROUPS = COMPACT_TOOLBAR.split("|").length
const COMPACT_EXTRA_TOOLBAR =
  "undo redo | styles | strikethrough | alignleft aligncenter alignright alignjustify | outdent indent | " +
  "fontselect fontsizeselect forecolor backcolor removeformat | table | charmap emoticons | code | ltr rtl"

/**
 * Marks the toolbar groups that only belong to fullscreen. The CSS below hides them while the editor is not
 * fullscreen. Only done when the theme honoured the requested layout (older theme copies ignore it).
 */
function setupCompactToolbar(editor) {
  editor.on("init", () => {
    if (!editor.getParam("chamiloToolbarApplied")) {
      return
    }

    const container = editor.getContainer()
    container.classList.add("chamilo-tiny-compact")
    container.querySelectorAll(".tox-toolbar__group").forEach((group, index) => {
      if (index >= COMPACT_TOOLBAR_GROUPS) {
        group.classList.add("chamilo-tiny-extra-group")
      }
    })
  })
}

const editorConfig = computed(() => {
  const builder = typeof window !== "undefined" ? window.buildTinyMceConfig : null

  const callerConfig = props.editorConfig || {}
  const callerHasPicker = callerConfig?.file_picker_callback && typeof callerConfig.file_picker_callback === "function"
  const callerHasImagesUploadHandler =
    callerConfig?.images_upload_handler && typeof callerConfig.images_upload_handler === "function"

  const callerSetup = typeof callerConfig.setup === "function" ? callerConfig.setup : null
  const appendToolbar = String(callerConfig.appendToolbar || "").trim()
  const removeToolbarButtons = String(callerConfig.removeToolbarButtons || "")
    .split(/\s+/)
    .filter(Boolean)

  const safeCallerConfig = { ...callerConfig }
  delete safeCallerConfig.setup
  delete safeCallerConfig.appendToolbar
  delete safeCallerConfig.removeToolbarButtons

  const local = {
    ...defaultEditorConfig,
    // The shared theme config is applied again by the global TinyMCE init wrapper.
    // Keep this marker so Vue-specific toolbar/plugin policy survives that second merge.
    chamiloVueEditor: true,
    ...(enableUploadImageInEditor.value && !callerHasImagesUploadHandler
      ? {
          automatic_uploads: true,
          paste_data_images: true,
          block_unsupported_drop: true,
          images_file_types: EDITOR_IMAGE_ALLOWED_EXTENSIONS.join(","),
          // TinyMCE 5 reports the result through callbacks and ignores a returned promise.
          images_upload_handler: (blobInfo, success, failure, progress) => {
            uploadEditorImage(blobInfo, progress).then(success, (error) => failure(error?.message || String(error)))
          },
        }
      : {}),
    ...safeCallerConfig,
    chamiloEditorFeatures: editorFeatureFlags.value,
    chamiloGeogebra: showGeogebra.value,
    file_picker_types: safeCallerConfig.file_picker_types || "file image media",
    ...(callerHasPicker
      ? {}
      : {
          file_picker_callback: filePickerCallback,
        }),
  }

  if (props.enableImageMap && toBool(platformConfigStore.getSetting("editor.enabled_imgmap"))) {
    local.plugins = mergeTinyPlugins(local.plugins, ["mapping"])
  }

  // Declared before the builder runs, not after: buildTinyMceConfig is what adds
  // the toolbar button (TOOLBAR_POLICY = "base" discards any toolbar sent from
  // here) and the extended_valid_elements entry that keeps data-latex alive.
  if (mathJaxEnabled.value) {
    local.plugins = mergeTinyPlugins(local.plugins, ["mathjax"])
  }

  // TinyMCE 5 live previews omit sandbox. Keep the normal media placeholder
  // and preserve the sandbox on the serialized iframe.
  if (showGeogebra.value) {
    local.media_live_embeds = false
    local.extended_valid_elements = preserveGeoGebraIframeSandbox(local.extended_valid_elements)
    const icon = encodeURIComponent(GEOGEBRA_ICON.replaceAll("currentColor", "#475569"))
    local.content_style = `${local.content_style || ""} img[data-mce-object="iframe"][data-mce-p-src^="https://www.geogebra.org/material/iframe/id/"] { background-image: url("data:image/svg+xml,${icon}"); }`
  }

  if (props.compactToolbar) {
    local.chamiloToolbar = `${COMPACT_TOOLBAR} | ${COMPACT_EXTRA_TOOLBAR}`
  }

  const built = builder ? builder(local) : local

  if (showGeogebra.value) {
    built.toolbar = appendToolbarItem(built.toolbar, "chamiloGeogebra")
  }

  if (translateHtmlEnabled.value) {
    built.plugins = mergeTinyPlugins(built.plugins, ["translatehtml"])
    built.toolbar = appendToolbarItem(built.toolbar, "translatehtml")
    built.translatehtml_ai_endpoint = built.translatehtml_ai_endpoint || "/api/wysiwyg_translation"
    built.translatehtml_context = {
      ...(built.translatehtml_context && typeof built.translatehtml_context === "object"
        ? built.translatehtml_context
        : {}),
      courseId: positiveContextId(course.value?.id || route.query?.cid),
      sessionId: positiveContextId(route.query?.sid),
      groupId: positiveContextId(route.query?.gid),
    }
  }

  if (removeToolbarButtons.length > 0) {
    built.toolbar = removeToolbarItems(built.toolbar, removeToolbarButtons)
  }

  if (appendToolbar) {
    const currentToolbar = String(built.toolbar || "").trim()
    built.toolbar = currentToolbar ? `${currentToolbar} | ${appendToolbar}` : appendToolbar
  }

  // First-pass safeguard; the shared theme builder also enforces this after the global
  // TinyMCE init wrapper applies the base config a second time.
  built.toolbar = removeToolbarItems(built.toolbar, ["save"])

  built.image_advtab = built.image_advtab ?? true
  built.image_class_list = buildImageClassList(built.image_class_list)
  built.extended_valid_elements = ensureExtendedValidElements(built.extended_valid_elements)
  built.content_style = ensureTinyContentStyles(built.content_style)

  const prevSetup = built.setup
  built.setup = (editor) => {
    attachChamiloHooks(editor)

    if (props.compactToolbar) {
      setupCompactToolbar(editor)
    }

    if (showGeogebra.value) {
      registerGeogebraButton(editor)
    }

    if (typeof prevSetup === "function") {
      prevSetup(editor)
    }

    if (typeof callerSetup === "function") {
      callerSetup(editor)
    }
  }

  return built
})

/* ---------- Picker helpers ---------- */

let activeMessageHandler = null

function removeActiveMessageHandler() {
  if (activeMessageHandler) {
    window.removeEventListener("message", activeMessageHandler)
    activeMessageHandler = null
  }
}

function openNativePicker(callback, meta) {
  const input = document.createElement("input")
  input.type = "file"

  if (meta?.filetype === "image") {
    input.accept = ".jpg,.jpeg,.png,.gif,.webp,.bmp"
  } else if (meta?.filetype === "media") {
    input.accept = "video/*,audio/*"
  } else {
    input.accept = "*/*"
  }

  input.onchange = () => {
    const file = input.files?.[0]
    if (!file) return

    const reader = new FileReader()
    reader.onload = () => callback(reader.result)
    reader.readAsDataURL(file)
  }

  input.click()
}

function createCbId() {
  try {
    return crypto.randomUUID()
  } catch {
    return `cb_${Date.now()}_${Math.random().toString(16).slice(2)}`
  }
}

function registerTinyPickerCallback(cbId, cb) {
  window.__chamiloTinyPickerCallbacks = window.__chamiloTinyPickerCallbacks || {}
  window.__chamiloTinyPickerCallbacks[cbId] = cb
}

function unregisterTinyPickerCallback(cbId) {
  if (window.__chamiloTinyPickerCallbacks && window.__chamiloTinyPickerCallbacks[cbId]) {
    delete window.__chamiloTinyPickerCallbacks[cbId]
  }
}

function appendParams(rawUrl, params) {
  const [path, existingQuery] = rawUrl.split("?")
  const sp = new URLSearchParams(existingQuery || "")
  Object.entries(params).forEach(([k, v]) => sp.set(k, String(v)))
  const qs = sp.toString()

  return qs ? `${path}?${qs}` : path
}

function buildManagerUrl(meta) {
  const ft = String(meta?.filetype || "file").toLowerCase()

  let type = "files"
  if (ft === "image") type = "images"
  else if (ft === "media") type = "media"

  try {
    if (typeof router.hasRoute === "function" && router.hasRoute("DocumentForHtmlEditor")) {
      const nodeIdFromRoute =
        Number(route?.params?.node || 0) || Number(route?.params?.id || 0) || Number(parentResourceNodeId.value || 0)

      const resolved = router.resolve({
        name: "DocumentForHtmlEditor",
        params: { id: nodeIdFromRoute },
        query: { ...route.query },
      })

      const sep = resolved.href.includes("?") ? "&" : "?"
      return `${resolved.href}${sep}type=${encodeURIComponent(type)}&picker=tinymce`
    }
  } catch {
    // Not fatal, fallback below
  }

  try {
    const hasCourse = Boolean(course.value?.id)
    // FileManagerList has My files + Documents tabs. Do not pass the course
    // resource node as :node — that polluted personal_files listing (parent=course).
    // Each tab resolves its own root (user vs course) inside useFileManager.
    const personalNodeId = resolvePersonalParentNodeId()
    const resolved = router.resolve({
      name: "FileManagerList",
      params: personalNodeId > 0 ? { node: personalNodeId } : {},
      query: hasCourse
        ? { cid: course.value.id, sid: 0, gid: 0, type, picker: "tinymce", loadNode: 1 }
        : { loadNode: 1, type, picker: "tinymce" },
    })
    return resolved.href
  } catch {
    // Ignore
  }

  return ""
}

async function filePickerCallback(callback, _value, meta) {
  if (!effectiveUseFileManager.value) {
    openNativePicker(callback, meta)
    return
  }

  const baseUrl = buildManagerUrl(meta)
  if (!baseUrl) {
    openNativePicker(callback, meta)
    return
  }

  removeActiveMessageHandler()

  const cbId = createCbId()
  registerTinyPickerCallback(cbId, (pickedUrl) => {
    try {
      const resolvedUrl = resolvePickedUrl(pickedUrl)

      if (!resolvedUrl) {
        return
      }

      callback(resolvedUrl)
    } finally {
      unregisterTinyPickerCallback(cbId)
    }
  })

  const url = appendParams(baseUrl, { cbId })

  const expectedOrigin = window.location.origin
  activeMessageHandler = (event) => {
    try {
      if (!event || event.origin !== expectedOrigin) return
      const data = event.data

      if (data?.mceAction === "fileSelected" && data?.content?.url) {
        const resolvedUrl = resolvePickedUrl(data.content.url)

        if (resolvedUrl) {
          callback(resolvedUrl)
        }

        unregisterTinyPickerCallback(cbId)
        removeActiveMessageHandler()

        return
      }

      if (data?.url) {
        const resolvedUrl = resolvePickedUrl(data.url)

        if (resolvedUrl) {
          callback(resolvedUrl)
        }

        unregisterTinyPickerCallback(cbId)
        removeActiveMessageHandler()
      }
    } catch {
      // Ignore
    }
  }
  window.addEventListener("message", activeMessageHandler)

  try {
    window.tinymce?.activeEditor?.windowManager.openUrl({
      url,
      title: t("File manager"),
      onMessage: (api, message) => {
        const picked = message?.content?.url || message?.url || message?.data?.url

        if (picked) {
          const resolvedUrl = resolvePickedUrl(picked)

          if (resolvedUrl) {
            callback(resolvedUrl)
            api.close()
          }

          unregisterTinyPickerCallback(cbId)
          removeActiveMessageHandler()
        }
      },
      onClose: () => {
        unregisterTinyPickerCallback(cbId)
        removeActiveMessageHandler()
      },
    })
  } catch {
    unregisterTinyPickerCallback(cbId)
    removeActiveMessageHandler()
    openNativePicker(callback, meta)
  }
}

onBeforeUnmount(() => {
  removeActiveMessageHandler()
})
</script>

<style>
/*
 * TinyMCE workspace fullscreen stays in its original Vue DOM tree so focus,
 * iframe events and v-model bindings remain intact. Hide the surrounding SPA
 * content via visibility instead of moving editor nodes to <body>; descendants
 * can opt back into visibility while hidden branches stop intercepting input.
 */
body.chamilo-tiny-workspace-fullscreen .app-main {
  visibility: hidden;
}

body.chamilo-tiny-workspace-fullscreen .app-main .tox.tox-tinymce.tox-fullscreen,
body.chamilo-tiny-workspace-fullscreen .app-main .tox.tox-tinymce.tox-fullscreen *,
body.chamilo-tiny-workspace-fullscreen .app-main .tox.tox-tinymce-aux,
body.chamilo-tiny-workspace-fullscreen .app-main .tox.tox-tinymce-aux * {
  visibility: visible;
}

/* Compact toolbar: the extra groups are for fullscreen only. */
.tox.tox-tinymce.chamilo-tiny-compact:not(.tox-fullscreen) .tox-toolbar__group.chamilo-tiny-extra-group {
  display: none;
}
</style>

<style scoped>
.html-editor-container :deep(.tox .tox-edit-area__iframe),
.html-editor-container :deep(.tox .tox-edit-area__iframe:focus),
.html-editor-container :deep(.tox .tox-edit-area__iframe:focus-visible) {
  outline: none !important;
  box-shadow: none !important;
}
</style>
