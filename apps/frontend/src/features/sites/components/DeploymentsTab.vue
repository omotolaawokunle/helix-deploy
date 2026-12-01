<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import { isAxiosError } from 'axios'
import { RocketIcon } from '@lucide/vue'
import { toast } from 'vue-sonner'
import EmptyState from '@/components/common/EmptyState.vue'
import StatusBadge from '@/components/common/StatusBadge.vue'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import {
  Table,
  TableBody,
  TableCell,
  TableHead,
  TableHeader,
  TableRow,
} from '@/components/ui/table'
import { useActiveOrg } from '@/composables/useActiveOrg'
import { fetchBuildRunners } from '@/features/build-runners/api'
import type { BuildRunner } from '@/features/build-runners/types'
import { fetchSiteDeployments, triggerDeployment } from '@/features/deployments/api'
import type { DeploymentListItem } from '@/features/deployments/types'
import DeployNowModal from '@/features/sites/components/DeployNowModal.vue'
import {
  formatDurationSeconds,
  formatRelativeTime,
  shortCommitHash,
} from '@/lib/format'
import { extractApiErrorMessage, toastApiError } from '@/lib/api-error'
import { DeploymentType, TeamRole, type Site } from '@/types'

interface Props {
  site: Site
  isProduction: boolean
  memberRole: TeamRole | null
}

const props = defineProps<Props>()

const router = useRouter()
const { orgId } = useActiveOrg()

const deployments = ref<DeploymentListItem[]>([])
const nextCursor = ref<string | null>(null)
const isLoading = ref(true)
const isLoadingMore = ref(false)
const isDeployModalOpen = ref(false)
const isDeploying = ref(false)
const buildRunners = ref<BuildRunner[]>([])
const hasLoadedBuildRunners = ref(false)

const latestDeployment = computed(() => deployments.value[0] ?? null)

const isEmpty = computed(
  () => !isLoading.value && deployments.value.length === 0,
)

// From the API's policies (owners/admins anywhere; developers outside production),
// so viewers and production-restricted developers are not offered actions that 403.
const canDeploy = computed(() => props.site.can?.deploy === true)

function canRollbackRow(deployment: DeploymentListItem): boolean {
  return deployment.isRollbackable && deployment.can?.rollback === true
}

function typeLabel(type: string): string {
  return type === DeploymentType.Rollback ? 'Rollback' : 'Deploy'
}

async function loadBuildRunners(): Promise<void> {
  const activeOrgId = orgId.value

  if (
    activeOrgId === null
    || props.site.buildStrategy !== 'runner'
    || hasLoadedBuildRunners.value
  ) {
    return
  }

  try {
    buildRunners.value = await fetchBuildRunners(activeOrgId)
    hasLoadedBuildRunners.value = true
  } catch {
    buildRunners.value = []
  }
}

async function loadDeployments(append = false): Promise<void> {
  if (append) {
    isLoadingMore.value = true
  } else {
    isLoading.value = true
  }

  try {
    const response = await fetchSiteDeployments(props.site.id, {
      cursor: append ? nextCursor.value ?? undefined : undefined,
      per_page: 20,
    })

    deployments.value = append
      ? [...deployments.value, ...response.data]
      : response.data
    nextCursor.value = response.meta.next_cursor
  } catch (error) {
    if (!append) {
      toastApiError('Unable to load deployments', error)
    }
  } finally {
    isLoading.value = false
    isLoadingMore.value = false
  }
}

async function handleDeploy(branch: string): Promise<void> {
  isDeploying.value = true

  try {
    const response = await triggerDeployment(props.site.id, { branch })
    isDeployModalOpen.value = false
    await router.push(`/deployments/${response.data.id}`)
  } catch (error) {
    const fallback = isAxiosError(error) && error.response?.status === 409
      ? 'Another deployment may already be in progress.'
      : 'Unable to start deployment.'

    toast.error('Deploy failed', {
      description: extractApiErrorMessage(error, fallback),
    })
  } finally {
    isDeploying.value = false
  }
}

function openDeployModal(): void {
  void loadBuildRunners()
  isDeployModalOpen.value = true
}

function navigateToDeployment(deploymentId: string): void {
  void router.push(`/deployments/${deploymentId}`)
}

function truncateMessage(message: string | null, max = 48): string {
  if (message === null || message === '') {
    return ''
  }

  return message.length > max ? `${message.slice(0, max)}…` : message
}

onMounted(() => {
  void loadDeployments()
})
</script>

