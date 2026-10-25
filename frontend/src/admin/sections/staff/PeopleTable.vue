<script setup>
import { computed } from 'vue'
import { BoChip, BoEmpty, BoIcon } from '../../components/index.js'
import { t } from '../../lib/i18n.js'
import { initials, avatarTone, statusOf, lastActiveText, rateText } from './staff.js'

const props = defineProps({
  people: { type: Array, required: true },
  roles: { type: Array, required: true },
  status: { type: String, default: 'all' },
  roleId: { type: [Number, String], default: null },
  q: { type: String, default: '' },
  // A write is in flight: the table says so to assistive technology and nothing else (the owner may still open another person).
  busy: { type: Boolean, default: false },
})
const emit = defineEmits(['open', 'update:status', 'update:roleId', 'update:q'])

const STATUSES = ['all', 'onShift', 'inactive']

const rolesById = computed(() => new Map(props.roles.map((r) => [r.id, r])))

function rolesOf(person) {
  return (person.roleIds || []).map((id) => rolesById.value.get(id)).filter(Boolean)
}

/** Everything a row shows, worked out once. The on-shift flag is the status, not the raw time clock (an inactive person's forgotten clock-out must not read as "on shift"). */
const rows = computed(() => props.people.map((person) => {
  const roles = rolesOf(person)
  const state = statusOf(person)
  const onShift = state === 'onShift'
  const last = person.lastActive || { at: null }
  return {
    person,
    roles,
    state,
    onShift,
    tone: avatarTone(roles.map((r) => r.name)),
    initials: initials(person.name),
    sub: person.email || person.phone || '',
    rate: rateText(person.hourlyRate) || '—',
    last: lastActiveText(last.at, onShift),
  }
}))

function pickRole(event) {
  const value = event.target.value
  emit('update:roleId', value === '' ? null : Number(value))
}
</script>

<template>
  <div class="bo-stack">
    <div class="bo-toolbar" role="group" :aria-label="t('staff.filters.aria')">
      <BoChip v-for="s in STATUSES" :key="s" filter :tone="s === status ? 'on' : 'default'" :data-test="`filter-${s}`" @click="emit('update:status', s)">{{ t(`staff.filters.${s}`) }}</BoChip>
      <select class="bo-input bo-people__role-filter" :value="roleId === null ? '' : String(roleId)" :aria-label="t('staff.filters.role')" data-test="role-filter" @change="pickRole">
        <option value="">{{ t('staff.filters.allRoles') }}</option>
        <option v-for="r in roles" :key="r.id" :value="String(r.id)">{{ r.label }}</option>
      </select>
      <label class="bo-search">
        <BoIcon name="search" :size="16" />
        <input type="search" :value="q" :placeholder="t('staff.search')" :aria-label="t('staff.search')" data-test="search" @input="emit('update:q', $event.target.value)" />
      </label>
    </div>

    <div class="bo-card bo-table__scroll">
      <section class="bo-table bo-table--people" :aria-label="t('staff.title')" :aria-busy="busy ? 'true' : 'false'">
        <div class="bo-table__head">
          <span>{{ t('staff.columns.name') }}</span>
          <span>{{ t('staff.columns.roles') }}</span>
          <span class="bo-col-hide-narrow">{{ t('staff.columns.pin') }}</span>
          <span class="bo-col-hide-narrow">{{ t('staff.columns.rate') }}</span>
          <span class="bo-col-hide-narrow">{{ t('staff.columns.last') }}</span>
          <span>{{ t('staff.columns.status') }}</span>
          <span class="bo-col-hide-narrow"></span>
        </div>
        <BoEmpty v-if="rows.length === 0">{{ t('staff.empty') }}</BoEmpty>
        <div v-for="row in rows" :key="row.person.id" class="bo-table__row is-clickable" :class="{ 'is-faded': row.state === 'inactive' }" :data-test="`row-${row.person.id}`" @click="emit('open', row.person.id)">
          <span class="bo-people__who">
            <span class="bo-avatar" :class="`bo-avatar--${row.tone}`" aria-hidden="true" data-test="avatar">{{ row.initials }}</span>
            <span class="bo-people__who-text">
              <button type="button" class="bo-table__name bo-link-btn" data-test="name" @click.stop="emit('open', row.person.id)">{{ row.person.name }}</button>
              <span v-if="row.sub" class="bo-table__sub" data-test="sub">{{ row.sub }}</span>
            </span>
          </span>
          <span class="bo-people__roles" data-test="roles">
            <BoChip v-for="role in row.roles" :key="role.id" data-test="role">{{ role.label }}</BoChip>
            <span v-if="row.roles.length === 0" class="bo-table__sub is-warn" data-test="no-roles">{{ t('staff.noRoles') }}</span>
          </span>
          <span class="bo-pin bo-col-hide-narrow" data-test="pin">{{ t('staff.pinMask') }}</span>
          <span class="bo-col-hide-narrow" data-test="rate">{{ row.rate }}</span>
          <span class="bo-people__last bo-col-hide-narrow" :class="{ 'is-live': row.onShift }" data-test="last">{{ row.last }}</span>
          <span class="bo-status" data-test="status-cell"><span class="bo-status__dot" :class="`is-${row.state}`" aria-hidden="true" data-test="status-dot"></span><span data-test="status">{{ t(`staff.status.${row.state}`) }}</span></span>
          <span class="bo-table__right bo-table__controls bo-col-hide-narrow"><button type="button" class="bo-btn bo-btn--outline bo-btn--sm" data-test="edit" :aria-label="t('staff.editPerson', { name: row.person.name })" @click.stop="emit('open', row.person.id)">{{ t('common.edit') }}</button></span>
        </div>
      </section>
    </div>
  </div>
</template>
