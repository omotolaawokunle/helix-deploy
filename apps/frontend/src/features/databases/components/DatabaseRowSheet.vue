<script setup lang="ts">
import { computed } from 'vue'
import { toast } from 'vue-sonner'
import { ChevronLeftIcon, ChevronRightIcon, CopyIcon, ListFilterIcon } from '@lucide/vue'
import { Button } from '@/components/ui/button'
import { Sheet, SheetBody, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet'
import { isCutValue, readableCell } from '@/features/databases/cells'
import type { DatabaseCell, DatabaseColumnDetail, DatabaseRowFilter } from '@/features/databases/types'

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
}>()

const emit = defineEmits<{ 'update:index': [index: number | null]; filter: [filter: DatabaseRowFilter] }>()

const row = computed(() => (props.index === null ? null : props.rows[props.index] ?? null))
const fields = computed(() => props.columns.map((column, position) => {
  const value = row.value?.[position] ?? null

  return { column, value, text: readableCell(value, column.type), isCut: isCutValue(value, props.valueLimit) }
}))

async function copy(column: string, value: string): Promise<void> {
  try {
    await navigator.clipboard.writeText(value)
    toast.success(`Copied ${column}.`)
  } catch {
    toast.error('The browser did not allow copying.')
  }
}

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
          <div v-for="field in fields" :key="field.column.name" class="px-4 py-3">
            <dt class="flex min-h-7 items-center gap-2">
              <span class="min-w-0 truncate font-mono text-xs font-medium" :title="field.column.name">{{ field.column.name }}</span>
              <span class="shrink-0 text-xs text-muted-foreground">{{ field.column.type }}<template v-if="field.column.primaryKey">, primary key</template></span>
              <span class="ml-auto flex shrink-0">
                <Button
                  v-if="canFilter && !field.isCut && field.value !== ''"
                  type="button"
                  size="icon-sm"
                  variant="ghost"
                  :aria-label="`Show rows with the same ${field.column.name}`"
                  :title="`Show rows with the same ${field.column.name}`"
                  @click="showMatching(field.column.name, field.value)"
                >
                  <ListFilterIcon class="size-3.5 text-muted-foreground" aria-hidden="true" />
                </Button>
                <Button
                  v-if="field.value !== null && field.value !== ''"
                  type="button"
                  size="icon-sm"
                  variant="ghost"
                  :aria-label="`Copy ${field.column.name}`"
                  :title="`Copy ${field.column.name}`"
                  @click="copy(field.column.name, field.value)"
                >
                  <CopyIcon class="size-3.5 text-muted-foreground" aria-hidden="true" />
                </Button>
              </span>
            </dt>
            <dd class="mt-1 text-sm">
              <span v-if="field.value === null" class="italic text-muted-foreground">NULL</span>
              <span v-else-if="field.value === ''" class="italic text-muted-foreground">Empty text</span>
              <pre v-else class="max-h-80 overflow-y-auto whitespace-pre-wrap break-all font-mono text-xs leading-relaxed">{{ field.text }}</pre>
              <p v-if="field.isCut" class="mt-1 text-xs text-muted-foreground">
                Only the first {{ valueLimit }} characters are loaded.
              </p>
            </dd>
          </div>
        </dl>
      </SheetBody>
    </SheetContent>
  </Sheet>
</template>
