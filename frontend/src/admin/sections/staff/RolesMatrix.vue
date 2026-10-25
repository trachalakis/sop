<script setup>
import { ref, computed, watch } from 'vue'
import { BoSwitch } from '../../components/index.js'
import { t, plural } from '../../lib/i18n.js'
import { groupPermissions } from './staff.js'

const props = defineProps({
  // PermissionRow: {id, path, group, label, description, roleNames}
  permissions: { type: Array, required: true },
  // RoleRef: {id, name, label, minimumManHours, peopleCount, reserved}
  roles: { type: Array, required: true },
  // A write is in flight somewhere on the page.
  busy: { type: Boolean, default: false },
})
const emit = defineEmits(['toggle'])

// webmaster is never stored in a row: the middleware lets it through before it reads any (and the server refuses the name).
const WEBMASTER = 'webmaster'

/** The owner's column first, then the others as the server listed them. */
const columns = computed(() => {
  const owner = props.roles.filter((r) => r.name === WEBMASTER)
  const rest = props.roles.filter((r) => r.name !== WEBMASTER)
  const granted = new Set(props.permissions.flatMap((p) => p.roleNames || []))
  return [...owner, ...rest].map((role) => ({
    role,
    locked: role.name === WEBMASTER,
    zero: !(role.peopleCount > 0),
    // People hold the role but no permission row names it: the column is all off, and that is the true state, so the header says so.
    noGrants: role.name !== WEBMASTER && role.peopleCount > 0 && !granted.has(role.name),
  }))
})

const groups = computed(() => groupPermissions(props.permissions))

/*
 * The switch never moves ahead of the server. A click is remembered as a wish ({cellKey: requested value}); a cell is "pending"
 * while it has a wish the row does not yet show. The answer either makes the row agree with the wish (the cell stops waiting on
 * its own) or leaves the row alone (a refusal: the composable toasts) and then busy falls and every wish is dropped.
 */
const wishes = ref({})
const keyOf = (permissionId, roleName) => `${permissionId}:${roleName}`
const isOn = (row, roleName) => (row.roleNames || []).includes(roleName)
const isPending = (row, roleName) => {
  const wish = wishes.value[keyOf(row.id, roleName)]
  return wish !== undefined && wish !== isOn(row, roleName)
}

watch(() => props.busy, (busy) => { if (!busy) wishes.value = {} })

function toggle(row, column, on) {
  if (column.locked || column.role.name === WEBMASTER) return
  if (isPending(row, column.role.name)) return // a second click would only repeat the first; the cell is showing that it is waiting
  wishes.value = { ...wishes.value, [keyOf(row.id, column.role.name)]: on }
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
          <span v-if="col.locked" class="bo-matrix__note" data-test="always">{{ t('staff.roles.always') }}</span>
          <span v-else-if="col.noGrants" class="bo-matrix__note is-warn" data-test="no-grants">{{ t('staff.roles.noGrants') }}</span>
        </span>
      </div>
      <div v-for="group in groups" :key="group.name" role="rowgroup">
        <div class="bo-matrix__group" role="row"><span role="rowheader" data-test="group">{{ group.name }}</span></div>
        <div v-for="row in group.rows" :key="row.id" class="bo-matrix__row" role="row" :data-test="`row-${row.id}`">
          <span class="bo-matrix__label" role="rowheader">
            <span class="bo-matrix__name" data-test="label">{{ row.label }}</span>
            <span v-if="row.description" class="bo-table__sub" data-test="description">{{ row.description }}</span>
          </span>
          <span v-for="col in columns" :key="col.role.id" class="bo-matrix__cell" role="cell">
            <BoSwitch
              class="bo-matrix__switch"
              :class="{ 'is-pending': !col.locked && isPending(row, col.role.name) }"
              :model-value="col.locked || isOn(row, col.role.name)"
              :disabled="col.locked"
              :aria-label="`${row.label} — ${col.role.label}`"
              :aria-busy="!col.locked && isPending(row, col.role.name) ? 'true' : undefined"
              :data-test="`cell-${row.id}-${col.role.name}`"
              @update:model-value="toggle(row, col, $event)"
            />
          </span>
        </div>
      </div>
    </section>
  </div>
</template>
