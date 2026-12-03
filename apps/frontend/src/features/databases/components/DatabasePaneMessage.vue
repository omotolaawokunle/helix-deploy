<script setup lang="ts">
import { Button } from '@/components/ui/button'

/** An empty or failed pane: what is the case, and what to do about it. */
defineProps<{
  title: string
  description?: string | null
  actionLabel?: string
  isError?: boolean
}>()

defineEmits<{ action: [] }>()
</script>

<template>
  <div class="mx-auto flex max-w-md flex-col items-center px-6 py-16 text-center" :role="isError ? 'alert' : undefined">
    <p class="text-sm font-medium">
      {{ title }}
    </p>
    <p v-if="description" class="mt-1 break-words text-sm text-muted-foreground">
      {{ description }}
    </p>
    <slot />
    <Button v-if="actionLabel" type="button" size="sm" variant="outline" class="mt-4" @click="$emit('action')">
      {{ actionLabel }}
    </Button>
  </div>
</template>
