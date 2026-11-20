import {
  createRouter,
  createWebHistory,
  type RouteLocationNormalized,
  type RouteRecordRaw,
} from 'vue-router'
import type { PlanFeature } from '@/api/types'
import AuthLayout from '@/layouts/AuthLayout.vue'
import { isNative } from '@/mobile/platform'
import type { Ability } from '@/lib/permissions'
import { useAuthStore } from '@/stores/auth'
import { useOrgStore } from '@/stores/org'
import { useVenueStore } from '@/stores/venue'

declare module 'vue-router' {
  interface RouteMeta {
    guest?: boolean
    public?: boolean
    titleKey?: string
    ability?: Ability
    /** Plan feature: when missing, the layout shows the upsell screen instead of the page. */
    feature?: PlanFeature
    /** Route param holding the venue id (abilities are checked against that venue). */
    venueParam?: string
    noOrg?: boolean
  }
}

const DashboardLayout = () => import('@/layouts/DashboardLayout.vue')
const HallScreenLayout = () => import('@/layouts/HallScreenLayout.vue')
const WaiterLayout = () => import('@/layouts/WaiterLayout.vue')
const AdminLayout = () => import('@/layouts/AdminLayout.vue')

export const routes: RouteRecordRaw[] = [
  // Resolved entirely by the guard (role-based landing page); the component is never rendered.
  { path: '/', name: 'home', component: () => import('@/views/NotFoundView.vue') },
  {
    // what the platform is, for people who have not signed up yet
    path: '/welcome',
    component: () => import('@/views/WelcomeView.vue'),
    meta: { public: true, titleKey: 'welcome.title' },
  },
  {
    path: '/',
    component: AuthLayout,
    children: [
      {
        path: 'login',
        component: () => import('@/views/auth/LoginView.vue'),
        meta: { guest: true, titleKey: 'auth.login' },
      },
      {
        path: 'register',
        component: () => import('@/views/auth/RegisterView.vue'),
        meta: { guest: true, titleKey: 'auth.register' },
      },
      {
        path: 'forgot',
        component: () => import('@/views/auth/ForgotView.vue'),
        meta: { guest: true, titleKey: 'auth.forgot' },
      },
      {
        path: 'reset',
        component: () => import('@/views/auth/ResetView.vue'),
        meta: { guest: true, titleKey: 'auth.reset' },
      },
      {
        path: 'accept-invite',
        component: () => import('@/views/auth/AcceptInviteView.vue'),
        meta: { guest: true, public: true, titleKey: 'auth.acceptInvite' },
      },
      {
        path: 'select-org',
        component: () => import('@/views/auth/SelectOrgView.vue'),
        meta: { noOrg: true, titleKey: 'auth.chooseOrg' },
      },
    ],
  },
  {
    path: '/',
    component: DashboardLayout,
    children: [
      {
        path: 'dashboard',
        component: () => import('@/views/DashboardView.vue'),
        meta: { titleKey: 'nav.dashboard', ability: 'dashboard.view' },
      },
      {
        path: 'venues/new',
        component: () => import('@/views/VenueCreateView.vue'),
        meta: { titleKey: 'venue.create', ability: 'venue.create' },
      },
      {
        path: 'venues/:id/hall',
        component: () => import('@/views/hall/HallView.vue'),
        meta: { titleKey: 'nav.hall', ability: 'hall.view', venueParam: 'id' },
      },
      {
        path: 'venues/:id/analytics/:section(occupancy|waiting|turnover|flow|waiters|forecast)?',
        component: () => import('@/views/analytics/AnalyticsView.vue'),
        meta: { titleKey: 'nav.analytics', ability: 'analytics.light', venueParam: 'id' },
      },
      {
        path: 'venues/:id/events',
        component: () => import('@/views/EventsView.vue'),
        meta: { titleKey: 'nav.events', ability: 'events.view', venueParam: 'id' },
      },
      {
        path: 'venues/:id/setup',
        component: () => import('@/views/setup/SetupView.vue'),
        meta: { titleKey: 'nav.setup', ability: 'setup.access', venueParam: 'id' },
      },
      {
        path: 'venues/:id/settings',
        component: () => import('@/views/settings/SettingsView.vue'),
        meta: { titleKey: 'nav.settings', ability: 'venue.settings', venueParam: 'id' },
      },
      {
        path: 'venues/:id/team',
        component: () => import('@/views/team/TeamView.vue'),
        meta: { titleKey: 'nav.team', ability: 'team.manage', venueParam: 'id' },
      },
      {
        path: 'organization',
        component: () => import('@/views/OrganizationView.vue'),
        meta: { titleKey: 'nav.organization', ability: 'organization.view' },
      },
      {
        path: 'ai-reports',
        component: () => import('@/views/AiReportsView.vue'),
        meta: { titleKey: 'nav.aiReports', ability: 'ai_reports.view', feature: 'ai_reports' },
      },
      {
        path: 'audit',
        component: () => import('@/views/AuditView.vue'),
        meta: { titleKey: 'nav.audit', ability: 'audit.view' },
      },
      {
        path: 'profile',
        component: () => import('@/views/ProfileView.vue'),
        meta: { titleKey: 'nav.profile', noOrg: true },
      },
      {
        path: '403',
        component: () => import('@/views/ForbiddenView.vue'),
        meta: { titleKey: 'common.forbidden', noOrg: true },
      },
    ],
  },
  {
    path: '/hall/:venueId',
    component: HallScreenLayout,
    children: [
      {
        path: '',
        component: () => import('@/views/hall/HallScreenView.vue'),
        meta: { titleKey: 'nav.hallScreen', ability: 'hallscreen.view', venueParam: 'venueId' },
      },
    ],
  },
  {
    path: '/waiter',
    component: WaiterLayout,
    meta: { ability: 'waiter.app' },
    children: [
      {
        path: '',
        component: () => import('@/views/waiter/WaiterTablesView.vue'),
        meta: { titleKey: 'nav.waiter', ability: 'waiter.app' },
      },
      {
        path: 'tables/:id',
        component: () => import('@/views/waiter/WaiterTableView.vue'),
        meta: { titleKey: 'nav.waiter', ability: 'waiter.app' },
      },
      {
        path: 'notifications',
        component: () => import('@/views/waiter/WaiterNotificationsView.vue'),
        meta: { titleKey: 'waiter.notifications', ability: 'waiter.app' },
      },
      {
        path: 'shift',
        component: () => import('@/views/waiter/WaiterShiftView.vue'),
        meta: { titleKey: 'waiter.shift', ability: 'waiter.app' },
      },
      {
        path: 'profile',
        component: () => import('@/views/ProfileView.vue'),
        meta: { titleKey: 'nav.profile', ability: 'waiter.app' },
      },
    ],
  },
  {
    path: '/admin',
    component: AdminLayout,
    meta: { ability: 'admin', noOrg: true },
    children: [
      { path: '', redirect: '/admin/organizations' },
      {
        path: 'organizations',
        component: () => import('@/views/admin/AdminOrganizationsView.vue'),
        meta: { titleKey: 'admin.organizations', ability: 'admin', noOrg: true },
      },
      {
        path: 'devices',
        component: () => import('@/views/admin/AdminDevicesView.vue'),
        meta: { titleKey: 'admin.devices', ability: 'admin', noOrg: true },
      },
      {
        path: 'stats',
        component: () => import('@/views/admin/AdminStatsView.vue'),
        meta: { titleKey: 'admin.stats', ability: 'admin', noOrg: true },
      },
    ],
  },
  {
    path: '/:pathMatch(.*)*',
    component: () => import('@/views/NotFoundView.vue'),
    meta: { public: true, titleKey: 'common.notFound' },
  },
]

