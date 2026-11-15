<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { toApiError } from '@/api/errors'
import { shiftsApi, type ShiftDto } from '@/api/shifts'
import { teamApi, type TeamMember } from '@/api/team'
import type { Table, Zone } from '@/api/types'
import { tablesApi, zonesApi } from '@/api/venues'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import ErrorState from '@/components/ui/ErrorState.vue'
import Icon from '@/components/ui/Icon.vue'
import SaveBar from '@/components/ui/SaveBar.vue'
import Select from '@/components/ui/Select.vue'
import Skeleton from '@/components/ui/Skeleton.vue'
import { useVenueTime } from '@/composables/useVenueTime'
import { useAuthStore } from '@/stores/auth'
import { useUiStore } from '@/stores/ui'

const props = defineProps<{ venueId: number }>()
const { t } = useI18n()
const auth = useAuthStore()
const ui = useUiStore()
const { time } = useVenueTime()

const shifts = ref<ShiftDto[]>([])
const members = ref<TeamMember[]>([])
const zones = ref<Zone[]>([])
const tables = ref<Table[]>([])
const loading = ref(true)
const failed = ref(false)
const starting = ref(false)
const endingId = ref<number | null>(null)
const saving = ref(false)
const selectedUser = ref<number>(auth.user?.id ?? 0)
const openTables = ref<number | null>(null)

/** Draft of the assignment matrix: shift id → { zones, tables }. */
interface Pick {
  zones: Set<number>
  tables: Set<number>
}
const drafts = ref<Record<number, Pick>>({})
const original = ref<Record<number, string>>({})

const keyOf = (p: Pick) =>
  JSON.stringify([[...p.zones].sort((a, b) => a - b), [...p.tables].sort((a, b) => a - b)])
function pickOf(s: ShiftDto): Pick {
  return {
    zones: new Set(s.assignments.filter((a) => a.zone_id).map((a) => a.zone_id as number)),
    tables: new Set(s.assignments.filter((a) => a.table_id).map((a) => a.table_id as number)),
  }
}
function resetDrafts(): void {
  drafts.value = Object.fromEntries(shifts.value.map((s) => [s.id, pickOf(s)]))
  original.value = Object.fromEntries(shifts.value.map((s) => [s.id, keyOf(pickOf(s))]))
}

const dirtyIds = computed(() =>
  shifts.value
    .filter((s) => drafts.value[s.id] && keyOf(drafts.value[s.id]) !== original.value[s.id])
    .map((s) => s.id),
)

/** Distinct people (a person may hold several memberships); sorted by name. */
const people = computed(() => {
  const map = new Map<number, string>()
  for (const m of members.value) map.set(m.user.id, m.user.name)
  const me = auth.user
  if (me && !map.has(me.id)) map.set(me.id, me.name)
  const onShift = new Set(shifts.value.map((s) => s.user.id))
  return [...map.entries()]
    .filter(([id]) => !onShift.has(id))
    .sort((a, b) => a[1].localeCompare(b[1]))
    .map(([value, label]) => ({ value, label }))
})

async function load(): Promise<void> {
  loading.value = true
  failed.value = false
  try {
    const [s, z, tb, m] = await Promise.all([
      shiftsApi.list(props.venueId, { active: true }),
      zonesApi.list(props.venueId),
      tablesApi.list(props.venueId),
      teamApi.list(props.venueId).catch(() => [] as TeamMember[]),
    ])
    shifts.value = s
    zones.value = z
    tables.value = tb
    members.value = m
    resetDrafts()
    if (!people.value.some((p) => p.value === selectedUser.value))
      selectedUser.value = people.value[0]?.value ?? 0
  } catch {
    failed.value = true
  } finally {
    loading.value = false
  }
}
onMounted(load)

async function start(): Promise<void> {
  if (!selectedUser.value || starting.value) return
  starting.value = true
  try {
    const own = selectedUser.value === auth.user?.id
    const shift = await shiftsApi.start(props.venueId, own ? undefined : selectedUser.value)
    shifts.value = [shift, ...shifts.value]
    drafts.value[shift.id] = pickOf(shift)
    original.value[shift.id] = keyOf(pickOf(shift))
    selectedUser.value = people.value[0]?.value ?? 0
    ui.toast(t('team.shifts.started'), 'success')
  } catch (e) {
    const err = toApiError(e)
    ui.toast(
      err.code === 'conflict'
        ? t('team.shifts.alreadyRunning')
        : err.message || t('errors.server_error'),
      'error',
    )
  } finally {
    starting.value = false
  }
}

