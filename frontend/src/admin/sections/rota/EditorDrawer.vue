<script setup>
import { computed, ref, watch } from 'vue'
import { BoConfirmInline, BoDrawer, BoField } from '../../components/index.js'
import { t } from '../../lib/i18n.js'
import { duration, money } from '../timesheets/timesheets.js'
import { DAY_MINUTES, GRID, endOf, hm, parseHm } from './rota.js'

/**
 * The shift editor. Presentational over the draft: it shows `draft` (`{id, userId, roleId, in, out}` in grid minutes) and
 * what `useRota` derived from it (`editor`: the person, `warnings`, `cost`, `nextDay`), and says what the owner did as
 * `patch({...})`, `save`, `remove` and `close`. Warnings never block a save, except the 14-hour one, which mirrors the
 * server's refusal. A refusal the server answered arrives as `refusal` and sits beside Save.
 */
const props = defineProps({
  draft: { type: Object, required: true },
  editor: { type: Object, required: true },
  people: { type: Array, default: () => [] },
  roles: { type: Array, default: () => [] },
  dayLabel: { type: String, default: '' },
  saving: { type: Boolean, default: false },
  refusal: { type: String, default: '' },
  /** Who the SAVED shift names (null for a new one), so a person who has since left stays on offer while editing. */
  savedUserId: { type: Number, default: null },
})
const emit = defineEmits(['patch', 'save', 'remove', 'close'])

const isNew = computed(() => props.draft.id === null || props.draft.id === undefined)
// Active people, plus the person the saved shift names when they have since left (so the chip is not lost, and the original stays selectable).
const choices = computed(() => props.people.filter((p) => p.isActive || p.id === props.draft.userId || p.id === props.savedUserId))
const roleLabel = computed(() => (props.editor.role ? props.editor.role.label : ''))
const title = computed(() => roleLabel.value || t('rota.title'))

// ---- the times ---------------------------------------------------------------------------------------------------
const inText = ref('')
const outText = ref('')
const inBad = ref(false)
const outBad = ref(false)
watch(() => [props.draft.in, props.draft.out, props.draft.id], () => {
  inText.value = hm(props.draft.in)
  outText.value = hm(props.draft.out)
  inBad.value = false
  outBad.value = false
}, { immediate: true })

function typeIn() {
  const m = parseHm(inText.value)
  inBad.value = m === null
  if (m !== null) emit('patch', { in: m })
}
function typeOut() {
  const m = parseHm(outText.value)
  outBad.value = m === null
  // An end at or before the start is the next morning, so it is kept as such on the draft.
  if (m !== null) emit('patch', { out: endOf(props.draft.in, m) })
}
const stepIn = (d) => emit('patch', { in: Math.min(DAY_MINUTES - GRID, Math.max(0, props.draft.in + d)) })
const stepOut = (d) => emit('patch', { out: Math.min(2 * DAY_MINUTES, Math.max(GRID, props.draft.out + d)) })

// ---- what the shift costs, and what to look at -------------------------------------------------------------------
const span = computed(() => {
  return endOf(props.draft.in, props.draft.out) - props.draft.in
})
const hours = (minutes) => (minutes / 60).toLocaleString('el-GR', { maximumFractionDigits: 2 })
const cost = computed(() => props.editor.cost)
const person = computed(() => props.editor.person)

const costLine = computed(() => {
  if (!cost.value) return { head: duration(span.value), note: t('rota.open'), value: '' }
  if (cost.value.noRate) return { head: duration(span.value), note: t('rota.editor.costNoRate'), value: t('rota.noRate') }
  return {
    head: duration(span.value),
    note: t('rota.editor.costPaid', { hours: hours(cost.value.paidMinutes), rate: money(person.value.rate) }),
    value: money(cost.value.cost),
  }
})

const warningText = (key) => t(`rota.warnings.${key}`, { name: person.value ? person.value.name : '', role: roleLabel.value })
const over14 = computed(() => props.editor.warnings.includes('over_14h'))
const under1 = computed(() => props.editor.warnings.includes('under_1h'))
// Both length limits are the server's hard refusals, so Save is off for either (the other warnings never block).
const cannotSave = computed(() => props.saving || over14.value || under1.value || inBad.value || outBad.value)

const confirming = ref(false)
watch(() => props.draft.id, () => { confirming.value = false })
</script>

