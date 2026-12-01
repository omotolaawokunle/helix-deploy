import { describe, expect, it } from 'vitest'
import { defineComponent, h, ref } from 'vue'
import { flushPromises, mount } from '@vue/test-utils'
import { createMemoryHistory, createRouter } from 'vue-router'
import { useRouteTab } from '@/composables/useRouteTab'

const allowed = ref<string[]>(['overview', 'logs', 'ssl'])
let tab: ReturnType<typeof useRouteTab>

const Page = defineComponent({
  setup() {
    tab = useRouteTab('overview', () => allowed.value)

    return () => h('div', tab.value)
  },
})

async function mountAt(path: string) {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [{ path: '/servers/:id', component: Page }],
  })

  await router.push(path)
  await router.isReady()

  const wrapper = mount({ render: () => h(Page) }, { global: { plugins: [router] } })
  await flushPromises()

  return { router, wrapper }
}

describe('useRouteTab', () => {
  it('restores the tab from the URL, as after a reload', async () => {
    const { wrapper } = await mountAt('/servers/1?tab=logs')

    expect(wrapper.text()).toBe('logs')
  })

  it('writes the selected tab to the URL and omits the default', async () => {
    const { router } = await mountAt('/servers/1?other=keep')

    tab.value = 'ssl'
    await flushPromises()
    expect(router.currentRoute.value.query).toEqual({ other: 'keep', tab: 'ssl' })

    tab.value = 'overview'
    await flushPromises()
    expect(router.currentRoute.value.query).toEqual({ other: 'keep' })
  })

  it('falls back to the default for unknown or unavailable tabs', async () => {
    allowed.value = ['overview', 'logs']
    const { wrapper } = await mountAt('/servers/1?tab=ssl')

    expect(wrapper.text()).toBe('overview')
    allowed.value = ['overview', 'logs', 'ssl']
  })
})
