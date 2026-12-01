import { describe, expect, it, vi } from 'vitest'
import { AxiosError, type AxiosResponse } from 'axios'

vi.mock('vue-sonner', () => ({ toast: { error: vi.fn() } }))

import { toast } from 'vue-sonner'
import { apiErrorReason, describeApiError, extractApiErrorMessage, toastApiError } from '@/lib/api-error'

function httpError(status: number, data: unknown = {}): AxiosError {
  const error = new AxiosError('Request failed')
  error.response = { status, data, statusText: '', headers: {}, config: {} as never } as AxiosResponse

  return error
}

describe('apiErrorReason', () => {
  it('returns the server message when it is specific', () => {
    expect(apiErrorReason(httpError(409, { message: 'A deployment is already in progress for this site.' })))
      .toBe('A deployment is already in progress for this site.')
  })

  it('prefers the first validation message on 422', () => {
    expect(apiErrorReason(httpError(422, {
      message: 'The given data was invalid.',
      errors: { deployBranch: ['The deploy branch field is required.'] },
    }))).toBe('The deploy branch field is required.')
  })

  it("replaces Laravel's generic messages with an actionable one", () => {
    expect(apiErrorReason(httpError(403, { message: 'This action is unauthorized.' })))
      .toMatch(/permission/)
    expect(apiErrorReason(httpError(500, { message: 'Server Error' })))
      .toMatch(/unexpected error/)
  })

  it('explains network failures', () => {
    expect(apiErrorReason(new AxiosError('Network Error'))).toMatch(/Can't reach/)
  })

  it('returns null for non-HTTP errors and cancelled requests', () => {
    expect(apiErrorReason(new Error('boom'))).toBeNull()
    expect(apiErrorReason(new AxiosError('canceled', 'ERR_CANCELED'))).toBeNull()
  })
})

describe('describeApiError / extractApiErrorMessage', () => {
  it('appends the reason to the summary', () => {
    expect(describeApiError(httpError(404), 'Unable to load site.'))
      .toBe('Unable to load site. It may have been deleted, or you no longer have access to it.')
  })

  it('falls back when there is no reason', () => {
    expect(describeApiError(new Error('x'), 'Unable to load site.')).toBe('Unable to load site.')
    expect(extractApiErrorMessage(new Error('x'), 'Fallback')).toBe('Fallback')
  })
})

describe('toastApiError', () => {
  it('puts the reason in the description', () => {
    toastApiError('Deploy failed', httpError(503, { message: 'Cannot connect to server.' }))

    expect(toast.error).toHaveBeenCalledWith('Deploy failed', {
      description: 'Cannot connect to server.',
      duration: 8000,
    })
  })
})
