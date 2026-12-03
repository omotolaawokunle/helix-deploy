import { mount, type VueWrapper } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, ref } from 'vue'
import { useServerSslOverview } from '@/features/servers/composables/useServerSslOverview'

const load = vi.fn()

vi.mock('@/features/servers/api', () => ({ fetchServerSslCertificates: () => load() }))

const TEN_MINUTES = 10 * 60 * 1000

let ssl: ReturnType<typeof useServerSslOverview>
let wrapper: VueWrapper

describe('useServerSslOverview', () => {
  beforeEach(() => {
    vi.useFakeTimers()
    load.mockReset().mockImplementation(async () => ({ certificates: [], syncQueued: false }))
    wrapper = mount(defineComponent({
      setup() {
        ssl = useServerSslOverview(ref('server-1'))

        return () => null
      },
    }))
  })

  afterEach(() => {
    wrapper.unmount()
    vi.useRealTimers()
  })

  it('does not poll when nothing is being checked', async () => {
    await ssl.loadOverview()
    await vi.advanceTimersByTimeAsync(TEN_MINUTES)

    expect(load).toHaveBeenCalledTimes(1)
  })

  it('stops when the check is done', async () => {
    load.mockImplementationOnce(async () => ({ certificates: [], syncQueued: true }))
    await ssl.loadOverview()
    await vi.advanceTimersByTimeAsync(TEN_MINUTES)

    expect(load).toHaveBeenCalledTimes(2)
  })

  it('gives up after a minute when the check never ends', async () => {
    load.mockImplementation(async () => ({ certificates: [], syncQueued: true }))
    await ssl.loadOverview()
    await vi.advanceTimersByTimeAsync(TEN_MINUTES)

    expect(load).toHaveBeenCalledTimes(13)
    expect(ssl.overview.value?.syncQueued).toBe(false)
  })

  it('stops a minute after a change that was started by hand', async () => {
    ssl.beginBackgroundRefresh()
    await ssl.refreshOverview()
    await vi.advanceTimersByTimeAsync(TEN_MINUTES)

    expect(load).toHaveBeenCalledTimes(13)
    expect(ssl.isBackgroundUpdatePending.value).toBe(false)
  })
})
