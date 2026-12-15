<script setup>
import { computed } from 'vue'
import { BoSwitch } from '../../components/index.js'
import { t, plural } from '../../lib/i18n.js'
import { groupPermissions } from './staff.js'

const props = defineProps({
  // PermissionRow: {id, path, group, label, description, roleNames}
  permissions: { type: Array, required: true },
  // RoleRef: {id, name, label, minimumManHours, peopleCount, reserved}
  roles: { type: Array, required: true },
  // A write is in flight somewhere on the page (aria-busy on the table).
  busy: { type: Boolean, default: false },
  // The cells whose write is out, as "<permissionId>:<roleName>". The page owns them: it adds a key when it sends a toggle and removes it when the answer or refusal arrives.
  pending: { type: Array, default: () => [] },
})
const emit = defineEmits(['toggle'])

// The owner has no column: the role is hard-wired, opens everything and is never stored in a row, so the server does not list it.
// Should a list ever carry it, it is still left out here (and never reported as a ghost name).
const OWNER = 'owner'

/** One column per role, as the server listed them. */
const columns = computed(() => {
  const granted = new Set(props.permissions.flatMap((p) => p.roleNames || []))
  return props.roles.filter((r) => r.name !== OWNER).map((role) => ({
    role,
    zero: !(role.peopleCount > 0),
    // People hold the role but no permission row names it: the column is all off, and that is the true state, so the header says so.
    noGrants: role.peopleCount > 0 && !granted.has(role.name),
  }))
})

const groups = computed(() => groupPermissions(props.permissions))

/*
 * The switch never moves ahead of the server: a pending cell keeps showing what the server last said, and says it is waiting.
 * Not `disabled` (that would drop keyboard focus); `aria-disabled` tells assistive technology the press is ignored.
 */
const keyOf = (permissionId, roleName) => `${permissionId}:${roleName}`
const isOn = (row, roleName) => (row.roleNames || []).includes(roleName)
const isPending = (row, roleName) => props.pending.includes(keyOf(row.id, roleName))

/** Names a row holds that no role answers to (the role was deleted). Permissions match by name, so a role created later with one of them would be granted the row. */
const knownNames = computed(() => new Set(props.roles.map((r) => r.name)))
const ghostsOf = (row) => (row.roleNames || []).filter((name) => name !== OWNER && !knownNames.value.has(name))

function toggle(row, column, on) {
  if (isPending(row, column.role.name)) return // the cell is showing that it is waiting, and a second press would only repeat the first
  emit('toggle', { permissionId: row.id, roleName: column.role.name, on })
}
</script>

<template>
  <div class="bo-card bo-table__scroll">
    <section class="bo-matrix" role="table" :aria-label="t('staff.roles.matrixTitle')" :aria-busy="busy ? 'true' : 'false'">
      <div class="bo-matrix__head" role="row">
        <span class="bo-matrix__label" role="columnheader">{{ t('staff.roles.matrixTitle') }}</span>
        <span v-for="col in columns" :key="col.role.id" class="bo-matrix__col" :class="{ 'is-zero': col.zero }" role="columnheader" :data-test="`head-${col.role.name}`">
          <span class="bo-matrix__role" data-test="role-label">{{ col.role.label }}</span>
          <span class="bo-matrix__count" data-test="count">{{ plural('staff.roles.people', col.role.peopleCount) }}</span>
          <span v-if="col.noGrants" class="bo-matrix__note" data-test="no-grants">{{ t('staff.roles.noGrants') }}</span>
        </span>
      </div>
      <div v-for="group in groups" :key="group.name" role="rowgroup">
        <div class="bo-matrix__group" role="row"><span role="rowheader" data-test="group">{{ group.name }}</span></div>
        <div v-for="row in group.rows" :key="row.id" class="bo-matrix__row" role="row" :data-test="`row-${row.id}`">
          <span class="bo-matrix__label" role="rowheader">
            <span class="bo-matrix__name" data-test="label">{{ row.label }}</span>
            <span v-if="row.description" class="bo-table__sub" data-test="description">{{ row.description }}</span>
            <span v-if="ghostsOf(row).length" class="bo-table__sub" data-test="ghost">{{ plural('staff.roles.ghost', ghostsOf(row).length, { names: ghostsOf(row).join(', ') }) }}</span>
          </span>
          <span v-for="col in columns" :key="col.role.id" class="bo-matrix__cell" role="cell">
            <BoSwitch
              class="bo-matrix__switch"
              :class="{ 'is-pending': isPending(row, col.role.name) }"
              :model-value="isOn(row, col.role.name)"
              :aria-label="`${row.label} — ${col.role.label}`"
              :aria-busy="isPending(row, col.role.name) ? 'true' : undefined"
              :aria-disabled="isPending(row, col.role.name) ? 'true' : undefined"
              :data-test="`cell-${row.id}-${col.role.name}`"
              @update:model-value="toggle(row, col, $event)"
            />
          </span>
        </div>
      </div>
    </section>
  </div>
</template>
