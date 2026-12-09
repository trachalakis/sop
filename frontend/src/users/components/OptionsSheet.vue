<script setup>
import { computed, nextTick, onMounted, ref } from 'vue'
import { t } from '../lib/i18n.js'
import { familyLabel, money } from '../lib/labels.js'
import { MAX_QUANTITY, NOTE_MAX, MIN_WEIGHT, MAX_WEIGHT, lineTotal, lineUnit, missingFor } from '../lib/orderLines.js'
import './optionsSheet.css'

// The options sheet for one item (ItemOptions: a bottom sheet on the phone; ItemOptionsWeb: a centred dialog on the
// tablet). Add mode saves a NEW line each time; edit mode saves over the line it was opened on. A `kg` item gains a
// grams field, drawn like the note input. The preview total is the draft's display arithmetic; the server prices.
// Shared by the waiter Orders app and My orders: My orders passes its own `kicker` (no round, no family) and
// `timing: false`, which hides the "Kitchen timing" control (its lines are always sent now; `hold` is emitted false).
const props = defineProps({
  item: { type: Object, required: true },
  sectionName: { type: String, default: '' },
  round: { type: Number, default: 1 },
  family: { type: Number, default: 1 },
  /** Replaces the round/family kicker when set. */
  kicker: { type: String, default: '' },
  /** false hides the "Kitchen timing" (send now / hold) control. */
  timing: { type: Boolean, default: true },
  mode: { type: String, default: 'add' }, // 'add' | 'edit'
  initial: { type: Object, default: null }, // { quantity, hold, note, weight, choiceIds }
  wide: { type: Boolean, default: false },
})
const emit = defineEmits(['save', 'close'])

const init = props.initial || {}
const picked = ref((init.choiceIds || []).map(String))
const qty = ref(init.quantity || 1)
const hold = ref(Boolean(init.hold))
const note = ref(init.note || '')
const weight = ref(init.weight != null ? String(init.weight) : '')

const edit = computed(() => props.mode === 'edit')
const isKg = computed(() => props.item.priceUnit === 'kg')
const weightValue = computed(() => (weight.value === '' ? null : Number(weight.value)))
/** Choice ids as the payload had them (ints stay ints, "x12" strings stay strings). */
const choiceIds = computed(() => {
  const out = []
  for (const g of props.item.optionGroups || []) for (const c of g.choices) if (picked.value.includes(String(c.id))) out.push(c.id)
  return out
})

/** A required group with one pick at most behaves as radios; anything else as checkboxes. */
const isRadio = (g) => g.required && g.max === 1
const limit = (g) => (g.max > 0 ? g.max : Infinity)
const groupTitle = (g) => (g.id === 'extras' ? t('orders.options.extras') : g.title)
const countIn = (g) => g.choices.filter((c) => picked.value.includes(String(c.id))).length

const groups = computed(() => (props.item.optionGroups || []).map((g) => {
  const n = countIn(g)
  const full = !isRadio(g) && n >= limit(g)
  let tag = 'optional'
  let text = t('orders.options.optional')
  if (g.required && n >= 1) { tag = 'done'; text = t('orders.options.done') } else if (g.required) { tag = 'required'; text = t('orders.options.required') } else if (g.max > 1 && g.max < g.choices.length) text = t('orders.options.upTo', { n: g.max })
  return {
    g,
    key: `grp-${g.id}`,
    title: groupTitle(g),
    radio: isRadio(g),
    tag,
    text,
    choices: g.choices.map((c) => {
      const on = picked.value.includes(String(c.id))
      return { c, on, disabled: full && !on }
    }),
  }
}))

function toggle(g, c) {
  const id = String(c.id)
  const inGroup = g.choices.map((x) => String(x.id))
  if (isRadio(g)) {
    picked.value = [...picked.value.filter((p) => !inGroup.includes(p)), id]
    return
  }
  if (picked.value.includes(id)) picked.value = picked.value.filter((p) => p !== id)
  else if (countIn(g) < limit(g)) picked.value = [...picked.value, id]
}

const missing = computed(() => missingFor(props.item, choiceIds.value, weightValue.value))
const unit = computed(() => lineUnit(props.item, choiceIds.value, weightValue.value))
const total = computed(() => lineTotal(qty.value, unit.value))
const saveLabel = computed(() => {
  if (missing.value === 'weight') return t(edit.value ? 'orders.options.weightSave' : 'orders.options.weightAdd')
  if (missing.value) {
    const group = (props.item.optionGroups || []).find((g) => g.title === missing.value)
    const what = (group ? groupTitle(group) : missing.value).toLocaleLowerCase('el-GR')
    return t(edit.value ? 'orders.options.chooseSave' : 'orders.options.chooseAdd', { what })
  }
  return edit.value ? t('orders.options.save', { total: money(total.value) }) : t('orders.options.add', { n: qty.value, total: money(total.value) })
})

const kickerText = computed(() => props.kicker || (edit.value
  ? t('orders.options.kickerEdit', { n: props.round, label: familyLabel(props.family) })
  : t('orders.options.kicker', { section: props.sectionName, n: props.round, label: familyLabel(props.family) })))
