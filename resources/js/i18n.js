import { usePage } from '@inertiajs/vue3'

/**
 * Translate a UI string. Keys are the English text; dictionaries live in
 * lang/<locale>.json (shared by the server as `translations`).
 *   t('Hello :name', { name: 'Ana' })
 */
export function t(key, replace = {}) {
  const dict = usePage().props.translations ?? {}
  let text = dict[key] ?? key
  for (const [k, v] of Object.entries(replace)) {
    text = text.replaceAll(`:${k}`, v)
  }
  return text
}

export function locale() {
  return usePage().props.locale ?? 'en'
}

/** Vue plugin: $t() in templates */
export const I18n = {
  install(app) {
    app.config.globalProperties.$t = t
  },
}
