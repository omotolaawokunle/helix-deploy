<script setup lang="ts">
import { computed, ref, useTemplateRef, watch } from 'vue'
import { toast } from 'vue-sonner'
import { Button } from '@/components/ui/button'
import { Label } from '@/components/ui/label'
import {
  Sheet,
  SheetBody,
  SheetContent,
  SheetDescription,
  SheetFooter,
  SheetHeader,
  SheetTitle,
} from '@/components/ui/sheet'
import { Skeleton } from '@/components/ui/skeleton'
import { Textarea } from '@/components/ui/textarea'
import { fetchEnvVarValues, saveEnvVarChanges } from '@/features/sites/api'
import { apiErrorReason, toastApiError } from '@/lib/api-error'
import { formatEnvText, parseEnvText } from '@/lib/parseEnv'
import type { EnvVarListItem } from '@/types'

interface Props {
  siteId: string
  envVars: EnvVarListItem[]
  /**
   * Both update the variables that exist and add the ones that do not.
   * edit: starts with every variable, and deletes the ones that are taken out.
   * import: starts empty, and deletes nothing.
   */
  mode: 'edit' | 'import'
}

const props = defineProps<Props>()
const open = defineModel<boolean>('open', { required: true })
const emit = defineEmits<{ saved: [] }>()

const text = ref('')
const originalText = ref('')
/** The values when the editor was opened. Null while they are loading, or when that failed. */
const originalValues = ref<Map<string, string> | null>(null)
const loadError = ref<string | null>(null)
const isSaving = ref(false)
const isAskingToDiscard = ref(false)
const editor = useTemplateRef<HTMLElement>('editor')

let loadNumber = 0

const isEditing = computed((): boolean => props.mode === 'edit')
const isReady = computed((): boolean => !isEditing.value || originalValues.value !== null)
const isDirty = computed((): boolean => text.value !== originalText.value)

const linkedKeys = computed((): string[] => props.envVars.filter(item => item.isReference).map(item => item.key))

const parsed = computed(() => parseEnvText(text.value))

const problems = computed(() => {
  if (!isEditing.value) {
    return parsed.value.problems
  }

  const linked = parsed.value.entries
    .filter(entry => linkedKeys.value.includes(entry.key))
    .map(entry => ({
      line: entry.line,
      message: `${entry.key} is linked to a server credential. To type a value here, delete the linked variable first.`,
    }))

  return [...parsed.value.problems, ...linked].sort((a, b) => a.line - b.line)
})

/** Linked variables in a pasted file. Their link stays, and the pasted value is not used. */
const keptLinks = computed((): string[] => isEditing.value
  ? []
  : parsed.value.entries.map(entry => entry.key).filter(key => linkedKeys.value.includes(key)))

const changes = computed(() => {
  const entries = parsed.value.entries.filter(entry => !linkedKeys.value.includes(entry.key))
  const known = isEditing.value
    ? new Set(originalValues.value?.keys())
    : new Set(props.envVars.map(item => item.key))
  const present = new Set(entries.map(entry => entry.key))

  return {
    added: entries.filter(entry => !known.has(entry.key)),
    // An import does not read the current values. The API leaves out what is already the same.
    changed: entries.filter(entry => known.has(entry.key)
      && (!isEditing.value || originalValues.value?.get(entry.key) !== entry.value)),
    removed: isEditing.value ? [...known].filter(key => !present.has(key)) : [],
  }
})

const summary = computed(() => [
  { id: 'added', label: 'Add', keys: changes.value.added.map(entry => entry.key) },
  { id: 'changed', label: isEditing.value ? 'Change' : 'Replace', keys: changes.value.changed.map(entry => entry.key) },
  { id: 'removed', label: 'Delete', keys: changes.value.removed },
].filter(group => group.keys.length > 0))

const removedCount = computed((): number => changes.value.removed.length)

