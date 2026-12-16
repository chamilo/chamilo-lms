/**
 * Check that every Vue route which renders a breadcrumb declares its label.
 *
 * The breadcrumb component falls back to the route name when `meta.breadcrumb` is missing. A
 * route name is a technical identifier, not a translation key, so that fallback shows raw text
 * such as "Ctoolintro" in the interface. The component warns in the browser console, but nobody
 * reads a console during a release. This script turns the same check into a build failure.
 *
 * It parses every file in assets/vue/router/ (except index.js, which holds the assembly), walks
 * each route tree, and reports two kinds of gap on the routes whose merged meta asks for a
 * breadcrumb:
 *   - a named root route with no `meta.breadcrumb`, used as the tool crumb;
 *   - a leaf route with no `meta.breadcrumb`.
 *
 * Usage: node tests/scripts/check-breadcrumb-routes.cjs
 * Exit code 0 when every route declares its label, 1 otherwise.
 */

const fs = require("fs")
const path = require("path")
const vm = require("vm")

const routerDir = path.resolve(__dirname, "../../assets/vue/router")

/**
 * Evaluate a router module in a sandbox and return the route tree it exports.
 *
 * Resolve default imports of sibling router modules and stub other imports.
 * Dynamic `import()` calls are replaced by resolved promises. Nothing is rendered.
 *
 * @param {string} file - File name inside the router directory.
 * @param {Set<string>} loading - Router modules currently being evaluated.
 * @returns {object|Array} The exported route tree.
 */
function loadRouteTree(file, loading = new Set()) {
  if (loading.has(file)) {
    throw new Error(`Circular router import: ${file}`)
  }

  const nextLoading = new Set([...loading, file])
  let source = fs.readFileSync(path.join(routerDir, file), "utf8")
  const imported = []

  source = source.replace(/^import\s+(\w+)\s+from\s+["']([^"']+)["'];?[^\S\r\n]*$/gm, (match, name, specifier) => {
    imported.push([name, specifier])

    return ""
  })
  source = source.replace(/^import\s+.*$/gm, "")
  source = source.replace(/\bimport\(/g, "Promise.resolve(")
  source = source.replace(/export default/, "module.exports =")

  const sandbox = { module: { exports: {} } }

  imported.forEach(([name, specifier]) => {
    const routeModule = /^\.\/([\w-]+)(?:\.js)?$/.exec(specifier)
    sandbox[name] = routeModule ? loadRouteTree(`${routeModule[1]}.js`, nextLoading) : null
  })

  vm.runInNewContext(source, sandbox)

  return sandbox.module.exports
}

/**
 * Walk one route tree and collect the routes that render a breadcrumb without declaring a label.
 *
 * @param {string} file - File name, used in the report.
 * @param {object} root - The route tree exported by that file.
 * @param {Array} gaps - Accumulator the findings are pushed into.
 * @returns {void}
 */
function collectGaps(file, root, gaps) {
  if (Array.isArray(root)) {
    root.forEach((route) => collectGaps(file, route, gaps))

    return
  }

  const declaresLabel = (node) => Boolean(node && node.meta && "breadcrumb" in node.meta)

  const walk = (node, parentPath, inheritedMeta) => {
    if (!node) {
      return
    }

    const fullPath = (parentPath + "/" + (node.path || "")).replace(/\/+/g, "/")
    const meta = { ...inheritedMeta, ...(node.meta || {}) }

    if (node.children && node.children.length > 0) {
      node.children.forEach((child) => walk(child, fullPath, meta))

      return
    }

    if (!meta.showBreadcrumb) {
      return
    }

    if (root.name && !declaresLabel(root)) {
      gaps.push(`${file}: root route "${root.name}" has no meta.breadcrumb`)
    }

    if (!declaresLabel(node)) {
      gaps.push(`${file}: route "${node.name}" (${fullPath}) has no meta.breadcrumb`)
    }
  }

  walk(root, "", {})
}

const gaps = []
const parseErrors = []

fs.readdirSync(routerDir)
  .filter((file) => file.endsWith(".js") && "index.js" !== file)
  .forEach((file) => {
    try {
      collectGaps(file, loadRouteTree(file), gaps)
    } catch (error) {
      parseErrors.push(`[breadcrumb-routes] cannot parse ${file}: ${error.message}`)
    }
  })

if (parseErrors.length > 0) {
  parseErrors.forEach((error) => console.error(error))
  process.exit(1)
}

const unique = [...new Set(gaps)]

if (0 === unique.length) {
  console.log("[breadcrumb-routes] every route that renders a breadcrumb declares its label")
  process.exit(0)
}

console.error("[breadcrumb-routes] routes render a breadcrumb without declaring meta.breadcrumb:")
unique.forEach((gap) => console.error("  " + gap))
console.error("\nDeclare meta.breadcrumb with a translation key on each route listed above.")
process.exit(1)
