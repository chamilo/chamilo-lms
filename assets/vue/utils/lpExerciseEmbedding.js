// Only the native exercise runtime embedded by the Vue learning path player
// can reuse its parent's already loaded, read-only course context.
export const LP_EXERCISE_CONTEXT_PROVIDER = "chamiloLpExerciseContext"

function readId(params, key, { optional = false } = {}) {
  const values = params.getAll(key)
  if (!values.length && optional) return 0
  if (values.length !== 1 || !/^\d+$/.test(values[0])) return null

  const value = Number(values[0])
  return Number.isSafeInteger(value) ? value : null
}

export function courseContextKey(cid, sid = 0) {
  return `${Number(cid)}:${Number(sid || 0)}`
}

export function getLpExerciseContext(url, origin) {
  try {
    const parsed = new URL(url, origin)
    const match = parsed.pathname.match(/^\/resources\/exercise\/(\d+)\/(\d+)\/(overview|player|result\/\d+)$/)
    const params = parsed.searchParams
    if (
      parsed.origin !== origin ||
      !match ||
      ["origin", "embedded", "lp_init"].some((key) => params.getAll(key).length !== 1) ||
      params.get("origin") !== "learnpath" ||
      params.get("embedded") !== "1" ||
      params.get("lp_init") !== "1"
    ) {
      return null
    }

    const cid = readId(params, "cid")
    const sid = readId(params, "sid", { optional: true })
    const gid = readId(params, "gid", { optional: true })
    const lpId = readId(params, "learnpath_id")
    const itemId = readId(params, "learnpath_item_id")
    const itemViewId = readId(params, "learnpath_item_view_id")
    if (
      !cid ||
      sid === null ||
      gid === null ||
      !lpId ||
      !itemId ||
      itemViewId === null ||
      readId(params, "lp_id") !== lpId ||
      readId(params, "item_id") !== itemId
    ) {
      return null
    }

    return { cid, sid, gid, lpId, itemId, itemViewId, page: match[3], href: parsed.href }
  } catch {
    return null
  }
}

export function getLpExerciseFrameContext(url, browserWindow) {
  try {
    const origin = browserWindow.location.origin
    const context = getLpExerciseContext(url, origin)
    if (
      !context ||
      browserWindow.parent === browserWindow ||
      !browserWindow.frameElement?.classList.contains("lp-runtime-iframe")
    ) {
      return null
    }

    const parentUrl = new URL(browserWindow.parent.location.href)
    const match = parentUrl.pathname.match(/^\/resources\/lp\/\d+\/(\d+)\/runtime$/)
    const params = parentUrl.searchParams
    const parentItemId = readId(params, "item_id", { optional: true })
    if (
      parentUrl.origin !== origin ||
      !match ||
      Number(match[1]) !== context.lpId ||
      readId(params, "cid") !== context.cid ||
      readId(params, "sid", { optional: true }) !== context.sid ||
      readId(params, "gid", { optional: true }) !== context.gid ||
      parentItemId === null ||
      (parentItemId > 0 && parentItemId !== context.itemId)
    ) {
      return null
    }

    return context
  } catch {
    // An inaccessible or cross-origin parent must use the ordinary bootstrap.
    return null
  }
}

export function sameUserRoles(parentUser, childUser) {
  return (
    Number(parentUser?.id) > 0 &&
    Number(parentUser.id) === Number(childUser?.id) &&
    Array.isArray(parentUser.roles) &&
    Array.isArray(childUser.roles) &&
    JSON.stringify([...parentUser.roles].sort()) === JSON.stringify([...childUser.roles].sort())
  )
}

export function readLpExerciseParentContext(url, browserWindow, user) {
  const context = getLpExerciseFrameContext(url, browserWindow)
  // Group and teacher contexts keep their ordinary independent bootstrap.
  if (!context || context.page !== "overview" || context.itemViewId <= 0 || context.gid !== 0 || !user?.id) return null

  try {
    const provideContext = browserWindow.parent[LP_EXERCISE_CONTEXT_PROVIDER]
    if (typeof provideContext !== "function") return null

    const snapshot = provideContext(browserWindow, context.href, { id: user.id, roles: [...user.roles] })
    // Never share reactive objects or store references between applications.
    return snapshot ? JSON.parse(JSON.stringify(snapshot)) : null
  } catch {
    return null
  }
}

export function isInitialLpExerciseOverviewLoad(frame, expectedUrl, origin, seenFrames) {
  if (!frame || seenFrames.has(frame)) return false

  try {
    const href = frame.contentWindow.location.href
    if (href === "about:blank") return false
    seenFrames.add(frame)

    const expected = getLpExerciseContext(expectedUrl, origin)
    return expected?.page === "overview" && expected.itemViewId > 0 && href === expected.href
  } catch {
    seenFrames.add(frame)
    return false
  }
}
