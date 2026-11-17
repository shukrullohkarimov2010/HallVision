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
  ink: '#0d1a16',
  ink2: '#33443e',
  muted: '#5a6b64',
  line: '#d6ded9',
  surface: '#ffffff',
  primary: '#0b6b5d',
  reference: '#8fa198',
  accent: '#d97706',
  ramp: ['#e6f1ed', '#a9d6cb', '#4fae9d', '#0b6b5d', '#06382f'],
}
const DARK: ChartTheme = {
  dark: true,
  ink: '#e8f1ec',
  ink2: '#b6c8c0',
  muted: '#8a9d94',
  line: '#213631',
  surface: '#111e1a',
  primary: '#3cc8ae',
  reference: '#5f7a70',
  accent: '#fbbf24',
  ramp: ['#182923', '#1d5a4f', '#2a9b86', '#3cc8ae', '#b8f0e2'],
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
