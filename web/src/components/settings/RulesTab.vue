<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { fieldErrors, toApiError } from '@/api/errors'
import { rulesApi } from '@/api/rules'
import type { NotificationRule, Role, RuleType, Zone } from '@/api/types'
import { zonesApi } from '@/api/venues'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import ErrorState from '@/components/ui/ErrorState.vue'
import Icon from '@/components/ui/Icon.vue'
import Input from '@/components/ui/Input.vue'
import Modal from '@/components/ui/Modal.vue'
import Skeleton from '@/components/ui/Skeleton.vue'
import Switch from '@/components/ui/Switch.vue'
import { durationParts } from '@/lib/units'
import { useUiStore } from '@/stores/ui'
import RoleChips from './RoleChips.vue'

const props = defineProps<{ venueId: number }>()
const { t } = useI18n()
const ui = useUiStore()

const RULE_TYPES: RuleType[] = [
  'wait_exceeded',
  'cleaning_exceeded',
  'long_stay',
  'device_offline',
  'camera_offline',
]
const ICONS: Record<RuleType, string> = {
  wait_exceeded: 'hand',
  cleaning_exceeded: 'broom',
  long_stay: 'clock',
  device_offline: 'cpu',
  camera_offline: 'video',
}
const RECIPIENTS: Role[] = ['waiter', 'host', 'manager', 'owner']
const ESCALATE: Role[] = ['manager', 'owner', 'host']
/** 06 §4.1 defaults, used when a missing rule type is added. */
const DEFAULTS: Record<RuleType, Omit<NotificationRule, 'id' | 'venue_id' | 'zone_id'>> = {
  wait_exceeded: {
    type: 'wait_exceeded',
    threshold_seconds: 300,
    repeat_seconds: 180,
    max_repeats: 3,
    recipient_roles: ['waiter', 'host'],
    escalate_after_seconds: 600,
    escalate_roles: ['manager'],
    quiet_hours: null,
    is_active: true,
  },
  cleaning_exceeded: {
    type: 'cleaning_exceeded',
    threshold_seconds: 600,
    repeat_seconds: 300,
    max_repeats: 2,
    recipient_roles: ['waiter', 'host'],
    escalate_after_seconds: null,
    escalate_roles: [],
    quiet_hours: null,
    is_active: true,
  },
  long_stay: {
    type: 'long_stay',
    threshold_seconds: 5400,
    repeat_seconds: null,
    max_repeats: 0,
    recipient_roles: ['host'],
    escalate_after_seconds: null,
    escalate_roles: [],
    quiet_hours: null,
    is_active: false,
  },
  device_offline: {
    type: 'device_offline',
    threshold_seconds: 300,
    repeat_seconds: null,
    max_repeats: 0,
    recipient_roles: ['manager', 'owner'],
    escalate_after_seconds: null,
    escalate_roles: [],
    quiet_hours: null,
    is_active: true,
  },
  camera_offline: {
    type: 'camera_offline',
    threshold_seconds: 300,
    repeat_seconds: null,
    max_repeats: 0,
    recipient_roles: ['manager'],
    escalate_after_seconds: null,
    escalate_roles: [],
    quiet_hours: null,
    is_active: true,
  },
}
const WITH_REPEAT: RuleType[] = ['wait_exceeded', 'cleaning_exceeded', 'long_stay']
const WITH_ESCALATION: RuleType[] = ['wait_exceeded', 'cleaning_exceeded']

const rules = ref<NotificationRule[]>([])
const zones = ref<Zone[]>([])
const loading = ref(true)
const failed = ref(false)
const busyId = ref<number | null>(null)

const missingTypes = computed(() =>
  RULE_TYPES.filter((ty) => !rules.value.some((r) => r.type === ty && r.zone_id === null)),
)

async function load(): Promise<void> {
  loading.value = true
  failed.value = false
  try {
    const [r, z] = await Promise.all([rulesApi.list(props.venueId), zonesApi.list(props.venueId)])
    rules.value = r.sort(
      (a, b) => RULE_TYPES.indexOf(a.type) - RULE_TYPES.indexOf(b.type) || a.id - b.id,
    )
    zones.value = z
  } catch {
    failed.value = true
  } finally {
    loading.value = false
  }
}
onMounted(load)

