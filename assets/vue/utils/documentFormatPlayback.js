export function captureMediaPlayback(player) {
  if (!player || player.readyState < 1 || !Number.isFinite(player.currentTime)) {
    return null
  }

  return {
    time: player.currentTime,
    playing: !player.paused && !player.ended,
    muted: player.muted,
    volume: player.volume,
    rate: player.playbackRate,
  }
}

export function restoreMediaPlayback(player, state) {
  if (!player || !state) return

  // A shorter alternative may not have the same duration as the source.
  const duration = player.duration
  const time = Math.max(0, Number.isFinite(duration) ? Math.min(state.time, duration) : state.time)
  try {
    player.currentTime = time
    player.muted = state.muted
    player.volume = state.volume
    player.playbackRate = state.rate
    if (state.playing && (!Number.isFinite(duration) || time < duration)) {
      // Browsers may block automatic resume; the native play button remains available.
      player.play()?.catch(() => {})
    }
  } catch (error) {
    console.debug("[DocumentFormats] Unable to restore media playback", error)
  }
}
