<script setup>
// Settings (B14). `now` is what is being edited, `base` the last saved copy. The groups in `props.sections` are
// stored on the server (PUT /admin/api/settings/<section>, one whole section per write); every other group is
// still a preview held in this page's memory, and its tab says so.
import { computed, ref } from 'vue'
import { t, plural } from '../../lib/i18n.js'
import { api } from '../../lib/api.js'
import { CARDS, TABS, cardStored, changes, clone, dirtySections, initial, problems, rowProblems, span, tabStored } from './settings.js'

const props = defineProps({ sections: { type: Object, default: () => ({}) } })
const stored = Object.keys(props.sections)

const tab = ref('shop')
const now = ref(initial(props.sections))
const base = ref(initial(props.sections))
const toast = ref('')
const saving = ref(false)
const errors = ref({}) // { <section>: { <field>: 'required' | 'invalid' | … } } from the last refused save
const failure = ref('')

const cards = computed(() => CARDS[tab.value])
const count = computed(() => changes(now.value, base.value))
const issues = computed(() => problems(now.value.custom))
const rowIssues = computed(() => rowProblems(now.value.custom))
const hasErrors = computed(() => Object.keys(errors.value).length > 0)
// A failed request (network, 500) is not a reason to disable Save: pressing it again is the retry.
const blocked = computed(() => issues.value.length > 0 || hasErrors.value)
const isPreview = computed(() => !tabStored(tab.value, stored))
const dirtyText = computed(() => {
  if (failure.value) return t('settings.failed', { message: failure.value })
  if (hasErrors.value) return t('settings.invalid')
  if (!blocked.value) return plural('settings.dirty', count.value)
  const first = issues.value[0]
  const more = issues.value.length - 1
  return t(`settings.custom.bar.${first.kind}`, { name: first.name }) + (more > 0 ? t('settings.andMore', { n: more }) : '')
})

const f = (field, part) => t(`settings.f.${field.g}.${field.k}.${part}`)
const toggleWords = (field) => {
  const on = now.value[field.g][field.k]
  if (on) return field.on ? f(field, 'on') : t('settings.yes')
  return field.off ? f(field, 'off') : t('settings.no')
}
const spanText = (h) => {
  const s = span(h.from, h.to)
  return t(s.minutes ? 'settings.hours.spanMin' : 'settings.hours.span', { h: s.hours, m: s.minutes })
    + (s.pastMidnight ? t('settings.hours.pastMidnight') : '')
}

const errorOf = (fd) => errors.value[fd.g]?.[fd.k]
// A list-shaped section (the VAT rates) reports its refusals per row: `<row>.<field>`, or `list` for the list itself.
const rowError = (section, i, field) => errors.value[section]?.[`${i}.${field}`]

function touched() { toast.value = ''; errors.value = {}; failure.value = '' }
function pick(id) { tab.value = id; toast.value = '' }
function flip(obj, key) { obj[key] = !obj[key]; touched() }
function add(list, row) { now.value[list].push(row); touched() }
function drop(list, i) { now.value[list].splice(i, 1); touched() }
async function save() {
  if (issues.value.length > 0 || saving.value) return
  touched()
  const real = dirtySections(now.value, base.value, stored)
  const previewToo = count.value > real.reduce((n, name) => n + changes(now.value[name], base.value[name]), 0)
  saving.value = true
  for (const name of real) {
    try {
      const answer = await api.put(`/admin/api/settings/${name}`, now.value[name])
      now.value[name] = clone(answer.sections[name])
      base.value[name] = clone(answer.sections[name])
    } catch (e) {
      if (e.status === 422) errors.value = { ...errors.value, [name]: e.fields }
      else failure.value = e.message
    }
  }
  saving.value = false
  if (hasErrors.value || failure.value) return
  // The preview groups have nowhere to go yet: they are kept on this page, and the message says so.
  base.value = clone(now.value)
  toast.value = t(real.length === 0 ? 'settings.toast.previewOnly' : previewToo ? 'settings.toast.savedPartly' : 'settings.toast.saved')
}
function discard() {
  now.value = clone(base.value)
  touched()
  toast.value = t('settings.toast.discarded')
}
</script>

