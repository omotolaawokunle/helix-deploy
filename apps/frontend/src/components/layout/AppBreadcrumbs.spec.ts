import { describe, expect, it } from 'vitest'
import { defineComponent, h, ref } from 'vue'
import { flushPromises, mount } from '@vue/test-utils'
import { createMemoryHistory, createRouter, RouterView } from 'vue-router'
import AppBreadcrumbs from '@/components/layout/AppBreadcrumbs.vue'
import { useBreadcrumbs } from '@/composables/useBreadcrumbs'

const domain = ref<string | null>(null)

const SitePage = defineComponent({
  setup() {
    useBreadcrumbs(() => [{ label: 'Sites', to: '/sites' }, { label: domain.value ?? 'Site' }])

    return () => h('div')
  },
})

const ListPage = defineComponent({ render: () => h('div') })

async function mountAt(path: string) {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/sites', component: ListPage, meta: { title: 'Sites' } },
      { path: '/sites/:id', component: SitePage, meta: { title: 'Site' } },
    ],
  })

  await router.push(path)
  await router.isReady()

  const wrapper = mount(
    { render: () => [h(AppBreadcrumbs), h(RouterView)] },
    { global: { plugins: [router] } },
  )
  await flushPromises()

  return { router, wrapper }
}

describe('AppBreadcrumbs', () => {
  it('shows the route title on pages without a trail', async () => {
    const { wrapper } = await mountAt('/sites')

    expect(wrapper.find('[aria-current="page"]').text()).toBe('Sites')
    expect(wrapper.findAll('a')).toHaveLength(0)
  })

  it('shows the page trail, with links for every crumb but the last', async () => {
    domain.value = null
    const { wrapper } = await mountAt('/sites/1')

    expect(wrapper.find('a').attributes('href')).toBe('/sites')
    expect(wrapper.find('[aria-current="page"]').text()).toBe('Site')

    domain.value = 'acme.com'
    await flushPromises()
    expect(wrapper.find('[aria-current="page"]').text()).toBe('acme.com')
  })

  it('drops the trail when the page that set it goes away', async () => {
    const { router, wrapper } = await mountAt('/sites/1')

    await router.push('/sites')
    await flushPromises()

    expect(wrapper.find('[aria-current="page"]').text()).toBe('Sites')
  })
})
