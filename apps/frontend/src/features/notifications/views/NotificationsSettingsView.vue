<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { BellIcon, PlusIcon } from '@lucide/vue'
import { toast } from 'vue-sonner'
import ConfirmDestructiveDialog from '@/components/common/ConfirmDestructiveDialog.vue'
import EmptyState from '@/components/common/EmptyState.vue'
import LoadErrorPanel from '@/components/common/LoadErrorPanel.vue'
import PageHeader from '@/components/layout/PageHeader.vue'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Skeleton } from '@/components/ui/skeleton'
import { useActiveOrg } from '@/composables/useActiveOrg'
import { useAuthStore } from '@/features/auth/stores/useAuthStore'
import {
  deleteNotificationChannel,
  fetchNotificationChannels,
  testNotificationChannel,
} from '@/features/notifications/api'
import NotificationChannelSheet from '@/features/notifications/components/NotificationChannelSheet.vue'
import { notificationEventLabel } from '@/features/notifications/types'
import type { NotificationChannel } from '@/features/notifications/types'
import { describeApiError, toastApiError } from '@/lib/api-error'

const authStore = useAuthStore()
const { orgId } = useActiveOrg()

const channels = ref<NotificationChannel[]>([])
const isLoading = ref(true)
const loadError = ref<string | null>(null)
const isSheetOpen = ref(false)
const editingChannel = ref<NotificationChannel | null>(null)
const deletingChannel = ref<NotificationChannel | null>(null)
const testingChannelId = ref<string | null>(null)

const canManage = computed(() => authStore.isAdmin)

async function loadChannels(): Promise<void> {
  const activeOrgId = orgId.value

  if (activeOrgId === null) {
    return
  }

  isLoading.value = true
  loadError.value = null

  try {
    channels.value = await fetchNotificationChannels(activeOrgId)
  } catch (error) {
    loadError.value = describeApiError(error, 'Unable to load notification channels.')
  } finally {
    isLoading.value = false
  }
}

function openSheet(channel: NotificationChannel | null): void {
  editingChannel.value = channel
  isSheetOpen.value = true
}

function handleSaved(saved: NotificationChannel): void {
  const others = channels.value.filter(channel => channel.id !== saved.id)
  channels.value = [...others, saved].sort((left, right) => left.name.localeCompare(right.name))
  toast.success('Notification channel saved.')
}

async function handleTest(channel: NotificationChannel): Promise<void> {
  testingChannelId.value = channel.id

  try {
    const result = await testNotificationChannel(channel.id)

    if (result.delivered) {
      toast.success(result.message)
    } else {
      toast.warning('Email is not set up', { description: result.message, duration: 10000 })
    }
  } catch (error) {
    toastApiError('Unable to send a test email.', error)
  } finally {
    testingChannelId.value = null
  }
}

async function handleDelete(): Promise<void> {
  const channel = deletingChannel.value

  if (channel === null) {
    return
  }

  try {
    await deleteNotificationChannel(channel.id)
    channels.value = channels.value.filter(entry => entry.id !== channel.id)
    toast.success('Notification channel deleted.')
  } catch (error) {
    toastApiError('Unable to delete the channel.', error)
  } finally {
    deletingChannel.value = null
  }
}

watch(orgId, () => void loadChannels(), { immediate: true })
</script>

<template>
  <div class="space-y-8">
    <PageHeader
      title="Notifications"
      description="Who hears about deploys and failed backups. Channels cover everything in this organization."
    >
      <template v-if="canManage && channels.length > 0" #actions>
        <Button type="button" @click="openSheet(null)">
          <PlusIcon class="mr-2 size-4" aria-hidden="true" />
          Add email channel
        </Button>
      </template>
    </PageHeader>

    <Skeleton v-if="isLoading" class="h-32 w-full rounded-lg" />

    <LoadErrorPanel v-else-if="loadError !== null" :message="loadError" @retry="loadChannels()" />

    <EmptyState
      v-else-if="channels.length === 0 && canManage"
      :icon="BellIcon"
      title="Nobody is notified yet"
      description="Add an email channel to hear when a deploy or backup fails, or a site is rolled back."
      data-testid="notifications-empty"
      @action="openSheet(null)"
    >
      <PlusIcon class="mr-2 size-4" aria-hidden="true" />
      Add email channel
    </EmptyState>
    <EmptyState
      v-else-if="channels.length === 0"
      :icon="BellIcon"
      title="Nobody is notified yet"
      description="Ask an owner or admin to add an email channel."
    />

    <ul v-else class="panel divide-y" data-testid="notification-channels">
      <li
        v-for="channel in channels"
        :key="channel.id"
        class="flex flex-col gap-4 p-5 sm:flex-row sm:items-start sm:justify-between"
      >
        <div class="min-w-0 space-y-1">
          <div class="flex flex-wrap items-center gap-2">
            <h2 class="font-medium">
              {{ channel.name }}
            </h2>
            <Badge v-if="!channel.enabled" variant="outline">
              Off
            </Badge>
          </div>
          <p class="break-words text-sm text-muted-foreground">
            {{ channel.recipients.join(', ') }}
          </p>
          <p class="text-sm text-muted-foreground">
            {{ channel.events.map(notificationEventLabel).join(' · ') }}
          </p>
        </div>
        <div v-if="canManage" class="flex shrink-0 gap-2">
          <Button
            type="button"
            size="sm"
            variant="outline"
            :disabled="testingChannelId !== null"
            :aria-label="`Send a test email to ${channel.name}`"
            data-testid="test-channel"
            @click="handleTest(channel)"
          >
            {{ testingChannelId === channel.id ? 'Sending…' : 'Send test' }}
          </Button>
          <Button
            type="button"
            size="sm"
            variant="outline"
            :aria-label="`Edit ${channel.name}`"
            @click="openSheet(channel)"
          >
            Edit
          </Button>
          <Button
            type="button"
            size="sm"
            variant="ghost"
            :aria-label="`Delete ${channel.name}`"
            @click="deletingChannel = channel"
          >
            Delete
          </Button>
        </div>
      </li>
    </ul>

    <NotificationChannelSheet
      v-if="orgId !== null"
      v-model:open="isSheetOpen"
      :organization-id="orgId"
      :channel="editingChannel"
      :default-recipient="authStore.user?.email ?? ''"
      @saved="handleSaved"
    />

    <ConfirmDestructiveDialog
      v-if="deletingChannel !== null"
      :open="true"
      title="Delete notification channel"
      :description="`${deletingChannel.recipients.length === 1 ? '1 address' : `${deletingChannel.recipients.length} addresses`} will stop receiving these emails.`"
      :confirm-text="deletingChannel.name"
      confirm-button-label="Delete channel"
      @update:open="(value) => { if (!value) deletingChannel = null }"
      @confirm="handleDelete"
    />
  </div>
</template>
