<script setup lang="ts">
import { computed, ref } from 'vue'
import { toast } from 'vue-sonner'
import ConfirmDestructiveDialog from '@/components/common/ConfirmDestructiveDialog.vue'
import { Button } from '@/components/ui/button'
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog'
import { createAgentInstallation, deleteServerSshKey, revokeAgent } from '@/features/servers/api'
import type { AgentInstallation } from '@/features/servers/types'
import { extractApiErrorMessage, toastApiError } from '@/lib/api-error'
import { ManagementMode, type Server } from '@/types'

interface Props {
  server: Server
  canManage: boolean
}

const props = defineProps<Props>()

const emit = defineEmits<{
  install: [payload: { installation: AgentInstallation; allowRoot: boolean }]
  changed: []
}>()

const isInstallDialogOpen = ref(false)
const isRevokeDialogOpen = ref(false)
const isDeleteKeyDialogOpen = ref(false)
const isBusy = ref(false)
const allowRoot = ref(false)
const installError = ref<string | null>(null)

const usesAgent = computed(() => props.server.connectionType === 'agent')
const isAgentInstalled = computed(() => usesAgent.value && (props.server.agent ?? null) !== null)
const canDeleteKey = computed(() => isAgentInstalled.value && props.server.hasSshKey)

// The user that commands run as is always allowed, and only provisioning needs more.
const canChooseRoot = computed(() => (
  props.server.sshUser !== 'root' && props.server.managementMode !== ManagementMode.Observe
))

const installLabel = computed((): string => {
  if (!usesAgent.value) {
    return 'Switch to the agent'
  }

  return isAgentInstalled.value ? 'Reinstall the agent' : 'Get install command'
})

const revokeDescription = computed(() => (
  props.server.hasSshKey
    ? `HelixDeploy stops trusting the agent on ${props.server.hostname} and goes back to SSH with the stored key.`
    : `HelixDeploy stops trusting the agent on ${props.server.hostname}. There is no SSH key to go back to, so the server stays disconnected until you install the agent again.`
))

interface ConnectionRow {
  label: string
  value: string
}

function formatDate(value: string | null | undefined): string {
  return value ? new Date(value).toLocaleString() : '—'
}

const rows = computed((): ConnectionRow[] => {
  const { server } = props
  const health = server.healthStatus
  const result: ConnectionRow[] = [
    { label: 'Connects with', value: usesAgent.value ? 'Agent' : 'SSH' },
  ]

  if (!usesAgent.value) {
    result.push(
      { label: 'SSH address', value: `${server.sshUser}@${server.ipAddress}:${server.sshPort}` },
      { label: 'Fingerprint', value: health?.fingerprintVerified === true ? 'Verified' : 'Not verified' },
    )
  } else if (server.agent) {
    result.push(
      { label: 'Commands run as', value: server.sshUser },
      { label: 'Agent version', value: server.agent.version ?? '—' },
      { label: 'Installed on', value: [server.agent.hostname, server.agent.arch].filter(Boolean).join(', ') || '—' },
      { label: 'Installed at', value: formatDate(server.agent.enrolledAt) },
    )
  } else {
    result.push({ label: 'Agent', value: 'Not installed' })
  }

  if (usesAgent.value && server.hasSshKey) {
    result.push({ label: 'Old SSH key', value: 'Still stored' })
  }

  if (health?.lastCheckedAt !== undefined) {
    result.push({ label: 'Last checked', value: formatDate(health.lastCheckedAt) })
  }

  return result
})

function openInstallDialog(): void {
  allowRoot.value = props.server.sshUser === 'root'
  installError.value = null
  isInstallDialogOpen.value = true
}

async function handleCreateCommand(): Promise<void> {
  isBusy.value = true
  installError.value = null

  try {
    const installation = await createAgentInstallation(props.server.id, allowRoot.value)
    isInstallDialogOpen.value = false
    emit('install', { installation, allowRoot: allowRoot.value })
  } catch (error) {
    installError.value = extractApiErrorMessage(error, 'Unable to create the install command.')
  } finally {
    isBusy.value = false
  }
}

async function handleRevoke(): Promise<void> {
  isBusy.value = true

  try {
    await revokeAgent(props.server.id)
    toast.success('Agent revoked.', {
      description: props.server.hasSshKey ? 'Checking the SSH connection.' : undefined,
    })
    emit('changed')
  } catch (error) {
    toastApiError('Unable to revoke the agent.', error)
  } finally {
    isBusy.value = false
  }
}

