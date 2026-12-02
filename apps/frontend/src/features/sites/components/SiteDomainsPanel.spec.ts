import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import SiteDomainsPanel from '@/features/sites/components/SiteDomainsPanel.vue'
import type { Site } from '@/types'

const updateMock = vi.fn()
const fetchMock = vi.fn()

vi.mock('vue-sonner', () => ({ toast: { error: vi.fn(), success: vi.fn() } }))
vi.mock('@/features/sites/api', () => ({
  updateSiteDomains: (...args: unknown[]) => updateMock(...args),
  fetchSite: (...args: unknown[]) => fetchMock(...args),
}))

function createSite(overrides: Partial<Site> = {}): Site {
  return {
    id: 'site-1',
    domain: 'old.test',
    aliases: ['www.old.test'],
    redirectDomains: [],
    redirects: [],
    domainUpdate: null,
    status: 'active',
    can: { deploy: true, update: true, delete: true, renewSsl: true, runCommands: true },
    ...overrides,
  } as Site
}

const change = { domain: 'new.test', aliases: [], redirectDomains: ['old.test'], redirects: [] }

describe('SiteDomainsPanel', () => {
  beforeEach(() => {
    vi.useFakeTimers()
    updateMock.mockReset().mockResolvedValue(createSite())
    fetchMock.mockReset()
  })

  afterEach(() => vi.useRealTimers())

  it('redirects the old domain by default when the main domain changes', async () => {
    const wrapper = mount(SiteDomainsPanel, { props: { site: createSite() } })

    await wrapper.get('[data-testid="site-domain-input"]').setValue(' New.test ')
    await wrapper.get('form').trigger('submit')

    expect(updateMock).toHaveBeenCalledWith('site-1', {
      domain: 'new.test',
      aliases: ['www.old.test'],
      redirectDomains: ['old.test'],
      redirects: [],
      replaceNginxConfig: false,
    })
  })

  it('drops the old domain when asked to', async () => {
    const wrapper = mount(SiteDomainsPanel, { props: { site: createSite() } })

    await wrapper.get('[data-testid="site-domain-input"]').setValue('new.test')
    await wrapper.get('#keep-old-domain').setValue(false)
    await wrapper.get('form').trigger('submit')

    expect(updateMock.mock.calls[0][1].redirectDomains).toEqual([])
  })

  it('follows a change until it is applied', async () => {
    const wrapper = mount(SiteDomainsPanel, {
      props: { site: createSite({ domainUpdate: { status: 'applying', error: null, code: null, ...change } }) },
    })
    const done = createSite({ domain: 'new.test' })
    fetchMock.mockResolvedValue(done)

    expect(wrapper.find('[data-testid="domains-applying"]').exists()).toBe(true)
    await vi.advanceTimersByTimeAsync(3000)
    await flushPromises()

    expect(wrapper.emitted('updated')).toEqual([[done]])
  })

  it('shows a failed change again, and asks before replacing an edited nginx config', async () => {
    const wrapper = mount(SiteDomainsPanel, {
      props: { site: createSite({ domainUpdate: { status: 'failed', error: 'Edited by hand.', code: 'nginx_edited', ...change } }) },
    })

    expect(wrapper.get('[data-testid="domains-failed"]').text()).toContain('still uses old.test')
    expect((wrapper.get('[data-testid="site-domain-input"]').element as HTMLInputElement).value).toBe('new.test')
    expect(wrapper.get('[data-testid="save-domains"]').attributes('disabled')).toBeDefined()

    await wrapper.get('[data-testid="replace-nginx"]').setValue(true)
    await wrapper.get('form').trigger('submit')
    expect(updateMock.mock.calls[0][1]).toMatchObject({ domain: 'new.test', redirectDomains: ['old.test'], replaceNginxConfig: true })
  })
})
