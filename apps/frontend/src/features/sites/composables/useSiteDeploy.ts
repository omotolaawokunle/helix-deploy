import { ref, type Ref } from 'vue'
import { useRouter } from 'vue-router'
import { useActiveOrg } from '@/composables/useActiveOrg'
import { fetchBuildRunners } from '@/features/build-runners/api'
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
    void loadBuildRunners()
    isDeployModalOpen.value = true
  }

  async function deploy(branch: string): Promise<void> {
    isDeploying.value = true

    try {
      const response = await triggerDeployment(site.value.id, { branch })
      isDeployModalOpen.value = false
      await router.push(`/deployments/${response.data.id}`)
    } catch (error) {
      toastApiError('Deploy failed', error)
    } finally {
      isDeploying.value = false
    }
  }

  return { isDeployModalOpen, isDeploying, buildRunners, openDeployModal, deploy }
}
