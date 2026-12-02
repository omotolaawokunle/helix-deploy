import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { toast } from 'vue-sonner'
import SiteMaintenance from '@/features/sites/components/SiteMaintenance.vue'
import type { Site, SiteMaintenanceState } from '@/types'

const updateMock = vi.fn()
const fetchMock = vi.fn()

vi.mock('vue-sonner', () => ({ toast: { error: vi.fn(), success: vi.fn() } }))
vi.mock('@/features/sites/api', () => ({
  updateSiteMaintenance: (...args: unknown[]) => updateMock(...args),
  fetchSite: (...args: unknown[]) => fetchMock(...args),
}))

const off: SiteMaintenanceState = { enabled: false, message: null, startedAt: null, pending: null, error: null, previewUrl: null }
const on: SiteMaintenanceState = { ...off, enabled: true, message: 'Back soon', previewUrl: 'https://app.test/?helix_preview=x' }

function createSite(maintenance: SiteMaintenanceState, deploy = true): Site {
  return { id: 'site-1', domain: 'app.test', maintenance, can: { deploy } } as Site
}

describe('SiteMaintenance', () => {
  beforeEach(() => {
    vi.useFakeTimers()
    vi.clearAllMocks()
  })

  afterEach(() => vi.useRealTimers())

  it('shows nothing while the site is open', () => {
    const wrapper = mount(SiteMaintenance, { props: { site: createSite(off), isProduction: false, open: false } })

    expect(wrapper.find('[data-testid="maintenance-banner"]').exists()).toBe(false)
  })

  it('turns on with the message and follows the change to its result', async () => {
    const pending = createSite({ ...off, pending: 'on' })
    updateMock.mockResolvedValue(pending)
    const wrapper = mount(SiteMaintenance, {
      props: { site: createSite(off), isProduction: true, open: false },
      attachTo: document.body,
    })
    await wrapper.setProps({ open: true })
    await flushPromises()
    const input = document.querySelector<HTMLTextAreaElement>('#maintenance-message')!
    input.value = 'Back at 10'
    input.dispatchEvent(new Event('input'))
    await flushPromises()
    document.querySelector('#maintenance-form')!.dispatchEvent(new Event('submit', { cancelable: true }))
    await flushPromises()

    expect(updateMock).toHaveBeenCalledWith('site-1', { enabled: true, message: 'Back at 10' })

    await wrapper.setProps({ site: pending, open: false })
    const done = createSite(on)
    fetchMock.mockResolvedValue(done)
    await vi.advanceTimersByTimeAsync(2000)

    expect(wrapper.emitted('updated')).toEqual([[pending], [done]])
    expect(toast.success).toHaveBeenCalledWith('app.test is in maintenance mode.')
    wrapper.unmount()
  })

  it('turns off in one click', async () => {
    updateMock.mockResolvedValue(createSite({ ...on, pending: 'off' }))
    const wrapper = mount(SiteMaintenance, { props: { site: createSite(on), isProduction: true, open: false } })

    await wrapper.get('[data-testid="maintenance-off"]').trigger('click')

    expect(updateMock).toHaveBeenCalledWith('site-1', { enabled: false })
  })

  it('says that the site is open when turning on failed', () => {
    const wrapper = mount(SiteMaintenance, {
      props: { site: createSite({ ...off, error: 'nginx said no' }), isProduction: false, open: false },
    })

    expect(wrapper.get('[data-testid="maintenance-banner"]').text()).toContain('The site is open')
  })

  it('informs people who may not change it', () => {
    const wrapper = mount(SiteMaintenance, { props: { site: createSite(on, false), isProduction: false, open: false } })

    expect(wrapper.text()).toContain('Maintenance mode is on')
    expect(wrapper.find('[data-testid="maintenance-off"]').exists()).toBe(false)
  })
})