const saveLabel = computed((): string => {
  if (isSaving.value) {
    return 'Saving…'
  }

  if (!isEditing.value) {
    return 'Import'
  }

  return removedCount.value > 0 && problems.value.length === 0
    ? `Save and delete ${removedCount.value}`
    : 'Save changes'
})

const canSave = computed((): boolean => isReady.value
  && !isSaving.value
  && problems.value.length === 0
  && summary.value.length > 0)

watch(open, (isOpen) => {
  reset()

  if (isOpen && isEditing.value) {
    void load()
  }
}, { immediate: true })

/** Also takes the values out of memory when the sheet closes. */
function reset(): void {
  loadNumber++
  text.value = ''
  originalText.value = ''
  originalValues.value = null
  loadError.value = null
  isAskingToDiscard.value = false
}

async function load(): Promise<void> {
  const number = ++loadNumber
  loadError.value = null

  try {
    const variables = await fetchEnvVarValues(props.siteId)

    if (number !== loadNumber) {
      return
    }

    originalValues.value = new Map(variables.map(variable => [variable.key, variable.value]))
    originalText.value = formatEnvText(variables)
    text.value = originalText.value
  } catch (error) {
    if (number === loadNumber) {
      loadError.value = apiErrorReason(error) ?? 'Try again in a moment.'
    }
  }
}

function handleOpenChange(isOpen: boolean): void {
  if (isOpen || isSaving.value) {
    return
  }

  if (isDirty.value) {
    isAskingToDiscard.value = true

    return
  }

  open.value = false
}

function goToLine(line: number): void {
  const textarea = editor.value?.querySelector('textarea')

  if (textarea === null || textarea === undefined) {
    return
  }

  const lines = textarea.value.split('\n')
  const start = lines.slice(0, line - 1).reduce((total, current) => total + current.length + 1, 0)

  textarea.focus()
  textarea.setSelectionRange(start, start + (lines[line - 1]?.length ?? 0))
  textarea.scrollTop = Math.max(0, (textarea.scrollHeight / lines.length) * (line - 3))
}

async function save(): Promise<void> {
  if (!canSave.value) {
    return
  }

  isSaving.value = true

  try {
    const result = await saveEnvVarChanges(props.siteId, {
      set: [...changes.value.added, ...changes.value.changed].map(({ key, value }) => ({ key, value })),
      delete: changes.value.removed,
    })
    const count = result.created.length + result.updated.length + result.deleted.length

    if (count === 0) {
      toast.success('Nothing to change. The variables already have these values.')
    } else {
      toast.success(`${countOf(count)} saved.`, {
        description: 'The server gets them with the next deployment, or when you choose Push to server.',
      })
    }

    open.value = false
    emit('saved')
  } catch (error) {
    toastApiError('Nothing was saved.', error)
  } finally {
    isSaving.value = false
  }
}

function countOf(count: number): string {
  return `${count} variable${count === 1 ? '' : 's'}`
}
</script>

