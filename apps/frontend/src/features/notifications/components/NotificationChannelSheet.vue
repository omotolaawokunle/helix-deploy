<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Textarea } from '@/components/ui/textarea'
import {
  Sheet,
  SheetBody,
  SheetContent,
  SheetDescription,
  SheetFooter,
  SheetHeader,
  SheetTitle,
} from '@/components/ui/sheet'
import { createNotificationChannel, updateNotificationChannel } from '@/features/notifications/api'
import { NOTIFICATION_EVENTS } from '@/features/notifications/types'
import type { NotificationChannel, NotificationChannelPayload, NotificationEvent } from '@/features/notifications/types'
import { extractApiErrorMessage } from '@/lib/api-error'

interface Props {
  open: boolean
  organizationId: string
  /** Null creates a new channel. */
  channel: NotificationChannel | null
  /** Pre-filled when creating, so the common case is one click. */
  defaultRecipient?: string
}

const props = withDefaults(defineProps<Props>(), {
  defaultRecipient: '',
})

const emit = defineEmits<{
  'update:open': [value: boolean]
  saved: [channel: NotificationChannel]
}>()

const name = ref('')
const recipientsText = ref('')
const events = ref<NotificationEvent[]>([])
const enabled = ref(true)
const isSubmitting = ref(false)
const apiError = ref<string | null>(null)

const recipients = computed(() => recipientsText.value
  .split(/[\s,;]+/)
  .filter(address => address !== ''))

const canSubmit = computed(() => name.value.trim() !== ''
  && recipients.value.length > 0
  && events.value.length > 0
  && !isSubmitting.value)

watch(
  () => [props.open, props.channel] as const,
  ([isOpen, channel]) => {
    if (!isOpen) {
      return
    }

    name.value = channel?.name ?? 'Deploy emails'
    recipientsText.value = (channel?.recipients ?? [props.defaultRecipient]).join('\n')
    events.value = [...(channel?.events ?? ['deployment.failed', 'deployment.rolled_back', 'database.backup_failed'] as const)]
    enabled.value = channel?.enabled ?? true
    apiError.value = null
  },
  { immediate: true },
)

async function handleSubmit(): Promise<void> {
  if (!canSubmit.value) {
    return
  }

  isSubmitting.value = true
  apiError.value = null

  const payload: NotificationChannelPayload = {
    name: name.value.trim(),
    type: 'email',
    recipients: recipients.value,
    events: events.value,
    enabled: enabled.value,
  }

  try {
    const saved = props.channel === null
      ? await createNotificationChannel(props.organizationId, payload)
      : await updateNotificationChannel(props.channel.id, payload)

    emit('saved', saved)
    emit('update:open', false)
  } catch (error) {
    apiError.value = extractApiErrorMessage(error, 'Unable to save the channel.')
  } finally {
    isSubmitting.value = false
  }
}
</script>

<template>
  <Sheet :open="open" @update:open="(value) => emit('update:open', value)">
    <SheetContent side="right" class="flex w-full flex-col sm:max-w-lg">
      <SheetHeader>
        <SheetTitle>{{ channel === null ? 'Add email channel' : 'Edit email channel' }}</SheetTitle>
        <SheetDescription>
          Applies to every site in this organization.
        </SheetDescription>
      </SheetHeader>

      <SheetBody>
        <form id="notification-channel-form" class="space-y-6" @submit.prevent="handleSubmit">
          <p
            v-if="apiError !== null"
            class="text-sm text-destructive"
            role="alert"
            data-testid="channel-error"
          >
            {{ apiError }}
          </p>

          <div class="space-y-2">
            <Label for="channel-name">Name</Label>
            <Input id="channel-name" v-model="name" maxlength="255" />
          </div>

          <div class="space-y-2">
            <Label for="channel-recipients">Email addresses</Label>
            <Textarea
              id="channel-recipients"
              v-model="recipientsText"
              rows="4"
              aria-describedby="channel-recipients-hint"
            />
            <p id="channel-recipients-hint" class="text-sm text-muted-foreground">
              One per line, up to 20. They do not need a HelixDeploy account.
            </p>
          </div>

          <fieldset class="space-y-3">
            <legend class="text-sm font-medium">
              Send an email when
            </legend>
            <div v-for="option in NOTIFICATION_EVENTS" :key="option.value" class="flex items-start gap-3">
              <input
                :id="`channel-event-${option.value}`"
                v-model="events"
                :value="option.value"
                type="checkbox"
                class="mt-0.5 rounded border-input"
              >
              <div>
                <Label :for="`channel-event-${option.value}`">{{ option.label }}</Label>
                <p class="mt-1 text-sm text-muted-foreground">
                  {{ option.description }}
                </p>
              </div>
            </div>
          </fieldset>

          <div class="flex items-center gap-3 border-t pt-6">
            <input
              id="channel-enabled"
              v-model="enabled"
              type="checkbox"
              class="rounded border-input"
            >
            <Label for="channel-enabled">Channel is on</Label>
          </div>
        </form>
      </SheetBody>

      <SheetFooter>
        <Button type="button" variant="outline" @click="emit('update:open', false)">
          Cancel
        </Button>
        <Button
          type="submit"
          form="notification-channel-form"
          :disabled="!canSubmit"
          data-testid="save-channel"
        >
          {{ isSubmitting ? 'Saving…' : 'Save channel' }}
        </Button>
      </SheetFooter>
    </SheetContent>
  </Sheet>
</template>
