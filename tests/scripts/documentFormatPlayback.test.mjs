import assert from "node:assert/strict"
import { test } from "node:test"
import { captureMediaPlayback, restoreMediaPlayback } from "../../assets/vue/utils/documentFormatPlayback.js"

function media(overrides = {}) {
  return {
    readyState: 1,
    currentTime: 0,
    duration: 180,
    paused: true,
    ended: false,
    muted: false,
    volume: 1,
    playbackRate: 1,
    playCalls: 0,
    play() {
      this.playCalls++
      return Promise.resolve()
    },
    ...overrides,
  }
}

test("Switching a playing media file restores its position and playback preferences", () => {
  const state = captureMediaPlayback(media({ currentTime: 38.25, paused: false, muted: true, volume: 0.4, playbackRate: 1.5 }))
  const next = media()
  restoreMediaPlayback(next, state)
  assert.equal(next.currentTime, 38.25)
  assert.equal(next.muted, true)
  assert.equal(next.volume, 0.4)
  assert.equal(next.playbackRate, 1.5)
  assert.equal(next.playCalls, 1)
})

test("A paused or finished file stays paused on selection", () => {
  for (const previous of [media({ currentTime: 12 }), media({ currentTime: 60, paused: false, ended: true })]) {
    const next = media()
    restoreMediaPlayback(next, captureMediaPlayback(previous))
    assert.equal(next.currentTime, previous.currentTime)
    assert.equal(next.playCalls, 0)
  }
})

test("A shorter version clamps the position and does not resume at its end", () => {
  const next = media({ duration: 10 })
  restoreMediaPlayback(next, captureMediaPlayback(media({ currentTime: 25, paused: false })))
  assert.equal(next.currentTime, 10)
  assert.equal(next.playCalls, 0)
})

test("Unloaded players cannot overwrite the previous position", () => {
  assert.equal(captureMediaPlayback(null), null)
  assert.equal(captureMediaPlayback(media({ readyState: 0 })), null)
  assert.equal(captureMediaPlayback(media({ currentTime: NaN })), null)
})

test("Autoplay rejection leaves the restored position available for manual playback", async () => {
  const next = media({ play: () => Promise.reject(new Error("Autoplay blocked")) })
  restoreMediaPlayback(next, captureMediaPlayback(media({ currentTime: 5, paused: false })))
  await Promise.resolve()
  assert.equal(next.currentTime, 5)
})

test("Unknown duration does not discard a valid position", () => {
  const next = media({ duration: Infinity })
  restoreMediaPlayback(next, captureMediaPlayback(media({ currentTime: 15, paused: false })))
  assert.equal(next.currentTime, 15)
  assert.equal(next.playCalls, 1)
})
