import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { computed, h, reactive } from 'vue'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { createMemoryHistory, createRouter } from 'vue-router'
import NotificationBell from '@/features/notifications/components/NotificationBell.vue'
import type { UserNotification } from '@/features/notifications/types'

const fetchUserNotifications = vi.fn()
const markUserNotificationRead = vi.fn()
const markAllUserNotificationsRead = vi.fn()
let pushed: ((notification: UserNotification) => void) | null = null

vi.mock('@/features/notifications/api', () => ({
  fetchUserNotifications: (...args: unknown[]) => fetchUserNotifications(...args),
  markUserNotificationRead: (...args: unknown[]) => markUserNotificationRead(...args),
  markAllUserNotificationsRead: (...args: unknown[]) => markAllUserNotificationsRead(...args),
}))
vi.mock('@/features/notifications/composables/useUserNotificationChannel', () => ({
  useUserNotificationChannel: (_userId: unknown, onCreated: (notification: UserNotification) => void) => {
    pushed = onCreated
  },
}))
vi.mock('@/composables/useActiveOrg', () => ({
  useActiveOrg: () => ({ orgId: computed(() => 'org-1'), currentOrg: computed(() => null) }),
}))
vi.mock('@/features/auth/stores/useAuthStore', () => ({
  useAuthStore: () => reactive({ user: { id: 'user-1' } }),
}))

function notification(overrides: Partial<UserNotification> = {}): UserNotification {
  return {
    id: 'n1',
    organizationId: 'org-1',
    event: 'deployment.failed',
    title: 'Deploy failed: acme.com',
    summary: 'composer install exited with code 1',
    path: '/deployments/d1',
    pathLabel: 'View deployment',
    readAt: null,
    createdAt: new Date().toISOString(),
    ...overrides,
  }
}

let wrapper: VueWrapper | null = null

async function mountBell() {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [{ path: '/:path(.*)*', component: { render: () => h('div') } }],
  })
  await router.push('/dashboard')
  await router.isReady()

  wrapper = mount(NotificationBell, { global: { plugins: [router] }, attachTo: document.body })
  await flushPromises()

  return router
}

async function openBell() {
  await wrapper!.get('[data-testid="notification-bell"]').trigger('click')
  await flushPromises()
}

describe('NotificationBell', () => {
  beforeEach(() => {
    fetchUserNotifications.mockResolvedValue({
      notifications: [notification(), notification({ id: 'n2', title: 'Database backup failed: billing' })],
      unreadCount: 12,
      hasMore: false,
    })
    markUserNotificationRead.mockResolvedValue(undefined)
    markAllUserNotificationsRead.mockResolvedValue(undefined)
  })

  afterEach(() => {
    wrapper?.unmount()
    wrapper = null
    pushed = null
    vi.clearAllMocks()
  })

  it('shows the unread count on the bell before it is opened, capped at 9+', async () => {
    await mountBell()

    expect(fetchUserNotifications).toHaveBeenCalledWith('org-1', { unread: true, page: 1 })
    expect(wrapper!.get('[data-testid="notification-count"]').text()).toBe('9+')
    expect(wrapper!.get('[data-testid="notification-bell"]').attributes('aria-label')).toBe('Notifications, 12 unread')
  })

  it('opens a notification: marks it read and goes to its page', async () => {
    const router = await mountBell()
    await openBell()

    document.querySelector<HTMLElement>('[data-testid="notification-n1"]')!.click()
    await flushPromises()

    expect(markUserNotificationRead).toHaveBeenCalledWith('n1')
    expect(router.currentRoute.value.path).toBe('/deployments/d1')
    expect(wrapper!.get('[data-testid="notification-count"]').text()).toBe('9+')
  })

  it('marks everything read and empties the unread tab', async () => {
    await mountBell()
    await openBell()

    document.querySelector<HTMLElement>('[data-testid="notification-mark-all"]')!.click()
    await flushPromises()

    expect(markAllUserNotificationsRead).toHaveBeenCalledWith('org-1')
    expect(wrapper!.find('[data-testid="notification-count"]').exists()).toBe(false)
    expect(document.querySelector('[data-testid="notification-empty"]')?.textContent).toContain('No unread notifications.')
  })

  it('adds a pushed notification for this organization and ignores other organizations', async () => {
    fetchUserNotifications.mockResolvedValue({ notifications: [], unreadCount: 0, hasMore: false })
    await mountBell()

    pushed!(notification({ id: 'other', organizationId: 'org-2' }))
    await flushPromises()
    expect(wrapper!.find('[data-testid="notification-count"]').exists()).toBe(false)

    pushed!(notification({ id: 'n9' }))
    await flushPromises()
    expect(wrapper!.get('[data-testid="notification-count"]').text()).toBe('1')
  })
})
