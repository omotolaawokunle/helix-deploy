<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import ProductionWarningBanner from '@/components/common/ProductionWarningBanner.vue'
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
import {
  Sheet,
  SheetBody,
  SheetContent,
  SheetDescription,
  SheetFooter,
  SheetHeader,
  SheetTitle,
} from '@/components/ui/sheet'
import BuildRunnerRuntimeWarningAlert from '@/features/build-runners/components/BuildRunnerRuntimeWarningAlert.vue'
import { evaluateBuildRunnerRuntimeCompatibility } from '@/features/build-runners/lib/buildRunnerRuntimeCompatibility'
import type { BuildRunner } from '@/features/build-runners/types'
import type { TriggerDeploymentPayload } from '@/features/deployments/types'
import type { Site } from '@/types'

interface Props {
  open: boolean
  site: Site | null
  isProduction: boolean
  isSubmitting?: boolean
  buildRunners?: BuildRunner[]
  /** Opens on this commit instead of the tip of the branch. */
  initialCommit?: string | null
}

type Revision = 'branch' | 'commit' | 'tag'

const props = withDefaults(defineProps<Props>(), {
  isSubmitting: false,
  buildRunners: () => [],
  initialCommit: null,
})

const emit = defineEmits<{
  'update:open': [value: boolean]
  submit: [payload: TriggerDeploymentPayload]
}>()

const revision = ref<Revision>('branch')
const branch = ref('')
const commit = ref('')
const tag = ref('')
const productionConfirmed = ref(false)

const isCommitValid = computed(() => /^[0-9a-f]{7,40}$/i.test(commit.value.trim()))

const isRevisionComplete = computed(() => {
  if (revision.value === 'commit') {
    return isCommitValid.value
  }

  return (revision.value === 'tag' ? tag.value : branch.value).trim() !== ''
})

const canSubmit = computed(() => {
  if (props.isSubmitting || !isRevisionComplete.value) {
    return false
  }

  if (props.isProduction) {
    return productionConfirmed.value
  }

  return true
})

const buildRunnerRuntimeWarning = computed(() => {
  if (props.site === null) {
    return null
  }

  return evaluateBuildRunnerRuntimeCompatibility({
    siteRuntime: props.site.runtime,
    siteProjectId: props.site.projectId,
    buildStrategy: props.site.buildStrategy,
    buildRunnerId: props.site.buildRunnerId,
    buildRunners: props.buildRunners,
  })
})

watch(
  () => props.open,
  (isOpen) => {
    if (isOpen && props.site !== null) {
      revision.value = props.initialCommit === null ? 'branch' : 'commit'
      branch.value = props.site.deployBranch
      commit.value = props.initialCommit ?? ''
      tag.value = ''
      productionConfirmed.value = false
    }
  },
  { immediate: true },
)

function handleOpenChange(value: boolean): void {
  emit('update:open', value)
}

function handleSubmit(): void {
  if (!canSubmit.value) {
    return
  }

  if (revision.value === 'commit') {
    emit('submit', { commit: commit.value.trim() })
  } else if (revision.value === 'tag') {
    emit('submit', { tag: tag.value.trim() })
  } else {
    emit('submit', { branch: branch.value.trim() })
  }
}
</script>

<template>
  <Sheet :open="open" @update:open="handleOpenChange">
    <SheetContent
      side="right"
      class="flex w-full flex-col sm:max-w-md"
      data-testid="deploy-now-sheet"
    >
      <SheetHeader>
        <SheetTitle>{{ initialCommit === null ? 'Deploy now' : 'Redeploy commit' }}</SheetTitle>
        <SheetDescription>
          Trigger a deployment for {{ site?.domain ?? 'this site' }}.
        </SheetDescription>
      </SheetHeader>

      <SheetBody class="space-y-4">
        <ProductionWarningBanner
          :resource-name="site?.domain ?? 'site'"
          :is-production="isProduction"
          variant="inline"
        />

        <BuildRunnerRuntimeWarningAlert
          v-if="buildRunnerRuntimeWarning !== null"
          :warning="buildRunnerRuntimeWarning"
        />

        <div v-if="site?.deploysFromRepository" class="space-y-2">
          <Label for="deploy-revision">What to deploy</Label>
          <Select
            :model-value="revision"
            @update:model-value="(value) => { revision = value as Revision }"
          >
            <SelectTrigger id="deploy-revision" data-testid="deploy-revision-select">
              <SelectValue />
            </SelectTrigger>
            <SelectContent>
              <SelectItem value="branch">
                Latest commit on a branch
              </SelectItem>
              <SelectItem value="commit">
                A specific commit
              </SelectItem>
              <SelectItem value="tag">
                A tag
              </SelectItem>
            </SelectContent>
          </Select>
        </div>

        <div v-if="revision === 'commit'" class="space-y-2">
          <Label for="deploy-commit">Commit hash</Label>
          <Input
            id="deploy-commit"
            v-model="commit"
            class="font-mono"
            data-testid="deploy-commit-input"
            placeholder="3f2a91c"
            autocomplete="off"
            spellcheck="false"
            aria-describedby="deploy-commit-hint"
            :aria-invalid="commit.trim() !== '' && !isCommitValid"
          />
          <p id="deploy-commit-hint" class="text-sm text-muted-foreground">
            The full hash, or at least its first 7 characters.
          </p>
        </div>

        <div v-else-if="revision === 'tag'" class="space-y-2">
          <Label for="deploy-tag">Tag</Label>
          <Input
            id="deploy-tag"
            v-model="tag"
            data-testid="deploy-tag-input"
            placeholder="v1.4.0"
            autocomplete="off"
            spellcheck="false"
          />
        </div>

        <div v-else class="space-y-2">
          <Label for="deploy-branch">Branch</Label>
          <Input
            id="deploy-branch"
            v-model="branch"
            data-testid="deploy-branch-input"
            placeholder="main"
          />
        </div>

        <div
          v-if="revision !== 'branch'"
          class="space-y-2 text-sm text-muted-foreground"
          data-testid="deploy-revision-notes"
        >
          <p>
            The code is built again with the site's current settings and environment variables. Database migrations from newer releases are not reversed.
          </p>
          <p v-if="site?.autoDeployEnabled" class="font-medium text-foreground">
            Auto deploy is on: the next push to {{ site.deployBranch }} will replace this release.
          </p>
        </div>

        <div
          v-if="isProduction"
          class="flex items-start gap-2"
        >
          <input
            id="production-confirm"
            v-model="productionConfirmed"
            type="checkbox"
            class="mt-1 size-4 rounded border-input"
            data-testid="production-confirm-checkbox"
          />
          <Label for="production-confirm" class="text-sm leading-snug text-foreground">
            I confirm this deployment will affect live traffic
          </Label>
        </div>
      </SheetBody>

      <SheetFooter>
        <Button variant="outline" @click="handleOpenChange(false)">
          Cancel
        </Button>
        <Button
          data-testid="deploy-submit"
          :disabled="!canSubmit"
          @click="handleSubmit"
        >
          Deploy
        </Button>
      </SheetFooter>
    </SheetContent>
  </Sheet>
</template>
