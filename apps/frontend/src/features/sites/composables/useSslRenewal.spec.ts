import { mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { toast } from 'vue-sonner'
import { useSslRenewal } from '@/features/sites/composables/useSslRenewal'

const renewMock = vi.fn()
const fetchMock = vi.fn()
const finished = vi.fn()

vi.mock('vue-sonner', () => ({ toast: { error: vi.fn(), success: vi.fn() } }))
vi.mock('@/features/integrations/api', () => ({ renewSiteSsl: (...args: unknown[]) => renewMock(...args) }))
vi.mock('@/features/sites/api', () => ({ fetchSite: (...args: unknown[]) => fetchMock(...args) }))

function setup(): { renewal: ReturnType<typeof useSslRenewal>; unmount: () => void } {
  let renewal!: ReturnType<typeof useSslRenewal>
  const wrapper = mount({
    setup() {
      renewal = useSslRenewal(finished)

      return () => null
    },
  })

  return { renewal, unmount: () => wrapper.unmount() }
}

const site = (overrides: object): object => ({
  id: 'site-1', domain: 'app.test', sslRenewal: null, sslError: null, sslExpiresAt: '2027-03-01T00:00:00Z', ...overrides,
})

describe('useSslRenewal', () => {
  beforeEach(() => {
    vi.useFakeTimers()
    vi.clearAllMocks()
    renewMock.mockResolvedValue(undefined)
  })

  afterEach(() => vi.useRealTimers())

  it('waits for the renewal and then confirms it', async () => {
    fetchMock.mockResolvedValueOnce(site({ sslRenewal: 'pending' })).mockResolvedValueOnce(site({}))
    const { renewal } = setup()

    await renewal.renew('site-1', 'app.test')
    await vi.advanceTimersByTimeAsync(4000)
    expect(toast.success).not.toHaveBeenCalled()
    expect(renewal.renewingSiteIds.value).toEqual(['site-1'])

    await vi.advanceTimersByTimeAsync(4000)
    expect(toast.success).toHaveBeenCalledWith('Certificate renewed for app.test.', expect.anything())
    expect(renewal.renewingSiteIds.value).toEqual([])
    expect(finished).toHaveBeenCalledOnce()
  })

  it('shows why a renewal failed', async () => {
    fetchMock.mockResolvedValue(site({ sslError: 'Too many certificates.' }))
    const { renewal } = setup()

    await renewal.renew('site-1', 'app.test')
    await vi.advanceTimersByTimeAsync(4000)

    expect(toast.success).not.toHaveBeenCalled()
    expect(toast.error).toHaveBeenCalledWith(
      'The certificate for app.test was not renewed.',
      expect.objectContaining({ description: 'Too many certificates.' }),
    )
  })

  it('says so when no worker picked it up', async () => {
    fetchMock.mockResolvedValue(site({ sslRenewal: 'stalled' }))
    const { renewal } = setup()

    renewal.follow('site-1')
    await vi.advanceTimersByTimeAsync(4000)

    expect(toast.error).toHaveBeenCalledWith('The renewal for app.test did not start.', expect.anything())
  })

  it('stops asking once the page is left', async () => {
    const { renewal, unmount } = setup()
    renewal.follow('site-1')
    unmount()
    await vi.advanceTimersByTimeAsync(20000)

    expect(fetchMock).not.toHaveBeenCalled()
  })
})
