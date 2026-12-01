import { computed, type ComputedRef, type WritableComputedRef } from 'vue'
import { useRoute, useRouter } from 'vue-router'

/**
 * Keeps a page's active tab in the URL (`?tab=…`) so a reload, a shared link or the
 * back button lands on the same tab. Switching tabs uses `replace`, so it does not
 * fill the history with one entry per click.
 *
 * @param defaultTab shown when the URL has no tab, and left out of the URL
 * @param allowedTabs tabs valid right now (e.g. some depend on permissions); an
 *                    unknown or unavailable tab in the URL falls back to the default
 */
export function useRouteTab(
  defaultTab: string,
  allowedTabs?: ComputedRef<readonly string[]> | (() => readonly string[]),
): WritableComputedRef<string> {
  const route = useRoute()
  const router = useRouter()

  const allowed = (): readonly string[] | null => {
    if (allowedTabs === undefined) {
      return null
    }

    return typeof allowedTabs === 'function' ? allowedTabs() : allowedTabs.value
  }

  return computed({
    get(): string {
      const requested = route.query.tab
      const tabs = allowed()

      if (typeof requested !== 'string' || requested === '') {
        return defaultTab
      }

      return tabs === null || tabs.includes(requested) ? requested : defaultTab
    },
    set(tab: string): void {
      const query = { ...route.query }

      if (tab === defaultTab) {
        delete query.tab
      } else {
        query.tab = tab
      }

      void router.replace({ query })
    },
  })
}
