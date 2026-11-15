import { reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import type { z } from 'zod'
import { fieldErrors, toApiError, type ApiError } from '@/api/errors'
import { validate, type Msg } from '@/lib/validation'

/**
 * Form state with zod validation, server 422 mapping and double-submit protection (05 §7).
 * `submit(fn)` runs only when valid and not already pending.
 */
export function useForm<T extends Record<string, unknown>>(initial: T, schema?: z.ZodType) {
  const { t, te } = useI18n()
  const values = reactive({ ...initial }) as T
  const errors = reactive<Record<string, string>>({})
  const pending = ref(false)
  const formError = ref<string | null>(null)

  function translate(m: Msg): string {
    return t(m.key, m.params ?? {})
  }

  function clear(): void {
    for (const k of Object.keys(errors)) delete errors[k]
    formError.value = null
  }

  function check(): boolean {
    clear()
    if (!schema) return true
    const res = validate(schema, values)
    if (!res) return true
    for (const [k, m] of Object.entries(res)) errors[k] = translate(m)
    return false
  }

  function applyApiError(err: ApiError): void {
    const fields = fieldErrors(err)
    for (const [k, v] of Object.entries(fields)) errors[k] = v
    if (!Object.keys(fields).length || err.code !== 'validation_failed') {
      formError.value =
        err.message ||
        (te(`errors.${err.code}`) ? t(`errors.${err.code}`) : t('errors.server_error'))
      if (te(`errors.${err.code}`) && err.code !== 'validation_failed')
        formError.value = t(`errors.${err.code}`)
    }
  }

  async function submit<R>(fn: (v: T) => Promise<R>): Promise<R | undefined> {
    if (pending.value || !check()) return undefined
    pending.value = true
    try {
      return await fn(values)
    } catch (e) {
      applyApiError(toApiError(e))
      return undefined
    } finally {
      pending.value = false
    }
  }

  return { values, errors, pending, formError, submit, check, clear, applyApiError }
}