async function end(s: ShiftDto): Promise<void> {
  endingId.value = s.id
  try {
    await shiftsApi.end(s.id)
    shifts.value = shifts.value.filter((x) => x.id !== s.id)
    delete drafts.value[s.id]
    ui.toast(t('team.shifts.ended'), 'success')
  } catch (e) {
    ui.toast(toApiError(e).message || t('errors.server_error'), 'error')
  } finally {
    endingId.value = null
  }
}

function toggleZone(shiftId: number, zoneId: number): void {
  const p = drafts.value[shiftId]
  if (!p) return
  if (p.zones.has(zoneId)) p.zones.delete(zoneId)
  else p.zones.add(zoneId)
  drafts.value = { ...drafts.value }
}
function toggleTable(shiftId: number, tableId: number): void {
  const p = drafts.value[shiftId]
  if (!p) return
  if (p.tables.has(tableId)) p.tables.delete(tableId)
  else p.tables.add(tableId)
  drafts.value = { ...drafts.value }
}

async function saveAll(): Promise<void> {
  if (saving.value) return
  saving.value = true
  try {
    for (const id of dirtyIds.value) {
      const p = drafts.value[id]
      const items = [
        ...[...p.zones].map((zone_id) => ({ zone_id })),
        ...[...p.tables].map((table_id) => ({ table_id })),
      ]
      await shiftsApi.setAssignments(id, items)
      original.value[id] = keyOf(p)
    }
    original.value = { ...original.value }
    ui.toast(t('team.shifts.assignmentsSaved'), 'success')
  } catch (e) {
    ui.toast(toApiError(e).message || t('errors.server_error'), 'error')
  } finally {
    saving.value = false
  }
}

const tablesOf = (zoneId: number | null) => tables.value.filter((x) => x.zone_id === zoneId)
const tableGroups = computed(() =>
  [
    ...zones.value.map((z) => ({ id: z.id as number | null, name: z.name, items: tablesOf(z.id) })),
    { id: null, name: t('team.shifts.noZone'), items: tablesOf(null) },
  ].filter((g) => g.items.length),
)
</script>

