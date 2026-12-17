<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { GitBranchIcon } from '@lucide/vue'
import { toast } from 'vue-sonner'
import EnvironmentBadge from '@/components/common/EnvironmentBadge.vue'
import ProductionWarningBanner from '@/components/common/ProductionWarningBanner.vue'
import StatusBadge from '@/components/common/StatusBadge.vue'
import { useBreadcrumbs } from '@/composables/useBreadcrumbs'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Skeleton } from '@/components/ui/skeleton'
import {
  approvePipelineRun,
  cancelDeployment,
  fetchDeployment,
  rejectPipelineRun,
  rollbackDeployment,
} from '@/features/deployments/api'
import DeploymentLogViewer from '@/features/deployments/components/DeploymentLogViewer.vue'
import RollbackDialog from '@/features/deployments/components/RollbackDialog.vue'
import type { DeploymentCompletedPayload, DeploymentDetail } from '@/features/deployments/types'
import {
  formatDurationSeconds,
  formatRelativeTime,
  shortCommitHash,
} from '@/lib/format'
import { DeploymentStatus } from '@/types'
import { describeApiError, toastApiError } from '@/lib/api-error'

const route = useRoute()
const router = useRouter()

const deployment = ref<DeploymentDetail | null>(null)
const isLoading = ref(true)
const loadError = ref<string | null>(null)
const isRollbackDialogOpen = ref(false)
const isSubmittingRollback = ref(false)
const isCancelling = ref(false)
const isApproving = ref(false)
const isRejecting = ref(false)
const rejectReason = ref('')
const hasHandledCompletion = ref(false)

const deploymentId = computed(() => String(route.params.id))

useBreadcrumbs(() => [
  { label: 'Sites', to: '/sites' },
  {
    label: deployment.value?.site?.domain ?? 'Site',
    to: deployment.value !== null ? `/sites/${deployment.value.siteId}` : '/sites',
  },
  {
    label: deployment.value?.commitHash != null
      ? `Deployment ${shortCommitHash(deployment.value.commitHash)}`
      : 'Deployment',
  },
])

const siteBackLink = computed(() => {
  const serverId = deployment.value?.site?.serverId

  if (serverId === undefined) {
    return '/servers'
  }

  return `/servers/${serverId}/sites/${deployment.value?.siteId}`
})

// `can` comes from the API's policies: viewers no longer see buttons that 403, and
// developers see rollback where they are actually allowed to use it.
const canRollback = computed(
  () => deployment.value?.isRollbackable === true && deployment.value.can?.rollback === true,
)

const canRedeploy = computed(
  () => deployment.value?.commitHash != null && deployment.value.can?.redeploy === true,
)

function openRedeploy(): void {
  void router.push({
    path: siteBackLink.value,
    query: { tab: 'deployments', redeploy: deployment.value?.commitHash },
  })
}

const canCancel = computed(() => {
  const status = deployment.value?.status
  const isCancellable = status === DeploymentStatus.Pending
    || status === DeploymentStatus.Building
    || status === DeploymentStatus.Built
    || status === DeploymentStatus.Running

  return isCancellable && deployment.value?.can?.cancel === true
})

const isProduction = computed(() => deployment.value?.site?.isProduction ?? false)

// The API sends "Step X failed with exit code N." then a blank line and the tail of
// the failed command's output.
const failureParts = computed(() => {
  const [summary, ...rest] = (deployment.value?.failureReason ?? '').split('\n\n')

  return { summary: summary ?? '', output: rest.join('\n\n').trim() }
})
const failureSummary = computed(() => failureParts.value.summary)
const failureOutput = computed(() => failureParts.value.output)

const environmentName = computed(
  () => (isProduction.value ? 'production' : 'development'),
)

const isAwaitingApproval = computed(
  () => deployment.value?.status === DeploymentStatus.AwaitingApproval,
)

const canApprove = computed(
  () => isAwaitingApproval.value
    && deployment.value?.pipelineRunId !== null
    && deployment.value?.pipelineRunId !== undefined
    && deployment.value.can?.approve === true,
)

async function loadDeployment(options: { silent?: boolean } = {}): Promise<void> {
  const silent = options.silent === true

  // Full-page loading unmounts DeploymentLogViewer. That reconnects the SSE stream,
  // which immediately re-emits deployment.completed for terminal deployments and loops.
  if (!silent) {
    isLoading.value = true
  }

  loadError.value = null

  try {
    deployment.value = await fetchDeployment(deploymentId.value)

    if (route.query.rollback === '1' && deployment.value.isRollbackable) {
      isRollbackDialogOpen.value = true
    }
  } catch (error) {
    loadError.value = describeApiError(error, 'Unable to load deployment.')
  } finally {
    if (!silent) {
      isLoading.value = false
    }
  }
}

