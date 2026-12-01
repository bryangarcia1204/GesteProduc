import { reactive } from 'vue'

export const toasts = reactive([])
let id = 0

export function toast(text, kind = 'info', ms = 3500) {
  const t = { id: ++id, text, kind }
  toasts.push(t)
  setTimeout(() => {
    const i = toasts.indexOf(t)
    if (i >= 0) toasts.splice(i, 1)
  }, ms)
}
