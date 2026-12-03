import { mount } from '@vue/test-utils'
import { defineComponent, ref } from 'vue'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { fetchEnvVarsPullPreview } from '@/features/sites/api'
import { useEnvVarsPullPreview } from '@/features/sites/composables/useEnvVarsPullPreview'

vi.mock('@/features/sites/api', () => ({
  fetchEnvVarsPullPreview: vi.fn(),
}))

describe('useEnvVarsPullPreview', () => {
  afterEach(() => vi.useRealTimers())

  it('deduplicates concurrent preview requests', async () => {
    const fetchMock = vi.mocked(fetchEnvVarsPullPreview)
    let resolvePreview: ((value: Awaited<ReturnType<typeof fetchEnvVarsPullPreview>>) => void) | undefined

    fetchMock.mockImplementation(() => new Promise((resolve) => {
      resolvePreview = resolve
    }))

    const TestComponent = defineComponent({
      setup() {
        const siteId = ref('site-1')
        const { loadPreview, pullPreview } = useEnvVarsPullPreview({ siteId })

        return { loadPreview, pullPreview }
      },
      template: '<div />',
    })

    const wrapper = mount(TestComponent)
    const vm = wrapper.vm as {
      loadPreview: (refresh?: boolean, silent?: boolean) => Promise<void>
      pullPreview: { new: string[] } | null
    }

    const first = vm.loadPreview(false)
    const second = vm.loadPreview(false)

    resolvePreview?.({
      status: 'ready',
      serverFileExists: true,
      new: ['APP_KEY'],
      changed: [],
      unchanged: [],
      helixOnly: [],
      skipped: [],
    })

    await Promise.all([first, second])

    expect(fetchMock).toHaveBeenCalledTimes(1)
    expect(vm.pullPreview?.new).toEqual(['APP_KEY'])
    wrapper.unmount()
  })

  it('stops asking when the server never answers', async () => {
    vi.useFakeTimers()
    const fetchMock = vi.mocked(fetchEnvVarsPullPreview)
    fetchMock.mockReset().mockResolvedValue({ status: 'loading' } as Awaited<ReturnType<typeof fetchEnvVarsPullPreview>>)

    let preview!: ReturnType<typeof useEnvVarsPullPreview>
    const wrapper = mount(defineComponent({
      setup() {
        preview = useEnvVarsPullPreview({ siteId: ref('site-1') })

        return () => null
      },
    }))

    preview.startPolling()
    await vi.advanceTimersByTimeAsync(10 * 60 * 1000)

    expect(fetchMock).toHaveBeenCalledTimes(60)
    expect(preview.isLoading.value).toBe(false)
    expect(preview.errorMessage.value).toContain('has not answered')
    wrapper.unmount()
  })
})