async function handleRollback(reason: string | undefined): Promise<void> {
  if (deployment.value === null) {
    return
  }

  isSubmittingRollback.value = true

  try {
    const response = await rollbackDeployment(deployment.value.id, { reason })
    isRollbackDialogOpen.value = false
    await router.push(`/deployments/${response.data.id}`)
  } catch (error) {
    toastApiError('Rollback failed', error)
  } finally {
    isSubmittingRollback.value = false
  }
}

async function handleCancel(): Promise<void> {
  if (deployment.value === null) {
    return
  }

  isCancelling.value = true

  try {
    deployment.value = await cancelDeployment(deployment.value.id)
    toast.success('Deployment cancelled')
  } catch (error) {
    toastApiError('Unable to cancel deployment', error)
  } finally {
    isCancelling.value = false
  }
}

async function handleApprove(): Promise<void> {
  const pipelineRunId = deployment.value?.pipelineRunId

  if (pipelineRunId === null || pipelineRunId === undefined) {
    return
  }

  isApproving.value = true

  try {
    await approvePipelineRun(pipelineRunId)
    await loadDeployment()
    toast.success('Pipeline approved. Execution resumed.')
  } catch (error) {
    toastApiError('Unable to approve pipeline.', error)
  } finally {
    isApproving.value = false
  }
}

async function handleReject(): Promise<void> {
  const pipelineRunId = deployment.value?.pipelineRunId

  if (pipelineRunId === null || pipelineRunId === undefined) {
    return
  }

  isRejecting.value = true

  try {
    const reason = rejectReason.value.trim()
    await rejectPipelineRun(pipelineRunId, { reason: reason !== '' ? reason : null })
    rejectReason.value = ''
    await loadDeployment()
    toast.success('Pipeline rejected.')
  } catch (error) {
    toastApiError('Unable to reject pipeline.', error)
  } finally {
    isRejecting.value = false
  }
}

async function handleDeploymentCompleted(payload: DeploymentCompletedPayload): Promise<void> {
  if (hasHandledCompletion.value) {
    return
  }

  const alreadyTerminal = deployment.value !== null
    && (
      deployment.value.status === DeploymentStatus.Succeeded
      || deployment.value.status === DeploymentStatus.Failed
      || deployment.value.status === DeploymentStatus.Cancelled
    )

  hasHandledCompletion.value = true

  if (deployment.value !== null) {
    deployment.value = {
      ...deployment.value,
      status: payload.status,
      duration: payload.duration,
      finishedAt: new Date().toISOString(),
    }
  }

  if (alreadyTerminal) {
    return
  }

  await loadDeployment({ silent: true })
}

// An automatic rollback links from one deployment to another, which reuses this page.
watch(deploymentId, () => {
  deployment.value = null
  hasHandledCompletion.value = false
  void loadDeployment()
})

onMounted(() => {
  void loadDeployment()
})
</script>

