/** Delete only the selected mailbox copies, using the existing authorized DELETE operation. */
export async function deleteMailboxSelection(messages, findReceiver, remove, onProgress, isActive = () => true) {
  // Snapshot the relation IDs before the first asynchronous operation.
  const targets = new Map()
  for (const message of messages) {
    const receiver = findReceiver(message)
    const iri = receiver?.["@id"]
    const valid = typeof iri === "string" && /^\/api\/message_rel_users\/[1-9]\d*$/.test(iri)
    // Keep invalid entries in the count, but never send a DELETE for them.
    targets.set(valid ? iri : message, valid ? { "@id": iri } : null)
  }

  let deleted = 0
  const total = targets.size
  onProgress({ deleted, total })

  for (const receiver of targets.values()) {
    if (!isActive() || !receiver) break
    try {
      // Do not run overlapping mutations or retry an ambiguous failure automatically.
      await remove(receiver)
    } catch {
      break
    }
    deleted++
    onProgress({ deleted, total })
  }

  return { deleted, total }
}
