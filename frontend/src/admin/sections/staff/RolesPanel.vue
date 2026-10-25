<script setup>
import { ref, computed, watch } from 'vue'
import { BoField, BoConfirmInline, BoIcon } from '../../components/index.js'
import { t, plural } from '../../lib/i18n.js'

const props = defineProps({
  // RoleRef: {id, name, label, minimumManHours, peopleCount, reserved}
  roles: { type: Array, required: true },
  busy: { type: Boolean, default: false },
  // The server's refusal of the last save or delete (a 409, or a 422 that belongs to no box), shown in the form that asked.
  refusal: { type: String, default: '' },
  // {field: message} from a 422, shown under the box it names.
  fieldErrors: { type: Object, default: () => ({}) },
})
const emit = defineEmits(['save', 'delete'])

const NEW = 'new'
const FIELD_KEYS = ['name', 'label', 'minimumManHours']

// null: no form open. NEW: the new-role form. A number: that role's form, under its line.
const editing = ref(null)
const draft = ref({ name: '', label: '', hours: '' })
const confirming = ref(false)
// What the open form last sent, so the answer can be recognised. Null until it has sent something: a refusal left over from an
// earlier attempt (the parent holds it) must not appear in a form that has not tried anything.
const sent = ref(null)
// Boxes edited since the last answer: their old error no longer describes what is in them.
const edited = ref({})

const hoursText = (hours) => (hours === null || hours === undefined ? '' : String(hours).replace('.', ','))

function open(key, role) {
  editing.value = key
  draft.value = role ? { name: role.name, label: role.label, hours: hoursText(role.minimumManHours) } : { name: '', label: '', hours: '' }
  confirming.value = false
  sent.value = null
  edited.value = {}
}

const close = () => { editing.value = null; confirming.value = false; sent.value = null }
const editingRole = computed(() => (typeof editing.value === 'number' ? props.roles.find((r) => r.id === editing.value) || null : null))
const isNew = computed(() => editing.value === NEW)
// A reserved name is read by the code, so it is shown and never edited; its label and hours are the owner's.
const reserved = computed(() => !!(editingRole.value && editingRole.value.reserved))

/** Blank is "no target" (null); a number is a number; anything else goes on as typed, so the server can refuse it under the box. */
function hoursValue() {
  const raw = draft.value.hours.trim()
  if (raw === '') return null
  const n = Number(raw.replace(',', '.'))
  return Number.isFinite(n) ? n : raw
}

const missing = computed(() => {
  const list = []
  if (isNew.value && draft.value.name.trim() === '') list.push(t('staff.roles.roleName'))
  if (draft.value.label.trim() === '') list.push(t('staff.roles.roleLabel'))
  return list
})
const hint = computed(() => (missing.value.length ? t('staff.drawer.missing', { list: missing.value.join(', ') }) : ''))
const canSave = computed(() => missing.value.length === 0 && !props.busy)

function save() {
  if (!canSave.value) return
  const form = {
    id: isNew.value ? null : editing.value,
    name: draft.value.name.trim(), // a reserved role's box is read-only, so this is its own name, unchanged
    label: draft.value.label.trim(),
    minimumManHours: hoursValue(),
  }
  sent.value = { kind: 'save', ...form }
  emit('save', form)
}

function remove() {
  confirming.value = false
  sent.value = { kind: 'delete', id: editing.value }
  emit('delete', editing.value)
}

/*
 * The panel does not wait on a promise: it recognises the server's answer in the roles it is given. A save has succeeded when the role
 * is there with what was sent; a role that has gone (deleted here or by someone else) closes its form. Anything else leaves the form open.
 */
watch(() => props.roles, (roles) => {
  if (editing.value === null) return
  if (editing.value !== NEW && !roles.some((r) => r.id === editing.value)) { close(); return }
  const s = sent.value
  if (!s || s.kind !== 'save') return
  const answered = s.id === null
    ? roles.some((r) => r.name === s.name && r.label === s.label)
    : roles.some((r) => r.id === s.id && r.name === s.name && r.label === s.label && r.minimumManHours === s.minimumManHours)
  if (answered) close()
})
watch(() => props.fieldErrors, () => { edited.value = {} })
watch(() => props.refusal, (text) => { if (text) confirming.value = false })

