<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { toast } from 'vue-sonner'
import { CopyIcon, ListFilterIcon } from '@lucide/vue'
import { Button } from '@/components/ui/button'
import { isCutValue, readableCell } from '@/features/databases/cells'
import { useBrowseResult } from '@/features/databases/composables/useBrowseResult'
import { formatCount, type DatabaseBrowseResponse, type DatabaseCell, type DatabaseColumnDetail } from '@/features/databases/types'

/** One value of an open row. Give it a `key` per row, so a loaded value stays with its row. */
const props = defineProps<{
  column: DatabaseColumnDetail
  value: DatabaseCell
  valueLimit: number | null
  canFilter: boolean
  readFull: (refresh: boolean) => Promise<DatabaseBrowseResponse>
  readySignal: number
}>()

defineEmits<{ filter: [] }>()

const isFullWanted = ref(false)
const full = useBrowseResult({
  key: () => (isFullWanted.value ? props.column.name : null),
  fetch: props.readFull,
  errorSummary: 'Unable to load the full value.',
  startFresh: true,
})

watch(() => props.readySignal, full.poke)

const isCut = computed(() => isCutValue(props.value, props.valueLimit))
// Another row can have taken this place since the page was loaded.
const isOtherRow = computed(() => full.data.value !== null && !(full.data.value.value ?? '').startsWith(props.value ?? ''))
const loaded = computed(() => (isOtherRow.value ? null : full.data.value))
const shown = computed(() => loaded.value?.value ?? props.value)
const shownLimit = computed(() => loaded.value?.valueLimit ?? props.valueLimit)
const error = computed(() => (isOtherRow.value ? 'This row has changed. Refresh the rows, then open it again.' : full.error.value))

function loadFull(): void {
  if (isFullWanted.value) {
    full.refresh()
  } else {
    isFullWanted.value = true
  }
}

async function copy(): Promise<void> {
  try {
    await navigator.clipboard.writeText(shown.value ?? '')
    toast.success(`Copied ${props.column.name}.`)
  } catch {
    toast.error('The browser did not allow copying.')
  }
}
</script>

<template>
  <div class="px-4 py-3">
    <dt class="flex min-h-7 items-center gap-2">
      <span class="min-w-0 truncate font-mono text-xs font-medium" :title="column.name">{{ column.name }}</span>
      <span class="shrink-0 text-xs text-muted-foreground">{{ column.type }}<template v-if="column.primaryKey">, primary key</template></span>
      <span class="ml-auto flex shrink-0">
        <Button
          v-if="canFilter && !isCut && value !== ''"
          type="button"
          size="icon-sm"
          variant="ghost"
          :aria-label="`Show rows with the same ${column.name}`"
          :title="`Show rows with the same ${column.name}`"
          @click="$emit('filter')"
        >
          <ListFilterIcon class="size-3.5 text-muted-foreground" aria-hidden="true" />
        </Button>
        <Button
          v-if="value !== null && value !== ''"
          type="button"
          size="icon-sm"
          variant="ghost"
          :aria-label="`Copy ${column.name}`"
          :title="`Copy ${column.name}`"
          @click="copy"
        >
          <CopyIcon class="size-3.5 text-muted-foreground" aria-hidden="true" />
        </Button>
      </span>
    </dt>
    <dd class="mt-1 text-sm">
      <span v-if="value === null" class="italic text-muted-foreground">NULL</span>
      <span v-else-if="value === ''" class="italic text-muted-foreground">Empty text</span>
      <pre v-else class="max-h-80 overflow-y-auto whitespace-pre-wrap break-all font-mono text-xs leading-relaxed">{{ readableCell(shown, column.type) }}</pre>
      <div v-if="isCutValue(shown, shownLimit)" class="mt-1 flex flex-wrap items-center gap-2 text-xs text-muted-foreground">
        <p>Showing the first {{ formatCount(shownLimit ?? 0) }} characters.</p>
        <Button v-if="loaded === null" type="button" size="xs" variant="outline" :disabled="full.isBusy.value" :data-testid="`load-full-${column.name}`" @click="loadFull">
          {{ full.isBusy.value ? 'Loading' : 'Load all of it' }}
        </Button>
      </div>
      <p v-if="error !== null" class="mt-1 text-xs text-destructive" role="alert">
        {{ error }}
      </p>
    </dd>
  </div>
</template>
