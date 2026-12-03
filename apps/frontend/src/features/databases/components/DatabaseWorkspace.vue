<script setup lang="ts">
import { ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { PanelLeftIcon } from '@lucide/vue'
import { Button } from '@/components/ui/button'
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet'

/**
 * A list of what there is next to what is open. Below `lg` the list moves into a sheet.
 */
defineProps<{
  /** What is open, for the button that opens the list on small screens. */
  current: string
}>()

const route = useRoute()
const isNavOpen = ref(false)

// Choosing something in the sheet is done once the page shows it.
watch(() => route.fullPath, () => {
  isNavOpen.value = false
})
</script>

<template>
  <div class="panel flex flex-col overflow-hidden lg:h-[clamp(30rem,calc(100dvh-7rem),52rem)] lg:flex-row" data-testid="database-workspace">
    <div class="border-b p-2 lg:hidden">
      <Button type="button" variant="ghost" class="h-10 w-full justify-start" data-testid="open-database-nav" @click="isNavOpen = true">
        <PanelLeftIcon class="text-muted-foreground" aria-hidden="true" />
        <span class="truncate">{{ current }}</span>
      </Button>
    </div>

    <aside class="hidden w-60 shrink-0 flex-col border-r bg-sidebar lg:flex" aria-label="Databases and tables">
      <slot name="nav" />
    </aside>

    <section class="flex min-h-96 min-w-0 flex-1 flex-col">
      <slot />
    </section>

    <Sheet v-model:open="isNavOpen">
      <SheetContent side="left" class="w-[85%]">
        <SheetHeader>
          <SheetTitle>Databases and tables</SheetTitle>
          <SheetDescription class="sr-only">
            Choose what to open.
          </SheetDescription>
        </SheetHeader>
        <div class="flex min-h-0 flex-1 flex-col">
          <slot name="nav" />
        </div>
      </SheetContent>
    </Sheet>
  </div>
</template>
