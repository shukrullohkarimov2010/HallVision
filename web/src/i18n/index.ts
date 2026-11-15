import { createI18n } from 'vue-i18n'
import en from './en.json'
import tg from './tg.json'
import ru from './ru.json'

export type Locale = 'ru' | 'tg' | 'en'
export const SUPPORTED_LOCALES: Locale[] = ['ru', 'tg', 'en']

export const i18n = createI18n({
  legacy: false,
  locale: 'ru',
  fallbackLocale: 'ru',
  messages: { ru, tg, en },
})

export function setLocale(locale: Locale): void {
  i18n.global.locale.value = locale
  document.documentElement.lang = locale
}
