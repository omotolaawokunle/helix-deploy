import { onBeforeUnmount, readonly, ref, toValue, watchEffect, type MaybeRefOrGetter } from 'vue'

export interface Breadcrumb {
  label: string
  /** Leave out for the current page. */
  to?: string
}

// One trail for the whole app: the page on screen owns it. Pages swap with an
// out-in transition, so the old page clears it before the new one sets it.
const pageTrail = ref<Breadcrumb[] | null>(null)

/** Set the top bar's breadcrumbs for as long as the calling page is mounted. */
export function useBreadcrumbs(trail: MaybeRefOrGetter<Breadcrumb[]>): void {
  watchEffect(() => {
    pageTrail.value = toValue(trail)
  })

  onBeforeUnmount(() => {
    pageTrail.value = null
  })
}

/** The trail the current page set, or null when it set none. */
export function usePageTrail() {
  return readonly(pageTrail)
}
