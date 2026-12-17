<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { BellIcon } from '@lucide/vue'
import { Button } from '@/components/ui/button'
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover'
import { Skeleton } from '@/components/ui/skeleton'
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs'
import { useActiveOrg } from '@/composables/useActiveOrg'
import { useAuthStore } from '@/features/auth/stores/useAuthStore'
import {
  fetchUserNotifications,
  markAllUserNotificationsRead,
  markUserNotificationRead,
} from '@/features/notifications/api'
import { useUserNotificationChannel } from '@/features/notifications/composables/useUserNotificationChannel'
import type { UserNotification } from '@/features/notifications/types'
import { formatRelativeTime } from '@/lib/format'

type Tab = 'unread' | 'all'

const router = useRouter()
const authStore = useAuthStore()
const { orgId } = useActiveOrg()

const isOpen = ref(false)
const tab = ref<Tab>('unread')
const notifications = ref<UserNotification[]>([])
const unreadCount = ref(0)
const hasMore = ref(false)
const page = ref(1)
const isLoading = ref(false)
const isLoadingMore = ref(false)
const hasLoadError = ref(false)

const userId = computed(() => authStore.user?.id ?? null)
const badgeLabel = computed(() => (unreadCount.value > 9 ? '9+' : String(unreadCount.value)))
const triggerLabel = computed(() => (
  unreadCount.value === 0 ? 'Notifications' : `Notifications, ${unreadCount.value} unread`
))

let latestRequest = 0

async function load(options: { append?: boolean } = {}): Promise<void> {
  if (orgId.value === null) {
    return
  }

  const request = ++latestRequest
  const nextPage = options.append === true ? page.value + 1 : 1

  if (options.append === true) {
    isLoadingMore.value = true
  } else {
    isLoading.value = true
  }

  hasLoadError.value = false

  try {
    const result = await fetchUserNotifications(orgId.value, { unread: tab.value === 'unread', page: nextPage })

    if (request !== latestRequest) {
      return
    }

    notifications.value = options.append === true
      ? [...notifications.value, ...result.notifications]
      : result.notifications
    unreadCount.value = result.unreadCount
    hasMore.value = result.hasMore
    page.value = nextPage
  } catch {
    if (request === latestRequest) {
      hasLoadError.value = true
    }
  } finally {
    if (request === latestRequest) {
      isLoading.value = false
      isLoadingMore.value = false
    }
  }
}

// The count on the bell is needed before anyone opens it.
watch(orgId, () => {
  tab.value = 'unread'
  void load()
}, { immediate: true })

watch(isOpen, (open) => {
  if (open) {
    void load()
  }
})

watch(tab, () => {
  void load()
})

useUserNotificationChannel(userId, (notification) => {
  if (notification.organizationId !== orgId.value) {
    return
  }

  unreadCount.value += 1

  if (!notifications.value.some(existing => existing.id === notification.id)) {
    notifications.value = [notification, ...notifications.value]
  }
})

async function open(notification: UserNotification): Promise<void> {
  isOpen.value = false

  if (notification.readAt === null) {
    notification.readAt = new Date().toISOString()
    unreadCount.value = Math.max(unreadCount.value - 1, 0)

    try {
      await markUserNotificationRead(notification.id)
    } catch {
      // It stays unread on the server and shows as unread again on the next load.
    }
  }

  if (notification.path !== null) {
    await router.push(notification.path)
  }
}

async function markAllRead(): Promise<void> {
  if (orgId.value === null) {
    return
  }

  const readAt = new Date().toISOString()
  notifications.value = tab.value === 'unread'
    ? []
    : notifications.value.map(notification => ({ ...notification, readAt: notification.readAt ?? readAt }))
  unreadCount.value = 0

  try {
    await markAllUserNotificationsRead(orgId.value)
  } catch {
    void load()
  }
}
</script>