export const router = createRouter({
  history: createWebHistory(),
  routes,
  scrollBehavior: () => ({ top: 0 }),
})

function venueIdOf(to: RouteLocationNormalized): number | null {
  const param = [...to.matched].reverse().find((r) => r.meta.venueParam)?.meta.venueParam
  if (!param) return null
  const raw = to.params[param]
  const n = Number(Array.isArray(raw) ? raw[0] : raw)
  return Number.isFinite(n) && n > 0 ? n : null
}

/** The Capacitor shell or the installed PWA: people there already have an account, so no sales page. */
function isInstalledApp(): boolean {
  if (isNative()) return true
  return (
    typeof window !== 'undefined' &&
    typeof window.matchMedia === 'function' &&
    window.matchMedia('(display-mode: standalone)').matches
  )
}

/**
 * Guards (05 §2): no token → /login?redirect= (a guest on the bare root sees /welcome first, except inside
 * the installed app); wrong role → /403; several orgs → org picker.
 */
export async function guard(to: RouteLocationNormalized) {
  const auth = useAuthStore()
  const isGuest = to.matched.some((r) => r.meta.guest)
  const isPublic = to.matched.some((r) => r.meta.public)

  if (!auth.isAuthenticated) {
    if (to.name === 'home' && !isInstalledApp()) return { path: '/welcome', replace: true }
    if (isGuest || isPublic) return true
    return { path: '/login', query: { redirect: to.fullPath } }
  }

  await auth.ensureLoaded()
  if (!auth.isAuthenticated) return { path: '/login', query: { redirect: to.fullPath } }

  if (isGuest && !isPublic) return { path: '/' }

  const noOrg = to.matched.some((r) => r.meta.noOrg)
  if (!noOrg && auth.needsOrgChoice)
    return { path: '/select-org', query: { redirect: to.fullPath } }

  const venueId = venueIdOf(to)
  if (venueId !== null) useVenueStore().select(venueId)

  if (to.name === 'home') {
    const venues = useVenueStore()
    const needsVenue = !auth.can('dashboard.view')
    if (needsVenue && !venues.loaded) await venues.load()
    return { path: auth.home(venues.current?.id ?? null), replace: true }
  }

  for (const record of to.matched) {
    const ability = record.meta.ability
    if (ability && !auth.can(ability, venueId))
      return { path: '/403', query: { from: to.fullPath } }
  }

  if (auth.orgId) void useOrgStore().load()
  return true
}

router.beforeEach(guard)
