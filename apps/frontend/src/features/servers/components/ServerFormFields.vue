<script setup lang="ts">
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from '@/components/ui/select'
import { Textarea } from '@/components/ui/textarea'
import type { ServerAuthMethod } from '@/features/servers/types'
import type { ServerProvider } from '@/types'

interface ProviderOption {
  value: ServerProvider
  label: string
}

interface Props {
  hostname: string
  ipAddress: string
  sshPort: number
  sshUser: string
  provider: ServerProvider
  projectId?: string
  environmentId?: string
  authMethod: ServerAuthMethod
  /** Whether to ask if HelixDeploy will provision the server. Only for the agent. */
  canProvision: boolean
  willProvision: boolean
  privateKey: string
  tags: string
  projects: Array<{ id: string; name: string }>
  environments: Array<{ id: string; name: string }>
  providerOptions: ProviderOption[]
}

defineProps<Props>()

const emit = defineEmits<{
  'update:hostname': [value: string]
  'update:ipAddress': [value: string]
  'update:sshPort': [value: number]
  'update:sshUser': [value: string]
  'update:provider': [value: ServerProvider]
  'update:projectId': [value: string | undefined]
  'update:environmentId': [value: string | undefined]
  'update:authMethod': [value: ServerAuthMethod]
  'update:willProvision': [value: boolean]
  'update:privateKey': [value: string]
  'update:tags': [value: string]
}>()
</script>

