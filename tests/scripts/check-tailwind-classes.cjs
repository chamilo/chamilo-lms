/**
 * Report colour utility classes that name a colour absent from the Chamilo theme.
 *
 * tailwind.config.js defines its palette in theme.colors (not theme.extend.colors), so
 * Tailwind's default palette does not exist: `text-red-700` or `bg-gray-100` produce no
 * CSS and no build error. Only the theme colours (primary, secondary, tertiary, success,
 * info, warning, danger, gray-5..90, support-1..6, ...) are valid, because they follow the
 * colour theme the administrator chooses. See issue #9441.
 *
 * A class is reported when its colour part starts with a theme colour or a default
 * Tailwind colour name but does not resolve in the theme (e.g. `text-red-700`,
 * `bg-gray-100`, `text-danger-dark`), or when it carries an opacity modifier
 * (`bg-danger/10`): the palette names its variants (`border-danger-border`, `bg-support-1`,
 * `bg-overlay`), so a class never picks its own opacity.
 *
 * Burn-down tool, not a merge gate: a manual command, not wired into CI (like
 * check-rtl-classes.cjs).
 *
 * Usage:
 *   node tests/scripts/check-tailwind-classes.cjs [path...]
 *   yarn check:tailwind-classes [path...]
 * With no path, scans the same places as the Tailwind `content` setting, plus the SCSS
 * sources (for `@apply`) and all of src/, whose PHP classes also build HTML.
 * Exit code 0 when nothing is found, 1 otherwise.
 */

const fs = require("fs")
const path = require("path")
const resolveConfig = require("tailwindcss/resolveConfig")
const defaultColors = require("tailwindcss/colors")

const repoRoot = path.resolve(__dirname, "../..")

const defaultRoots = ["assets/vue", "assets/js", "assets/css", "src", "public/main", "public/plugin"]

const scannedExtensions = new Set([".vue", ".js", ".scss", ".twig", ".php", ".tpl"])

const skippedDirNames = new Set(["node_modules", "vendor", "build", ".git"])

// Longest prefixes first, so "border-t-red-500" is not read as "border-" + "t-red-500".
const colorPrefixes = [
  "ring-offset",
  "border-x",
  "border-y",
  "border-t",
  "border-r",
  "border-b",
  "border-l",
  "border-s",
  "border-e",
  "border",
  "bg",
  "text",
  "ring",
  "outline",
  "fill",
  "stroke",
  "from",
  "via",
  "to",
  "divide",
  "placeholder",
  "decoration",
  "accent",
  "caret",
  "shadow",
]

const classRegex = new RegExp(
  `(?<![\\w$-])!?(?:${colorPrefixes.join("|")})-([a-z]+(?:-[a-z0-9]+)*)(/(?:[\\d.]+|\\[[^\\]\\s]+\\]))?(?![\\w-])`,
  "g",
)

/**
 * Flatten a Tailwind colour object into class-name suffixes ("primary", "primary-gradient", "gray-10").
 *
 * @param {Object} colors - theme.colors from the resolved config.
 * @param {string} prefix - Name of the parent key, empty at the top level.
 * @param {Set<string>} out - Accumulator for the names.
 * @returns {Set<string>} The accumulator.
 */
function flattenColors(colors, prefix, out) {
  for (const [key, value] of Object.entries(colors)) {
    const name = "DEFAULT" === key ? prefix : prefix ? `${prefix}-${key}` : key

    if (value && "object" === typeof value) {
      flattenColors(value, name, out)
    } else {
      out.add(name)
    }
  }

  return out
}

/**
 * Convert a camelCase key of tailwindcss/colors (e.g. "lightBlue") to its class form.
 *
 * @param {string} name - Key of tailwindcss/colors.
 * @returns {string} The kebab-case name.
 */
function toKebab(name) {
  return name.replace(/[A-Z]/g, (letter) => `-${letter.toLowerCase()}`)
}

