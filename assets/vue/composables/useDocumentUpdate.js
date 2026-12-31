import { ref } from "vue"
import { useRoute, useRouter } from "vue-router"
import { useNotification } from "./notification"
import documentsService from "../services/documents"
import SubmissionError from "../error/SubmissionError"
import { getResourceIri } from "../utils/resourceIri"

export function useDocumentUpdate() {
  const route = useRoute()
  const router = useRouter()
  const { showErrorNotification } = useNotification()

  const error = ref("")
  const updated = ref(null)
  const violations = ref(null)

  const item = ref({})
  const initialItem = ref({})
  const contentLoadError = ref(null)
  const isLoading = ref(false)

  /**
   * Loads the document of the current route, with its editable content.
   * @returns {Promise<void>}
   */
  async function retrieve() {
    const iri = getResourceIri(route.params.id || route.query.id, "documents")

    if (!iri) {
      return
    }

    contentLoadError.value = null
    isLoading.value = true

    try {
      const document = await documentsService.getDocumentByIri(iri, { getFile: true })
      let editableDocument = { ...document }

      try {
        editableDocument = await hydrateEditableContent(document)
      } catch (loadError) {
        contentLoadError.value = loadError
        console.error("[Documents] Unable to load editable document content.", loadError)
        showErrorNotification(loadError?.message || String(loadError))
      }

      // The page redirects a document without editable text, so it only receives the document with its content.
      item.value = editableDocument
      initialItem.value = { ...editableDocument }
    } catch (loadError) {
      error.value = loadError.message
      showErrorNotification(loadError)
    } finally {
      isLoading.value = false
    }
  }

  /**
   * Saves the document and goes back to the previous page. It rejects when the request fails.
   * @param {Object} payload
   * @returns {Promise<void>}
   */
  async function updateWithFormData(payload) {
    error.value = ""
    violations.value = null
    isLoading.value = true

    try {
      const response = await documentsService.updateWithFormData(payload)

      updated.value = await response.json()
      router.go(-1)
    } catch (e) {
      error.value = e.message
      violations.value = e instanceof SubmissionError ? e.errors : null
      showErrorNotification(e)

      throw e
    } finally {
      isLoading.value = false
    }
  }

  function onSendFormData(formRef) {
    if (!formRef) {
      return
    }

    if (contentLoadError.value) {
      showErrorNotification(contentLoadError.value?.message || String(contentLoadError.value))
      return
    }

    formRef.v$.$touch()

    if (!formRef.v$.$invalid) {
      updateWithFormData(formRef.v$.item.$model)
      item.value = { ...initialItem.value }
    }
  }

  function resetForm(formRef) {
    if (formRef) {
      formRef.v$.$reset()
    }

    item.value = { ...initialItem.value }
  }

  async function hydrateEditableContent(value) {
    const hydratedItem = { ...value }
    const filetype = String(hydratedItem.filetype || "")
      .trim()
      .toLowerCase()
    const resourceFile = hydratedItem.resourceNode?.firstResourceFile
    const isEditableText = Boolean(resourceFile?.text) || ["certificate", "html"].includes(filetype)

    if (!isEditableText) {
      return hydratedItem
    }

    const embeddedContent = String(hydratedItem.resourceNode?.content || "")
    const contentUrl = String(hydratedItem.contentUrl || resourceFile?.contentUrl || "").trim()

    if (!contentUrl) {
      hydratedItem.contentFile = embeddedContent
      return hydratedItem
    }

    try {
      const rawContent = await documentsService.fetchTextContent(contentUrl)
      hydratedItem.contentFile = String(rawContent ?? embeddedContent)
    } catch (loadError) {
      if (embeddedContent) {
        console.warn("[Documents] Falling back to embedded document content after file loading failed.", loadError)
        hydratedItem.contentFile = embeddedContent
        return hydratedItem
      }

      throw loadError
    }

    return hydratedItem
  }

  return {
    item,
    isLoading,
    error,
    updated,
    violations,
    retrieve,
    updateWithFormData,
    onSendFormData,
    resetForm,
  }
}
