import { describe, expect, it } from 'vitest'
import { passwordStrength, schemas, validate } from '@/lib/validation'

describe('validation (mirrors server rules)', () => {
  it('login requires both fields', () => {
    expect(validate(schemas.login, { login: 'a@b.kz', password: 'x' })).toBeNull()
    const errors = validate(schemas.login, { login: '', password: '' })
    expect(errors?.login.key).toBe('validation.required')
    expect(errors?.password.key).toBe('validation.required')
  })

  const base = {
    name: 'Aidar',
    email: 'a@b.kz',
    organization_name: 'Cafe',
    country: 'KZ',
    timezone: 'Asia/Almaty',
  }

  it('register: password needs 10+ chars with letters and digits', () => {
    expect(validate(schemas.register, { ...base, password: 'abcdefghij' })?.password.key).toBe(
      'validation.password',
    )
    expect(validate(schemas.register, { ...base, password: '1234567890' })?.password.key).toBe(
      'validation.password',
    )
    expect(validate(schemas.register, { ...base, password: 'abc1234567' })).toBeNull()
    expect(validate(schemas.register, { ...base, password: 'пароль12345' })).toBeNull()
  })

  it('register: a bad email is reported on the field', () => {
    const res = validate(schemas.register, { ...base, email: 'nope', password: 'abc1234567' })
    expect(res?.email.key).toBe('validation.email')
  })

  it('password strength meter stays in 0..4 and grows with variety', () => {
    expect(passwordStrength('')).toBe(0)
    expect(passwordStrength('short1')).toBeLessThanOrEqual(1)
    expect(passwordStrength('abcdefghi1')).toBeGreaterThanOrEqual(1)
    expect(passwordStrength('Abcdefghijk1!xyz')).toBe(4)
  })
})
