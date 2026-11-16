import { describe, expect, it } from 'vitest'
import { fieldErrors, toApiError, type ApiError } from '@/api/errors'

describe('toApiError', () => {
  it('passes an already normalized ApiError through (the http interceptor rejects with one)', () => {
    const e: ApiError = {
      status: 429,
      code: 'rate_limited',
      message: 'slow down',
      details: {},
    }
    expect(toApiError(e)).toBe(e)
  })

  it('keeps 422 field messages readable after the interceptor', () => {
    const e: ApiError = {
      status: 422,
      code: 'validation_failed',
      message: 'invalid',
      details: { period_start: ['bad date'] },
    }
    expect(fieldErrors(toApiError(e))).toEqual({ period_start: 'bad date' })
  })

  it('wraps unknown values as server_error', () => {
    expect(toApiError('boom').code).toBe('server_error')
  })
})
