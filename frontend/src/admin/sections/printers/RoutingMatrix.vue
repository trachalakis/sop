<script setup>
import { ref, computed } from 'vue'
import { BoSegmented, BoEmpty, BoModal, BoIcon } from '../../components/index.js'
import { t, plural } from '../../lib/i18n.js'
import { useToast } from '../../lib/toast.js'
import { useUrlState } from '../../lib/urlState.js'
import { api } from '../../lib/api.js'
import { refusalMessage } from '../../lib/errors.js'

/**
 * The routing matrix: where each category prints (spec 2026-10-30-printers-page-design 1.5).
 *
 * **Four cell states, and the third one is why this component exists.** `menu_items_printers` holds 859 hand-made
 * rows over 65 of the 72 categories, with no foreign key on either column, and routing is per ITEM while this grid
 * is per CATEGORY — so 9 of the 144 live cells are `some`: a per-item pattern the owner built by hand. A checkbox
 * renders that as either on or off, and the first click would write the wrong one of those two over it. So `some`
 * is drawn as a visibly partial third state (`aria-checked="mixed"`, its own words), and clicking it sets `all`.
 * `empty` — a category with no non-archived items, 12 live cells — is not a control at all: a vacuous "all" is a
 * lie, clicking it would write nothing, and the server refuses it with 409.
 *
 * **Every write carries the columns the grid was DRAWN from**, as `columnIds`. The server recomputes the governed
 * set at write time, so without it a grid drawn before someone reactivated a parked printer would govern more than
 * it ever showed, and the first click would delete that category's routes to a printer this page never named. The
 * server answers 409 when the two sets disagree, which this page reports and re-reads the grid for.
 *
 * **Nothing here computes a cell's state.** The states come from `CategoryRouting`, which counts the section's
 * non-archived items — so a category whose every item is archived arrives as `empty` exactly like one with no items
 * at all, and this component could not tell them apart even if it wanted to. The row is likewise redrawn from the
 * row the PUT answers with, never from what was asked for, so the grid cannot drift from the database.
 */
const BASE = '/admin/api/printer-routes'

/** The states `CategoryRouting` publishes. `empty` is the one that is text rather than a control. */
const ALL = 'all'
const SOME = 'some'
const NONE = 'none'
const EMPTY = 'empty'

const url = useUrlState(['menu'])
const { show } = useToast()

const menus = ref([])
const printers = ref([])
const rows = ref([])
const menuId = ref(null)
/** What apply-all declined and why, kept on screen: a toast cannot hold a list the owner has to act on. */
const skipped = ref([])
const confirmApply = ref(false)
/**
 * The click the owner has not agreed to yet, of the two kinds that cost something.
 *
 * **`clearing`** — the cell is `all`, so this click DELETES that category's route on every one of its non-archived
 * items, up to 55 rows on the largest live category. Ruling 36 chose to sweep a flattened partial to `all` rather
 * than `none` because "an extra ticket is noise; a missing one is food nobody cooks"; by that same ordering the
 * click that removes tickets is the one that has to ask. A checkbox grid conventionally toggles on one click, and
 * that convention is what left this unguarded while the additive click was not.
 *
 * **`names`** — the partial cells in the same row this click would flatten. A PUT applies one set to the WHOLE
 * category, so there is no way to touch one cell of a row and leave a partial sibling alone; what there is a way to
 * do is say so first.
 *
 * One click can be both, and then it says both things: the title is the destructive one, because that is the loss
 * the owner has least chance of noticing afterwards.
 */
const sweep = ref(null)

const loading = ref(false)
const writes = ref(0)
const busy = computed(() => writes.value > 0)
/** The newest read: an answer whose token is not this one answers a question already superseded. */
let token = 0

const menuOptions = computed(() => menus.value.map((m) => ({ id: m.id, label: m.name })))
/** The grid the page drew, which is the governed set every write has to name. */
const columnIds = computed(() => printers.value.map((p) => p.id))
const canApply = computed(() => !busy.value && !loading.value && menuId.value !== null && menus.value.length > 1)

load(url.menu.value)

async function load(menu) {
  const mine = ++token
  loading.value = true
  try {
    const answer = await api.get(menu ? `${BASE}?menu=${encodeURIComponent(menu)}` : BASE)
    if (mine === token) absorb(answer)
  } catch (e) {
    show(refusalMessage(e))
  } finally {
    if (mine === token) loading.value = false
  }
}

