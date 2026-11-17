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
    class="relative inline-flex select-none items-center justify-center gap-2 rounded-[var(--radius-control)] font-semibold tracking-[-0.005em] transition-[background,box-shadow,transform,color] duration-150 active:scale-[0.985] disabled:cursor-not-allowed disabled:opacity-50"
    :class="[
      {
        'bg-brand text-on-brand hover:bg-brand-strong': variant === 'primary',
        'border border-[var(--line-strong)] bg-[var(--surface)] text-[var(--ink)] hover:border-[var(--ink-2)] hover:bg-[var(--surface-2)]':
          variant === 'secondary',
        'text-[var(--ink-2)] hover:bg-[var(--surface-2)] hover:text-[var(--ink)]':
          variant === 'ghost',
        'bg-red-600 text-white hover:bg-red-700': variant === 'danger',
        'text-[var(--muted)] underline-offset-4 hover:text-[var(--ink)] hover:underline':
          variant === 'quiet',
      },
      {
        'h-9 px-3.5 text-small': size === 'sm',
        'h-11 px-4.5 text-body': size === 'md',
        'h-13 px-6 text-[16px]': size === 'lg',
        'min-h-16 px-6 text-[18px]': size === 'xl',
      },
      block ? 'w-full' : '',
    ]"
  >
    <span
      v-if="loading"
      class="size-4 animate-spin rounded-full border-2 border-current border-r-transparent"
      aria-hidden="true"
    />
    <Icon v-else-if="icon" :name="icon" :size="size === 'sm' ? 16 : size === 'xl' ? 22 : 19" />
    <slot />
  </button>
</template>