<template>
  <div class="flex flex-col gap-5" data-testid="team-shifts">
    <ErrorState v-if="failed" @retry="load" />
    <div v-else-if="loading" class="flex flex-col gap-3">
      <Skeleton block height="76px" />
      <Skeleton block height="160px" />
    </div>
    <template v-else>
      <section class="hv-surface flex flex-wrap items-end gap-3 p-4">
        <div class="min-w-48 flex-1">
          <Select
            v-model="selectedUser"
            :label="t('team.shifts.employee')"
            :options="
              people.map((p) => ({
                ...p,
                label: p.value === auth.user?.id ? `${p.label} (${t('team.you')})` : p.label,
              }))
            "
            :disabled="!people.length"
            testid="shift-user-select"
          />
        </div>
        <Button
          variant="primary"
          icon="play"
          :loading="starting"
          :disabled="!people.length"
          data-testid="shift-start"
          @click="start"
        >
          {{ t('team.shifts.start') }}
        </Button>
      </section>

      <EmptyState
        v-if="!shifts.length"
        :title="t('team.shifts.emptyTitle')"
        :text="t('team.shifts.emptyText')"
        icon="clock"
      />

      <template v-else>
        <section class="hv-surface overflow-hidden" data-testid="shift-active-list">
          <h3 class="border-b border-[var(--line)] px-4 py-3 font-semibold">
            {{ t('team.shifts.active') }}
            <Badge class="ml-1.5">{{ shifts.length }}</Badge>
          </h3>
          <ul class="divide-y divide-[var(--line)]">
            <li
              v-for="s in shifts"
              :key="s.id"
              class="flex flex-wrap items-center gap-3 px-4 py-3"
              :data-testid="`shift-row-${s.user.id}`"
            >
              <span class="relative grid size-2.5 place-items-center">
                <span class="absolute size-2.5 animate-pulse-wait rounded-full bg-status-free" />
              </span>
              <p class="min-w-0 flex-1 font-medium">
                {{ s.user.name }}
                <span class="tabular font-normal text-[var(--muted)]"
                  >· {{ t('team.shifts.since', { time: time(s.started_at) }) }}</span
                >
              </p>
              <Button
                size="sm"
                :loading="endingId === s.id"
                :data-testid="`shift-end-${s.user.id}`"
                @click="end(s)"
              >
                {{ t('team.shifts.end') }}
              </Button>
            </li>
          </ul>
        </section>

        <section class="hv-surface overflow-hidden" data-testid="assignment-matrix">
          <header class="border-b border-[var(--line)] px-4 py-3">
            <h3 class="font-semibold">{{ t('team.shifts.assignments') }}</h3>
            <p class="text-small text-[var(--muted)]">{{ t('team.shifts.assignmentsHint') }}</p>
          </header>
          <p v-if="!zones.length" class="px-4 py-6 text-center text-[var(--muted)]">
            {{ t('team.shifts.noZones') }}
          </p>
          <div v-else class="overflow-x-auto">
            <table class="w-full min-w-[420px] border-collapse">
              <thead>
                <tr class="text-left text-small text-[var(--muted)]">
                  <th class="px-4 py-2 font-medium">{{ t('team.shifts.employee') }}</th>
                  <th v-for="z in zones" :key="z.id" class="px-3 py-2 text-center font-medium">
                    {{ z.name }}
                  </th>
                  <th class="px-3 py-2 text-center font-medium">{{ t('team.shifts.tables') }}</th>
                </tr>
              </thead>
              <tbody>
                <template v-for="s in shifts" :key="s.id">
                  <tr class="border-t border-[var(--line)]">
                    <th class="px-4 py-2 text-left font-medium">{{ s.user.name }}</th>
                    <td v-for="z in zones" :key="z.id" class="px-3 py-2 text-center">
                      <input
                        type="checkbox"
                        class="size-5 accent-amber-500"
                        :checked="drafts[s.id]?.zones.has(z.id)"
                        :aria-label="`${s.user.name}: ${z.name}`"
                        :data-testid="`assign-${s.user.id}-zone-${z.id}`"
                        @change="toggleZone(s.id, z.id)"
                      />
                    </td>
                    <td class="px-3 py-2 text-center">
                      <Button
                        size="sm"
                        variant="ghost"
                        :aria-expanded="openTables === s.id"
                        :data-testid="`assign-${s.user.id}-tables`"
                        @click="openTables = openTables === s.id ? null : s.id"
                      >
                        {{ drafts[s.id]?.tables.size ?? 0 }}
                        <Icon
                          name="chevronDown"
                          :size="14"
                          :class="openTables === s.id ? 'rotate-180' : ''"
                        />
                      </Button>
                    </td>
                  </tr>
                  <tr v-if="openTables === s.id" class="bg-[var(--surface-2)]/50">
                    <td :colspan="zones.length + 2" class="px-4 py-3">
                      <div v-for="g in tableGroups" :key="String(g.id)" class="mb-2 last:mb-0">
                        <p class="mb-1 text-small text-[var(--muted)]">{{ g.name }}</p>
                        <div class="flex flex-wrap gap-1.5">
                          <label
                            v-for="tb in g.items"
                            :key="tb.id"
                            class="flex h-8 cursor-pointer items-center gap-1.5 rounded-lg border border-[var(--line-strong)] bg-[var(--surface)] px-2.5 text-small has-[:checked]:border-amber has-[:checked]:bg-amber/15"
                          >
                            <input
                              type="checkbox"
                              class="sr-only"
                              :checked="drafts[s.id]?.tables.has(tb.id)"
                              :data-testid="`assign-${s.user.id}-table-${tb.number}`"
                              @change="toggleTable(s.id, tb.id)"
                            />
                            {{ tb.number }}
                          </label>
                        </div>
                      </div>
                    </td>
                  </tr>
                </template>
              </tbody>
            </table>
          </div>
        </section>
      </template>

      <SaveBar
        :dirty="dirtyIds.length > 0"
        :saving="saving"
        testid="assign-bar"
        @save="saveAll"
        @discard="resetDrafts"
      />
    </template>
  </div>
</template>
