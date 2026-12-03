<script setup lang="ts">
import { computed } from 'vue'
import { ChevronLeftIcon, ChevronRightIcon } from '@lucide/vue'
import { Button } from '@/components/ui/button'
import { Sheet, SheetBody, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet'
import { isCutValue } from '@/features/databases/cells'
import DatabaseRowField from '@/features/databases/components/DatabaseRowField.vue'
import {
  MAX_DATABASE_ROW_FILTERS,
  type DatabaseBrowseResponse,
  type DatabaseCell,
  type DatabaseColumnDetail,
  type DatabaseRowFilter,
  type DatabaseRowQueryParams,
  type DatabaseRowSort,
} from '@/features/databases/types'

const props = defineProps<{
  table: string
  columns: DatabaseColumnDetail[]
  rows: DatabaseCell[][]
  /** Which of `rows` is open, or null when closed. */
  index: number | null
  /** Number of the first of `rows` in the whole result. */
  firstNumber: number
  valueLimit: number | null
  canFilter: boolean
  /** What `rows` was asked with. */
  filters: DatabaseRowFilter[]
  sort: DatabaseRowSort | null
  readValue: (query: DatabaseRowQueryParams, refresh: boolean) => Promise<DatabaseBrowseResponse>
  readySignal: number
}>()

const emit = defineEmits<{ 'update:index': [index: number | null]; filter: [filter: DatabaseRowFilter] }>()

const row = computed(() => (props.index === null ? null : props.rows[props.index] ?? null))

/** Finds the open row again: by its primary key, or by its place when it has none. */
const rowQuery = computed((): DatabaseRowQueryParams => {
  const keys = props.columns.flatMap((column, position) => (column.primaryKey
    ? [{ column: column.name, operator: 'eq' as const, value: row.value?.[position] ?? null }]
    : []))
  const isUsable = keys.length > 0
    && keys.length <= MAX_DATABASE_ROW_FILTERS
    && keys.every(key => key.value !== null && key.value !== '' && !isCutValue(key.value, props.valueLimit))

  return isUsable
    ? { page: 1, limit: 1, filter: keys }
    : { page: props.firstNumber + (props.index ?? 0), limit: 1, filter: props.filters, sort: props.sort }
})

function showMatching(column: string, value: DatabaseCell): void {
  emit('filter', value === null ? { column, operator: 'is_null', value: null } : { column, operator: 'eq', value })
}

function step(by: number): void {
  if (props.index !== null && props.rows[props.index + by] !== undefined) {
    emit('update:index', props.index + by)
  }
}
</script>

<template>
  <Sheet :open="row !== null" @update:open="(open) => { if (!open) emit('update:index', null) }">
    <SheetContent class="data-[side=right]:w-full data-[side=right]:sm:max-w-xl" data-testid="row-sheet">
      <SheetHeader>
        <SheetTitle class="truncate font-mono">
          {{ table }}
        </SheetTitle>
        <div class="flex items-center gap-1">
          <SheetDescription class="mr-1 tabular-nums">
            Row {{ firstNumber + (index ?? 0) }}
          </SheetDescription>
          <Button type="button" size="icon-xs" variant="ghost" aria-label="Previous row" :disabled="index === 0" @click="step(-1)">
            <ChevronLeftIcon aria-hidden="true" />
          </Button>
          <Button type="button" size="icon-xs" variant="ghost" aria-label="Next row" :disabled="index === rows.length - 1" @click="step(1)">
            <ChevronRightIcon aria-hidden="true" />
          </Button>
        </div>
      </SheetHeader>
      <SheetBody class="p-0">
        <dl class="divide-y">
          <DatabaseRowField
            v-for="(column, position) in columns"
            :key="`${index}:${column.name}`"
            :column="column"
            :value="row?.[position] ?? null"
            :value-limit="valueLimit"
            :can-filter="canFilter"
            :ready-signal="readySignal"
            :read-full="fresh => readValue({ ...rowQuery, column: column.name }, fresh)"
            @filter="showMatching(column.name, row?.[position] ?? null)"
          />
        </dl>
      </SheetBody>
    </SheetContent>
  </Sheet>
</template>
