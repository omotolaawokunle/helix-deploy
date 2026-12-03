import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, nextTick, ref } from 'vue'
import { useBrowseResult, type BrowseResult } from '@/features/databases/composables/useBrowseResult'
import type { DatabaseBrowseResponse } from '@/features/databases/types'

const answer = (fields: Partial<DatabaseBrowseResponse>): DatabaseBrowseResponse => fields as DatabaseBrowseResponse

describe('useBrowseResult', () => {
  const key = ref<string | null>('a')
  const fetch = vi.fn<(refresh: boolean) => Promise<DatabaseBrowseResponse>>()
  let wrapper: VueWrapper
  let result: BrowseResult

  function start(keepPrevious = false): void {
    wrapper = mount(defineComponent({
      setup() {
        result = useBrowseResult({ key: () => key.value, fetch, errorSummary: 'Unable to load.', keepPrevious })

        return () => null
      },
    }))
  }

  beforeEach(() => {
    vi.useFakeTimers()
    key.value = 'a'
    fetch.mockReset()
  })

  afterEach(() => {
    wrapper.unmount()
    vi.useRealTimers()
  })

  it('asks again until there is an answer, and says when it is slow', async () => {
    fetch.mockResolvedValue(answer({ status: 'loading' }))
    start()
    await flushPromises()
    expect(result.isBusy.value).toBe(true)
    expect(result.isSlow.value).toBe(false)

    await vi.advanceTimersByTimeAsync(6000)
    expect(fetch).toHaveBeenCalledTimes(4)
    expect(result.isSlow.value).toBe(true)

    fetch.mockResolvedValue(answer({ status: 'ready', tables: ['users'] }))
    await vi.advanceTimersByTimeAsync(2000)
    expect(result.data.value?.tables).toEqual(['users'])
    expect(result.isBusy.value).toBe(false)
    expect(result.isSlow.value).toBe(false)

    await vi.advanceTimersByTimeAsync(10_000)
    expect(fetch).toHaveBeenCalledTimes(5)
  })

  it('asks right away when the server says the answer is ready', async () => {
    fetch.mockResolvedValueOnce(answer({ status: 'loading' })).mockResolvedValue(answer({ status: 'ready' }))
    start()
    await flushPromises()

    result.poke()
    await flushPromises()
    expect(result.data.value?.status).toBe('ready')

    result.poke()
    expect(fetch).toHaveBeenCalledTimes(2)
  })

  it('ignores a late answer to an old question', async () => {
    let finishOld: (response: DatabaseBrowseResponse) => void = () => {}
    fetch.mockReturnValueOnce(new Promise((resolve) => {
      finishOld = resolve
    }))
    start()

    fetch.mockResolvedValue(answer({ status: 'ready', table: 'new' }))
    key.value = 'b'
    await flushPromises()
    finishOld(answer({ status: 'ready', table: 'old' }))
    await flushPromises()

    expect(result.data.value?.table).toBe('new')
  })

  it('shows why it failed and asks for a fresh answer on retry', async () => {
    fetch.mockResolvedValueOnce(answer({ status: 'failed', message: 'The database answered: no' }))
    start()
    await flushPromises()
    expect(result.error.value).toBe('The database answered: no')

    fetch.mockResolvedValueOnce(answer({ status: 'ready' }))
    result.refresh()
    expect(result.error.value).toBeNull()
    await flushPromises()
    expect(fetch).toHaveBeenLastCalledWith(true)
  })

  it('clears the old answer for a new question, unless told to keep it', async () => {
    fetch.mockResolvedValue(answer({ status: 'ready' }))
    start()
    await flushPromises()
    key.value = null
    await nextTick()
    expect(result.data.value).toBeNull()
    expect(result.isBusy.value).toBe(false)
    wrapper.unmount()

    key.value = 'a'
    start(true)
    await flushPromises()
    fetch.mockResolvedValue(answer({ status: 'loading' }))
    key.value = 'b'
    await flushPromises()
    expect(result.data.value).not.toBeNull()
    expect(result.isBusy.value).toBe(true)
  })

  it('gives up after two minutes', async () => {
    fetch.mockResolvedValue(answer({ status: 'loading' }))
    start()
    await vi.advanceTimersByTimeAsync(130_000)

    expect(result.error.value).toContain('has not answered')
    expect(result.isBusy.value).toBe(false)
  })
})