/**
 * The whole payload, and the URL corrected from it.
 *
 * An unusable `?menu=` is not an error: the endpoint opens on the first menu with a 200 and says which one in
 * `menuId`, because the list a client would need in order to fix its address is inside the payload a refusal would
 * withhold. So the answer's menu is written back rather than leaving the address lying about what is on screen.
 */
function absorb(answer) {
  menus.value = answer.menus || []
  printers.value = answer.printers || []
  rows.value = (answer.rows || []).map((r) => ({ ...r, cells: (r.cells || []).map((c) => ({ ...c })) }))
  menuId.value = answer.menuId ?? null
  const wanted = menuId.value === null ? null : String(menuId.value)
  if (url.menu.value !== wanted) url.menu.value = wanted
}

function pickMenu(id) {
  if (id === menuId.value) return
  skipped.value = []
  load(String(id))
}

/** A cell by column, so the grid stays aligned with its header whatever order the payload lists cells in. */
function cellState(row, printerId) {
  const cell = (row.cells || []).find((c) => c.printerId === printerId)

  return cell ? cell.state : EMPTY
}

const ariaChecked = (state) => (state === ALL ? 'true' : state === SOME ? 'mixed' : 'false')

/** The one row the owner most needs to notice: it has items, and none of them prints anywhere. */
function unrouted(row) {
  const states = printers.value.map((p) => cellState(row, p.id))

  return states.length > 0 && states.every((s) => s === NONE)
}

/** The partial cells this click would sweep along with it, by column name. */
function swept(row, printerId) {
  return printers.value.filter((p) => p.id !== printerId && cellState(row, p.id) === SOME).map((p) => p.name)
}

/**
 * The category's resulting routing, which is what the PUT carries: the clicked column flipped, every other `all`
 * column kept — and a `some` column swept to `all`, never dropped. Of the two readings a whole-row write forces on
 * a partial sibling, that is the one that cannot stop food being cooked; the owner has already been told.
 */
function selectionAfter(row, printerId) {
  const ids = []
  for (const printer of printers.value) {
    const state = cellState(row, printer.id)
    if (printer.id === printerId) {
      if (state !== ALL) ids.push(printer.id)
      continue
    }
    if (state === ALL || state === SOME) ids.push(printer.id)
  }

  return ids
}

function click(row, printerId) {
  // `empty` is inert, so this is reachable only from a grid the server has since disagreed with.
  if (busy.value || cellState(row, printerId) === EMPTY) return
  const names = swept(row, printerId)
  // `all` is the only state whose click takes a route away: `none` adds one and `some` is swept up to `all`.
  const clearing = cellState(row, printerId) === ALL
  if (clearing || names.length > 0) {
    sweep.value = {
      sectionId: row.sectionId,
      printerId,
      names,
      clearing,
      category: row.name,
      printer: (printers.value.find((p) => p.id === printerId) || {}).name || '',
      // The row's own write set, from the server (`RouteMatrix::row()`'s `itemCount`), never counted here: this page
      // has no items, only cell states, and a guessed number in a destructive dialog is worse than none.
      items: Number(row.itemCount || 0),
    }

    return
  }
  write(row.sectionId, printerId)
}

function confirmSweep() {
  const pending = sweep.value
  sweep.value = null
  if (pending) write(pending.sectionId, pending.printerId)
}

async function write(sectionId, printerId) {
  const row = rows.value.find((r) => r.sectionId === sectionId)
  if (!row) return

  writes.value++
  try {
    const answer = await api.put(`${BASE}/${sectionId}`, {
      printerIds: selectionAfter(row, printerId),
      columnIds: columnIds.value,
    })
    replace(answer)
    const parts = [plural('printers.routing.toast.items', answer.items || 0)]
    if (answer.archivedSkipped > 0) parts.push(plural('printers.routing.toast.archived', answer.archivedSkipped))
    show(t('printers.routing.toast.saved', { name: answer.name, items: parts.join(' · ') }))
  } catch (e) {
    // The server's own sentence: `errorMessage()` prefers a FIELD over the message, and a refusal here puts data
    // rather than field errors in `fields`.
    show(refusalMessage(e))
    // 409 is either a stale column set or a category the grid still thinks has items. Both mean this grid is
    // describing a database that has moved on, and neither has anything in the body to correct.
    if (e && e.status === 409) await load(url.menu.value)
  } finally {
    writes.value--
  }
}

