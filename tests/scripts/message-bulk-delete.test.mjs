import { readFile } from "node:fs/promises"
import { test } from "node:test"
import assert from "node:assert/strict"

const source = await readFile(new URL("../../assets/vue/utils/deleteMailboxSelection.js", import.meta.url), "utf8")
const { deleteMailboxSelection } = await import(`data:text/javascript,${encodeURIComponent(source)}`)

const makeMessages = (count) => Array.from({ length: count }, (_, i) => ({ receiver: { "@id": `/api/message_rel_users/${i + 1}` } }))
const findReceiver = (message) => message.receiver

test("deletes 1,001 mailbox copies sequentially and reports progress", async () => {
  const messages = makeMessages(1001)
  const deleted = []
  const progress = []
  let active = 0
  const result = await deleteMailboxSelection(messages, findReceiver, async (receiver) => {
    assert.equal(active++, 0)
    await Promise.resolve()
    deleted.push(receiver["@id"])
    active--
  }, (value) => progress.push(value))
  assert.deepEqual(result, { deleted: 1001, total: 1001 })
  assert.deepEqual(deleted, messages.map((m) => m.receiver["@id"]))
  assert.deepEqual(progress[0], { deleted: 0, total: 1001 })
  assert.deepEqual(progress.at(-1), result)
  assert.equal(progress.length, 1002)
})

test("does not count a failed request or continue deleting after it", async () => {
  const called = []
  const result = await deleteMailboxSelection(makeMessages(5), findReceiver, async (receiver) => {
    called.push(receiver["@id"])
    if (called.length === 3) throw new Error("Request failed")
  }, () => {})
  assert.deepEqual(result, { deleted: 2, total: 5 })
  assert.equal(called.length, 3)
})

test("deduplicates mailbox relations and snapshots IDs before asynchronous work", async () => {
  const messages = makeMessages(2)
  messages.push(messages[0])
  const called = []
  const result = await deleteMailboxSelection(messages, findReceiver, async (receiver) => {
    called.push(receiver["@id"])
    messages[1].receiver["@id"] = "/api/message_rel_users/999"
  }, () => {})
  assert.deepEqual(called, ["/api/message_rel_users/1", "/api/message_rel_users/2"])
  assert.deepEqual(result, { deleted: 2, total: 2 })
})

test("never sends a delete for an invalid or absent mailbox relation", async () => {
  for (const receiver of [null, { "@id": "/api/messages/42" }, { "@id": "https://other.test/api/message_rel_users/1" }]) {
    const result = await deleteMailboxSelection([{ receiver }], findReceiver, async () => assert.fail("Unexpected deletion"), () => {})
    assert.deepEqual(result, { deleted: 0, total: 1 })
  }
})

test("stops before the next request when the view is unmounted", async () => {
  let active = true
  let called = 0
  const result = await deleteMailboxSelection(makeMessages(3), findReceiver, async () => {
    called++
    active = false
  }, () => {}, () => active)
  assert.equal(called, 1)
  assert.deepEqual(result, { deleted: 1, total: 3 })
})
