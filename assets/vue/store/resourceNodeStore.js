import { defineStore } from "pinia"
import { ref } from "vue"
import resourceNodeService from "../services/resourcenode"

export const useResourceNodeStore = defineStore("resourceNode", () => {
  const resourceNode = ref(null)

  // The breadcrumb and the page ask for the same node: only an answer about the last requested node is kept.
  let requestedIri = null

  /**
   * Loads a resource node and shares it with the breadcrumb and the page.
   * @param {Object} params
   * @param {string} params.id IRI of the resource node.
   * @param {number} [params.cid]
   * @param {number} [params.sid]
   * @param {number} [params.gid]
   * @returns {Promise<Object>}
   */
  async function findResourceNode({ id, cid, sid, gid }) {
    requestedIri = id

    const node = await resourceNodeService.findByIri(id, { cid, sid, gid })

    if (requestedIri === id) {
      resourceNode.value = node
    }

    return node
  }

  /**
   * Forgets the node, and ignores the answer of a request that is still in progress.
   * @returns {void}
   */
  function clear() {
    requestedIri = null
    resourceNode.value = null
  }

  return {
    resourceNode,
    findResourceNode,
    clear,
  }
})