<template>
  <div class="space-y-4">
    <div class="space-y-2">
      <Label for="hostname">Hostname</Label>
      <Input
        id="hostname"
        :model-value="hostname"
        placeholder="web-01.example.com"
        @update:model-value="emit('update:hostname', String($event))"
      />
    </div>

    <div class="space-y-2">
      <Label for="ip-address">IP address</Label>
      <Input
        id="ip-address"
        :model-value="ipAddress"
        placeholder="203.0.113.10"
        @update:model-value="emit('update:ipAddress', String($event))"
      />
    </div>

    <div v-if="authMethod !== 'agent'" class="grid grid-cols-2 gap-4">
      <div class="space-y-2">
        <Label for="ssh-port">SSH port</Label>
        <Input
          id="ssh-port"
          type="number"
          :model-value="String(sshPort)"
          @update:model-value="emit('update:sshPort', Number($event))"
        />
      </div>
      <div class="space-y-2">
        <Label for="ssh-user">SSH user</Label>
        <Input
          id="ssh-user"
          :model-value="sshUser"
          @update:model-value="emit('update:sshUser', String($event))"
        />
      </div>
    </div>

    <div class="space-y-2">
      <Label>Provider</Label>
      <Select
        :model-value="provider"
        @update:model-value="emit('update:provider', $event as ServerProvider)"
      >
        <SelectTrigger>
          <SelectValue placeholder="Select provider" />
        </SelectTrigger>
        <SelectContent>
          <SelectItem
            v-for="option in providerOptions"
            :key="option.value"
            :value="option.value"
          >
            {{ option.label }}
          </SelectItem>
        </SelectContent>
      </Select>
    </div>

    <div v-if="projects.length > 0" class="space-y-2">
      <Label>Project (optional)</Label>
      <Select
        :model-value="projectId ?? 'none'"
        @update:model-value="emit('update:projectId', $event === 'none' ? undefined : String($event))"
      >
        <SelectTrigger>
          <SelectValue placeholder="No project" />
        </SelectTrigger>
        <SelectContent>
          <SelectItem value="none">
            No project
          </SelectItem>
          <SelectItem
            v-for="project in projects"
            :key="project.id"
            :value="project.id"
          >
            {{ project.name }}
          </SelectItem>
        </SelectContent>
      </Select>
    </div>

    <div class="space-y-2">
      <Label for="server-tags">Tags (optional)</Label>
      <Input
        id="server-tags"
        :model-value="tags"
        placeholder="production, web, eu-west"
        @update:model-value="emit('update:tags', String($event))"
      />
      <p class="text-xs text-muted-foreground">
        Comma-separated labels for filtering servers.
      </p>
    </div>

    <div v-if="environments.length > 0" class="space-y-2">
      <Label>Environment (optional)</Label>
      <Select
        :model-value="environmentId ?? 'none'"
        @update:model-value="emit('update:environmentId', $event === 'none' ? undefined : String($event))"
      >
        <SelectTrigger>
          <SelectValue placeholder="No environment" />
        </SelectTrigger>
        <SelectContent>
          <SelectItem value="none">
            No environment
          </SelectItem>
          <SelectItem
            v-for="environment in environments"
            :key="environment.id"
            :value="environment.id"
          >
            {{ environment.name }}
          </SelectItem>
        </SelectContent>
      </Select>
    </div>

    <div class="space-y-3">
      <Label>Authentication</Label>
      <div
        class="flex flex-col gap-2"
        role="group"
        aria-label="Authentication method"
      >
        <Button
          type="button"
          class="h-auto min-h-10 w-full justify-start whitespace-normal px-3 py-2.5 text-left text-sm"
          :variant="authMethod === 'generate' ? 'default' : 'outline'"
          @click="emit('update:authMethod', 'generate')"
        >
          <span>
            <span class="block font-medium">Generate SSH key pair</span>
            <span class="mt-0.5 block text-xs font-normal opacity-80">
              HelixDeploy creates the key; you add the public key to the server after registering
            </span>
          </span>
        </Button>
        <Button
          type="button"
          class="h-auto min-h-10 w-full justify-start whitespace-normal px-3 py-2.5 text-left text-sm"
          :variant="authMethod === 'import' ? 'default' : 'outline'"
          @click="emit('update:authMethod', 'import')"
        >
          <span>
            <span class="block font-medium">Use existing private key</span>
            <span class="mt-0.5 block text-xs font-normal opacity-80">
              Paste a private key HelixDeploy already has access to on the server
            </span>
          </span>
        </Button>
        <Button
          type="button"
          class="h-auto min-h-10 w-full justify-start whitespace-normal px-3 py-2.5 text-left text-sm"
          :variant="authMethod === 'agent' ? 'default' : 'outline'"
          data-testid="auth-method-agent"
          @click="emit('update:authMethod', 'agent')"
        >
          <span>
            <span class="block font-medium">Install the HelixDeploy agent</span>
            <span class="mt-0.5 block text-xs font-normal opacity-80">
              The server connects to HelixDeploy itself, without SSH or a stored key
            </span>
          </span>
        </Button>
      </div>
      <p
        v-if="authMethod === 'generate'"
        class="text-xs text-muted-foreground"
      >
        After you register, a sheet will show the public key to add to
        <span class="font-mono">{{ sshUser }}</span>@your-server:~/.ssh/authorized_keys.
        The server stays in Connecting until the key is in place.
      </p>
    </div>

    <template v-if="authMethod === 'agent'">
      <label v-if="canProvision" class="flex items-start gap-3 text-sm">
        <input
          type="checkbox"
          class="mt-0.5 rounded border-input"
          :checked="willProvision"
          data-testid="agent-will-provision"
          @change="emit('update:willProvision', ($event.target as HTMLInputElement).checked)"
        >
        <span>
          <span class="block font-medium">HelixDeploy will provision this server</span>
          <span class="text-xs text-muted-foreground">
            The agent may then run commands as root, which installing Nginx, PHP and other services needs.
          </span>
        </span>
      </label>

      <div v-if="!canProvision || !willProvision" class="space-y-2">
        <Label for="agent-user">Run commands as</Label>
        <Input
          id="agent-user"
          :model-value="sshUser"
          @update:model-value="emit('update:sshUser', String($event))"
        />
        <p class="text-xs text-muted-foreground">
          A user that exists on the server already.
        </p>
      </div>

      <p class="text-xs text-muted-foreground">
        After you register, a sheet will show a command to run on the server.
        The server stays in Connecting until the agent is installed.
      </p>
    </template>

    <div v-if="authMethod === 'import'" class="space-y-2">
      <Label for="private-key">Private key</Label>
      <Textarea
        id="private-key"
        :model-value="privateKey"
        class="font-mono text-xs"
        :rows="6"
        placeholder="-----BEGIN OPENSSH PRIVATE KEY-----"
        @update:model-value="emit('update:privateKey', String($event))"
      />
    </div>
  </div>
</template>
