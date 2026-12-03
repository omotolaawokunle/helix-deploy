<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { toast } from 'vue-sonner'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import DatabaseFormSheet from '@/features/databases/components/DatabaseFormSheet.vue'
import { createDatabase, createDatabaseUser } from '@/features/databases/managementApi'
import { DATABASE_ENGINE_LABELS } from '@/features/databases/managementTypes'
import type { DatabaseEngine } from '@/features/databases/types'
import { extractApiErrorMessage } from '@/lib/api-error'

interface Props {
  open: boolean
  serverId: string
  engine: DatabaseEngine
  /** "user" adds a login to a database that already exists. */
  kind: 'database' | 'user'
  databases: string[]
  /** The database that is open, as a first choice for a new user. */
  database?: string | null
}

const props = defineProps<Props>()
const emit = defineEmits<{ 'update:open': [value: boolean]; queued: [] }>()

const database = ref('')
const username = ref('')
const withUser = ref(true)
const isSubmitting = ref(false)
const error = ref<string | null>(null)

const needsUser = computed(() => props.kind === 'user' || withUser.value)
const canSubmit = computed(() => database.value.trim() !== '' && (!needsUser.value || username.value.trim() !== ''))

watch(() => props.open, (isOpen) => {
  if (isOpen) {
    database.value = props.kind === 'user' ? props.database ?? '' : ''
    username.value = ''
    withUser.value = true
    error.value = null
  }
})

async function submit(): Promise<void> {
  isSubmitting.value = true
  error.value = null

  try {
    if (props.kind === 'user') {
      await createDatabaseUser(props.serverId, {
        engine: props.engine,
        username: username.value.trim(),
        database: database.value.trim(),
      })
    } else {
      await createDatabase(props.serverId, {
        engine: props.engine,
        name: database.value.trim(),
        ...(withUser.value ? { username: username.value.trim() } : {}),
      })
    }

    toast.success(props.kind === 'user' ? 'Creating the user.' : 'Creating the database.')
    emit('update:open', false)
    emit('queued')
  } catch (exception) {
    error.value = extractApiErrorMessage(exception, 'Unable to start.')
  } finally {
    isSubmitting.value = false
  }
}
</script>

<template>
  <DatabaseFormSheet
    :open="open"
    :title="kind === 'user' ? 'Add user' : 'Create database'"
    :description="`${DATABASE_ENGINE_LABELS[engine]} on this server.`"
    :submit-label="kind === 'user' ? 'Add user' : 'Create database'"
    :can-submit="canSubmit"
    :is-submitting="isSubmitting"
    :error="error"
    @update:open="(value) => emit('update:open', value)"
    @submit="submit"
  >
    <div class="space-y-2">
      <Label for="database-name">{{ kind === 'user' ? 'Database' : 'Name' }}</Label>
      <Input
        id="database-name"
        v-model="database"
        class="font-mono"
        autocomplete="off"
        spellcheck="false"
        :list="kind === 'user' ? 'known-databases' : undefined"
      />
      <datalist v-if="kind === 'user'" id="known-databases">
        <option v-for="name in databases" :key="name" :value="name" />
      </datalist>
      <p v-else class="text-sm text-muted-foreground">
        Lowercase letters, digits and underscores.
      </p>
    </div>

    <div v-if="kind === 'database'" class="flex items-start gap-3">
      <input
        id="database-with-user"
        v-model="withUser"
        type="checkbox"
        class="mt-0.5 rounded border-input"
      >
      <div>
        <Label for="database-with-user">Create a user for it</Label>
        <p class="mt-1 text-sm text-muted-foreground">
          The user can only reach this database. Use it in the site's environment variables.
        </p>
      </div>
    </div>

    <div v-if="needsUser" class="space-y-2">
      <Label for="database-username">Username</Label>
      <Input
        id="database-username"
        v-model="username"
        class="font-mono"
        maxlength="32"
        autocomplete="off"
        spellcheck="false"
      />
      <p class="text-sm text-muted-foreground">
        A password is generated. Find it under Users when the job is done.
      </p>
    </div>
  </DatabaseFormSheet>
</template>
