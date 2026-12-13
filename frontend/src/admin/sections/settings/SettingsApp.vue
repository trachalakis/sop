<script setup>
// Settings (B14) — LAYOUT ONLY: `now` is what is being edited, `base` the last "saved" copy, both in this page's
// memory. No API exists yet; Save copies now over base and says plainly that nothing was stored.
import { computed, ref } from 'vue'
import { t, plural } from '../../lib/i18n.js'
import { CARDS, TABS, changes, clone, problems, rowProblems, sample, span } from './settings.js'

const tab = ref('shop')
const now = ref(sample())
const base = ref(sample())
const toast = ref('')

const cards = computed(() => CARDS[tab.value])
const count = computed(() => changes(now.value, base.value))
const issues = computed(() => problems(now.value.custom))
const rowIssues = computed(() => rowProblems(now.value.custom))
const blocked = computed(() => issues.value.length > 0)
const dirtyText = computed(() => {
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

function touched() { toast.value = '' }
function pick(id) { tab.value = id; toast.value = '' }
function flip(obj, key) { obj[key] = !obj[key]; touched() }
function add(list, row) { now.value[list].push(row); touched() }
function drop(list, i) { now.value[list].splice(i, 1); touched() }
function save() {
  if (blocked.value) return
  base.value = clone(now.value)
  toast.value = t('settings.toast.saved')
}
function discard() {
  now.value = clone(base.value)
  toast.value = t('settings.toast.discarded')
}
</script>

<template>
  <div class="st-page">
    <div class="st-head">
      <div class="st-headline">
        <h1>{{ t('settings.title') }}</h1>
        <span class="st-lede">{{ t('settings.lede') }}</span>
        <span class="st-preview" data-test="preview">{{ t('settings.preview') }}</span>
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
          <h2>{{ t(`settings.cards.${c.id}.title`) }}</h2>
          <span v-if="t(`settings.cards.${c.id}.note`)" class="st-note">{{ t(`settings.cards.${c.id}.note`) }}</span>
        </div>

        <div v-if="c.fields" class="st-fields">
          <div v-for="fd in c.fields" :key="fd.k" class="st-frow">
            <div class="st-flabel">
              <span class="st-fname">{{ f(fd, 'label') }}</span>
              <span v-if="fd.hint" class="st-fhint">{{ f(fd, 'hint') }}</span>
            </div>
            <div class="st-fctl">
              <input v-if="fd.type === 'text'" v-model="now[fd.g][fd.k]" :type="fd.kind" class="st-input" :style="{ width: fd.width }"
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
          <div v-for="(r, i) in now.vat" :key="i" class="st-vrow" data-test="vat-row">
            <input v-model="r.name" class="st-input" :aria-label="t('settings.vat.name')" @input="touched">
            <div class="st-rate">
              <input v-model="r.rate" type="number" class="st-input st-ratein" :aria-label="t('settings.vat.rate')" @input="touched">
              <span class="st-pct">%</span>
            </div>
            <button type="button" class="st-bin" :aria-label="`${t('settings.remove')} ${r.name}`" data-test="vat-remove" @click="drop('vat', i)">
              <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M5 7h14M10 7V5h4v2M7 7l1 13h8l1-13"></path></svg></button>
          </div>
          <button type="button" class="st-add" data-test="vat-add" @click="add('vat', { name: '', rate: '13' })">{{ t('settings.vat.add') }}</button>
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

    <div v-if="count > 0" class="st-savebar" :class="{ 'is-blocked': blocked }" data-test="savebar">
      <span class="st-dirty" data-test="dirty"><span class="st-dot"></span>{{ dirtyText }}</span>
      <div class="st-actions">
        <button type="button" class="st-btn" data-test="discard" @click="discard">{{ t('settings.discard') }}</button>
        <button type="button" class="st-btn st-btn--primary" data-test="save" :disabled="blocked" @click="save">{{ t('settings.save') }}</button>
      </div>
    </div>
  </div>
</template>
