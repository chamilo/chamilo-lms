<script setup>
import { ref, useSlots, computed } from "vue"
import DataTable from "primevue/datatable"
import { usePlatformConfig } from "../../store/platformConfig"
import { MAX_ITEMS_PER_PAGE } from "../../services/baseService"

const platformConfigStore = usePlatformConfig()

/* v-models */
const filters = defineModel("filters", { type: Object, required: false })
const selectedItems = defineModel("selectedItems", { type: Array, required: false })
const sortOrder = defineModel("sortOrder", { type: Number, required: false, default: null })
const sortField = defineModel("sortField", { type: String, required: false, default: null })
const multiSortMeta = defineModel("multiSortMeta", { type: Array, required: false, default: null })
const rows = defineModel("rows", { type: Number, required: false })

/* props */
const props = defineProps({
  globalFilterFields: {
    type: Array,
    required: false,
    default: null,
  },
  lazy: {
    type: Boolean,
    required: false,
    default: false,
  },
  scrollable: {
    type: Boolean,
    default: false,
  },
  isLoading: {
    type: Boolean,
    required: false,
  },
  totalItems: {
    type: Number,
    required: false,
    default: 0,
  },
  values: {
    type: Array,
    required: false,
    default: () => [],
  },
  dataKey: {
    type: String,
    required: false,
    default: null,
  },
  showFilterRow: {
    type: Boolean,
    required: false,
    default: false,
  },
  removableSort: {
    type: Boolean,
    required: false,
    default: false,
  },
  sortMode: {
    type: String,
    required: false,
    default: "single", // single, multiple
  },
  rowClass: {
    type: Function,
    required: false,
    default: null,
  },
  textForEmpty: {
    type: String,
    required: false,
    default: null,
  },
  reorderableRows: {
    type: Boolean,
    required: false,
    default: false,
  },
})

/* ---------- helpers settings ---------- */
const DEFAULT_FALLBACK_ROWS = 20

function getSetting(key, fallback) {
  const v = platformConfigStore.getSetting(key)
  return v === undefined || v === null || v === "" ? fallback : v
}

function parseRowList(val) {
  if (!val) return [5, 10, 20, 50]
  if (Array.isArray(val)) return val.map(Number).filter(Number.isFinite)
  if (typeof val === "string") {
    try {
      const parsed = JSON.parse(val)
      const arr = Array.isArray(parsed) ? parsed : parsed?.options
      if (Array.isArray(arr)) return arr.map(Number).filter(Number.isFinite)
    } catch {
      const arr = val.split(",").map((s) => Number(s.trim()))
      if (arr.some((n) => !Number.isNaN(n))) return arr
    }
  } else if (typeof val === "object" && val?.options) {
    const arr = val.options
    if (Array.isArray(arr)) return arr.map(Number).filter(Number.isFinite)
  }
  return [5, 10, 20, 50]
}

const rowListRaw = computed(() => getSetting("display.table_row_list", [5, 10, 20, 50]))

const defaultRowSetting = computed(() => {
  const raw = getSetting("display.table_default_row", DEFAULT_FALLBACK_ROWS)
  const n = Number(raw)
  if (!Number.isFinite(n) || n <= 0) return DEFAULT_FALLBACK_ROWS
  return props.lazy ? Math.min(n, MAX_ITEMS_PER_PAGE) : n
})

const rowsPerPageOptions = computed(() => {
  const opts = parseRowList(rowListRaw.value)
  const list = []
  for (const raw of opts) {
    const n = Number(raw)
    if (!Number.isFinite(n) || n < 0) continue
    if (n === 0) {
      list.push(props.totalItems || Number.MAX_SAFE_INTEGER)
    } else {
      list.push(n)
    }
  }
  // A lazy table gets each page from the API, and a page larger than its maximum would skip rows.
  const sizes = props.lazy ? list.map((n) => Math.min(n, MAX_ITEMS_PER_PAGE)) : list

  return [...new Set(sizes)].sort((a, b) => a - b).slice(0, 10)
})

function initialRows() {
  return defaultRowSetting.value
}
if (rows.value == null) {
  rows.value = initialRows()
}

defineEmits(["filter", "page", "sort", "row-reorder"])

const slots = useSlots()

const elRef = ref(null)

defineExpose({
  resetPage: elRef.value ? elRef.value.resetPage : () => {},
})
</script>

<template>
  <DataTable
    ref="elRef"
    v-model:filters="filters"
    v-model:multi-sort-meta="multiSortMeta"
    v-model:rows="rows"
    v-model:selection="selectedItems"
    v-model:sort-field="sortField"
    v-model:sort-order="sortOrder"
    :data-key="dataKey"
    :filter-display="showFilterRow ? 'row' : undefined"
    :global-filter-fields="globalFilterFields"
    :lazy="lazy"
    :loading="isLoading"
    :reorderable-rows="reorderableRows"
    :removable-sort="removableSort"
    :row-class="rowClass"
    :scrollable="scrollable"
    :rows-per-page-options="rowsPerPageOptions"
    :sort-mode="sortMode"
    :total-records="totalItems"
    :value="values"
    current-page-report-template="{first} - {last} / {totalRecords}"
    paginator
    paginator-template="CurrentPageReport FirstPageLink PrevPageLink PageLinks NextPageLink LastPageLink RowsPerPageDropdown"
    responsive-layout="scroll"
    size="small"
    striped-rows
    @filter="$emit('filter', $event)"
    @page="$emit('page', $event)"
    @row-reorder="$emit('row-reorder', $event)"
    @sort="$emit('sort', $event)"
  >
    <slot />

    <template
      #header
      v-if="slots.header"
    >
      <slot name="header" />
    </template>

    <template
      #footer
      v-if="slots.footer"
    >
      <slot name="footer" />
    </template>

    <template
      #expansion="slotProps"
      v-if="slots.expansion"
    >
      <slot
        name="expansion"
        v-bind="slotProps"
      />
    </template>

    <template
      #empty
      v-if="textForEmpty"
    >
      {{ textForEmpty }}
    </template>

    <template #paginatorfirstpagelinkicon>
      <i class="mdi mdi-page-first rtl:rotate-180" />
    </template>
    <template #paginatorprevpagelinkicon>
      <i class="mdi mdi-chevron-left rtl:rotate-180" />
    </template>
    <template #paginatornextpagelinkicon>
      <i class="mdi mdi-chevron-right rtl:rotate-180" />
    </template>
    <template #paginatorlastpagelinkicon>
      <i class="mdi mdi-page-last rtl:rotate-180" />
    </template>
  </DataTable>
</template>
