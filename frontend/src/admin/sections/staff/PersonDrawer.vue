<script setup>
import { ref, computed, watch } from 'vue'
import { BoDrawer, BoField, BoSwitch, BoConfirmInline, BoIcon } from '../../components/index.js'
import { t, plural } from '../../lib/i18n.js'
import { statusOf, lastActiveText, generatePin, rateText } from './staff.js'

const props = defineProps({
  // The person being edited; null for a new one. The drawer is open for as long as it is mounted.
  person: { type: Object, default: null },
  roles: { type: Array, required: true },
  // The signed-in person: they can be neither deactivated nor deleted.
  isSelf: { type: Boolean, default: false },
  // False for everybody but the owner: a manager is then read-only (unless it is yourself), and the manager role cannot be given or taken away.
  canManageManagers: { type: Boolean, default: true },
  busy: { type: Boolean, default: false },
  // {field: message} from a 422, rendered under the field it names.
  fieldErrors: { type: Object, default: () => ({}) },
  // A refusal that belongs to no field (409, 403, a failed delete), rendered as an alert.
  refusal: { type: String, default: '' },
})
const emit = defineEmits(['save', 'delete', 'close'])

// The form's own boxes; an error under any other key (isActive) has nowhere to sit and goes to the alert.
const FIELD_KEYS = ['name', 'email', 'phone', 'hourlyRate', 'notes', 'pin', 'password', 'roleIds']

const rateInput = (rate) => rateText(rate)

function draftOf(person) {
  return {
    name: person ? person.name : '',
    email: person ? person.email || '' : '',
    phone: person ? person.phone || '' : '',
    hourlyRate: person ? rateInput(person.hourlyRate) : '',
    notes: person ? person.notes || '' : '',
    isActive: person ? person.isActive : true,
    roleIds: person ? [...(person.roleIds || [])] : [],
  }
}

/*
 * The drawer is a form: the draft is a copy of what the server sent, edits stay in it until Save is pressed, and the server's answer
 * to its own save replaces it (see the person watcher below). Closing throws the draft away; nothing here writes anything.
 */
const draft = ref(draftOf(props.person))
// `pendingPin` is what the next save sends; `shownPin` is what the box shows. After a successful save the first is gone (it
// must not be re-sent) and the second stays for as long as the owner is looking at that person, because it can never be shown again.
const pendingPin = ref(null)
const shownPin = ref(null)
const confirming = ref(false)
// Fields the owner has edited since the last answer from the server: their old error no longer describes what is in the box.
const edited = ref({})

// True from the moment a save is emitted until the parent answers (a different person object, new field errors or a refusal).
let awaitingAnswer = false
const contentOf = (person) => JSON.stringify(draftOf(person))

/*
 * The draft is replaced when the drawer is pointed at another person (or created), when the server's answer to our own save
 * arrives, or when this person's saved values really changed. A new object carrying the same id and the same values (the
 * list was rebuilt for an unrelated reason) leaves the owner's edits and the pending PIN alone.
 */
watch(() => props.person, (next, prev) => {
  const samePerson = prev && next && prev.id === next.id
  if (samePerson && !awaitingAnswer && contentOf(prev) === contentOf(next)) return
  awaitingAnswer = false
  draft.value = draftOf(next)
  pendingPin.value = null
  typedPassword.value = ''
  confirming.value = false
  edited.value = {}
  if (!samePerson && !(prev === null && next !== null)) shownPin.value = null
})
watch(() => props.fieldErrors, () => { edited.value = {}; awaitingAnswer = false })
watch(() => props.refusal, (text) => { awaitingAnswer = false; if (text) confirming.value = false })

const isNew = computed(() => props.person === null)
const savedName = computed(() => (props.person ? props.person.name : ''))
const displayName = computed(() => draft.value.name.trim() || savedName.value)
const title = computed(() => displayName.value || t('staff.drawer.newTitle'))

