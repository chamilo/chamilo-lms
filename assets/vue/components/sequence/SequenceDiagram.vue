<template>
  <div class="max-h-[30rem] overflow-auto rounded border p-2">
    <svg
      :width="diagram.width"
      :height="diagram.height"
      :viewBox="`0 ${diagram.top} ${diagram.width} ${diagram.height}`"
      :class="{ 'mx-auto h-auto max-w-full': fit }"
      role="img"
      :aria-label="t('Dependency tree graph')"
    >
      <defs>
        <marker
          :id="arrowId"
          markerWidth="8"
          markerHeight="8"
          refX="7"
          refY="4"
          orient="auto"
        >
          <path
            d="M0 0 L8 4 L0 8 Z"
            fill="currentColor"
          />
        </marker>
      </defs>
      <path
        v-for="edge in diagram.edges"
        :key="edge.key"
        :d="`M ${edge.from.x + 210} ${edge.from.y + 25} C ${edge.from.x + 240} ${edge.from.y + 25}, ${edge.to.x - 30} ${edge.to.y + 25}, ${edge.to.x - 2} ${edge.to.y + 25}`"
        fill="none"
        stroke="currentColor"
        :marker-end="`url(#${arrowId})`"
      />
      <g
        v-for="node in diagram.nodes"
        :key="node.id"
        :transform="`translate(${node.x},${node.y})`"
      >
        <title>{{ node.label }}</title>
        <rect
          width="210"
          height="50"
          rx="6"
          class="fill-white dark:fill-gray-90"
          stroke="currentColor"
        />
        <text
          x="105"
          y="30"
          text-anchor="middle"
          class="fill-current text-xs"
        >
          {{ node.label.length > 28 ? node.label.slice(0, 25) + "…" : node.label }}
        </text>
      </g>
    </svg>
  </div>
</template>

<script setup>
import { computed, useId } from "vue"
import { useI18n } from "vue-i18n"

const props = defineProps({
  // [{ id, label }]
  nodes: { type: Array, required: true },
  // [[fromId, toId]]
  edges: { type: Array, required: true },
  // Shrink a wide diagram to its container instead of scrolling it
  fit: { type: Boolean, default: false },
})

const { t } = useI18n()
const arrowId = `sequence-arrow-${useId()}`

// Topological levels for a compact, read-only preview. Circular graphs are drawn
// in one column: the preview must never hide their edges.
const diagram = computed(() => {
  const degrees = new Map(props.nodes.map(({ id }) => [id, 0]))
  const levels = new Map(props.nodes.map(({ id }) => [id, 0]))
  const adjacent = new Map(props.nodes.map(({ id }) => [id, []]))
  for (const [from, to] of props.edges) {
    if (!degrees.has(from) || !degrees.has(to)) continue
    degrees.set(to, degrees.get(to) + 1)
    adjacent.get(from).push(to)
  }
  const ready = props.nodes.map(({ id }) => id).filter((id) => degrees.get(id) === 0)
  let visited = 0
  while (ready.length) {
    const id = ready.pop()
    visited++
    for (const to of adjacent.get(id)) {
      levels.set(to, Math.max(levels.get(to), levels.get(id) + 1))
      degrees.set(to, degrees.get(to) - 1)
      if (degrees.get(to) === 0) ready.push(to)
    }
  }
  const positions = new Map()
  const counts = new Map()
  let width = 340
  let height = 110
  for (const { id } of props.nodes) {
    const column = visited === props.nodes.length ? levels.get(id) : 0
    const row = counts.get(column) || 0
    counts.set(column, row + 1)
    const x = 20 + column * 260
    const y = 20 + row * 76
    positions.set(id, { x, y })
    width = Math.max(width, x + 240)
    height = Math.max(height, y + 70)
  }
  // Some air above and below the nodes, which stay centred
  const boxHeight = height * 1.25
  return {
    width,
    height: boxHeight,
    top: (height - boxHeight) / 2,
    nodes: props.nodes.map((node) => ({ ...node, ...positions.get(node.id) })),
    edges: props.edges
      .filter(([from, to]) => positions.has(from) && positions.has(to))
      .map(([from, to]) => ({ key: `${from}-${to}`, from: positions.get(from), to: positions.get(to) })),
  }
})
</script>
