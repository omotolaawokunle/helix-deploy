<script setup lang="ts">
import { computed, onUnmounted, ref, watch } from 'vue'
import { useClipboard } from '@vueuse/core'
import { AlertTriangleIcon, CheckIcon, CircleCheckIcon, CopyIcon, LoaderCircleIcon } from '@lucide/vue'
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
import { createAgentInstallation, fetchServer, testServerConnection } from '@/features/servers/api'
import type { AgentInstallation } from '@/features/servers/types'
import { extractApiErrorMessage } from '@/lib/api-error'
import { ServerStatus, type Server } from '@/types'

const POLL_INTERVAL_MS = 3000

type InstallState = 'waiting' | 'expired' | 'checking' | 'connected' | 'failed'

interface Props {
  open: boolean
  /** The server as it was when the command was created. */
  server: Server
  installation: AgentInstallation
  /** Used again when a new command is needed. */
  allowRoot: boolean
}

const props = defineProps<Props>()

const emit = defineEmits<{
  'update:open': [value: boolean]
  updated: [server: Server]
}>()

const { copy, copied } = useClipboard({ legacy: true })

const current = ref<Server>(props.server)
const activeInstallation = ref<AgentInstallation>(props.installation)
const now = ref(Date.now())
const isStatusUnavailable = ref(false)
const isBusy = ref(false)
const actionError = ref<string | null>(null)

let timer: ReturnType<typeof setTimeout> | undefined
// Goes up when the sheet closes or shows another server, so that late answers are ignored.
let session = 0

const state = computed((): InstallState => {
  const enrolledAt = current.value.agent?.enrolledAt ?? null

  // A server can have an agent already. Then the new one has another time.
  if (enrolledAt === null || enrolledAt === (props.server.agent?.enrolledAt ?? null)) {
    return now.value >= Date.parse(activeInstallation.value.expiresAt) ? 'expired' : 'waiting'
  }

  if (current.value.status === ServerStatus.Connecting) {
    return 'checking'
  }

  return current.value.status === ServerStatus.Disconnected ? 'failed' : 'connected'
})

const needsCommand = computed(() => state.value === 'waiting' || state.value === 'expired')

const expiresAtLabel = computed(() => new Date(activeInstallation.value.expiresAt).toLocaleTimeString([], {
  hour: '2-digit',
  minute: '2-digit',
}))

const statusText = computed((): { title: string; description: string } => {
  switch (state.value) {
    case 'waiting':
      return {
        title: 'Waiting for the agent…',
        description: `Run the command before ${expiresAtLabel.value}. It works once.`,
      }
    case 'expired':
      return {
        title: 'The command has expired',
        description: 'Get a new one and run that on the server.',
      }
    case 'checking':
      return {
        title: 'Agent installed. Checking the connection…',
        description: 'This takes about 10 seconds.',
      }
    case 'failed':
      return {
        title: 'The agent is installed, but HelixDeploy could not use it',
        description: 'On the server, look at "journalctl -u helix-agent". Then check the connection again.',
      }
    default:
      return {
        title: 'Connected',
        description: `${current.value.hostname} now uses the agent.`,
      }
  }
})

// The API announces the connection, but not the installation, so this asks for both.
async function poll(pollSession: number): Promise<void> {
  now.value = Date.now()

  try {
    const server = await fetchServer(props.server.id)

    if (pollSession !== session) {
      return
    }

    isStatusUnavailable.value = false
    current.value = server
    emit('updated', server)
  } catch {
    if (pollSession !== session) {
      return
    }

    isStatusUnavailable.value = true
  }

  if (state.value !== 'connected') {
    timer = setTimeout(() => void poll(pollSession), POLL_INTERVAL_MS)
  }
}

function stop(): void {
  session += 1
  clearTimeout(timer)
}

watch(
  () => [props.open, props.installation] as const,
  ([isOpen]) => {
    stop()

    if (!isOpen) {
      return
    }

    current.value = props.server
    activeInstallation.value = props.installation
    now.value = Date.now()
    isStatusUnavailable.value = false
    isBusy.value = false
    actionError.value = null

    const pollSession = session
    timer = setTimeout(() => void poll(pollSession), POLL_INTERVAL_MS)
  },
  { immediate: true },
)

onUnmounted(stop)

async function runAction(action: () => Promise<void>, fallback: string): Promise<void> {
  const actionSession = session
  isBusy.value = true
  actionError.value = null

  try {
    await action()
  } catch (error) {
    if (actionSession === session) {
      actionError.value = extractApiErrorMessage(error, fallback)
    }
  } finally {
    if (actionSession === session) {
      isBusy.value = false
    }
  }
}

