<script setup>
import { computed, ref } from 'vue'
import { BoChip, BoEmpty } from '../../components/index.js'
import { t } from '../../lib/i18n.js'
import { initials, avatarTone, statusOf, lastActiveText, rateText } from './staff.js'

const props = defineProps({
  people: { type: Array, required: true },
  roles: { type: Array, required: true },
  // A write is in flight: the table says so to assistive technology and nothing else (the owner may still open another person).
  busy: { type: Boolean, default: false },
})
const emit = defineEmits(['open'])

// Inactive people are hidden until the owner asks for them (the button under the table); deactivating someone from the
// drawer moves them behind it. Local view state: it is not deep-linked, and a reload starts hidden again.
const showInactive = ref(false)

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

const inactiveCount = computed(() => rows.value.reduce((n, row) => n + (row.state === 'inactive' ? 1 : 0), 0))
const visibleRows = computed(() => (showInactive.value ? rows.value : rows.value.filter((row) => row.state !== 'inactive')))
</script>

<template>
  <div class="bo-stack">
    <div class="bo-card bo-table__scroll">
      <section class="bo-table bo-table--people" :aria-label="t('staff.title')" :aria-busy="busy ? 'true' : 'false'">
        <div class="bo-table__head">
          <span>{{ t('staff.columns.name') }}</span>
          <span>{{ t('staff.columns.roles') }}</span>
          <span class="bo-col-hide-narrow">{{ t('staff.columns.rate') }}</span>
          <span class="bo-col-hide-narrow">{{ t('staff.columns.last') }}</span>
          <span>{{ t('staff.columns.status') }}</span>
          <span class="bo-col-hide-narrow"></span>
        </div>
        <BoEmpty v-if="visibleRows.length === 0">{{ t('staff.empty') }}</BoEmpty>
        <div v-for="row in visibleRows" :key="row.person.id" class="bo-table__row is-clickable" :class="{ 'is-faded': row.state === 'inactive' }" :data-test="`row-${row.person.id}`" @click="emit('open', row.person.id)">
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
          <span class="bo-col-hide-narrow" data-test="rate">{{ row.rate }}</span>
          <span class="bo-people__last bo-col-hide-narrow" :class="{ 'is-live': row.onShift }" data-test="last">{{ row.last }}</span>
          <span class="bo-status" data-test="status-cell"><span class="bo-status__dot" :class="`is-${row.state}`" aria-hidden="true" data-test="status-dot"></span><span data-test="status">{{ t(`staff.status.${row.state}`) }}</span></span>
          <span class="bo-table__right bo-table__controls bo-col-hide-narrow"><button type="button" class="bo-btn bo-btn--outline bo-btn--sm" data-test="edit" :aria-label="t('staff.editPerson', { name: row.person.name })" @click.stop="emit('open', row.person.id)">{{ t('common.edit') }}</button></span>
        </div>
      </section>
    </div>

    <div v-if="inactiveCount > 0" class="bo-people__more">
      <button type="button" class="bo-btn bo-btn--outline bo-btn--sm" data-test="toggle-inactive" :aria-pressed="showInactive ? 'true' : 'false'" @click="showInactive = !showInactive">
        {{ showInactive ? t('staff.hideInactive') : t('staff.showInactive', { n: inactiveCount }) }}
      </button>
    </div>
  </div>
</template>
