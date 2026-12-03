<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { ArrowDownIcon, ArrowUpIcon, KeyRoundIcon, ListFilterIcon, Maximize2Icon, RefreshCwIcon, XIcon } from '@lucide/vue'
import { Button } from '@/components/ui/button'
import { Skeleton } from '@/components/ui/skeleton'
import { previewCell } from '@/features/databases/cells'
import DatabasePane from '@/features/databases/components/DatabasePane.vue'
import DatabasePaneMessage from '@/features/databases/components/DatabasePaneMessage.vue'
import DatabaseRowSheet from '@/features/databases/components/DatabaseRowSheet.vue'
import RowFilterPopover from '@/features/databases/components/RowFilterPopover.vue'
import { useBrowseResult } from '@/features/databases/composables/useBrowseResult'
import {
  filterOperatorLabel,
  formatCount,
  isNumericType,
  MAX_DATABASE_ROW_FILTERS,
  tableLabel,
  type DatabaseBrowseResponse,
  type DatabaseRowFilter,
  type DatabaseRowQueryParams,
  type DatabaseRowSort,
  type DatabaseTableRead,
} from '@/features/databases/types'

const PAGE_SIZE = 50

/** The rows of one table. Give it a `key` per table, so each starts without old filters. */
const props = defineProps<{
  table: string
  schema: string | null
  rowEstimate: number | null
  readTable: (read: DatabaseTableRead, query: DatabaseRowQueryParams, refresh: boolean) => Promise<DatabaseBrowseResponse>
  /** Changes when the server says that an answer is ready. */
  readySignal: number
}>()

const page = ref(1)
const filters = ref<DatabaseRowFilter[]>([])
const sort = ref<DatabaseRowSort | null>(null)
const openRow = ref<number | null>(null)
const grid = ref<HTMLElement | null>(null)

const { data, error, isBusy, isSlow, refresh, poke } = useBrowseResult({
  key: () => JSON.stringify([page.value, filters.value, sort.value]),
  fetch: fresh => props.readTable('rows', { page: page.value, limit: PAGE_SIZE, filter: filters.value, sort: sort.value }, fresh),
  errorSummary: 'Unable to load the rows.',
  keepPrevious: true,
})

/** The filters to count for, or null when nobody asked. */
const countedFilters = ref<string | null>(null)
const counter = useBrowseResult({
  key: () => countedFilters.value,
  fetch: fresh => props.readTable('count', { filter: filters.value }, fresh),
  errorSummary: 'Unable to count the rows.',
  startFresh: true,
})
const exactCount = computed(() => counter.data.value?.count ?? null)

watch(() => props.readySignal, () => {
  poke()
  counter.poke()
})

// The count belongs to the filters and to the moment.
watch(filters, () => {
  countedFilters.value = null
})

function refreshAll(): void {
  countedFilters.value = null
  refresh()
}

function count(): void {
  if (countedFilters.value === null) {
    countedFilters.value = JSON.stringify(filters.value)
  } else {
    counter.refresh()
  }
}

// The rows on screen are another page now.
watch(data, () => {
  openRow.value = null

  const scroller = grid.value?.closest('.overflow-auto')

  if (scroller) {
    scroller.scrollTop = 0
  }
})

const columns = computed(() => data.value?.columnDetails ?? [])
const rows = computed(() => data.value?.rows ?? [])
const columnNames = computed(() => columns.value.map(column => column.name))
const firstNumber = computed(() => (data.value?.offset ?? 0) + 1)
const canAddFilter = computed(() => filters.value.length < MAX_DATABASE_ROW_FILTERS)

const range = computed(() => {
  if (rows.value.length === 0) {
    return ''
  }

  const last = firstNumber.value + rows.value.length - 1
  const shown = `Rows ${formatCount(firstNumber.value)} to ${formatCount(last)}`

  if (exactCount.value !== null) {
    return `${shown} of ${formatCount(Math.max(exactCount.value, last))}`
  }

  // The estimate is for the whole table, and it can lag behind what is on screen.
  if (data.value?.hasMore === false) {
    return `${shown} of ${formatCount(last)}`
  }

  return data.value?.filters.length === 0 && props.rowEstimate !== null && props.rowEstimate > last
    ? `${shown} of about ${formatCount(props.rowEstimate)}`
    : shown
})

const canCount = computed(() => data.value?.hasMore === true && exactCount.value === null)

function setFilters(next: DatabaseRowFilter[]): void {
  filters.value = next
  page.value = 1
}

