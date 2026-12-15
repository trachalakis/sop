<script setup>
import { computed, nextTick, ref, watch } from 'vue'
import { BoHeader, BoTabs, BoToast } from '../../components/index.js'
import { t } from '../../lib/i18n.js'
import PeopleTable from './PeopleTable.vue'
import PersonDrawer from './PersonDrawer.vue'
import RolesMatrix from './RolesMatrix.vue'
import RolesPanel from './RolesPanel.vue'
import { summaryText } from './staff.js'
import { useStaff } from './useStaff.js'

const props = defineProps({
  // The list payload: {people, roles, permissions, summary}.
  data: { type: Object, required: true },
  // The id of the person ?person= named, when the list holds them; the composable reads it into the url state.
  selected: { type: Number, default: null },
  // The signed-in user: their own drawer offers neither deactivate nor delete.
  currentUserId: { type: Number, default: null },
  // The role names the code reads. Each role in `data.roles` already carries `reserved`, which is what the screens use;
  // the list is declared so the page's prop set matches what the page action sends.
  reservedRoles: { type: Array, default: () => [] },
  // Whether the signed-in person is the owner: nobody else may create, change or delete a manager (the server refuses it too).
  canManageManagers: { type: Boolean, default: true },
})

const {
  tab, personId, creating, people, roles, permissions, summary, busy,
  currentPerson,
  openPerson, closePerson, newPerson, savePerson, deletePerson, togglePermission, saveRole, deleteRole,
} = useStaff(props)

/*
 * A ?person= the list does not hold (the person was deleted since the link was made, or the url was typed) opens nothing, so it
 * must not stay in the url either. The server already drops an id it cannot resolve; this covers the url the browser restored.
 * The same goes for a ?person= on the roles tab (a hand-written ?tab=roles&person=3): the drawer belongs to the people tab,
 * so the url must not keep naming one that is not shown.
 */
if (personId.value !== null && (currentPerson.value === null || tab.value !== 'people')) closePerson()

const tabs = computed(() => [
  { id: 'people', label: t('staff.tabs.people') },
  { id: 'roles', label: t('staff.tabs.roles') },
  { id: 'permissions', label: t('staff.tabs.permissions') },
])
const headline = computed(() => summaryText(summary.value))

/** Each tab is mounted only while it is the one on screen: the roles tab costs nothing until the owner opens it. */
function changeTab(id) {
  closePerson() // a drawer belongs to the people tab, and the url must not keep naming one that is not shown
  tab.value = id
}

function addPerson() {
  tab.value = 'people'
  newPerson()
}

/* ---- the person drawer ---- */

// What the last refused write said, for the drawer. Both are replaced, never mutated: the drawer watches their identity, so an
// unchanged object (or an unchanged string) would be an unchanged render and a second identical refusal would not register.
const personRefusal = ref('')
const personFields = ref({})

const drawerOpen = computed(() => tab.value === 'people' && (creating.value || currentPerson.value !== null))
const isSelf = computed(() => currentPerson.value !== null && props.currentUserId !== null && currentPerson.value.id === props.currentUserId)
/** Which drawer is on screen: a refusal belongs to the one that asked and to no other. */
const drawerKey = () => (creating.value ? 'new' : personId.value)

watch([personId, creating], () => {
  personRefusal.value = ''
  personFields.value = {}
})

async function clearPersonRefusal() {
  personRefusal.value = ''
  personFields.value = {}
  await nextTick() // the drawer must render the cleared state before the answer, or two identical refusals would look like one
}

/** A 422's text belongs under its box; only a refusal with no field of its own (409, 403) goes in the alert. */
function showPersonRefusal(key, result) {
  if (drawerKey() !== key) return // the owner has moved on, or the person is gone
  // The copy is belt and braces: clearPersonRefusal() already made the identity change. It does not replace the clear, which is
  // the only thing that makes a second identical 409 register (a 409 has no fields, its text is the whole signal).
  personFields.value = { ...result.fields }
  personRefusal.value = Object.keys(result.fields).length > 0 ? '' : result.message
}

async function onSavePerson(form) {
  const key = drawerKey()
  const isNew = form.id === null || form.id === undefined
  await clearPersonRefusal()
  const result = await savePerson(form)
  if (!result.ok) return showPersonRefusal(key, result)
  // A create has already selected the new person (the drawer stays on them). An edit closes, unless it issued a PIN: the
  // drawer is the only place that PIN is ever shown, so closing would throw it away. This relies on PersonDrawer adding `pin`
  // to the form only while a new one is pending (it clears it after a save), so a second Save with no new PIN closes the
  // drawer, and the owner has by then had the PIN on screen.
  if (!isNew && form.pin === undefined && personId.value === form.id) closePerson()
}

async function onDeletePerson(id) {
  const key = drawerKey()
  await clearPersonRefusal()
  const result = await deletePerson(id)
  if (!result.ok) showPersonRefusal(key, result)
}

/* ---- the roles tab ---- */

const roleRefusal = ref('')
const roleFields = ref({})

async function clearRoleRefusal() {
  roleRefusal.value = ''
  roleFields.value = {}
  await nextTick()
}

function showRoleRefusal(result) {
  // Belt and braces, as in showPersonRefusal: the clear in clearRoleRefusal() is what the next identical refusal depends on.
  roleFields.value = { ...result.fields }
  roleRefusal.value = Object.keys(result.fields).length > 0 ? '' : result.message
}

async function onSaveRole(form) {
  await clearRoleRefusal()
  const result = await saveRole(form)
  if (!result.ok) showRoleRefusal(result)
}

async function onDeleteRole(id) {
  await clearRoleRefusal()
  const result = await deleteRole(id)
  if (!result.ok) showRoleRefusal(result)
}

/** The cells whose write is out, as "<permissionId>:<roleName>"; the matrix shows each as working. */
const pending = ref([])

async function onToggle({ permissionId, roleName, on }) {
  const key = `${permissionId}:${roleName}`
  pending.value = [...pending.value, key]
  try {
    await togglePermission(permissionId, roleName, on)
  } finally {
    const at = pending.value.indexOf(key)
    pending.value = pending.value.filter((_, i) => i !== at)
  }
}
</script>

<template>
  <BoHeader :title="t('staff.title')" :summary="headline">
    <template #actions>
      <button type="button" class="bo-btn bo-btn--primary" data-test="new-person" :disabled="busy" @click="addPerson">{{ t('staff.add') }}</button>
    </template>
    <template #below>
      <BoTabs :tabs="tabs" :model-value="tab" @update:model-value="changeTab" />
    </template>
  </BoHeader>

  <div class="bo-page">
    <PeopleTable
      v-if="tab === 'people'"
      :people="people"
      :roles="roles"
      :busy="busy"
      @open="openPerson"
    />

    <RolesPanel
      v-else-if="tab === 'roles'"
      :roles="roles"
      :busy="busy"
      :refusal="roleRefusal"
      :field-errors="roleFields"
      @save="onSaveRole"
      @delete="onDeleteRole"
    />

    <RolesMatrix v-else :permissions="permissions" :roles="roles" :busy="busy" :pending="pending" @toggle="onToggle" />
  </div>

  <PersonDrawer
    v-if="drawerOpen"
    :person="currentPerson"
    :roles="roles"
    :is-self="isSelf"
    :can-manage-managers="canManageManagers"
    :busy="busy"
    :field-errors="personFields"
    :refusal="personRefusal"
    @save="onSavePerson"
    @delete="onDeletePerson"
    @close="closePerson"
  />

  <BoToast />
</template>
