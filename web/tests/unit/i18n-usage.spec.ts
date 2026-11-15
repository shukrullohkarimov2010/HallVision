import { readdirSync, readFileSync, statSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'
import en from '@/i18n/en.json'
import ru from '@/i18n/ru.json'
import tg from '@/i18n/tg.json'

function walk(dir: string): string[] {
  return readdirSync(dir).flatMap((name) => {
    const p = join(dir, name)
    return statSync(p).isDirectory() ? walk(p) : /\.(vue|ts)$/.test(name) ? [p] : []
  })
}

const has = (dict: unknown, key: string): boolean =>
  key
    .split('.')
    .reduce<unknown>(
      (o, k) => (o && typeof o === 'object' ? (o as Record<string, unknown>)[k] : undefined),
      dict,
    ) !== undefined

/** Static `t('a.b')` / `te('a.b')` / `titleKey: 'a.b'` keys used in the source must exist in every dictionary. */
describe('i18n keys used in source exist', () => {
  const files = walk(join(__dirname, '../../src'))
  const used = new Map<string, string>()
  for (const f of files) {
    const src = readFileSync(f, 'utf8')
    for (const m of src.matchAll(/\b(?:t|te|\$t)\(\s*'([a-zA-Z0-9_.]+)'/g)) used.set(m[1], f)
    for (const m of src.matchAll(/(?:titleKey|labelKey|i18nKey):\s*'([a-zA-Z0-9_.]+)'/g))
      used.set(m[1], f)
  }
  it('finds some keys', () => expect(used.size).toBeGreaterThan(50))
  for (const [name, dict] of [
    ['ru', ru],
    ['tg', tg],
    ['en', en],
  ] as const) {
    it(`${name} has every static key`, () => {
      const missing = [...used.keys()].filter((k) => !has(dict, k))
      expect(missing).toEqual([])
    })
  }
})