<template>
  <Popover v-model:open="isOpen">
    <PopoverTrigger as-child>
      <Button
        variant="outline"
        size="icon"
        class="relative size-8 shrink-0"
        :aria-label="triggerLabel"
        data-testid="notification-bell"
      >
        <BellIcon class="size-4" aria-hidden="true" />
        <span
          v-if="unreadCount > 0"
          class="absolute -right-1.5 -top-1.5 flex h-4 min-w-4 items-center justify-center rounded-full bg-primary px-1 text-[10px] font-semibold leading-none text-primary-foreground"
          aria-hidden="true"
          data-testid="notification-count"
        >
          {{ badgeLabel }}
        </span>
      </Button>
    </PopoverTrigger>

    <PopoverContent align="end" class="w-[22rem] p-0" data-testid="notification-panel">
      <div class="flex items-center justify-between gap-2 border-b px-3 py-2">
        <Tabs v-model="tab">
          <TabsList class="h-8">
            <TabsTrigger value="unread" class="px-2 text-xs">
              Unread{{ unreadCount > 0 ? ` ${unreadCount}` : '' }}
            </TabsTrigger>
            <TabsTrigger value="all" class="px-2 text-xs">
              All
            </TabsTrigger>
          </TabsList>
        </Tabs>
        <button
          v-if="unreadCount > 0"
          type="button"
          class="rounded-sm text-xs text-primary hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
          data-testid="notification-mark-all"
          @click="markAllRead"
        >
          Mark all as read
        </button>
      </div>

      <div class="max-h-[26rem] overflow-y-auto">
        <div v-if="isLoading && notifications.length === 0" class="space-y-3 p-3" aria-busy="true">
          <Skeleton class="h-4 w-3/4" />
          <Skeleton class="h-3 w-full" />
          <Skeleton class="h-4 w-2/3" />
          <Skeleton class="h-3 w-5/6" />
        </div>

        <div v-else-if="hasLoadError && notifications.length === 0" class="space-y-2 p-4 text-sm">
          <p class="text-muted-foreground">
            Notifications could not be loaded.
          </p>
          <button type="button" class="text-primary hover:underline" @click="load()">
            Try again
          </button>
        </div>

        <p
          v-else-if="notifications.length === 0"
          class="p-4 text-sm text-muted-foreground"
          data-testid="notification-empty"
        >
          {{ tab === 'unread'
            ? 'No unread notifications.'
            : 'Nothing yet. Failed deploys, rollbacks and failed backups appear here.' }}
        </p>

        <ul v-else class="divide-y">
          <li v-for="notification in notifications" :key="notification.id">
            <button
              type="button"
              class="flex w-full gap-2.5 px-3 py-2.5 text-left text-sm transition-colors hover:bg-muted/50 focus-visible:bg-muted/50 focus-visible:outline-none"
              :data-testid="`notification-${notification.id}`"
              @click="open(notification)"
            >
              <span
                class="mt-1.5 size-1.5 shrink-0 rounded-full"
                :class="notification.readAt === null ? 'bg-primary' : 'bg-transparent'"
                aria-hidden="true"
              />
              <span class="min-w-0 flex-1">
                <span
                  class="block truncate"
                  :class="notification.readAt === null ? 'font-semibold' : 'font-normal'"
                >
                  {{ notification.title }}
                  <span v-if="notification.readAt === null" class="sr-only">(unread)</span>
                </span>
                <span v-if="notification.summary" class="mt-0.5 line-clamp-2 block text-muted-foreground">
                  {{ notification.summary }}
                </span>
                <span class="mt-0.5 block text-xs text-muted-foreground">
                  {{ formatRelativeTime(notification.createdAt) }}
                </span>
              </span>
            </button>
          </li>
        </ul>

        <div v-if="hasMore" class="border-t p-2 text-center">
          <Button variant="ghost" size="sm" :disabled="isLoadingMore" @click="load({ append: true })">
            {{ isLoadingMore ? 'Loading…' : 'Show more' }}
          </Button>
        </div>
      </div>
    </PopoverContent>
  </Popover>
</template>