function addFilter(filter: DatabaseRowFilter): void {
  setFilters([...filters.value, filter])
}

function sortBy(column: string): void {
  if (sort.value?.column !== column) {
    sort.value = { column, direction: 'asc' }
  } else {
    // Third click: back to the order of the primary key.
    sort.value = sort.value.direction === 'asc' ? { column, direction: 'desc' } : null
  }

  page.value = 1
}

function ariaSort(column: string): 'ascending' | 'descending' | 'none' {
  return sort.value?.column !== column ? 'none' : sort.value.direction === 'asc' ? 'ascending' : 'descending'
}

function openFromRow(index: number): void {
  // Dragging over text is for copying it.
  if (window.getSelection()?.toString() === '' || window.getSelection() === null) {
    openRow.value = index
  }
}
</script>

<template>
  <DatabasePane :title="tableLabel(table, schema)" is-name>
    <template #detail>
      <span v-if="isSlow" role="status">Still waiting for the server.</span>
      <template v-else-if="columns.length > 0">
        {{ columns.length }} {{ columns.length === 1 ? 'column' : 'columns' }}, read-only
      </template>
    </template>
    <template #actions>
      <RowFilterPopover :columns="columnNames" align="end" @apply="addFilter">
        <Button type="button" size="sm" variant="outline" :disabled="columns.length === 0 || !canAddFilter" :title="canAddFilter ? undefined : `At most ${MAX_DATABASE_ROW_FILTERS} filters`" data-testid="add-filter">
          <ListFilterIcon aria-hidden="true" />
          Filter
        </Button>
      </RowFilterPopover>
      <Button type="button" size="icon-sm" variant="ghost" :disabled="isBusy" aria-label="Refresh rows" title="Refresh rows" @click="refreshAll">
        <RefreshCwIcon :class="isBusy && 'animate-spin motion-reduce:animate-none'" aria-hidden="true" />
      </Button>
    </template>

    <template #toolbar>
      <div v-if="filters.length > 0" class="flex shrink-0 flex-wrap items-center gap-2 border-b px-4 py-2" data-testid="row-filters">
        <span v-for="(filter, index) in filters" :key="index" class="inline-flex h-7 max-w-full items-center rounded-md border bg-muted text-xs">
          <RowFilterPopover :columns="columnNames" :filter="filter" @apply="changed => setFilters(filters.map((old, at) => (at === index ? changed : old)))">
            <button type="button" class="flex h-full min-w-0 items-center gap-1 rounded-l-md px-2 outline-none transition-colors hover:bg-accent focus-visible:ring-3 focus-visible:ring-ring/50" :aria-label="`Change filter on ${filter.column}`">
              <span class="shrink-0 font-mono">{{ filter.column }}</span>
              <span class="shrink-0 text-muted-foreground">{{ filterOperatorLabel(filter.operator) }}</span>
              <span v-if="filter.value !== null" class="max-w-48 truncate font-mono">{{ filter.value }}</span>
            </button>
          </RowFilterPopover>
          <button type="button" class="flex h-full w-7 shrink-0 items-center justify-center rounded-r-md text-muted-foreground outline-none transition-colors hover:bg-accent hover:text-foreground focus-visible:ring-3 focus-visible:ring-ring/50" :aria-label="`Remove filter on ${filter.column}`" @click="setFilters(filters.filter((_, at) => at !== index))">
            <XIcon class="size-3.5" aria-hidden="true" />
          </button>
        </span>
        <Button v-if="filters.length > 1" type="button" size="sm" variant="ghost" @click="setFilters([])">
          Clear all
        </Button>
      </div>
    </template>

    <DatabasePaneMessage v-if="error !== null" title="Unable to load the rows" :description="error" action-label="Try again" is-error @action="refresh" />

    <div v-else-if="data === null" class="space-y-4 p-4" role="status">
      <span class="sr-only">Loading rows</span>
      <div v-for="line in 10" :key="line" class="flex gap-8">
        <Skeleton class="h-4 w-10 shrink-0" />
        <Skeleton class="h-4 w-40 shrink-0" />
        <Skeleton class="h-4 w-56 shrink-0" />
        <Skeleton class="h-4 w-24 shrink-0" />
      </div>
    </div>

    <template v-else>
      <table
        ref="grid"
        class="min-w-full border-separate border-spacing-0 text-xs transition-opacity duration-150"
        :class="isBusy && 'opacity-60'"
        :aria-busy="isBusy"
        data-testid="database-rows"
      >
        <thead>
          <tr>
            <th scope="col" class="sticky top-0 z-10 w-10 border-b bg-card">
              <span class="sr-only">Open row</span>
            </th>
            <th
              v-for="column in columns"
              :key="column.name"
              scope="col"
              class="sticky top-0 z-10 border-b bg-card p-0 font-normal"
              :aria-sort="ariaSort(column.name)"
            >
              <button
                type="button"
                class="flex w-full flex-col px-3 py-2 outline-none transition-colors hover:bg-muted focus-visible:ring-3 focus-visible:ring-inset focus-visible:ring-ring/50"
                :class="isNumericType(column.type) ? 'items-end' : 'items-start'"
                :title="`Sort by ${column.name}`"
                @click="sortBy(column.name)"
              >
                <span class="flex max-w-60 items-center gap-1 font-mono font-medium text-foreground">
                  <KeyRoundIcon v-if="column.primaryKey" class="size-3 shrink-0 text-muted-foreground" aria-label="Primary key" />
                  <span class="truncate">{{ column.name }}</span>
                  <component :is="sort.direction === 'asc' ? ArrowUpIcon : ArrowDownIcon" v-if="sort?.column === column.name" class="size-3 shrink-0" aria-hidden="true" />
                </span>
                <span class="max-w-60 truncate whitespace-nowrap text-muted-foreground">{{ column.type }}</span>
              </button>
            </th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="(row, index) in rows" :key="index" class="group cursor-pointer transition-colors hover:bg-muted/60" :class="openRow === index && 'bg-accent'" @click="openFromRow(index)">
            <td class="border-b p-0 text-center">
              <button type="button" class="inline-flex size-8 items-center justify-center rounded-md text-muted-foreground outline-none hover:text-foreground focus-visible:ring-3 focus-visible:ring-inset focus-visible:ring-ring/50" :aria-label="`Open row ${firstNumber + index}`" @click.stop="openRow = index">
                <Maximize2Icon class="size-3" aria-hidden="true" />
              </button>
            </td>
            <td
              v-for="(cell, position) in row"
              :key="position"
              class="max-w-72 truncate border-b px-3 font-mono"
              :class="isNumericType(columns[position]?.type ?? '') && 'text-right tabular-nums'"
            >
              <span v-if="cell === null" class="italic text-muted-foreground">NULL</span>
              <span v-else-if="cell === ''" class="sr-only">Empty text</span>
              <template v-else>
                {{ previewCell(cell) }}
              </template>
            </td>
          </tr>
        </tbody>
      </table>
      <DatabasePaneMessage
        v-if="rows.length === 0"
        :title="filters.length > 0 ? 'No row matches these filters' : page > 1 ? 'There are no more rows' : 'This table is empty'"
        :action-label="filters.length > 0 ? 'Clear filters' : page > 1 ? 'Back to the first page' : undefined"
        @action="setFilters([])"
      />
    </template>

    <template #footer>
      <footer v-if="data !== null && error === null && (rows.length > 0 || page > 1)" class="flex shrink-0 items-center justify-between gap-4 border-t px-4 py-2">
        <div class="flex min-w-0 flex-wrap items-center gap-x-2 gap-y-1 text-xs text-muted-foreground">
          <p class="tabular-nums" data-testid="row-range">
            {{ range }}
          </p>
          <Button v-if="canCount" type="button" size="xs" variant="ghost" :disabled="counter.isBusy.value" data-testid="count-rows" @click="count">
            {{ counter.isBusy.value ? 'Counting' : counter.error.value === null ? 'Count exactly' : 'Count again' }}
          </Button>
          <p v-if="counter.error.value !== null" class="text-destructive" role="alert">
            {{ counter.error.value }}
          </p>
        </div>
        <div class="flex gap-2">
          <Button type="button" size="sm" variant="outline" :disabled="isBusy || page === 1" @click="page -= 1">
            Previous
          </Button>
          <Button type="button" size="sm" variant="outline" :disabled="isBusy || !data.hasMore" data-testid="next-page" @click="page += 1">
            Next
          </Button>
        </div>
      </footer>
    </template>
  </DatabasePane>

  <DatabaseRowSheet
    v-model:index="openRow"
    :table="tableLabel(table, schema)"
    :columns="columns"
    :rows="rows"
    :first-number="firstNumber"
    :value-limit="data?.valueLimit ?? null"
    :can-filter="canAddFilter"
    :filters="filters"
    :sort="sort"
    :ready-signal="readySignal"
    :read-value="(query, fresh) => readTable('value', query, fresh)"
    @filter="(filter) => { openRow = null; addFilter(filter) }"
  />
</template>