<template>
  <div class="st-page">
    <div class="st-head">
      <div class="st-headline">
        <h1>{{ t('settings.title') }}</h1>
        <span class="st-lede">{{ t('settings.lede') }}</span>
        <span v-if="isPreview" class="st-preview" data-test="preview">{{ t('settings.preview') }}</span>
        <span v-if="toast" class="st-toast" role="status" data-test="toast">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12.5l4.5 4.5L19 7.5"></path></svg>{{ toast }}</span>
      </div>
      <div class="st-tabs" role="tablist" :aria-label="t('settings.tabsLabel')">
        <button v-for="id in TABS" :key="id" type="button" role="tab" class="st-tab" :class="{ 'is-on': tab === id }"
          :aria-selected="tab === id ? 'true' : 'false'" :data-test="`tab-${id}`" @click="pick(id)">{{ t(`settings.tabs.${id}`) }}</button>
      </div>
    </div>

    <div class="st-body">
      <section v-for="c in cards" :key="c.id" class="st-card" :data-test="`card-${c.id}`">
        <div class="st-cardhead">
          <h2>{{ t(`settings.cards.${c.id}.title`) }}<span v-if="isPreview && cardStored(c, stored)" class="st-saved" data-test="card-stored">{{ t('settings.cardStored') }}</span></h2>
          <span v-if="t(`settings.cards.${c.id}.note`)" class="st-note">{{ t(`settings.cards.${c.id}.note`) }}</span>
        </div>

        <div v-if="c.fields" class="st-fields">
          <div v-for="fd in c.fields" :key="fd.k" class="st-frow">
            <div class="st-flabel">
              <span class="st-fname">{{ f(fd, 'label') }}</span>
              <span v-if="fd.hint" class="st-fhint">{{ f(fd, 'hint') }}</span>
            </div>
            <div class="st-fctl">
              <input v-if="fd.type === 'text'" v-model="now[fd.g][fd.k]" :type="fd.kind" class="st-input" :class="{ 'is-bad': errorOf(fd) }" :style="{ width: fd.width }"
                :aria-label="f(fd, 'label')" :data-test="`f-${fd.g}-${fd.k}`" @input="touched">
              <textarea v-else-if="fd.type === 'area'" v-model="now[fd.g][fd.k]" class="st-area" :rows="fd.rows"
                :placeholder="fd.ph ? f(fd, 'ph') : ''" :aria-label="f(fd, 'label')" :data-test="`f-${fd.g}-${fd.k}`" @input="touched"></textarea>
              <select v-else-if="fd.type === 'select'" v-model="now[fd.g][fd.k]" class="st-select" :aria-label="f(fd, 'label')"
                :data-test="`f-${fd.g}-${fd.k}`" @change="touched">
                <option v-for="o in fd.opts" :key="o" :value="o">{{ f(fd, `opts.${o}`) }}</option>
              </select>
              <template v-else>
                <button type="button" role="switch" class="st-switch" :class="{ 'is-on': now[fd.g][fd.k] }"
                  :aria-checked="now[fd.g][fd.k] ? 'true' : 'false'" :aria-label="f(fd, 'label')" :data-test="`f-${fd.g}-${fd.k}`"
                  @click="flip(now[fd.g], fd.k)"><span></span></button>
                <span class="st-state" :class="{ 'is-on': now[fd.g][fd.k] }">{{ toggleWords(fd) }}</span>
              </template>
              <span v-if="fd.suffix" class="st-suffix">{{ f(fd, 'suffix') }}</span>
              <span v-if="errorOf(fd)" class="st-bad st-fbad" :data-test="`e-${fd.g}-${fd.k}`">{{ t(`settings.errors.${errorOf(fd)}`) }}</span>
            </div>
          </div>
        </div>

        <div v-if="c.rows === 'hours'" class="st-hours">
          <div v-for="(h, i) in now.hours" :key="i" class="st-hrow" data-test="hours-row">
            <span class="st-day" :class="{ 'is-off': !h.on }">{{ t(`settings.days.${i}`) }}</span>
            <div class="st-hswitch">
              <button type="button" role="switch" class="st-switch" :class="{ 'is-on': h.on }" :aria-checked="h.on ? 'true' : 'false'"
                :aria-label="t(`settings.days.${i}`)" data-test="hours-switch" @click="flip(h, 'on')"><span></span></button>
              <span class="st-state" :class="{ 'is-on': h.on }">{{ t(h.on ? 'settings.hours.open' : 'settings.hours.closed') }}</span>
            </div>
            <div class="st-htimes">
              <template v-if="h.on">
                <input v-model="h.from" type="time" class="st-input st-time" :aria-label="`${t(`settings.days.${i}`)} ${t('settings.hours.from')}`" data-test="hours-from" @input="touched">
                <span class="st-suffix">{{ t('settings.hours.to') }}</span>
                <input v-model="h.to" type="time" class="st-input st-time" :aria-label="`${t(`settings.days.${i}`)} ${t('settings.hours.to')}`" data-test="hours-to" @input="touched">
                <span class="st-span" data-test="hours-span">{{ spanText(h) }}</span>
              </template>
              <span v-else class="st-shut">{{ t('settings.hours.shut') }}</span>
            </div>
          </div>
        </div>

        <div v-if="c.rows === 'vat'" class="st-rows">
          <div class="st-vrow st-rowhead"><span>{{ t('settings.vat.name') }}</span><span>{{ t('settings.vat.rate') }}</span><span></span></div>
          <span v-if="!now.vat.length" class="st-note" data-test="vat-empty">{{ t('settings.vat.empty') }}</span>
          <div v-for="(r, i) in now.vat" :key="i" class="st-cwrap st-vwrap" data-test="vat-row">
            <div class="st-vrow">
              <input v-model="r.name" class="st-input" :class="{ 'is-bad': rowError('vat', i, 'name') }" maxlength="64" :aria-label="t('settings.vat.name')" data-test="vat-name" @input="touched">
              <div class="st-rate">
                <input v-model.number="r.rate" type="number" min="0" max="100" step="0.01" class="st-input st-ratein" :class="{ 'is-bad': rowError('vat', i, 'rate') }" :aria-label="t('settings.vat.rate')" data-test="vat-rate" @input="touched">
                <span class="st-pct">%</span>
              </div>
              <button type="button" class="st-bin" :aria-label="`${t('settings.remove')} ${r.name}`" data-test="vat-remove" @click="drop('vat', i)">
                <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M5 7h14M10 7V5h4v2M7 7l1 13h8l1-13"></path></svg></button>
            </div>
            <span v-if="rowError('vat', i, 'name')" class="st-bad" data-test="vat-name-error">{{ t(`settings.errors.${rowError('vat', i, 'name')}`) }}</span>
            <span v-if="rowError('vat', i, 'rate')" class="st-bad" data-test="vat-rate-error">{{ t(`settings.errors.${rowError('vat', i, 'rate')}`) }}</span>
          </div>
          <span v-if="errors.vat?.list" class="st-bad" data-test="vat-list-error">{{ t(`settings.errors.${errors.vat.list}`) }}</span>
          <button type="button" class="st-add" data-test="vat-add" @click="add('vat', { name: '', rate: 13 })">{{ t('settings.vat.add') }}</button>
        </div>

        <div v-if="c.rows === 'zones'" class="st-rows">
          <div class="st-zrow st-rowhead st-zhead"><span>{{ t('settings.zones.name') }}</span><span>{{ t('settings.zones.fee') }}</span><span>{{ t('settings.zones.min') }}</span><span>{{ t('settings.zones.free') }}</span><span></span></div>
          <div v-for="(z, i) in now.zones" :key="i" class="st-zrow" data-test="zone-row">
            <input v-model="z.name" class="st-input" :aria-label="t('settings.zones.name')" @input="touched">
            <input v-model="z.fee" class="st-input st-mono" :aria-label="t('settings.zones.fee')" @input="touched">
            <input v-model="z.min" class="st-input st-mono" :aria-label="t('settings.zones.min')" @input="touched">
            <input v-model="z.free" class="st-input st-mono" :aria-label="t('settings.zones.free')" @input="touched">
            <button type="button" class="st-bin" :aria-label="`${t('settings.remove')} ${z.name}`" data-test="zone-remove" @click="drop('zones', i)">
              <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M5 7h14M10 7V5h4v2M7 7l1 13h8l1-13"></path></svg></button>
          </div>
          <button type="button" class="st-add" data-test="zone-add" @click="add('zones', { name: '', fee: '0.00', min: '0.00', free: '0.00' })">{{ t('settings.zones.add') }}</button>
        </div>

        <div v-if="c.rows === 'custom'" class="st-rows">
          <div v-for="(k, i) in now.custom" :key="i" class="st-cwrap" data-test="custom-row">
            <div class="st-crow">
              <input v-model="k.key" class="st-input st-mono st-key" :class="{ 'is-bad': rowIssues[i] }" :aria-label="t('settings.custom.name')"
                :placeholder="t('settings.custom.namePh')" data-test="custom-key" @input="touched">
              <input v-model="k.val" class="st-input" :aria-label="t('settings.custom.value')" :placeholder="t('settings.custom.valuePh')" data-test="custom-val" @input="touched">
              <button type="button" class="st-bin" :aria-label="t('settings.remove')" data-test="custom-remove" @click="drop('custom', i)">
                <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M5 7h14M10 7V5h4v2M7 7l1 13h8l1-13"></path></svg></button>
            </div>
            <span v-if="rowIssues[i]" class="st-bad" data-test="custom-bad">{{ t(`settings.custom.row.${rowIssues[i]}`) }}</span>
          </div>
          <button type="button" class="st-add" data-test="custom-add" @click="add('custom', { key: '', val: '' })">{{ t('settings.custom.add') }}</button>
        </div>

        <div v-if="c.links" class="st-links">
          <a v-for="[id, href] in c.links" :key="id" :href="href">{{ t(`settings.links.${id}`) }}</a>
        </div>
      </section>
    </div>

    <div v-if="count > 0" class="st-savebar" :class="{ 'is-blocked': blocked || failure }" data-test="savebar">
      <span class="st-dirty" data-test="dirty"><span class="st-dot"></span>{{ dirtyText }}</span>
      <div class="st-actions">
        <button type="button" class="st-btn" data-test="discard" :disabled="saving" @click="discard">{{ t('settings.discard') }}</button>
        <button type="button" class="st-btn st-btn--primary" data-test="save" :disabled="blocked || saving" @click="save">{{ t(saving ? 'settings.saving' : 'settings.save') }}</button>
      </div>
    </div>
  </div>
</template>
