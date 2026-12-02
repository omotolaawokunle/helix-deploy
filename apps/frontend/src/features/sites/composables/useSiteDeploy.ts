import { ref, type Ref } from 'vue'
import { useRouter } from 'vue-router'
import { useActiveOrg } from '@/composables/useActiveOrg'
import { fetchBuildRunners } from '@/features/build-runners/api'
import type { TriggerDeploymentPayload } from '@/features/deployments/types'
import type { BuildRunner } from '@/features/build-runners/types'
import { triggerDeployment } from '@/features/deployments/api'
import { toastApiError } from '@/lib/api-error'
import type { Site } from '@/types'

/**
 * The "Deploy now" flow shared by the site Overview and Deployments tabs: the modal's
 * open state, build runners (loaded only for runner builds), and the trigger itself,
 * which opens the new deployment's live log.
 */
export function useSiteDeploy(site: Ref<Site>) {
  const router = useRouter()
  const { orgId } = useActiveOrg()

  const isDeployModalOpen = ref(false)
  const isDeploying = ref(false)
  /** Commit the modal opens with, for a redeploy. */
  const redeployCommit = ref<string | null>(null)
  const buildRunners = ref<BuildRunner[]>([])
  let hasLoadedBuildRunners = false

  async function loadBuildRunners(): Promise<void> {
    if (orgId.value === null || site.value.buildStrategy !== 'runner' || hasLoadedBuildRunners) {
      return
    }

    try {
      buildRunners.value = await fetchBuildRunners(orgId.value)
      hasLoadedBuildRunners = true
    } catch {
      buildRunners.value = []
    }
  }

  function openDeployModal(): void {
    openModal(null)
  }

  function openRedeployModal(commit: string): void {
    openModal(commit)
  }

  function openModal(commit: string | null): void {
    redeployCommit.value = commit
    void loadBuildRunners()
    isDeployModalOpen.value = true
  }

  async function deploy(payload: TriggerDeploymentPayload): Promise<void> {
    isDeploying.value = true

    try {
      const response = await triggerDeployment(site.value.id, payload)
      isDeployModalOpen.value = false
      await router.push(`/deployments/${response.data.id}`)
    } catch (error) {
      toastApiError('Deploy failed', error)
    } finally {
      isDeploying.value = false
    }
  }

  return { isDeployModalOpen, isDeploying, buildRunners, redeployCommit, openDeployModal, openRedeployModal, deploy }
}
