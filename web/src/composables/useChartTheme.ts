import { onBeforeUnmount, onMounted, ref } from 'vue'

/** Colours for ECharts (canvas cannot read CSS variables), one validated set per theme. */
export interface ChartTheme {
  dark: boolean
  ink: string
  ink2: string
  muted: string
  line: string
  surface: string
  /** the entity "today / this period" */
  primary: string
  /** the entity "typical / reference", always quieter than the primary */
  reference: string
  /** a second measure that must stay distinguishable from the primary (p90, out, ...) */
  accent: string
  /** single-hue sequential ramp, light to strong (dark mode: dim to bright) */
  ramp: string[]
}

const LIGHT: ChartTheme = {
  dark: false,
  ink: '#0f172a',
  ink2: '#334155',
  muted: '#64748b',
  line: '#e2e8f0',
  surface: '#ffffff',
  primary: '#d97706',
  reference: '#94a3b8',
  accent: '#2563eb',
  ramp: ['#f1f5f9', '#fde68a', '#f59e0b', '#b45309', '#78350f'],
}
const DARK: ChartTheme = {
  dark: true,
  ink: '#e6ebf5',
  ink2: '#b8c2d6',
  muted: '#8592ab',
  line: '#1f2b45',
  surface: '#111a2e',
  primary: '#fbbf24',
  reference: '#64748b',
  accent: '#60a5fa',
  ramp: ['#17223a', '#5b3a12', '#b45309', '#f59e0b', '#fde68a'],
}

export const themeFor = (dark: boolean): ChartTheme => (dark ? DARK : LIGHT)

/** Reactive chart theme that follows the `dark` class on <html> (set by the ui store). */
export function useChartTheme() {
  const theme = ref<ChartTheme>(themeFor(document.documentElement.classList.contains('dark')))
  let observer: MutationObserver | null = null
  onMounted(() => {
    observer = new MutationObserver(() => {
      theme.value = themeFor(document.documentElement.classList.contains('dark'))
    })
    observer.observe(document.documentElement, { attributes: true, attributeFilter: ['class'] })
  })
  onBeforeUnmount(() => observer?.disconnect())
  return theme
}
