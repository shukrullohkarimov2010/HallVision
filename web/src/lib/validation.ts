import { z } from 'zod'

/**
 * Client-side form validation with zod. Rules mirror the server FormRequests; messages are i18n keys
 * (`validation.*`) with params, translated by the view. The server stays authoritative (422 → field errors).
 */
export type Msg = { key: string; params?: Record<string, unknown> }

const msg = (key: string, params?: Record<string, unknown>) => JSON.stringify({ key, params })

export const rules = {
  required: () => z.string().trim().min(1, msg('validation.required')),
  email: () => z.string().trim().min(1, msg('validation.required')).email(msg('validation.email')),
  /** Password policy of RegisterRequest: ≥ 10 chars, letters and digits. */
  password: () =>
    z
      .string()
      .min(10, msg('validation.password'))
      .regex(/\p{L}/u, msg('validation.password'))
      .regex(/\d/, msg('validation.password')),
  length: (min: number, max: number) =>
    z
      .string()
      .trim()
      .min(min, min <= 1 ? msg('validation.required') : msg('validation.min', { n: min }))
      .max(max, msg('validation.max', { n: max })),
  intRange: (min: number, max: number) =>
    z.coerce
      .number({ error: msg('validation.integer') })
      .int(msg('validation.integer'))
      .min(min, msg('validation.range', { min, max }))
      .max(max, msg('validation.range', { min, max })),
  totp: () => z.string().regex(/^\d{6}$/, msg('validation.code')),
  rtsp: () =>
    z
      .string()
      .trim()
      .regex(/^rtsps?:\/\/\S+$/i, msg('validation.rtsp')),
}

export const schemas = {
  login: z.object({ login: rules.required(), password: rules.required() }),
  register: z.object({
    name: rules.length(2, 120),
    email: rules.email(),
    password: rules.password(),
    organization_name: rules.length(2, 160),
    country: z.string().length(2),
    timezone: rules.required(),
  }),
  venue: z.object({ name: rules.length(2, 160), timezone: rules.required() }),
}

/** Returns `{field: Msg}` for the first issue of each field, or null when valid. */
export function validate<T extends z.ZodType>(
  schema: T,
  data: unknown,
): Record<string, Msg> | null {
  const res = schema.safeParse(data)
  if (res.success) return null
  const out: Record<string, Msg> = {}
  for (const issue of res.error.issues) {
    const field = issue.path.join('.')
    if (out[field]) continue
    try {
      out[field] = JSON.parse(issue.message) as Msg
    } catch {
      out[field] = { key: 'validation.required' }
    }
  }
  return out
}

/** 0..4 password strength for the meter: length, mixed case, digits, symbols. */
export function passwordStrength(pw: string): number {
  if (!pw) return 0
  let score = 0
  if (pw.length >= 10) score++
  if (pw.length >= 14) score++
  if (/[a-zа-яё]/.test(pw) && /[A-ZА-ЯЁ]/.test(pw)) score++
  if (/\d/.test(pw) && /[^\p{L}\d]/u.test(pw)) score++
  if (pw.length < 10) return Math.min(score, 1)
  return Math.min(4, Math.max(1, score))
}