const touch = (key) => { edited.value = { ...edited.value, [key]: true } }
const errorOf = (key) => (sent.value === null || edited.value[key] ? '' : (props.fieldErrors && props.fieldErrors[key]) || '')
const invalid = (key) => (errorOf(key) ? 'true' : 'false')
const describedBy = (key, id, hasHint = false) => (errorOf(key) || hasHint ? `${id}-hint` : undefined)
const alertText = computed(() => {
  if (sent.value === null) return ''
  const other = Object.keys(props.fieldErrors || {}).filter((k) => !FIELD_KEYS.includes(k) && !edited.value[k]).map((k) => props.fieldErrors[k])
  return [props.refusal, ...other].filter(Boolean).join(' ')
})
const idOf = (suffix) => `role-${editing.value === NEW ? 'new' : editing.value}-${suffix}`
</script>

<template>
  <aside class="bo-stack">
    <section class="bo-card bo-card--pad bo-roles__how" data-test="how">
      <h2 class="bo-card__title">{{ t('staff.roles.howTitle') }}</h2>
      <p>{{ t('staff.roles.how1') }}</p>
      <p>{{ t('staff.roles.how2') }}</p>
      <p>{{ t('staff.roles.how3') }}</p>
      <p>{{ t('staff.roles.how4') }}</p>
    </section>

    <section class="bo-card bo-card--pad" :aria-label="t('staff.roles.listTitle')" :aria-busy="busy ? 'true' : 'false'">
      <div class="bo-card__title">
        <h2 class="bo-roles__title">{{ t('staff.roles.listTitle') }}</h2>
        <button type="button" class="bo-btn bo-btn--outline bo-btn--sm" data-test="add" @click="open(NEW, null)">{{ t('staff.roles.addRole') }}</button>
      </div>

      <ul class="bo-roles__list">
        <li v-if="isNew" class="bo-roles__item">
          <div class="bo-role-form" data-test="form" :aria-label="t('staff.roles.addRole')" role="group">
            <BoField :label="t('staff.roles.roleName')" :error="errorOf('name')" :for="idOf('name')">
              <input :id="idOf('name')" v-model="draft.name" class="bo-input" autocomplete="off" spellcheck="false" :aria-invalid="invalid('name')" :aria-describedby="describedBy('name', idOf('name'))" data-test="name-input" @input="touch('name')" @keydown.enter.prevent="save" />
            </BoField>
            <BoField :label="t('staff.roles.roleLabel')" :error="errorOf('label')" :for="idOf('label')">
              <input :id="idOf('label')" v-model="draft.label" class="bo-input" autocomplete="off" :aria-invalid="invalid('label')" :aria-describedby="describedBy('label', idOf('label'))" data-test="label-input" @input="touch('label')" @keydown.enter.prevent="save" />
            </BoField>
            <BoField :label="t('staff.roles.minHours')" :hint="t('staff.roles.hoursHint')" :error="errorOf('minimumManHours')" :for="idOf('hours')">
              <input :id="idOf('hours')" v-model="draft.hours" class="bo-input bo-pack-qty" inputmode="decimal" autocomplete="off" :aria-invalid="invalid('minimumManHours')" :aria-describedby="describedBy('minimumManHours', idOf('hours'), true)" data-test="hours-input" @input="touch('minimumManHours')" @keydown.enter.prevent="save" />
            </BoField>
            <div v-if="alertText" class="bo-confirm" role="alert" data-test="refusal"><span class="bo-confirm__title">{{ alertText }}</span></div>
            <div class="bo-role-form__actions">
              <span class="bo-role-form__hint" data-test="hint">{{ hint }}</span>
              <button type="button" class="bo-btn bo-btn--outline" data-test="cancel" @click="close">{{ t('common.cancel') }}</button>
              <button type="button" class="bo-btn bo-btn--primary" data-test="save" :disabled="!canSave" @click="save">{{ t('common.save') }}</button>
            </div>
          </div>
        </li>

        <li v-for="role in roles" :key="role.id" class="bo-roles__item">
          <div class="bo-role-line" :class="{ 'is-zero': role.peopleCount === 0, 'is-open': editing === role.id }" :data-test="`role-${role.id}`">
            <span class="bo-role-line__who">
              <span class="bo-table__name" data-test="label">{{ role.label }}</span>
              <span class="bo-role-line__code" data-test="code">{{ role.name }}</span>
            </span>
            <span class="bo-role-line__count" data-test="count">{{ plural('staff.roles.people', role.peopleCount) }}</span>
            <button type="button" class="bo-btn bo-btn--outline bo-btn--sm" :aria-expanded="editing === role.id ? 'true' : 'false'" :aria-label="t('staff.roles.editRole', { name: role.label })" :data-test="`edit-${role.id}`" @click="open(role.id, role)">{{ t('common.edit') }}</button>
          </div>

          <div v-if="editing === role.id" class="bo-role-form" data-test="form" role="group" :aria-label="t('staff.roles.editRole', { name: role.label })">
            <BoField :label="t('staff.roles.roleName')" :hint="reserved ? t('staff.roles.reserved') : ''" :error="errorOf('name')" :for="idOf('name')">
              <input :id="idOf('name')" v-model="draft.name" class="bo-input" :class="{ 'bo-role-form__fixed': reserved }" :readonly="reserved" autocomplete="off" spellcheck="false" :aria-invalid="invalid('name')" :aria-describedby="describedBy('name', idOf('name'), reserved)" data-test="name-input" @input="touch('name')" @keydown.enter.prevent="save" />
            </BoField>
            <BoField :label="t('staff.roles.roleLabel')" :error="errorOf('label')" :for="idOf('label')">
              <input :id="idOf('label')" v-model="draft.label" class="bo-input" autocomplete="off" :aria-invalid="invalid('label')" :aria-describedby="describedBy('label', idOf('label'))" data-test="label-input" @input="touch('label')" @keydown.enter.prevent="save" />
            </BoField>
            <BoField :label="t('staff.roles.minHours')" :hint="t('staff.roles.hoursHint')" :error="errorOf('minimumManHours')" :for="idOf('hours')">
              <input :id="idOf('hours')" v-model="draft.hours" class="bo-input bo-pack-qty" inputmode="decimal" autocomplete="off" :aria-invalid="invalid('minimumManHours')" :aria-describedby="describedBy('minimumManHours', idOf('hours'), true)" data-test="hours-input" @input="touch('minimumManHours')" @keydown.enter.prevent="save" />
            </BoField>
            <div v-if="alertText" class="bo-confirm" role="alert" data-test="refusal"><span class="bo-confirm__title">{{ alertText }}</span></div>
            <BoConfirmInline v-if="confirming" :title="t('staff.roles.deleteAsk', { name: role.label })" :confirm-label="t('common.delete')" :keep-label="t('common.keep')" :busy="busy" @confirm="remove" @keep="confirming = false" />
            <div v-else class="bo-role-form__actions">
              <button v-if="!role.reserved" type="button" class="bo-btn bo-btn--danger-outline" data-test="delete" :disabled="busy" @click="confirming = true"><BoIcon name="trash" :size="16" />{{ t('common.delete') }}</button>
              <span class="bo-role-form__hint" data-test="hint">{{ hint }}</span>
              <button type="button" class="bo-btn bo-btn--outline" data-test="cancel" @click="close">{{ t('common.cancel') }}</button>
              <button type="button" class="bo-btn bo-btn--primary" data-test="save" :disabled="!canSave" @click="save">{{ t('common.save') }}</button>
            </div>
          </div>
        </li>
      </ul>
    </section>
  </aside>
</template>