const lastSeen = computed(() => {
  const person = props.person
  if (!person) return ''
  const at = person.lastActive ? person.lastActive.at : null
  const onShift = statusOf(person) === 'onShift' // never the raw clock flag: an inactive person's forgotten clock-out is not "on shift"
  if (onShift) return lastActiveText(at, true)
  if (at === null || at === undefined) return t('staff.drawer.neverSignedIn')
  const when = lastActiveText(at, false)
  return when ? t('staff.drawer.lastSeen', { when }) : ''
})
const kicker = computed(() => {
  if (!props.person) return ''
  const labels = (props.person.roleIds || []).map((id) => props.roles.find((r) => r.id === id)).filter(Boolean).map((r) => r.label)
  return [labels.join(', '), lastSeen.value].filter(Boolean).join(' · ')
})

/** What the Save button is waiting for. "Filled" is a trimmed, non-empty value: the server owns what a valid email is, and says so under the field. */
const missing = computed(() => {
  const list = []
  if (draft.value.name.trim() === '') list.push(t('staff.drawer.name'))
  if (isNew.value && draft.value.email.trim() === '') list.push(t('staff.drawer.email'))
  if (isNew.value && pendingPin.value === null) list.push(t('staff.drawer.pin'))
  return list
})
const hint = computed(() => (missing.value.length ? t('staff.missing', { list: missing.value.join(', ') }) : ''))
const canSave = computed(() => missing.value.length === 0 && !props.busy && !managerLocked.value)

// Managers are the owner's to appoint. The server refuses the same writes; this only keeps the form from offering them.
const managerRoleId = computed(() => props.roles.find((r) => r.name === 'manager')?.id ?? null)
const holdsManager = computed(() => managerRoleId.value !== null && !!props.person && (props.person.roleIds || []).includes(managerRoleId.value))
/** Somebody else's manager account, seen by anyone but the owner: nothing about it can be saved or deleted. */
const managerLocked = computed(() => !props.canManageManagers && holdsManager.value && !props.isSelf)
/** The manager chip itself is the owner's to press, on anybody's form. */
const roleLocked = (role) => !props.canManageManagers && role.id === managerRoleId.value

const errorOf = (key) => (edited.value[key] ? '' : (props.fieldErrors && props.fieldErrors[key]) || '')
const touch = (key) => { edited.value = { ...edited.value, [key]: true } }
const describedBy = (key, id, hasHint = false) => (errorOf(key) || hasHint ? `${id}-hint` : undefined)
const invalid = (key) => (errorOf(key) ? 'true' : 'false')
/** The copy keys that sit inline in the design start with a dash; as a line under the field they do not. */
const plain = (text) => text.replace(/^—\s*/, '')

const alertText = computed(() => {
  const other = Object.keys(props.fieldErrors || {}).filter((k) => !FIELD_KEYS.includes(k) && !edited.value[k]).map((k) => props.fieldErrors[k])
  return [props.refusal, ...other].filter(Boolean).join(' ')
})

// What the box shows: the value the next save will send, else a just-generated value kept visible after its save
// (it can never be shown again), else empty - and empty means the stored PIN stays as it is.
const pinBoxValue = computed(() => pendingPin.value ?? shownPin.value ?? '')
// The password, separate from the PIN since the 2026-11-04 split: /login accepts it, the PIN no longer does.
// Empty means the stored one stays; there is no generate - a password is chosen, not dealt.
const typedPassword = ref('')
function typePin(value) {
  const typed = value.trim()
  pendingPin.value = typed === '' ? null : typed
  shownPin.value = null // the told line belongs to generated PINs; a typed one is the owner's own to repeat
  touch('pin')
}
const pinTold = computed(() => (shownPin.value !== null && displayName.value ? t('staff.drawer.pinTold', { name: displayName.value }) : ''))

function newPin() {
  const pin = generatePin()
  pendingPin.value = pin
  shownPin.value = pin
  touch('pin')
}

function toggleRole(id) {
  if (id === managerRoleId.value && !props.canManageManagers) return
  const ids = draft.value.roleIds
  draft.value.roleIds = ids.includes(id) ? ids.filter((x) => x !== id) : [...ids, id]
  touch('roleIds')
}

/** A rate cannot be cleared (the server refuses null and the composable leaves a blank out), so a blank box goes back to the saved rate. */
function restoreRate() {
  const saved = props.person ? props.person.hourlyRate : null
  if (draft.value.hourlyRate.trim() === '' && saved !== null && saved !== undefined) draft.value.hourlyRate = rateInput(saved)
}

