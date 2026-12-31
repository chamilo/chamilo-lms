import { computed, nextTick, onUnmounted, ref, watch } from "vue"
import { useRoute, useRouter } from "vue-router"
import { useCidReqStore } from "../store/cidReq"
import pluginRegionService from "../services/pluginRegionService"

// The regions of a page ask for their blocks at the same time and with the same context: they are sent as one
// request, since each request of the same browser waits for the previous one on the server (session lock).
const pendingBatches = new Map()

function requestRegionBlocks(region, params, key) {
  return new Promise((resolve, reject) => {
    let batch = pendingBatches.get(key)

    if (!batch) {
      batch = { params, waiters: [] }
      pendingBatches.set(key, batch)
      setTimeout(() => sendBatch(key, batch), 0)
    }

    batch.waiters.push({ region, resolve, reject })
  })
}

async function sendBatch(key, batch) {
  pendingBatches.delete(key)
  const regions = [...new Set(batch.waiters.map((waiter) => waiter.region))]

  try {
    const blocksByRegion = await pluginRegionService.getRegions(regions, { params: batch.params })
    batch.waiters.forEach((waiter) => waiter.resolve(blocksByRegion[waiter.region] || []))
  } catch (error) {
    batch.waiters.forEach((waiter) => waiter.reject(error))
  }
}

/**
 * @param {string} region
 * @returns {{blocks: Ref<[]>}}
 */
export function usePluginRegion(region) {
  const route = useRoute()
  const router = useRouter()
  const cidReqStore = useCidReqStore()

  const blocks = ref([])
  const injectedElements = ref([])
  let abortController = null
  let stopRequestWatcher = null
  let isUnmounted = false

  function normalizeContextId(value) {
    if (value === null || value === undefined || value === "") {
      return undefined
    }

    return String(value)
  }

  const resolvedParams = computed(() => ({
    ...route.query,
    ...route.params,
    cid: normalizeContextId(cidReqStore.course?.id ?? route.query.cid),
    sid: normalizeContextId(cidReqStore.session?.id ?? route.query.sid),
    gid: normalizeContextId(cidReqStore.group?.id ?? route.query.gid),
    _route: route.path,
    _route_name: route.name ?? undefined,
  }))

  const requestKey = computed(() => JSON.stringify(resolvedParams.value))

  async function fetchBlocks() {
    if (abortController) {
      abortController.abort()
    }

    abortController = new AbortController()
    const { signal } = abortController

    cleanupInjectedElements()

    blocks.value = []

    try {
      const regionBlocks = await requestRegionBlocks(region, resolvedParams.value, requestKey.value)

      // The shared request cannot be cancelled for one region: a newer context or an unmount drops its answer.
      if (signal.aborted) {
        return
      }

      blocks.value = regionBlocks

      await nextTick()

      executeInlineScripts()
      injectAssets()
    } catch (e) {
      // Ignore request cancellations triggered by AbortController
      if (e?.code !== "ERR_CANCELED" && e?.name !== "CanceledError") {
        blocks.value = []
      }
    }
  }

  function executeInlineScripts() {
    const container = document.querySelector(`[data-region="${region}"]`)

    if (!container) {
      return
    }

    container.querySelectorAll("script").forEach((original) => {
      const script = document.createElement("script")

      for (const attr of original.attributes) {
        script.setAttribute(attr.name, attr.value)
      }

      if (original.textContent) {
        script.textContent = original.textContent
      }

      original.replaceWith(script)
      injectedElements.value.push(script)
    })
  }

  function injectAssets() {
    blocks.value.forEach((block) => {
      if (block.css) {
        block.css.forEach((href) => {
          if (document.querySelector(`link[href="${href}"]`)) {
            return
          }

          const link = document.createElement("link")
          link.rel = "stylesheet"
          link.href = href

          document.head.appendChild(link)
          injectedElements.value.push(link)
        })
      }

      if (block.js) {
        block.js.forEach((src) => {
          if (document.querySelector(`script[src="${src}"]`)) {
            return
          }

          const script = document.createElement("script")
          script.src = src
          script.async = false

          document.body.appendChild(script)
          injectedElements.value.push(script)
        })
      }
    })
  }

  function cleanupInjectedElements() {
    injectedElements.value.forEach((el) => el.remove())
    injectedElements.value = []
  }

  router.isReady().then(() => {
    if (isUnmounted) {
      return
    }

    stopRequestWatcher = watch(requestKey, fetchBlocks, { immediate: true })
  })

  onUnmounted(() => {
    isUnmounted = true

    if (stopRequestWatcher) {
      stopRequestWatcher()
    }

    if (abortController) {
      abortController.abort()
    }

    cleanupInjectedElements()
  })

  return {
    blocks,
  }
}