/**
 * The row the database now reports, in place of the one that was there.
 *
 * `itemCount` is carried over with the rest of it. It was dropped here at first, which cost nothing visible and
 * exactly one thing: after the first write to a row, the next click that CLEARS a column on it showed the
 * confirmation with no number in it, because the one source of that number is the row. Rebuilt field by field
 * rather than spread, so a field the server adds has to be thought about here -- which is the same property that
 * lost this one.
 */
function replace(answer) {
  rows.value = rows.value.map((r) => (r.sectionId === answer.sectionId
    ? {
      sectionId: answer.sectionId,
      name: answer.name,
      itemCount: answer.itemCount,
      cells: (answer.cells || []).map((c) => ({ ...c })),
    }
    : r))
}

/**
 * *"Use this routing on all menus (by category name)"*, which copies only the unambiguous cells.
 *
 * The current menu is the source and is excluded by the server, so nothing on screen changes and the grid is not
 * re-read. What changes is the other menus, which is why the confirmation has to say that a `none` cell here
 * CLEARS its namesakes there.
 */
async function applyAll() {
  confirmApply.value = false
  skipped.value = []
  writes.value++
  try {
    const answer = await api.post(`${BASE}/apply-all`, { menuId: menuId.value })
    skipped.value = (answer.skipped || []).map((s) => ({ ...s }))
    const sections = answer.sections || 0
    // Written, not changed: both figures count what the write set, so the words are ενημερώθηκαν.
    show(sections === 0 ? t('printers.routing.toast.nothing') : t('printers.routing.toast.applied', {
      sections: plural('printers.routing.toast.sections', sections),
      items: plural('printers.routing.toast.items', answer.items || 0),
    }))
  } catch (e) {
    show(refusalMessage(e))
  } finally {
    writes.value--
  }
}

/** The three machine keys the endpoint publishes, each with its own remedy; anything newer still names its row. */
function reasonText(reason) {
  const key = `printers.routing.reason.${reason}`
  const text = t(key)

  return text === key ? t('printers.routing.reason.unknown') : text
}
</script>

