import { createApp } from 'vue'
import { toast } from 'vue-sonner'
// vue-sonner v2 ships its layout (fixed position, stacking, animation) as a separate
// stylesheet. Without it toasts render inline at the end of the page.
import 'vue-sonner/style.css'
import './style.css'
import App from './App.vue'
import router from '@/router'
import { setApiUnauthorizedHandler } from '@/lib/axios'
import { initThemePreference } from '@/lib/theme'
import { pinia } from '@/stores'
import { useAuthStore } from '@/stores/auth'

initThemePreference()

const app = createApp(App)

const guestPaths = new Set(['/login', '/register', '/forgot-password', '/reset-password', '/verify-email', '/accept-invitation'])

setApiUnauthorizedHandler(async () => {
  const authStore = useAuthStore(pinia)
  authStore.clearAuth()

  const currentPath = router.currentRoute.value.path

  if (!guestPaths.has(currentPath)) {
    toast.info('Your session has ended. Sign in again to continue.', { id: 'session-ended' })
    await router.push({ path: '/login', query: { redirect: router.currentRoute.value.fullPath } })
  }
})

// Last line of defence: a render or watcher error should tell the user something
// went wrong instead of leaving a half-drawn page with no explanation.
app.config.errorHandler = (error, _instance, info) => {
  console.error(`[vue:${info}]`, error)
  toast.error('Something went wrong on this page', {
    id: 'unhandled-ui-error',
    description: 'Reload the page to try again. If it keeps happening, report it with the browser console output.',
  })
}

app.use(pinia)
app.use(router)
app.mount('#app')
