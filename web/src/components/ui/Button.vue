<script setup lang="ts">
import Icon from './Icon.vue'

withDefaults(
  defineProps<{
    variant?: 'primary' | 'secondary' | 'ghost' | 'danger' | 'quiet'
    size?: 'sm' | 'md' | 'lg' | 'xl'
    loading?: boolean
    disabled?: boolean
    icon?: string
    type?: 'button' | 'submit'
    block?: boolean
  }>(),
  {
    variant: 'secondary',
    size: 'md',
    loading: false,
    disabled: false,
    icon: undefined,
    type: 'button',
    block: false,
  },
)
</script>

<template>
  <button
    :type="type"
    :disabled="disabled || loading"
    :aria-busy="loading || undefined"
    class="relative inline-flex select-none items-center justify-center gap-2 rounded-[var(--radius-control)] font-medium transition-[background,box-shadow,transform,color] duration-150 active:translate-y-px disabled:cursor-not-allowed disabled:opacity-55"
    :class="[
      {
        'bg-amber text-slate-950 shadow-[inset_0_-1px_0_rgba(0,0,0,0.18)] hover:bg-amber-400':
          variant === 'primary',
        'border border-[var(--line-strong)] bg-[var(--surface)] text-[var(--ink)] hover:bg-[var(--surface-2)]':
          variant === 'secondary',
        'text-[var(--ink-2)] hover:bg-[var(--surface-2)] hover:text-[var(--ink)]':
          variant === 'ghost',
        'bg-red-600 text-white hover:bg-red-700': variant === 'danger',
        'text-[var(--muted)] underline-offset-4 hover:text-[var(--ink)] hover:underline':
          variant === 'quiet',
      },
      {
        'h-8 px-3 text-small': size === 'sm',
        'h-10 px-4 text-body': size === 'md',
        'h-12 px-5 text-[15px]': size === 'lg',
        'min-h-14 px-6 text-base': size === 'xl',
      },
      block ? 'w-full' : '',
    ]"
  >
    <span
      v-if="loading"
      class="size-4 animate-spin rounded-full border-2 border-current border-r-transparent"
      aria-hidden="true"
    />
    <Icon v-else-if="icon" :name="icon" :size="size === 'sm' ? 15 : 18" />
    <slot />
  </button>
</template>