<template>
  <Sheet :open="open" @update:open="handleOpenChange">
    <SheetContent
      side="right"
      class="data-[side=right]:w-full data-[side=right]:sm:max-w-2xl"
      data-testid="env-var-bulk-sheet"
    >
      <SheetHeader>
        <SheetTitle>{{ isEditing ? 'Edit all variables' : 'Bulk import' }}</SheetTitle>
        <SheetDescription>
          {{ isEditing
            ? 'Variables that exist are updated, and new ones are added. A variable that you take out is deleted. Comments are not saved.'
            : 'Paste the contents of a .env file. New variables are added, and variables with the same name get the pasted value. Nothing is deleted.' }}
        </SheetDescription>
      </SheetHeader>

      <SheetBody class="flex flex-col gap-4">
        <div v-if="loadError !== null" class="space-y-3" role="alert">
          <p class="text-sm text-destructive">
            The values could not be loaded. {{ loadError }}
          </p>
          <Button type="button" variant="outline" size="sm" @click="load">
            Try again
          </Button>
        </div>

        <div v-else-if="!isReady" class="space-y-3" role="status" aria-label="Loading values">
          <Skeleton v-for="width in ['w-2/3', 'w-1/2', 'w-3/4', 'w-2/5']" :key="width" class="h-4" :class="width" />
        </div>

        <template v-else>
          <div ref="editor" class="flex min-h-64 flex-1 flex-col">
            <Label for="env-var-bulk-text" class="sr-only">Variables</Label>
            <Textarea
              id="env-var-bulk-text"
              v-model="text"
              class="flex-1 resize-none overflow-auto whitespace-pre font-mono leading-6 [field-sizing:fixed]"
              placeholder="APP_ENV=production&#10;APP_KEY=base64:..."
              wrap="off"
              spellcheck="false"
              autocapitalize="off"
              autocomplete="off"
              autocorrect="off"
              :disabled="isSaving"
              :aria-invalid="problems.length > 0"
              aria-describedby="env-var-bulk-review"
              data-testid="env-var-bulk-text"
            />
          </div>

          <div id="env-var-bulk-review" class="max-h-[40%] shrink-0 space-y-3 overflow-y-auto" aria-live="polite">
            <ul v-if="problems.length > 0" class="space-y-1" data-testid="env-var-bulk-problems">
              <li v-for="problem in problems" :key="problem.line" class="flex items-baseline gap-2 text-sm">
                <button
                  type="button"
                  class="shrink-0 rounded-sm font-medium text-destructive underline underline-offset-4 outline-none focus-visible:ring-2 focus-visible:ring-ring"
                  @click="goToLine(problem.line)"
                >
                  Line {{ problem.line }}
                </button>
                <span class="min-w-0 break-words">{{ problem.message }}</span>
              </li>
            </ul>

            <dl
              v-else-if="summary.length > 0"
              class="grid grid-cols-[auto_minmax(0,1fr)] gap-x-4 gap-y-2 text-sm"
              data-testid="env-var-bulk-summary"
            >
              <template v-for="group in summary" :key="group.id">
                <dt :class="group.id === 'removed' ? 'text-destructive' : 'text-muted-foreground'">
                  {{ group.label }} {{ group.keys.length }}
                </dt>
                <dd class="break-words font-mono">
                  {{ group.keys.join(', ') }}
                </dd>
              </template>
            </dl>

            <p v-else-if="isEditing" class="text-sm text-muted-foreground">
              No changes yet.
            </p>

            <p v-if="isEditing && linkedKeys.length > 0" class="text-sm text-muted-foreground">
              Not shown, because the value comes from a server credential:
              <span class="break-words font-mono">{{ linkedKeys.join(', ') }}</span>
            </p>
            <p v-if="keptLinks.length > 0" class="text-sm text-muted-foreground">
              Stays linked to a server credential, so the pasted value is not used:
              <span class="break-words font-mono">{{ keptLinks.join(', ') }}</span>
            </p>
          </div>
        </template>
      </SheetBody>

      <SheetFooter v-if="isAskingToDiscard" class="sm:items-center" data-testid="env-var-bulk-discard">
        <p class="text-sm sm:mr-auto" role="alert">
          Your changes are not saved.
        </p>
        <Button type="button" variant="outline" @click="isAskingToDiscard = false">
          Keep editing
        </Button>
        <Button type="button" variant="destructive" @click="open = false">
          Discard changes
        </Button>
      </SheetFooter>

      <SheetFooter v-else>
        <Button type="button" variant="outline" :disabled="isSaving" @click="handleOpenChange(false)">
          Cancel
        </Button>
        <Button type="button" :disabled="!canSave" data-testid="env-var-bulk-save" @click="save">
          {{ saveLabel }}
        </Button>
      </SheetFooter>
    </SheetContent>
  </Sheet>
</template>