<template>
  <BoDrawer open :title="title" :kicker="t(isNew ? 'rota.editor.kickerNew' : 'rota.editor.kickerEdit', { day: dayLabel })" :width="420" @close="emit('close')">
    <div class="bo-field">
      <span class="bo-field__label">{{ t('rota.editor.who') }}</span>
      <div class="bo-rota-people">
        <button
          v-for="p in choices"
          :key="p.id"
          type="button"
          class="bo-rota-person"
          :class="{ 'is-on': draft.userId === p.id }"
          :aria-pressed="draft.userId === p.id ? 'true' : 'false'"
          @click="emit('patch', { userId: p.id })"
        ><span class="bo-rota-block__av" aria-hidden="true">{{ p.initials }}</span>{{ p.name }}</button>
        <button
          type="button"
          class="bo-rota-person is-open"
          :class="{ 'is-on': draft.userId === null }"
          :aria-pressed="draft.userId === null ? 'true' : 'false'"
          data-test="to-fill"
          @click="emit('patch', { userId: null })"
        >{{ t('rota.open') }}</button>
      </div>
    </div>

    <div class="bo-field">
      <span class="bo-field__label">{{ t('rota.editor.role') }}</span>
      <div class="bo-rota-people">
        <button
          v-for="r in roles"
          :key="r.id"
          type="button"
          class="bo-rota-person"
          :class="{ 'is-on': draft.roleId === r.id }"
          :aria-pressed="draft.roleId === r.id ? 'true' : 'false'"
          @click="emit('patch', { roleId: r.id })"
        >{{ r.label }}</button>
      </div>
    </div>

    <div class="bo-rota-times">
      <BoField :label="t('rota.editor.starts')" for="rota-in" :error="inBad ? t('rota.editor.timeInvalid') : ''">
        <div class="bo-rota-time">
          <input id="rota-in" v-model="inText" class="bo-input" inputmode="numeric" placeholder="17:00" data-test="in" @change="typeIn">
          <button type="button" class="bo-rota-step" aria-label="−15" data-test="in-down" @click="stepIn(-GRID)">−</button>
          <button type="button" class="bo-rota-step" aria-label="+15" data-test="in-up" @click="stepIn(GRID)">+</button>
        </div>
      </BoField>
      <BoField :label="t('rota.editor.ends')" for="rota-out" :error="outBad ? t('rota.editor.timeInvalid') : ''" :hint="editor.nextDay ? t('rota.editor.nextDay') : ''">
        <div class="bo-rota-time">
          <input id="rota-out" v-model="outText" class="bo-input" inputmode="numeric" placeholder="23:30" data-test="out" @change="typeOut">
          <button type="button" class="bo-rota-step" aria-label="−15" data-test="out-down" @click="stepOut(-GRID)">−</button>
          <button type="button" class="bo-rota-step" aria-label="+15" data-test="out-up" @click="stepOut(GRID)">+</button>
        </div>
      </BoField>
    </div>

    <div class="bo-rota-cost" :class="{ 'is-none': !cost || cost.noRate }" data-test="cost">
      <span class="bo-stack" style="gap: 2px; flex: 1; min-width: 120px">
        <span class="bo-rota-cost__value">{{ costLine.head }}</span>
        <span class="bo-field__hint">{{ costLine.note }}</span>
      </span>
      <span v-if="costLine.value" class="bo-rota-cost__value">{{ costLine.value }}</span>
    </div>

    <div v-if="editor.warnings.length" class="bo-rota-warnings" role="status" data-test="warnings">
      <span v-for="w in editor.warnings" :key="w">{{ warningText(w) }}</span>
    </div>

    <div v-if="!isNew">
      <BoConfirmInline
        v-if="confirming"
        :title="t('rota.editor.confirmTitle')"
        :hint="t('rota.editor.confirmHint')"
        :confirm-label="t('rota.editor.confirm')"
        :keep-label="t('rota.editor.keep')"
        :busy="saving"
        @confirm="emit('remove')"
        @keep="confirming = false"
      />
      <button v-else type="button" class="bo-btn bo-btn--danger-outline" data-test="remove" @click="confirming = true">{{ t('rota.editor.delete') }}</button>
    </div>

    <template #footer>
      <span class="bo-rota-footer-hint" :class="{ 'is-bad': !!refusal }" :role="refusal ? 'alert' : undefined">{{ refusal }}</span>
      <button type="button" class="bo-btn bo-btn--outline" data-test="cancel" @click="emit('close')">{{ t('rota.editor.cancel') }}</button>
      <button type="button" class="bo-btn bo-btn--primary" data-test="save" :disabled="cannotSave" @click="emit('save')">{{ isNew ? t('rota.editor.saveNew') : t('rota.editor.save') }}</button>
    </template>
  </BoDrawer>
</template>