function dur(sec: number | null): string {
  if (sec === null) return '—'
  const p = durationParts(sec)
  return t(p.unit === 'seconds' ? 'common.seconds' : 'common.minutes', { n: p.n })
}
function summary(r: NotificationRule): string {
  const parts: string[] = [t('settings.rules.after', { time: dur(r.threshold_seconds) })]
  if (r.repeat_seconds && r.max_repeats)
    parts.push(t('settings.rules.repeatSummary', { time: dur(r.repeat_seconds), n: r.max_repeats }))
  if (r.escalate_after_seconds)
    parts.push(t('settings.rules.escalateSummary', { time: dur(r.escalate_after_seconds) }))
  return parts.join(' · ')
}
function zoneName(r: NotificationRule): string | null {
  return r.zone_id ? (zones.value.find((z) => z.id === r.zone_id)?.name ?? `#${r.zone_id}`) : null
}

async function toggle(r: NotificationRule, on: boolean): Promise<void> {
  busyId.value = r.id
  const prev = r.is_active
  r.is_active = on
  try {
    const updated = await rulesApi.update(r.id, { is_active: on })
    Object.assign(r, updated)
    ui.toast(t('common.saved'), 'success')
  } catch {
    r.is_active = prev
    ui.toast(t('errors.server_error'), 'error')
  } finally {
    busyId.value = null
  }
}

/* ---- edit / create modal ---- */
interface Draft {
  id: number | null
  type: RuleType
  zone_id: number | null
  threshold_min: string
  repeat_min: string
  max_repeats: string
  recipient_roles: Role[]
  escalate_min: string
  escalate_roles: Role[]
  quiet: boolean
  quiet_from: string
  quiet_to: string
  is_active: boolean
}
const editing = ref<Draft | null>(null)
const errors = ref<Record<string, string>>({})
const saving = ref(false)
const formError = ref<string | null>(null)

const minOf = (sec: number | null): string =>
  sec === null ? '' : String(Math.round((sec / 60) * 100) / 100)
const secOf = (m: string): number | null =>
  String(m).trim() === '' ? null : Math.round(Number(m) * 60)

function openEdit(r: NotificationRule): void {
  editing.value = {
    id: r.id,
    type: r.type,
    zone_id: r.zone_id,
    threshold_min: minOf(r.threshold_seconds),
    repeat_min: minOf(r.repeat_seconds),
    max_repeats: String(r.max_repeats),
    recipient_roles: [...r.recipient_roles],
    escalate_min: minOf(r.escalate_after_seconds),
    escalate_roles: [...r.escalate_roles],
    quiet: r.quiet_hours !== null,
    quiet_from: r.quiet_hours?.from ?? '01:00',
    quiet_to: r.quiet_hours?.to ?? '09:00',
    is_active: r.is_active,
  }
  errors.value = {}
  formError.value = null
}
function openCreate(type: RuleType): void {
  const d = DEFAULTS[type]
  openEdit({ ...d, id: 0, venue_id: props.venueId, zone_id: null })
  editing.value!.id = null
}

function validationMessage(): string {
  return t('validation.integer')
}

async function saveRule(): Promise<void> {
  const d = editing.value
  if (!d || saving.value) return
  errors.value = {}
  formError.value = null
  const threshold = secOf(d.threshold_min)
  const repeat = secOf(d.repeat_min)
  const escalate = secOf(d.escalate_min)
  const max = Number(d.max_repeats)
  if (threshold === null || !Number.isFinite(threshold) || threshold < 1)
    errors.value.threshold_seconds = validationMessage()
  if (!Number.isInteger(max) || max < 0 || max > 10)
    errors.value.max_repeats = t('validation.range', { min: 0, max: 10 })
  if (WITH_REPEAT.includes(d.type) && max > 0 && (repeat === null || repeat < 30 || repeat > 3600))
    errors.value.repeat_seconds = t('validation.range', { min: '0,5', max: 60 })
  if (escalate !== null && (escalate < 60 || escalate > 7200))
    errors.value.escalate_after_seconds = t('validation.range', { min: 1, max: 120 })
  if (!d.recipient_roles.length) errors.value.recipient_roles = t('settings.rules.rolesRequired')
  if (Object.keys(errors.value).length) return

  const body = {
    threshold_seconds: threshold,
    repeat_seconds: WITH_REPEAT.includes(d.type) ? repeat : null,
    max_repeats: WITH_REPEAT.includes(d.type) ? max : 0,
    recipient_roles: d.recipient_roles,
    escalate_after_seconds: WITH_ESCALATION.includes(d.type) ? escalate : null,
    escalate_roles: WITH_ESCALATION.includes(d.type) && escalate !== null ? d.escalate_roles : [],
    quiet_hours:
      d.quiet && d.type !== 'device_offline' ? { from: d.quiet_from, to: d.quiet_to } : null,
    is_active: d.is_active,
  }
  saving.value = true
  try {
    if (d.id === null) {
      const created = await rulesApi.create(props.venueId, {
        ...body,
        type: d.type,
        zone_id: d.zone_id,
      })
      rules.value = [...rules.value, created].sort(
        (a, b) => RULE_TYPES.indexOf(a.type) - RULE_TYPES.indexOf(b.type) || a.id - b.id,
      )
    } else {
      const updated = await rulesApi.update(d.id, body)
      rules.value = rules.value.map((r) => (r.id === d.id ? updated : r))
    }
    editing.value = null
    ui.toast(t('common.saved'), 'success')
  } catch (e) {
    const err = toApiError(e)
    errors.value = fieldErrors(err)
    if (!Object.keys(errors.value).length) formError.value = err.message || t('errors.server_error')
  } finally {
    saving.value = false
  }
}