<template>
  <div class="space-y-6" data-testid="deployments-tab">
    <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
      <div>
        <h3 class="text-lg font-medium">
          Deployments
        </h3>
        <p
          v-if="latestDeployment !== null"
          class="mt-1 text-sm text-muted-foreground"
          data-testid="latest-deployment-summary"
        >
          Latest:
          <span class="font-mono">{{ shortCommitHash(latestDeployment.commitHash) }}</span>
          <span v-if="latestDeployment.commitMessage">
            — {{ truncateMessage(latestDeployment.commitMessage) }}
          </span>
          ·
          {{ formatRelativeTime(latestDeployment.finishedAt ?? latestDeployment.createdAt) }}
          ·
          <StatusBadge :status="latestDeployment.status" type="deployment" />
        </p>
      </div>
      <Button
        v-if="!isEmpty && canDeploy"
        data-testid="deploy-now-button"
        @click="openDeployModal"
      >
        Deploy Now
      </Button>
    </div>

    <div
      v-if="site.queuedDeploy"
      class="panel flex items-start gap-3 p-4 text-sm"
      role="status"
      data-testid="queued-deploy-notice"
    >
      <RocketIcon class="mt-0.5 size-4 shrink-0 text-muted-foreground" />
      <p class="text-muted-foreground">
        A push to
        <span class="font-medium text-foreground">{{ site.queuedDeploy.branch }}</span>
        <span v-if="site.queuedDeploy.commitHash" class="font-mono">
          ({{ shortCommitHash(site.queuedDeploy.commitHash) }})
        </span>
        arrived during a deployment. It will deploy automatically when the current one finishes.
      </p>
    </div>

    <EmptyState
      v-if="isEmpty && canDeploy"
      data-testid="deployments-empty-state"
      title="No deployments yet"
      description="Deploy your site to push the latest code and watch the live log output."
      :icon="RocketIcon"
      @action="openDeployModal"
    >
      Deploy Now
    </EmptyState>
    <EmptyState
      v-else-if="isEmpty"
      data-testid="deployments-empty-state"
      title="No deployments yet"
      description="Deployments will appear here. Ask an owner or admin if you need to deploy this site."
      :icon="RocketIcon"
    />

    <div v-else class="rounded-lg border">
      <Table>
        <TableHeader>
          <TableRow>
            <TableHead>Status</TableHead>
            <TableHead>Type</TableHead>
            <TableHead>Branch</TableHead>
            <TableHead>Commit</TableHead>
            <TableHead>Triggered By</TableHead>
            <TableHead>Duration</TableHead>
            <TableHead>When</TableHead>
            <TableHead class="text-right">
              Actions
            </TableHead>
          </TableRow>
        </TableHeader>
        <TableBody>
          <TableRow v-if="isLoading">
            <TableCell colspan="8" class="py-8 text-center text-muted-foreground">
              Loading deployments…
            </TableCell>
          </TableRow>
          <TableRow
            v-for="deployment in deployments"
            v-else
            :key="deployment.id"
            class="cursor-pointer"
            :class="deployment.isActiveRelease ? 'ring-1 ring-inset ring-primary/40' : ''"
            data-testid="deployment-row"
            @click="navigateToDeployment(deployment.id)"
          >
            <TableCell>
              <StatusBadge :status="deployment.status" type="deployment" />
            </TableCell>
            <TableCell>
              <Badge variant="outline" class="capitalize">
                {{ typeLabel(deployment.type) }}
              </Badge>
            </TableCell>
            <TableCell>{{ deployment.branch ?? '—' }}</TableCell>
            <TableCell>
              <span class="font-mono text-xs">{{ shortCommitHash(deployment.commitHash) }}</span>
              <span
                v-if="deployment.commitMessage"
                class="ml-2 text-muted-foreground"
              >
                {{ truncateMessage(deployment.commitMessage) }}
              </span>
            </TableCell>
            <TableCell>{{ deployment.triggeredBy?.name ?? 'System' }}</TableCell>
            <TableCell>{{ formatDurationSeconds(deployment.duration) }}</TableCell>
            <TableCell>{{ formatRelativeTime(deployment.finishedAt ?? deployment.createdAt) }}</TableCell>
            <TableCell class="text-right" @click.stop>
              <Button
                v-if="canRollbackRow(deployment)"
                variant="destructive"
                size="sm"
                data-testid="row-rollback-button"
                @click="void router.push(`/deployments/${deployment.id}?rollback=1`)"
              >
                Rollback
              </Button>
            </TableCell>
          </TableRow>
        </TableBody>
      </Table>
    </div>

    <div v-if="nextCursor !== null" class="flex justify-center">
      <Button
        variant="outline"
        data-testid="load-more-deployments"
        :disabled="isLoadingMore"
        @click="loadDeployments(true)"
      >
        {{ isLoadingMore ? 'Loading…' : 'Load more' }}
      </Button>
    </div>

    <DeployNowModal
      v-model:open="isDeployModalOpen"
      :site="site"
      :is-production="isProduction"
      :is-submitting="isDeploying"
      :build-runners="buildRunners"
      @submit="handleDeploy"
    />
  </div>
</template>
