<script setup lang="ts">
import { Button } from '@/components/ui/button'
import {
  Sheet,
  SheetBody,
  SheetContent,
  SheetDescription,
  SheetFooter,
  SheetHeader,
  SheetTitle,
} from '@/components/ui/sheet'

interface Props {
  open: boolean
  title: string
  description: string
  submitLabel: string
  canSubmit: boolean
  isSubmitting: boolean
  error: string | null
  destructive?: boolean
}

withDefaults(defineProps<Props>(), { destructive: false })

const emit = defineEmits<{
  'update:open': [value: boolean]
  submit: []
}>()
</script>

<template>
  <Sheet :open="open" @update:open="(value) => emit('update:open', value)">
    <SheetContent side="right" class="flex w-full flex-col sm:max-w-lg">
      <SheetHeader>
        <SheetTitle>{{ title }}</SheetTitle>
        <SheetDescription>{{ description }}</SheetDescription>
      </SheetHeader>
      <SheetBody>
        <form id="database-form" class="space-y-5" @submit.prevent="canSubmit && !isSubmitting && emit('submit')">
          <p v-if="error !== null" class="text-sm text-destructive" role="alert" data-testid="database-form-error">
            {{ error }}
          </p>
          <slot />
        </form>
      </SheetBody>
      <SheetFooter>
        <Button type="button" variant="outline" @click="emit('update:open', false)">
          Cancel
        </Button>
        <Button
          type="submit"
          form="database-form"
          :variant="destructive ? 'destructive' : 'default'"
          :disabled="!canSubmit || isSubmitting"
          data-testid="database-form-submit"
        >
          {{ submitLabel }}
        </Button>
      </SheetFooter>
    </SheetContent>
  </Sheet>
</template>