const showsRepeat = computed(() => !!editing.value && WITH_REPEAT.includes(editing.value.type))
const showsEscalation = computed(
  () => !!editing.value && WITH_ESCALATION.includes(editing.value.type),
)
</script>

<template>
  <div class="flex flex-col gap-4" data-testid="settings-rules">
    <ErrorState v-if="failed" @retry="load" />
    <div v-else-if="loading" class="flex flex-col gap-3">
      <Skeleton v-for="i in 3" :key="i" block height="76px" />
    </div>
    <template v-else>
      <div class="flex flex-wrap items-center justify-between gap-3">
        <p class="max-w-xl text-[var(--muted)]">{{ t('settings.rules.intro') }}</p>
        <details v-if="missingTypes.length" class="relative" data-testid="settings-rule-add">
          <summary
            class="flex h-9 cursor-pointer list-none items-center gap-2 rounded-[var(--radius-control)] border border-[var(--line-strong)] bg-[var(--surface)] px-3 font-medium select-none"
          >
            <Icon name="plus" :size="16" />{{ t('settings.rules.add') }}
          </summary>
          <div class="hv-surface absolute right-0 z-20 mt-1 w-64 p-1.5 shadow-xl">
            <button
              v-for="ty in missingTypes"
              :key="ty"
              type="button"
              class="flex w-full items-center gap-2 rounded-lg px-2.5 py-2 text-left hover:bg-[var(--surface-2)]"
              :data-testid="`settings-rule-add-${ty}`"
              @click="openCreate(ty)"
            >
              <Icon :name="ICONS[ty]" :size="16" class="text-[var(--muted)]" />
              {{ t(`settings.rules.type.${ty}`) }}
            </button>
          </div>
        </details>
      </div>

      <EmptyState
        v-if="!rules.length"
        :title="t('settings.rules.emptyTitle')"
        :text="t('settings.rules.emptyText')"
        icon="bell"
      />

      <ul v-else class="flex flex-col gap-3">
        <li
          v-for="r in rules"
          :key="r.id"
          class="hv-surface flex flex-wrap items-center gap-x-4 gap-y-3 p-4"
          :data-testid="`settings-rule-${r.type}`"
        >
          <span
            class="grid size-10 shrink-0 place-items-center rounded-xl bg-[var(--surface-2)] text-[var(--ink-2)]"
          >
            <Icon :name="ICONS[r.type]" :size="20" />
          </span>
          <div class="min-w-0 flex-1 basis-56">
            <p class="flex flex-wrap items-center gap-2 font-semibold">
              {{ t(`settings.rules.type.${r.type}`) }}
              <Badge v-if="zoneName(r)" tone="info">{{ zoneName(r) }}</Badge>
            </p>
            <p class="tabular text-small text-[var(--muted)]">{{ summary(r) }}</p>
            <p class="mt-1 flex flex-wrap gap-1.5">
              <Badge v-for="role in r.recipient_roles" :key="role">{{
                t(`team.roles.${role}`)
              }}</Badge>
              <Badge v-if="r.quiet_hours" tone="violet">
                {{ t('settings.rules.quietShort', r.quiet_hours) }}
              </Badge>
            </p>
          </div>
          <div class="flex items-center gap-3">
            <Switch
              :model-value="r.is_active"
              :label="t('settings.rules.active')"
              class="[&>span:first-child]:sr-only"
              :disabled="busyId === r.id"
              :testid="`settings-rule-${r.type}-active`"
              @update:model-value="toggle(r, $event)"
            />
            <Button size="sm" :data-testid="`settings-rule-${r.type}-edit`" @click="openEdit(r)">
              {{ t('common.edit') }}
            </Button>
          </div>
        </li>
      </ul>
    </template>

    <Modal
      :open="editing !== null"
      :title="editing ? t(`settings.rules.type.${editing.type}`) : ''"
      size="lg"
      testid="settings-rule-modal"
      @close="editing = null"
    >
      <form v-if="editing" class="flex flex-col gap-5" novalidate @submit.prevent="saveRule">
        <p class="text-body text-[var(--muted)]">
          {{ t(`settings.rules.hint.${editing.type}`) }}
        </p>
        <div class="grid gap-4 sm:grid-cols-2">
          <Input
            v-model="editing.threshold_min"
            type="number"
            inputmode="decimal"
            :label="t('settings.rules.threshold')"
            :hint="
              editing.type === 'wait_exceeded'
                ? t('settings.rules.thresholdFromSettings')
                : t('settings.rules.minutes')
            "
            :error="errors.threshold_seconds"
            :disabled="editing.type === 'wait_exceeded'"
            testid="rule-threshold"
          />
          <template v-if="showsRepeat">
            <Input
              v-model="editing.repeat_min"
              type="number"
              inputmode="decimal"
              :label="t('settings.rules.repeat')"
              :hint="t('settings.rules.minutes')"
              :error="errors.repeat_seconds"
              testid="rule-repeat"
            />
            <Input
              v-model="editing.max_repeats"
              type="number"
              inputmode="numeric"
              :label="t('settings.rules.maxRepeats')"
              :hint="t('settings.rules.maxRepeatsHint')"
              :error="errors.max_repeats"
              testid="rule-max-repeats"
            />
          </template>
        </div>
        <div>
          <RoleChips
            v-model="editing.recipient_roles"
            :options="RECIPIENTS"
            :label="t('settings.rules.recipients')"
            testid="rule-recipients"
          />
          <p v-if="errors.recipient_roles" class="mt-1 text-small text-red-600" role="alert">
            {{ errors.recipient_roles }}
          </p>
        </div>
        <div v-if="showsEscalation" class="grid gap-4 sm:grid-cols-2">
          <Input
            v-model="editing.escalate_min"
            type="number"
            inputmode="decimal"
            :label="t('settings.rules.escalateAfter')"
            :hint="t('settings.rules.escalateHint')"
            :error="errors.escalate_after_seconds"
            testid="rule-escalate"
          />
          <RoleChips
            v-model="editing.escalate_roles"
            :options="ESCALATE"
            :label="t('settings.rules.escalateTo')"
            testid="rule-escalate-roles"
          />
        </div>
        <div v-if="editing.type !== 'device_offline'" class="flex flex-col gap-3">
          <Switch
            v-model="editing.quiet"
            :label="t('settings.rules.quiet')"
            :description="t('settings.rules.quietHint')"
            testid="rule-quiet"
          />
          <div v-if="editing.quiet" class="flex items-center gap-3">
            <input
              v-model="editing.quiet_from"
              type="time"
              :aria-label="t('settings.rules.quietFrom')"
              class="h-10 rounded-lg border border-[var(--line-strong)] bg-[var(--surface)] px-2 tabular"
            />
            <span class="text-[var(--muted)]" aria-hidden="true">–</span>
            <input
              v-model="editing.quiet_to"
              type="time"
              :aria-label="t('settings.rules.quietTo')"
              class="h-10 rounded-lg border border-[var(--line-strong)] bg-[var(--surface)] px-2 tabular"
            />
          </div>
        </div>
        <p v-if="formError" role="alert" class="text-body text-red-600">{{ formError }}</p>
        <button type="submit" class="sr-only" tabindex="-1">{{ t('common.save') }}</button>
      </form>
      <template #footer>
        <Button variant="ghost" @click="editing = null">{{ t('common.cancel') }}</Button>
        <Button variant="primary" :loading="saving" data-testid="rule-save" @click="saveRule">
          {{ t('common.save') }}
        </Button>
      </template>
    </Modal>
  </div>
</template>
