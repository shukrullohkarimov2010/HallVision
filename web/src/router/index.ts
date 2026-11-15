import { createRouter, createWebHistory, type RouteRecordRaw } from 'vue-router'
import AdminLayout from '@/layouts/AdminLayout.vue'
import AuthLayout from '@/layouts/AuthLayout.vue'
import DashboardLayout from '@/layouts/DashboardLayout.vue'
import HallScreenLayout from '@/layouts/HallScreenLayout.vue'
import WaiterLayout from '@/layouts/WaiterLayout.vue'
import { useAuthStore } from '@/stores/auth'
import LoginView from '@/views/LoginView.vue'
import PlaceholderView from '@/views/PlaceholderView.vue'

const page = (path: string, titleKey: string, guest = false): RouteRecordRaw => ({
  path,
  component: PlaceholderView,
  meta: { titleKey, guest },
})

export const routes: RouteRecordRaw[] = [
  {
    path: '/',
    component: AuthLayout,
    children: [
      { path: 'login', component: LoginView, meta: { guest: true } },
      page('register', 'auth.register', true),
      page('forgot', 'auth.forgot', true),
      page('reset', 'auth.reset', true),
      page('accept-invite', 'auth.acceptInvite', true),
    ],
  },
  {
    path: '/',
    component: DashboardLayout,
    children: [
      { path: '', redirect: '/dashboard' },
      page('dashboard', 'nav.dashboard'),
      page('venues/:id/hall', 'nav.hall'),
      page('venues/:id/analytics/:section?', 'nav.analytics'),
      page('venues/:id/events', 'nav.events'),
      page('venues/:id/setup', 'nav.setup'),
      page('venues/:id/settings', 'nav.settings'),
      page('venues/:id/team', 'nav.team'),
      page('organization', 'nav.organization'),
      page('ai-reports', 'nav.aiReports'),
      page('audit', 'nav.audit'),
      page('profile', 'nav.profile'),
    ],
  },
  { path: '/hall/:venueId', component: HallScreenLayout, children: [page('', 'nav.hall')] },
  {
    path: '/waiter',
    component: WaiterLayout,
    children: [
      page('', 'nav.waiter'),
      page('tables/:id', 'nav.waiter'),
      page('notifications', 'nav.waiter'),
      page('shift', 'nav.waiter'),
    ],
  },
  { path: '/admin', component: AdminLayout, children: [page(':section(.*)*', 'nav.admin')] },
  { path: '/:pathMatch(.*)*', component: PlaceholderView, meta: { titleKey: 'common.notFound' } },
]

export const router = createRouter({ history: createWebHistory(), routes })

router.beforeEach((to) => {
  const auth = useAuthStore()
  const guest = to.matched.some((r) => r.meta.guest)
  const open = to.meta.titleKey === 'common.notFound'
  if (!guest && !open && !auth.isAuthenticated) {
    return { path: '/login', query: { redirect: to.fullPath } }
  }
  if (guest && auth.isAuthenticated && to.path === '/login') return { path: '/dashboard' }
  return true
})