/** The rate to send, or undefined when there is none: the contract is a number or no key at all, never null and never ''. */
function rateValue() {
  const raw = draft.value.hourlyRate.trim()
  if (raw === '') {
    const saved = props.person ? props.person.hourlyRate : null
    return saved === null || saved === undefined ? undefined : saved
  }
  const n = Number(raw.replace(',', '.'))
  return Number.isFinite(n) ? n : raw
}

function save() {
  if (!canSave.value) return
  const d = draft.value
  const ordered = props.roles.filter((r) => d.roleIds.includes(r.id)).map((r) => r.id)
  const form = {
    id: props.person ? props.person.id : null,
    name: d.name.trim(),
    email: d.email.trim(),
    phone: d.phone.trim(),
    notes: d.notes.trim(),
    isActive: d.isActive,
    roleIds: ordered,
  }
  const rate = rateValue()
  if (rate !== undefined) form.hourlyRate = rate
  if (pendingPin.value !== null) form.pin = pendingPin.value
  if (typedPassword.value.trim() !== '') form.password = typedPassword.value.trim()
  awaitingAnswer = true
  emit('save', form)
}
</script>

<template>
  <BoDrawer :open="true" :title="title" :kicker="kicker" :width="400" @close="emit('close')">
    <div class="bo-stack">
      <BoField :label="t('staff.drawer.name')" :error="errorOf('name')" for="staff-name">
        <input id="staff-name" v-model="draft.name" class="bo-input bo-input--strong" :placeholder="t('staff.drawer.namePlaceholder')" :aria-invalid="invalid('name')" :aria-describedby="describedBy('name', 'staff-name')" data-test="name" @input="touch('name')" />
      </BoField>

      <BoField :label="t('staff.drawer.roles')" :hint="plain(t('staff.drawer.rolesHint'))" :error="errorOf('roleIds')" for="staff-roles">
        <div id="staff-roles" class="bo-role-grid" role="group" :aria-label="t('staff.drawer.roles')" :aria-describedby="describedBy('roleIds', 'staff-roles', true)">
          <button v-for="role in roles" :key="role.id" type="button" class="bo-radio-card" :class="{ 'is-on': draft.roleIds.includes(role.id) }" :aria-pressed="draft.roleIds.includes(role.id) ? 'true' : 'false'" :disabled="roleLocked(role)" :data-test="`role-${role.id}`" @click="toggleRole(role.id)">
            <span class="bo-radio-card__dot" />
            <span class="bo-radio-card__text">
              <span class="bo-radio-card__title">{{ role.label }}</span>
              <span class="bo-radio-card__desc">{{ plural('staff.roles.people', role.peopleCount) }}</span>
            </span>
          </button>
        </div>
      </BoField>

      <BoField :label="t('staff.drawer.pin')" :hint="plain(isNew ? t('staff.drawer.pinHint') : t('staff.drawer.pinHintEdit'))" :error="errorOf('pin')" for="staff-pin">
        <div class="bo-pin-box">
          <input id="staff-pin" class="bo-pin" :value="pinBoxValue" :placeholder="t('staff.pinMask')" inputmode="numeric" autocomplete="new-password" :aria-invalid="invalid('pin')" :aria-describedby="describedBy('pin', 'staff-pin', true)" data-test="pin" @input="typePin($event.target.value)" />
          <button type="button" class="bo-btn bo-btn--outline bo-btn--sm" data-test="new-pin" @click="newPin">{{ t('staff.drawer.newPin') }}</button>
        </div>
        <span class="bo-field__hint bo-pin-told" role="status" data-test="pin-told">{{ pinTold }}</span>
      </BoField>

      <BoField :label="`${t('staff.drawer.password')} ${isNew ? t('staff.drawer.optional') : ''}`" :hint="plain(isNew ? t('staff.drawer.passwordHint') : t('staff.drawer.passwordHintEdit'))" :error="errorOf('password')" for="staff-password">
        <!-- Plain text on purpose: there is no confirm field, so the admin sees exactly what they are setting (as the PIN box shows its value too). -->
        <input id="staff-password" v-model="typedPassword" type="text" autocomplete="off" autocorrect="off" autocapitalize="off" spellcheck="false" class="bo-input" :aria-invalid="invalid('password')" :aria-describedby="describedBy('password', 'staff-password', true)" data-test="password" @input="touch('password')" />
      </BoField>

      <BoField :label="t('staff.drawer.email')" :hint="t('staff.drawer.emailHint')" :error="errorOf('email')" for="staff-email">
        <input id="staff-email" v-model="draft.email" type="email" autocomplete="off" class="bo-input" :aria-invalid="invalid('email')" :aria-describedby="describedBy('email', 'staff-email', true)" data-test="email" @input="touch('email')" />
      </BoField>

      <BoField :label="`${t('staff.drawer.phone')} ${t('staff.drawer.optional')}`" :error="errorOf('phone')" for="staff-phone">
        <input id="staff-phone" v-model="draft.phone" type="tel" autocomplete="off" class="bo-input" :aria-invalid="invalid('phone')" :aria-describedby="describedBy('phone', 'staff-phone')" data-test="phone" @input="touch('phone')" />
      </BoField>

      <BoField :label="t('staff.drawer.rate')" :hint="t('staff.drawer.rateHint')" :error="errorOf('hourlyRate')" for="staff-rate">
        <input id="staff-rate" v-model="draft.hourlyRate" inputmode="decimal" autocomplete="off" class="bo-input bo-pack-qty" placeholder="0,00" :aria-invalid="invalid('hourlyRate')" :aria-describedby="describedBy('hourlyRate', 'staff-rate', true)" data-test="rate" @input="touch('hourlyRate')" @change="restoreRate" @blur="restoreRate" />
      </BoField>

      <BoField :label="`${t('staff.drawer.notes')} ${t('staff.drawer.optional')}`" :error="errorOf('notes')" for="staff-notes">
        <textarea id="staff-notes" v-model="draft.notes" class="bo-textarea" :aria-invalid="invalid('notes')" :aria-describedby="describedBy('notes', 'staff-notes')" data-test="notes" @input="touch('notes')"></textarea>
      </BoField>

      <div class="bo-field">
        <BoSwitch v-model="draft.isActive" :label="draft.isActive ? t('staff.drawer.activeOn') : t('staff.drawer.activeOff')" :disabled="isSelf" data-test="active" @update:model-value="touch('isActive')" />
        <span class="bo-field__hint">{{ t('staff.drawer.activeHint') }}</span>
        <span v-if="isSelf" class="bo-field__hint" data-test="self-hint">{{ t('staff.drawer.selfHint') }}</span>
      </div>
    </div>

    <template #footer>
      <!-- In the footer, not the scrolling body: a refusal must be on screen beside the button that caused it. -->
      <div v-if="managerLocked" class="bo-confirm bo-drawer__refusal" data-test="manager-locked">
        <span class="bo-confirm__title">{{ t('staff.drawer.managerLocked') }}</span>
      </div>
      <div v-if="alertText" class="bo-confirm bo-drawer__refusal" role="alert" data-test="refusal">
        <span class="bo-confirm__title">{{ alertText }}</span>
      </div>
      <BoConfirmInline v-if="confirming" :title="t('staff.drawer.deleteAsk', { name: savedName })" :confirm-label="t('common.delete')" :keep-label="t('common.keep')" :busy="busy" @confirm="emit('delete', person.id)" @keep="confirming = false" />
      <template v-else>
        <button v-if="!isNew && !isSelf && !managerLocked" type="button" class="bo-btn bo-btn--danger-outline" data-test="delete" :disabled="busy" @click="confirming = true"><BoIcon name="trash" :size="16" />{{ t('common.delete') }}</button>
        <span id="staff-save-hint" class="bo-drawer__footer-hint" data-test="hint">{{ hint }}</span>
        <button type="button" class="bo-btn bo-btn--outline" data-test="close" @click="emit('close')">{{ isNew ? t('common.cancel') : t('common.close') }}</button>
        <button type="button" class="bo-btn bo-btn--primary" data-test="save" :disabled="!canSave" :aria-describedby="hint ? 'staff-save-hint' : undefined" @click="save">{{ t('common.save') }}</button>
      </template>
    </template>
  </BoDrawer>
</template>
