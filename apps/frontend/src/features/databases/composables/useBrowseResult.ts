import { onUnmounted, ref, watch, type Ref } from 'vue'
import type { DatabaseBrowseResponse } from '@/features/databases/types'
import { describeApiError } from '@/lib/api-error'

const POLL_MS = 2000
const MAX_POLLS = 60
const SLOW_MS = 6000

interface UseBrowseResultOptions {
  /** What is asked for. A new key asks again; null asks for nothing. */
  key: () => string | null
  fetch: (refresh: boolean) => Promise<DatabaseBrowseResponse>
  errorSummary: string
  /** Keep showing the last answer while the next one loads, instead of clearing it. */
  keepPrevious?: boolean
  /** Never take an earlier answer that the server still has. */
  startFresh?: boolean
}

export interface BrowseResult {
  data: Ref<DatabaseBrowseResponse | null>
  error: Ref<string | null>
  isBusy: Ref<boolean>
  /** Busy for long enough that the user should be told. */
  isSlow: Ref<boolean>
  refresh: () => void
  poke: () => void
}

/**
 * Asks the server for something in a database. The answer comes from a job, so the first
 * response is usually "loading": then it asks again until there is an answer. A realtime
 * event can `poke` it to ask right away.
 */
export function useBrowseResult(options: UseBrowseResultOptions): BrowseResult {
  const data = ref<DatabaseBrowseResponse | null>(null)
  const error = ref<string | null>(null)
  const isBusy = ref(false)
  const isSlow = ref(false)

  // Every new question gets a number, so a late answer to an old one is ignored.
  let question = 0
  let polls = 0
  let pollTimer: ReturnType<typeof setTimeout> | undefined
  let slowTimer: ReturnType<typeof setTimeout> | undefined

  function settle(): void {
    clearTimeout(pollTimer)
    clearTimeout(slowTimer)
    pollTimer = undefined
    isBusy.value = false
    isSlow.value = false
  }

  function start(refresh: boolean): void {
    settle()
    question += 1
    polls = 0
    error.value = null
    isBusy.value = true
    slowTimer = setTimeout(() => {
      isSlow.value = true
    }, SLOW_MS)
    void ask(question, refresh)
  }

  async function ask(asked: number, refresh: boolean): Promise<void> {
    try {
      const response = await options.fetch(refresh)

      if (asked !== question) {
        return
      }

      if (response.status === 'loading') {
        polls += 1

        if (polls > MAX_POLLS) {
          settle()
          error.value = 'The server has not answered after two minutes. Check that it is online, then try again.'

          return
        }

        pollTimer = setTimeout(() => {
          pollTimer = undefined
          void ask(asked, false)
        }, POLL_MS)

        return
      }

      settle()

      if (response.status === 'failed') {
        error.value = response.message ?? options.errorSummary
      } else {
        data.value = response
      }
    } catch (exception) {
      if (asked === question) {
        settle()
        error.value = describeApiError(exception, options.errorSummary)
      }
    }
  }

  function poke(): void {
    if (pollTimer === undefined) {
      return
    }

    clearTimeout(pollTimer)
    pollTimer = undefined
    void ask(question, false)
  }

  watch(options.key, (key) => {
    if (options.keepPrevious !== true) {
      data.value = null
    }

    if (key === null) {
      question += 1
      error.value = null
      settle()
    } else {
      start(options.startFresh === true)
    }
  }, { immediate: true })

  onUnmounted(() => {
    question += 1
    settle()
  })

  return { data, error, isBusy, isSlow, refresh: () => start(true), poke }
}
