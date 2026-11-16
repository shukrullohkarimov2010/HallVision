import type { EChartsOption } from 'echarts'
import type { ChartTheme } from '@/composables/useChartTheme'

/**
 * ECharts option builders. One axis per chart, thin 2 px lines, a quiet grid, a legend for two or more series,
 * tooltips on hover (docs/05 section 3.4). Pure functions of data + theme so they can be unit-tested.
 */
export interface LineSeries {
  name: string
  data: (number | null)[]
  color: string
  dashed?: boolean
  area?: boolean
}

const axisText = (t: ChartTheme) => ({ color: t.muted, fontSize: 12 })

function tooltipBase(t: ChartTheme) {
  return {
    trigger: 'axis' as const,
    backgroundColor: t.surface,
    borderColor: t.line,
    textStyle: { color: t.ink, fontSize: 12 },
    confine: true,
  }
}

function base(t: ChartTheme, legend: boolean): EChartsOption {
  return {
    animationDuration: 300,
    textStyle: { fontFamily: 'Inter, system-ui, sans-serif' },
    grid: { left: 8, right: 16, top: legend ? 36 : 12, bottom: 8, containLabel: true },
    legend: legend
      ? {
          top: 0,
          left: 0,
          icon: 'roundRect',
          itemWidth: 14,
          itemHeight: 4,
          textStyle: { color: t.ink2, fontSize: 12 },
        }
      : { show: false },
  }
}

export function lineOption(args: {
  theme: ChartTheme
  categories: string[]
  series: LineSeries[]
  format: (v: number) => string
  yMax?: number
}): EChartsOption {
  const { theme: t, categories, series, format, yMax } = args
  return {
    ...base(t, series.length > 1),
    xAxis: {
      type: 'category',
      data: categories,
      boundaryGap: false,
      axisLine: { lineStyle: { color: t.line } },
      axisTick: { show: false },
      axisLabel: { ...axisText(t), hideOverlap: true },
    },
    yAxis: {
      type: 'value',
      min: 0,
      max: yMax,
      axisLabel: { ...axisText(t), formatter: (v: number) => format(v) },
      splitLine: { lineStyle: { color: t.line } },
    },
    tooltip: {
      ...tooltipBase(t),
      valueFormatter: (v: unknown) => (typeof v === 'number' ? format(v) : '-'),
    },
    series: series.map((s) => ({
      type: 'line' as const,
      name: s.name,
      data: s.data,
      showSymbol: false,
      symbolSize: 8,
      smooth: false,
      lineStyle: {
        width: 2,
        color: s.color,
        type: s.dashed ? ('dashed' as const) : ('solid' as const),
      },
      itemStyle: { color: s.color, borderColor: t.surface, borderWidth: 2 },
      areaStyle: s.area ? { color: s.color, opacity: t.dark ? 0.16 : 0.1 } : undefined,
      emphasis: { focus: 'series' as const },
    })),
  }
}

export interface BarSeries {
  name: string
  data: (number | null)[]
  color: string
}

export function barOption(args: {
  theme: ChartTheme
  categories: string[]
  series: BarSeries[]
  format: (v: number) => string
  horizontal?: boolean
}): EChartsOption {
  const { theme: t, categories, series, format, horizontal } = args
  const cat = {
    type: 'category' as const,
    data: categories,
    axisLine: { lineStyle: { color: t.line } },
    axisTick: { show: false },
    axisLabel: { ...axisText(t), hideOverlap: true },
    inverse: horizontal,
  }
  const val = {
    type: 'value' as const,
    min: 0,
    axisLabel: { ...axisText(t), formatter: (v: number) => format(v) },
    splitLine: { lineStyle: { color: t.line } },
  }
  return {
    ...base(t, series.length > 1),
    xAxis: horizontal ? val : cat,
    yAxis: horizontal ? cat : val,
    tooltip: {
      ...tooltipBase(t),
      axisPointer: { type: 'shadow' },
      valueFormatter: (v: unknown) => (typeof v === 'number' ? format(v) : '-'),
    },
    series: series.map((s) => ({
      type: 'bar' as const,
      name: s.name,
      data: s.data,
      barMaxWidth: 28,
      barGap: '12%',
      itemStyle: {
        color: s.color,
        borderColor: t.surface,
        borderWidth: 1,
        borderRadius: horizontal ? [0, 4, 4, 0] : [4, 4, 0, 0],
      },
      emphasis: { focus: 'series' as const },
    })),
  }
}

/** Weekday x hour matrix (0..1 occupancy). `rows` are the labels of the 7 weekdays, Monday first. */
export function heatmapOption(args: {
  theme: ChartTheme
  rows: string[]
  hours: number[]
  cells: [number, number, number | null][]
  format: (v: number) => string
  valueLabel: string
}): EChartsOption {
  const { theme: t, rows, hours, cells, format, valueLabel } = args
  return {
    animationDuration: 300,
    textStyle: { fontFamily: 'Inter, system-ui, sans-serif' },
    grid: { left: 8, right: 16, top: 8, bottom: 44, containLabel: true },
    tooltip: {
      backgroundColor: t.surface,
      borderColor: t.line,
      textStyle: { color: t.ink, fontSize: 12 },
      confine: true,
      formatter: (p: unknown) => {
        const [x, y, v] = (p as { value: [number, number, number | null] }).value
        return `${rows[y]}, ${String(hours[x]).padStart(2, '0')}:00<br/>${valueLabel}: <b>${
          v === null ? '-' : format(v)
        }</b>`
      },
    },
    xAxis: {
      type: 'category',
      data: hours.map((h) => String(h).padStart(2, '0')),
      splitArea: { show: false },
      axisLine: { show: false },
      axisTick: { show: false },
      axisLabel: axisText(t),
    },
    yAxis: {
      type: 'category',
      data: rows,
      inverse: true,
      axisLine: { show: false },
      axisTick: { show: false },
      axisLabel: axisText(t),
    },
    visualMap: {
      min: 0,
      max: 1,
      calculable: false,
      orient: 'horizontal',
      left: 'center',
      bottom: 0,
      itemWidth: 12,
      itemHeight: 120,
      text: [format(1), format(0)],
      textStyle: { color: t.muted, fontSize: 12 },
      inRange: { color: t.ramp },
    },
    series: [
      {
        type: 'heatmap',
        data: cells.filter((c) => c[2] !== null),
        itemStyle: { borderColor: t.surface, borderWidth: 2, borderRadius: 3 },
        emphasis: { itemStyle: { borderColor: t.ink, borderWidth: 1 } },
        label: { show: false },
      },
    ],
  }
}

/** Matrix cells from the API: `dow` is ISO (Monday = 1), Sunday may come as 0 or 7. Returns [hourIndex, rowIndex, value]. */
export function matrixCells(
  matrix: { dow: number; hour: number; occupancy: number | null }[],
  hours: number[],
): [number, number, number | null][] {
  const hourIdx = new Map(hours.map((h, i) => [h, i]))
  const out: [number, number, number | null][] = []
  for (const m of matrix) {
    const x = hourIdx.get(m.hour)
    if (x === undefined) continue
    const y = m.dow === 0 || m.dow === 7 ? 6 : Math.min(5, Math.max(0, m.dow - 1))
    out.push([x, y, m.occupancy])
  }
  return out
}
