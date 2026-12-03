<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import {
  DATABASE_ROW_FILTER_OPERATORS,
  filterNeedsValue,
  type DatabaseRowFilter,
  type DatabaseRowFilterOperator,
} from '@/features/databases/types'

/** Adds a filter, or changes `filter`. The default slot is the button that opens it. */
const props = defineProps<{
  columns: string[]
  filter?: DatabaseRowFilter
  align?: 'start' | 'end'
}>()

const emit = defineEmits<{ apply: [filter: DatabaseRowFilter] }>()

const isOpen = ref(false)
const column = ref('')
const operator = ref<DatabaseRowFilterOperator>('eq')
const value = ref('')
const valueInput = ref<{ $el: HTMLInputElement } | null>(null)

const needsValue = computed(() => filterNeedsValue(operator.value))
const canApply = computed(() => column.value !== '' && (!needsValue.value || value.value !== ''))

watch(isOpen, (open) => {
  if (open) {
    column.value = props.filter?.column ?? props.columns[0] ?? ''
    operator.value = props.filter?.operator ?? 'eq'
    value.value = props.filter?.value ?? ''
  }
})

function focusFirst(event: Event): void {
  // An existing filter is usually opened to change its value.
  if (props.filter !== undefined && needsValue.value) {
    event.preventDefault()
    void nextTick(() => valueInput.value?.$el.select())
  }
}

function apply(): void {
  if (!canApply.value) {
    return
  }

  emit('apply', { column: column.value, operator: operator.value, value: needsValue.value ? value.value : null })
  isOpen.value = false
}
</script>

<template>
  <Popover v-model:open="isOpen">
    <PopoverTrigger as-child>
      <slot />
    </PopoverTrigger>
    <PopoverContent :align="align ?? 'start'" class="w-80 p-3" @open-auto-focus="focusFirst">
      <form class="space-y-3" data-testid="row-filter-form" @submit.prevent="apply">
        <div class="grid grid-cols-2 gap-2">
          <div class="min-w-0 space-y-1.5">
            <Label for="row-filter-column">Column</Label>
            <Select v-model="column">
              <SelectTrigger id="row-filter-column" class="w-full min-w-0 font-mono text-xs">
                <SelectValue class="truncate" />
              </SelectTrigger>
              <SelectContent class="max-h-72">
                <SelectItem v-for="name in columns" :key="name" :value="name" class="font-mono text-xs">
                  {{ name }}
                </SelectItem>
              </SelectContent>
            </Select>
          </div>
          <div class="min-w-0 space-y-1.5">
            <Label for="row-filter-operator">Condition</Label>
            <Select v-model="operator">
              <SelectTrigger id="row-filter-operator" class="w-full min-w-0">
                <SelectValue />
              </SelectTrigger>
              <SelectContent class="max-h-72">
                <SelectItem v-for="option in DATABASE_ROW_FILTER_OPERATORS" :key="option.value" :value="option.value">
                  {{ option.label }}
                </SelectItem>
              </SelectContent>
            </Select>
          </div>
        </div>
        <div v-if="needsValue" class="space-y-1.5">
          <Label for="row-filter-value">Value</Label>
          <Input id="row-filter-value" ref="valueInput" v-model="value" class="font-mono" autocomplete="off" spellcheck="false" />
        </div>
        <div class="flex justify-end">
          <Button type="submit" size="sm" :disabled="!canApply">
            Show matching rows
          </Button>
        </div>
      </form>
    </PopoverContent>
  </Popover>
</template>