<template>
  <div class="bo-page">
    <p class="bo-printers__intro">{{ t('printers.routing.intro') }}</p>

    <div class="bo-routes__toolbar">
      <BoSegmented v-if="menuOptions.length" :options="menuOptions" :model-value="menuId" @update:model-value="pickMenu" />
      <button type="button" class="bo-btn bo-btn--outline" data-test="apply-all" :disabled="!canApply" @click="confirmApply = true">
        {{ t('printers.routing.applyAll.button') }}
      </button>
    </div>

    <BoEmpty v-if="!loading && menus.length === 0" dashed>{{ t('printers.routing.noMenus') }}</BoEmpty>
    <BoEmpty v-else-if="!loading && printers.length === 0" dashed>{{ t('printers.routing.noColumns') }}</BoEmpty>
    <BoEmpty v-else-if="!loading && rows.length === 0" dashed>{{ t('printers.routing.noRows') }}</BoEmpty>
    <section v-else-if="rows.length" class="bo-card bo-routes" :style="{ '--bo-routes-cols': printers.length }">
      <div class="bo-routes__head">
        <span>{{ t('printers.routing.category') }}</span>
        <span v-for="printer in printers" :key="printer.id" class="bo-routes__column" data-test="column">
          {{ printer.name }}
          <!-- The design's red dot, from the health the endpoint publishes per column: the same PrinterHealth the
               card's badge reads, so the two cannot disagree. -->
          <span
            v-if="printer.health !== 'seen'"
            class="bo-routes__dot"
            data-test="dot"
            :title="t('printers.routing.offline')"
          />
        </span>
      </div>

      <div
        v-for="row in rows"
        :key="row.sectionId"
        class="bo-routes__row"
        :class="{ 'is-unrouted': unrouted(row) }"
        data-test="row"
        :data-section="row.sectionId"
      >
        <span class="bo-routes__name">
          <span data-test="row-name">{{ row.name }}</span>
          <span v-if="unrouted(row)" class="bo-routes__sub" data-test="row-nowhere">{{ t('printers.routing.nowhere') }}</span>
        </span>
        <template v-for="printer in printers" :key="printer.id">
          <!-- Text, not a control: a category with nothing in it cannot be routed, and the server refuses the
               write with 409. -->
          <span v-if="cellState(row, printer.id) === 'empty'" class="bo-routes__cell is-empty" data-test="cell" data-state="empty">
            {{ t('printers.routing.cell.empty') }}
          </span>
          <button
            v-else
            type="button"
            role="checkbox"
            class="bo-routes__cell"
            :class="`is-${cellState(row, printer.id)}`"
            data-test="cell"
            :data-state="cellState(row, printer.id)"
            :aria-checked="ariaChecked(cellState(row, printer.id))"
            :aria-label="t('printers.routing.cellAria', { category: row.name, printer: printer.name })"
            :disabled="busy"
            @click="click(row, printer.id)"
          >
            <span class="bo-routes__box" aria-hidden="true">
              <BoIcon v-if="cellState(row, printer.id) === 'all'" name="check" :size="14" />
              <span v-else-if="cellState(row, printer.id) === 'some'" class="bo-routes__half" />
            </span>
            <span class="bo-routes__text">{{ t(`printers.routing.cell.${cellState(row, printer.id)}`) }}</span>
          </button>
        </template>
      </div>
    </section>

    <section v-if="skipped.length" class="bo-card bo-card--pad bo-routes__skipped" data-test="skipped">
      <span class="bo-routes__skipped-title">{{ t('printers.routing.applyAll.skippedTitle') }}</span>
      <ul class="bo-routes__skipped-list">
        <li v-for="(entry, i) in skipped" :key="`${entry.reason}-${entry.name}-${i}`" data-test="skipped-row">
          <strong>{{ entry.name }}</strong> — {{ reasonText(entry.reason) }}
        </li>
      </ul>
    </section>
  </div>

  <BoModal :open="confirmApply" :title="t('printers.routing.applyAll.confirmTitle')" @close="confirmApply = false">
    <div class="bo-stack">
      <p class="bo-routes__warning" data-test="apply-warning">{{ t('printers.routing.applyAll.confirmBody') }}</p>
      <p class="bo-routes__hint">{{ t('printers.routing.applyAll.confirmHint') }}</p>
    </div>
    <template #actions>
      <button type="button" class="bo-btn bo-btn--outline" data-test="apply-cancel" @click="confirmApply = false">{{ t('common.cancel') }}</button>
      <button type="button" class="bo-btn bo-btn--danger" data-test="apply-confirm" @click="applyAll">{{ t('printers.routing.applyAll.yes') }}</button>
    </template>
  </BoModal>

  <BoModal
    :open="!!sweep"
    :title="t(sweep && sweep.clearing ? 'printers.routing.clear.title' : 'printers.routing.sweep.title')"
    @close="sweep = null"
  >
    <div class="bo-stack">
      <p v-if="sweep && sweep.clearing" class="bo-routes__warning" data-test="clear-warning">
        {{ t('printers.routing.clear.body', { category: sweep.category, printer: sweep.printer }) }}
      </p>
      <p v-if="sweep && sweep.clearing && sweep.items > 0" class="bo-routes__hint" data-test="clear-items">
        {{ plural('printers.routing.clear.items', sweep.items) }}
      </p>
      <p v-if="sweep && sweep.names.length" class="bo-routes__warning" data-test="sweep-warning">
        {{ t('printers.routing.sweep.body', { columns: sweep.names.map((n) => `«${n}»`).join(', ') }) }}
      </p>
    </div>
    <template #actions>
      <button type="button" class="bo-btn bo-btn--outline" data-test="sweep-cancel" @click="sweep = null">{{ t('common.cancel') }}</button>
      <button
        type="button"
        class="bo-btn"
        :class="sweep && sweep.clearing ? 'bo-btn--danger' : 'bo-btn--primary'"
        data-test="sweep-confirm"
        @click="confirmSweep"
      >
        {{ t(sweep && sweep.clearing ? 'printers.routing.clear.yes' : 'printers.routing.sweep.yes') }}
      </button>
    </template>
  </BoModal>
</template>
