import { onUnmounted, ref, type Ref } from 'vue'
import { toast } from 'vue-sonner'
import { renewSiteSsl } from '@/features/integrations/api'
import { fetchSite } from '@/features/sites/api'
import { formatExpiryDate } from '@/features/sites/composables/useSslExpiryDisplay'
import { toastApiError } from '@/lib/api-error'
import type { Site } from '@/types'

const POLL_MS = 4000

/**
 * Starts a certificate renewal and follows it to its result, which is shown as a toast.
 * Call `follow` for a renewal that was already running when the page opened.
 */
export function useSslRenewal(onFinished: (site: Site) => void): {
  renewingSiteIds: Ref<string[]>
  renew: (siteId: string, domain: string) => Promise<void>
  follow: (siteId: string) => void
} {
  const renewingSiteIds = ref<string[]>([])
  const timers = new Map<string, ReturnType<typeof setTimeout>>()
  let isUnmounted = false

  function stop(siteId: string): void {
    clearTimeout(timers.get(siteId))
    timers.delete(siteId)
    renewingSiteIds.value = renewingSiteIds.value.filter(id => id !== siteId)
  }

  function schedule(siteId: string): void {
    if (!isUnmounted) {
      timers.set(siteId, setTimeout(() => void check(siteId), POLL_MS))
    }
  }

  async function check(siteId: string): Promise<void> {
    let site: Site

    try {
      site = await fetchSite(siteId)
    } catch {
      // The renewal goes on without this page; ask again.
      schedule(siteId)

      return
    }

    if (isUnmounted) {
      return
    }

    if (site.sslRenewal === 'pending') {
      schedule(siteId)

      return
    }

    stop(siteId)
    onFinished(site)

    if (site.sslRenewal === 'stalled') {
      toast.error(`The renewal for ${site.domain} did not start.`, {
        description: 'Try again in a few minutes, or contact support if it keeps happening.',
        duration: 10000,
      })
    } else if (site.sslError !== null && site.sslError !== '') {
      toast.error(`The certificate for ${site.domain} was not renewed.`, {
        description: site.sslError,
        duration: 10000,
      })
    } else {
      toast.success(`Certificate renewed for ${site.domain}.`, {
        description: site.sslExpiresAt === null ? undefined : `Valid until ${formatExpiryDate(site.sslExpiresAt)}.`,
      })
    }
  }

  function follow(siteId: string): void {
    if (renewingSiteIds.value.includes(siteId)) {
      return
    }

    renewingSiteIds.value = [...renewingSiteIds.value, siteId]
    schedule(siteId)
  }

  async function renew(siteId: string, domain: string): Promise<void> {
    if (renewingSiteIds.value.includes(siteId)) {
      return
    }

    renewingSiteIds.value = [...renewingSiteIds.value, siteId]

    try {
      await renewSiteSsl(siteId)
      schedule(siteId)
    } catch (error) {
      stop(siteId)
      toastApiError(`Unable to renew the certificate for ${domain}.`, error)
    }
  }

  onUnmounted(() => {
    isUnmounted = true
    timers.forEach(timer => clearTimeout(timer))
  })

  return { renewingSiteIds, renew, follow }
}
