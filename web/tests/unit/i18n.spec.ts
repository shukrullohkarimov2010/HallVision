import { describe, expect, it } from 'vitest'
import en from '@/i18n/en.json'
import tg from '@/i18n/tg.json'
import ru from '@/i18n/ru.json'

const keys = (o: Record<string, unknown>, p = ''): string[] =>
  Object.entries(o).flatMap(([k, v]) =>
    typeof v === 'object' && v !== null
      ? keys(v as Record<string, unknown>, `${p}${k}.`)
      : [`${p}${k}`],
  )

describe('i18n dictionaries', () => {
  it('have identical key sets in ru/tg/en', () => {
    expect(keys(tg).sort()).toEqual(keys(ru).sort())
    expect(keys(en).sort()).toEqual(keys(ru).sort())
  })
})