function handleNewCommand(): Promise<void> {
  const actionSession = session

  return runAction(async () => {
    const installation = await createAgentInstallation(props.server.id, props.allowRoot)

    if (actionSession === session) {
      activeInstallation.value = installation
      now.value = Date.now()
    }
  }, 'Unable to create a new command.')
}

function handleCheckAgain(): Promise<void> {
  return runAction(
    () => testServerConnection(props.server.id),
    'Unable to check the connection.',
  )
}
</script>

<template>
  <Sheet :open="open" @update:open="emit('update:open', $event)">
    <SheetContent
      side="right"
      class="flex w-full flex-col sm:max-w-lg"
      data-testid="agent-install-sheet"
    >
      <SheetHeader>
        <SheetTitle>Install the agent</SheetTitle>
        <SheetDescription>
          <template v-if="needsCommand">
            Run this command on <span class="font-mono">{{ server.hostname }}</span>. The agent connects to HelixDeploy itself, so no SSH key is needed.
          </template>
          <template v-else>
            The command has run on <span class="font-mono">{{ server.hostname }}</span>.
          </template>
        </SheetDescription>
      </SheetHeader>

      <SheetBody class="space-y-5">
        <template v-if="needsCommand">
          <div
            class="rounded-lg border border-border bg-muted p-4"
            :class="{ 'opacity-50': state === 'expired' }"
          >
            <pre
              class="overflow-x-auto whitespace-pre-wrap break-all font-mono text-xs text-foreground"
              data-testid="agent-install-command"
            >{{ activeInstallation.command }}</pre>
          </div>

          <p class="text-sm text-muted-foreground">
            The command contains a secret that connects this server. Do not share it.
            <template v-if="allowRoot">
              It lets HelixDeploy run commands as root, which provisioning needs.
            </template>
          </p>
        </template>

        <div
          class="flex items-start gap-3 rounded-lg border px-4 py-3"
          role="status"
          aria-live="polite"
          data-testid="agent-install-status"
          :data-state="state"
        >
          <CircleCheckIcon
            v-if="state === 'connected'"
            class="mt-0.5 size-4 shrink-0 text-emerald-600 dark:text-emerald-400"
            aria-hidden="true"
          />
          <AlertTriangleIcon
            v-else-if="state === 'expired' || state === 'failed'"
            class="mt-0.5 size-4 shrink-0 text-amber-600 dark:text-amber-400"
            aria-hidden="true"
          />
          <LoaderCircleIcon
            v-else
            class="mt-0.5 size-4 shrink-0 animate-spin text-muted-foreground motion-reduce:animate-none"
            aria-hidden="true"
          />
          <div class="space-y-1 text-sm">
            <p class="font-medium">
              {{ statusText.title }}
            </p>
            <p class="text-muted-foreground">
              {{ statusText.description }}
            </p>
            <p v-if="isStatusUnavailable" class="text-muted-foreground">
              Unable to get the current status. Trying again…
            </p>
          </div>
        </div>

        <p v-if="actionError" class="text-sm text-destructive" role="alert">
          {{ actionError }}
        </p>

        <p v-if="state === 'waiting'" class="text-sm text-muted-foreground">
          You can close this and continue later. You can always get a new command on the server's page, under Connection.
        </p>
      </SheetBody>

      <SheetFooter>
        <Button
          v-if="state === 'waiting'"
          type="button"
          variant="outline"
          data-testid="agent-copy-command"
          @click="copy(activeInstallation.command)"
        >
          <CopyIcon class="mr-2 size-4" />
          {{ copied ? 'Copied!' : 'Copy command' }}
        </Button>
        <Button
          v-else-if="state === 'expired'"
          type="button"
          variant="outline"
          :disabled="isBusy"
          data-testid="agent-new-command"
          @click="handleNewCommand"
        >
          {{ isBusy ? 'Creating…' : 'Get a new command' }}
        </Button>
        <Button
          v-else-if="state === 'failed'"
          type="button"
          variant="outline"
          :disabled="isBusy"
          data-testid="agent-check-again"
          @click="handleCheckAgain"
        >
          Check again
        </Button>
        <Button type="button" @click="emit('update:open', false)">
          <CheckIcon v-if="state === 'connected'" class="mr-2 size-4" />
          {{ state === 'connected' ? 'Done' : 'Close' }}
        </Button>
      </SheetFooter>
    </SheetContent>
  </Sheet>
</template>