<template>
  <div class="space-y-8">
    <div v-if="isLoading" class="space-y-4">
      <Skeleton class="h-6 w-40" />
      <Skeleton class="h-10 w-full max-w-3xl" />
      <Skeleton class="min-h-96 w-full rounded-lg" />
    </div>

    <template v-else-if="deployment !== null">

      <div
        v-if="isProduction"
        class="-mx-4 lg:-mx-8"
      >
        <ProductionWarningBanner
          :resource-name="deployment.site?.domain ?? 'site'"
          :is-production="true"
        />
      </div>

      <div
        v-if="isAwaitingApproval"
        class="panel flex flex-col gap-4 border-yellow-500/40 bg-yellow-500/5 p-4 sm:flex-row sm:items-center sm:justify-between"
        data-testid="approval-banner"
      >
        <div>
          <p class="text-sm font-semibold text-foreground">
            Approval required
          </p>
          <p class="mt-1 text-sm text-muted-foreground">
            This deployment is paused at a pipeline approval gate. An authorized approver must continue or reject it.
          </p>
        </div>
        <div v-if="canApprove" class="flex shrink-0 flex-col gap-2 sm:flex-row sm:items-center">
          <Input
            v-model="rejectReason"
            class="sm:w-64"
            placeholder="Reason (optional, recorded if rejected)"
            aria-label="Reason for rejecting"
            maxlength="1000"
            data-testid="reject-reason-input"
          />
          <Button
            type="button"
            variant="outline"
            data-testid="reject-pipeline-button"
            :disabled="isRejecting || isApproving"
            @click="handleReject"
          >
            Reject
          </Button>
          <Button
            type="button"
            data-testid="approve-pipeline-button"
            :disabled="isApproving || isRejecting"
            @click="handleApprove"
          >
            Approve &amp; continue
          </Button>
        </div>
      </div>

      <div class="flex flex-col gap-4 border-b pb-8 lg:flex-row lg:items-start lg:justify-between">
        <div class="space-y-2">
          <h1 class="page-title">
            {{ deployment.site?.domain ?? 'Deployment' }}
          </h1>
          <div class="flex flex-wrap items-center gap-2 text-sm text-muted-foreground">
            <EnvironmentBadge
              v-if="deployment.site !== null"
              :environment="environmentName"
              :is-production="isProduction"
            />
            <span class="text-muted-foreground">·</span>
            <span class="inline-flex items-center gap-1">
              <GitBranchIcon class="size-3.5" />
              {{ deployment.tag ?? deployment.branch ?? deployment.site?.deployBranch ?? 'main' }}
            </span>
            <span class="font-mono text-xs">{{ shortCommitHash(deployment.commitHash) }}</span>
          </div>

          <div class="flex flex-wrap items-center gap-3">
            <StatusBadge :status="deployment.status" type="deployment" />
            <span class="text-sm text-muted-foreground">
              Triggered by {{ deployment.triggeredBy?.name ?? 'System' }}
            </span>
            <span class="text-sm text-muted-foreground">
              {{ formatRelativeTime(deployment.startedAt ?? deployment.createdAt) }}
            </span>
            <span class="text-sm text-muted-foreground">
              Duration: {{ formatDurationSeconds(deployment.duration) }}
            </span>
          </div>
        </div>

        <div class="flex shrink-0 gap-2">
          <Button
            v-if="canRedeploy"
            variant="outline"
            data-testid="redeploy-button"
            @click="openRedeploy"
          >
            Redeploy
          </Button>
          <Button
            v-if="canRollback"
            variant="destructive"
            data-testid="rollback-button"
            @click="isRollbackDialogOpen = true"
          >
            Rollback
          </Button>
          <Button
            v-if="canCancel"
            variant="outline"
            data-testid="cancel-button"
            :disabled="isCancelling"
            @click="handleCancel"
          >
            Cancel
          </Button>
        </div>
      </div>

      <div
        v-if="deployment.status === DeploymentStatus.Failed && deployment.failureReason"
        class="panel border-destructive/40 bg-destructive/5 p-4"
        role="alert"
        data-testid="deployment-failure-reason"
      >
        <p class="text-sm font-semibold text-foreground">
          Why this deployment failed
        </p>
        <p class="mt-1 break-words text-sm text-muted-foreground">
          {{ failureSummary }}
        </p>
        <!-- The last lines of the failed command: usually the actual error. -->
        <pre
          v-if="failureOutput"
          class="mt-3 max-h-48 overflow-auto whitespace-pre-wrap break-words rounded-md bg-background/60 p-3 font-mono text-xs text-foreground"
          data-testid="deployment-failure-output"
        >{{ failureOutput }}</pre>
        <RouterLink
          v-if="deployment.autoRollbackDeploymentId"
          :to="`/deployments/${deployment.autoRollbackDeploymentId}`"
          class="mt-3 inline-block text-sm text-primary hover:underline"
          data-testid="auto-rollback-link"
        >
          View the automatic rollback
        </RouterLink>
      </div>

      <p
        v-if="deployment.rollbackReason"
        class="break-words text-sm text-muted-foreground"
        data-testid="rollback-reason"
      >
        <span class="font-medium text-foreground">Rollback reason:</span>
        {{ deployment.rollbackReason }}
      </p>

      <DeploymentLogViewer
        :deployment-id="deployment.id"
        @completed="handleDeploymentCompleted"
        @approval-required="() => toast.warning('Deployment approval required', {
          description: 'An approver must confirm before this deployment can continue.',
        })"
      />
    </template>

    <div v-else class="panel border-dashed p-8 text-center">
      <p class="text-muted-foreground">
        {{ loadError ?? 'Deployment not found.' }}
      </p>
    </div>

    <RollbackDialog
      v-model:open="isRollbackDialogOpen"
      :deployment="deployment"
      :is-production="isProduction"
      :is-submitting="isSubmittingRollback"
      @submit="handleRollback"
    />
  </div>
</template>