async function handleDeleteKey(): Promise<void> {
  isBusy.value = true

  try {
    await deleteServerSshKey(props.server.id)
    toast.success('SSH key deleted.', {
      description: 'Also remove its public key from authorized_keys on the server.',
    })
    emit('changed')
  } catch (error) {
    toastApiError('Unable to delete the SSH key.', error)
  } finally {
    isBusy.value = false
  }
}
</script>

<template>
  <section data-testid="server-connection-panel">
    <h2 class="section-label">
      Connection
    </h2>
    <div class="panel divide-y">
      <dl class="divide-y">
        <div
          v-for="row in rows"
          :key="row.label"
          class="flex items-center justify-between gap-4 px-4 py-3"
        >
          <dt class="shrink-0 text-sm text-muted-foreground">
            {{ row.label }}
          </dt>
          <dd class="min-w-0 break-words text-right text-sm font-medium">
            {{ row.value }}
          </dd>
        </div>
      </dl>

      <div v-if="canManage" class="flex flex-wrap gap-2 px-4 py-3">
        <Button
          type="button"
          size="sm"
          :variant="usesAgent && !isAgentInstalled ? 'default' : 'outline'"
          :disabled="isBusy"
          data-testid="agent-install-button"
          @click="openInstallDialog"
        >
          {{ installLabel }}
        </Button>
        <Button
          v-if="canDeleteKey"
          type="button"
          size="sm"
          variant="outline"
          :disabled="isBusy"
          data-testid="delete-ssh-key-button"
          @click="isDeleteKeyDialogOpen = true"
        >
          Delete old SSH key
        </Button>
        <Button
          v-if="isAgentInstalled"
          type="button"
          size="sm"
          variant="destructive"
          :disabled="isBusy"
          data-testid="revoke-agent-button"
          @click="isRevokeDialogOpen = true"
        >
          Revoke agent
        </Button>
      </div>
    </div>

    <Dialog v-model:open="isInstallDialogOpen">
      <DialogContent class="sm:max-w-md">
        <DialogHeader>
          <DialogTitle>{{ installLabel }}</DialogTitle>
          <DialogDescription>
            <template v-if="!usesAgent">
              You get a command to run on the server. SSH stays in use until the agent is installed, and the stored key is kept until you delete it.
            </template>
            <template v-else>
              You get a command to run on the server. Any earlier command that was not used stops working.
            </template>
          </DialogDescription>
        </DialogHeader>

        <label v-if="canChooseRoot" class="flex items-start gap-3 text-sm">
          <input
            v-model="allowRoot"
            type="checkbox"
            class="mt-0.5 rounded border-input"
            data-testid="agent-allow-root"
          >
          <span>
            <span class="block font-medium">Allow commands as root</span>
            <span class="text-muted-foreground">
              Needed to provision this server or install services from HelixDeploy. Otherwise commands run only as {{ server.sshUser }}.
            </span>
          </span>
        </label>

        <p v-if="installError" class="text-sm text-destructive" role="alert">
          {{ installError }}
        </p>

        <DialogFooter>
          <Button type="button" variant="outline" @click="isInstallDialogOpen = false">
            Cancel
          </Button>
          <Button
            type="button"
            :disabled="isBusy"
            data-testid="agent-create-command"
            @click="handleCreateCommand"
          >
            {{ isBusy ? 'Creating…' : 'Create command' }}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>

    <ConfirmDestructiveDialog
      v-model:open="isRevokeDialogOpen"
      title="Revoke agent"
      :description="revokeDescription"
      :confirm-text="server.hostname"
      confirm-button-label="Revoke agent"
      :can-confirm="!isBusy"
      @confirm="handleRevoke"
    />

    <ConfirmDestructiveDialog
      v-model:open="isDeleteKeyDialogOpen"
      title="Delete old SSH key"
      :description="`This permanently deletes the key that HelixDeploy stores for ${server.hostname}. After that, the server cannot go back to SSH.`"
      :confirm-text="server.hostname"
      confirm-button-label="Delete SSH key"
      :can-confirm="!isBusy"
      @confirm="handleDeleteKey"
    />
  </section>
</template>
