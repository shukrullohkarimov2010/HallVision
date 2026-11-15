import { createI18n } from 'vue-i18n'
import en from './en.json'
import tg from './tg.json'
import ru from './ru.json'

export type Locale = 'ru' | 'tg' | 'en'
export const SUPPORTED_LOCALES: Locale[] = ['ru', 'tg', 'en']
export const LOCALE_KEY = 'hv_locale'

export function isLocale(v: unknown): v is Locale {
  return typeof v === 'string' && (SUPPORTED_LOCALES as string[]).includes(v)
}

function initialLocale(): Locale {
  try {
    const saved = localStorage.getItem(LOCALE_KEY)
    if (isLocale(saved)) return saved
  } catch {
    /* storage unavailable */
  }
  return 'ru'
}

export const i18n = createI18n({
  legacy: false,
  locale: initialLocale(),
  fallbackLocale: 'ru',
  messages: { ru, tg, en },
  missingWarn: false,
  fallbackWarn: false,
})

if (typeof document !== 'undefined') document.documentElement.lang = i18n.global.locale.value

export function setLocale(locale: Locale): void {
  i18n.global.locale.value = locale
  document.documentElement.lang = locale
  try {
    localStorage.setItem(LOCALE_KEY, locale)
  } catch {
    /* storage unavailable */
  }
}

export function currentLocale(): Locale {
  return i18n.global.locale.value as Locale
}