const themeColors = flattenColors(
  resolveConfig(require(path.join(repoRoot, "tailwind.config.js"))).theme.colors,
  "",
  new Set(),
)

// Object.keys does not call the getters of the deprecated colours, so no warning is printed.
const colorNames = new Set([
  ...Object.keys(defaultColors).map(toKebab),
  ...[...themeColors].map((c) => c.split("-")[0]),
])

/**
 * Recursively collect files with a scanned extension under a directory.
 *
 * @param {string} dir - Absolute directory path.
 * @param {string[]} out - Accumulator the file paths are pushed into.
 * @returns {void}
 */
function collectFiles(dir, out) {
  let entries
  try {
    entries = fs.readdirSync(dir, { withFileTypes: true })
  } catch {
    return
  }

  for (const entry of entries) {
    if (entry.isDirectory()) {
      if (!skippedDirNames.has(entry.name)) {
        collectFiles(path.join(dir, entry.name), out)
      }
      continue
    }

    if (scannedExtensions.has(path.extname(entry.name))) {
      out.push(path.join(dir, entry.name))
    }
  }
}

/**
 * Return the colour classes of one file that are outside the palette, grouped by line.
 *
 * @param {string} filePath - Absolute file path.
 * @returns {Array<{line: number, classes: string[]}>} One entry per line with a hit.
 */
function scanFile(filePath) {
  const lines = fs.readFileSync(filePath, "utf8").split("\n")
  const hits = []

  lines.forEach((line, index) => {
    const classes = []
    for (const match of line.matchAll(classRegex)) {
      const [, color, modifier] = match
      if (colorNames.has(color.split("-")[0]) && (modifier || !themeColors.has(color))) {
        classes.push(match[0].replace(/^!/, ""))
      }
    }
    if (classes.length > 0) {
      hits.push({ line: index + 1, classes })
    }
  })

  return hits
}

const roots = process.argv.slice(2)
const targets = roots.length > 0 ? roots : defaultRoots

const files = []
targets.forEach((target) => {
  const absolute = path.resolve(repoRoot, target)
  const stat = fs.existsSync(absolute) ? fs.statSync(absolute) : null

  if (!stat) {
    return
  }

  if (stat.isDirectory()) {
    collectFiles(absolute, files)
  } else if (scannedExtensions.has(path.extname(absolute))) {
    files.push(absolute)
  }
})

const report = []
const totals = new Map()
let totalHits = 0

files.forEach((filePath) => {
  const hits = scanFile(filePath)
  if (hits.length > 0) {
    report.push({ file: path.relative(repoRoot, filePath), hits })
    hits.forEach(({ classes }) =>
      classes.forEach((name) => {
        totalHits++
        totals.set(name, (totals.get(name) || 0) + 1)
      }),
    )
  }
})

if (0 === totalHits) {
  console.log("[tailwind-classes] no colour class outside the palette found in the scanned files")
  process.exit(0)
}

report
  .sort((a, b) => a.file.localeCompare(b.file))
  .forEach(({ file, hits }) => {
    console.log(file)
    hits.forEach(({ line, classes }) => console.log(`  ${line}: ${classes.join(" ")}`))
  })

console.log("\nMost used:")
;[...totals.entries()]
  .sort((a, b) => b[1] - a[1])
  .slice(0, 20)
  .forEach(([name, count]) => console.log(`  ${String(count).padStart(5)}  ${name}`))

console.log(`\n[tailwind-classes] ${totalHits} occurrence(s) of ${totals.size} class(es) in ${report.length} file(s)`)
console.log("These colours are not in the palette of tailwind.config.js. Use its colours and named")
console.log("variants instead, e.g. bg-danger text-white for a notice, border-danger-border for border-red-200 or")
console.log("border-danger/30, bg-support-1 for a selected item, and bg-overlay for a veil.")
process.exit(1)
