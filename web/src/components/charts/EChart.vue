<script setup lang="ts">
import { BarChart, HeatmapChart, LineChart } from 'echarts/charts'
import {
  GridComponent,
  LegendComponent,
  TooltipComponent,
  VisualMapComponent,
} from 'echarts/components'
import { use } from 'echarts/core'
import { CanvasRenderer } from 'echarts/renderers'
import type { EChartsOption } from 'echarts'
import VChart from 'vue-echarts'

use([
  LineChart,
  BarChart,
  HeatmapChart,
  GridComponent,
  TooltipComponent,
  LegendComponent,
  VisualMapComponent,
  CanvasRenderer,
])

/** Thin wrapper: tree-shaken ECharts (loaded with the analytics routes only), auto-resize, accessible name. */
withDefaults(
  defineProps<{ option: EChartsOption; height?: number; label: string; testid?: string }>(),
  { height: 280, testid: undefined },
)
</script>

<template>
  <div role="img" :aria-label="label" :data-testid="testid" :style="{ height: `${height}px` }">
    <VChart :option="option" autoresize :style="{ height: `${height}px`, width: '100%' }" />
  </div>
</template>
