<script setup lang="ts">
import { ref, watch } from 'vue'
import { RouterView, useRoute } from 'vue-router'
import { MenuIcon } from '@lucide/vue'
import { Button } from '@/components/ui/button'
import { Sheet, SheetContent, SheetTrigger } from '@/components/ui/sheet'
import AppBreadcrumbs from '@/components/layout/AppBreadcrumbs.vue'
import AppSidebar from '@/components/layout/AppSidebar.vue'
import JumpToDialog from '@/components/layout/JumpToDialog.vue'
import NotificationBell from '@/features/notifications/components/NotificationBell.vue'
import { useOrganizationRealtime } from '@/composables/useOrganizationRealtime'

const isMobileNavOpen = ref(false)
const route = useRoute()
const mainEl = ref<HTMLElement | null>(null)

// <main> is the scroll container (the sidebar stays fixed), so reset it on navigation
// the way the window would be reset in a normal page load.
watch(() => route.path, () => {
  mainEl.value?.scrollTo({ top: 0 })
  isMobileNavOpen.value = false
})

useOrganizationRealtime()
</script>

<template>
  <div class="flex h-dvh overflow-hidden bg-background">
    <aside class="hidden h-full w-64 shrink-0 overflow-hidden border-r border-sidebar-border bg-sidebar lg:block">
      <AppSidebar />
    </aside>

    <div class="flex min-h-0 min-w-0 flex-1 flex-col">
      <header class="flex h-14 shrink-0 items-center gap-3 border-b bg-background px-4 lg:px-8">
        <Sheet v-model:open="isMobileNavOpen">
          <SheetTrigger as-child>
            <Button variant="outline" size="icon" class="lg:hidden">
              <MenuIcon class="size-4" />
              <span class="sr-only">Open navigation</span>
            </Button>
          </SheetTrigger>
          <SheetContent side="left" class="w-64 border-sidebar-border bg-sidebar p-0">
            <AppSidebar />
          </SheetContent>
        </Sheet>

        <AppBreadcrumbs class="flex-1" />

        <JumpToDialog />
        <NotificationBell />
      </header>

      <main ref="mainEl" class="min-h-0 flex-1 overflow-y-auto px-4 py-6 lg:px-8 lg:py-8">
        <div class="mx-auto w-full max-w-6xl">
          <RouterView v-slot="{ Component, route: activeRoute }">
            <Transition name="page" mode="out-in">
              <component :is="Component" :key="activeRoute.path" />
            </Transition>
          </RouterView>
        </div>
      </main>
    </div>
  </div>
</template>