const priceText = computed(() => (isKg.value ? t('orders.menu.perKg', { price: money(props.item.price) }) : money(props.item.price)))
const sub = computed(() => (props.item.description ? `${priceText.value} · ${props.item.description}` : priceText.value))

function save() {
  if (missing.value) return
  emit('save', {
    quantity: qty.value,
    hold: props.timing ? hold.value : false,
    note: note.value.trim().slice(0, NOTE_MAX),
    weight: isKg.value ? weightValue.value : null,
    choiceIds: choiceIds.value,
  })
}

const closeBtn = ref(null)
onMounted(() => nextTick(() => closeBtn.value && closeBtn.value.focus && closeBtn.value.focus()))
</script>

<template>
  <div class="ord-sheet" :class="{ 'ord-sheet--wide': wide }" data-testid="options-sheet" @keydown.esc="emit('close')">
    <div class="ord-sheet__scrim" aria-hidden="true" @click="emit('close')" />
    <div role="dialog" aria-modal="true" aria-labelledby="ord-opt-title" class="ord-sheet__box">
      <div class="ord-sheet__head">
        <div v-if="!wide" class="ord-sheet__grip" aria-hidden="true" />
        <div class="ord-sheet__headrow">
          <div class="ord-sheet__title">
            <span class="ord-sheet__kicker" data-testid="opt-kicker">{{ kickerText }}</span>
            <h2 id="ord-opt-title">{{ item.name }}</h2>
            <span class="ord-sheet__sub" data-testid="opt-sub">{{ sub }}</span>
          </div>
          <button ref="closeBtn" type="button" class="ord-sheet__close" :aria-label="t('orders.options.close')" data-testid="opt-close" @click="emit('close')">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18" /></svg>
          </button>
        </div>
      </div>

      <div class="ord-sheet__body">
        <fieldset v-for="grp in groups" :key="grp.key" class="ord-optgroup" data-testid="opt-group">
          <legend>
            <span class="ord-optgroup__title">{{ grp.title }}</span>
            <span class="ord-optgroup__tag" :class="`ord-optgroup__tag--${grp.tag}`" data-testid="opt-tag">{{ grp.text }}</span>
          </legend>
          <div class="ord-optgroup__choices">
            <label v-for="ch in grp.choices" :key="ch.c.id" class="ord-optchoice" :class="{ 'ord-optchoice--on': ch.on, 'ord-optchoice--off': ch.disabled }" data-testid="opt-choice">
              <input :type="grp.radio ? 'radio' : 'checkbox'" :name="grp.key" :checked="ch.on" :disabled="ch.disabled" @change="toggle(grp.g, ch.c)">
              <span class="ord-optchoice__name">{{ ch.c.name }}</span><span v-if="ch.c.price > 0" class="ord-optchoice__price">{{ t('orders.options.price', { price: money(ch.c.price) }) }}</span>
            </label>
          </div>
        </fieldset>

        <label v-if="isKg" class="ord-field">{{ t('orders.options.weight') }}
          <input v-model="weight" type="number" inputmode="numeric" :min="MIN_WEIGHT" :max="MAX_WEIGHT" step="1" required :placeholder="t('orders.options.weightPh')" data-testid="opt-weight">
        </label>

        <fieldset v-if="timing" class="ord-optgroup" data-testid="opt-timing">
          <legend class="ord-optgroup__plain">{{ t('orders.options.timing') }}</legend>
          <div class="ord-seg">
            <button type="button" :class="{ 'ord-seg--on': !hold }" :aria-pressed="!hold ? 'true' : 'false'" data-testid="opt-now" @click="hold = false">{{ t('orders.options.now') }}</button>
            <button type="button" :class="{ 'ord-seg--on': hold }" :aria-pressed="hold ? 'true' : 'false'" data-testid="opt-hold" @click="hold = true">{{ t('orders.options.hold') }}</button>
          </div>
        </fieldset>

        <label class="ord-field">{{ t('orders.options.note') }}
          <input v-model="note" type="text" :maxlength="NOTE_MAX" :placeholder="t('orders.options.notePh')" data-testid="opt-note">
        </label>
      </div>

      <div class="ord-sheet__foot">
        <div class="ord-stepper">
          <button type="button" class="ord-round-btn" :disabled="qty <= 1" :aria-label="t('orders.options.less')" data-testid="opt-less" @click="qty = Math.max(1, qty - 1)">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" aria-hidden="true"><path d="M5 12h14" /></svg>
          </button>
          <span class="ord-stepper__value" data-testid="opt-qty">{{ qty }}</span>
          <button type="button" class="ord-round-btn" :disabled="qty >= MAX_QUANTITY" :aria-label="t('orders.options.more')" data-testid="opt-more" @click="qty = Math.min(MAX_QUANTITY, qty + 1)">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14" /></svg>
          </button>
        </div>
        <button type="button" class="ord-primary ord-sheet__save" :disabled="Boolean(missing)" data-testid="opt-save" @click="save">{{ saveLabel }}</button>
      </div>
    </div>
  </div>
</template>
