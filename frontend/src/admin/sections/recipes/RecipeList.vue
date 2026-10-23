<script setup>
import { computed } from 'vue'
import { BoChip, BoEmpty, BoIcon } from '../../components/index.js'
import { plural, t } from '../../lib/i18n.js'
import { costText, kindLabel, listSubline, yieldText } from './recipes.js'

const FILTERS = ['all', 'dish', 'prep']

const props = defineProps({
  // The summaries to show: already filtered and searched by the owner of the state.
  recipes: { type: Array, required: true },
  selectedId: { type: Number, default: null },
  filter: { type: String, default: 'all' },
  q: { type: String, default: '' },
  // Active non-drink menu items with no recipe, for the note under the list.
  unlinkedCount: { type: Number, default: 0 },
  // True while the page is fetching. The footer note and the empty state are claims about what exists, so
  // each waits while it has nothing to make the claim about — the search box and the filters never do.
  loading: { type: Boolean, default: false },
})
const emit = defineEmits(['select', 'filter', 'search'])

// The footer note and the empty state are the only two claims this pane makes about what exists; while a
// load is in flight neither has anything to stand on, so both wait. The search box, the filters and the rows
// never do.
const claims = computed(() => !props.loading)

const rows = computed(() => props.recipes.map((recipe) => ({
  id: recipe.id,
  name: recipe.name || t('recipes.unnamed'),
  cost: costText(recipe),
  meta: `${kindLabel(recipe.kind)} · ${yieldText(recipe)}`,
  sub: listSubline(recipe),
})))
</script>

<template>
  <aside class="bo-card bo-recipe-list" :aria-label="t('recipes.list.aria')">
    <div class="bo-recipe-list__head">
      <label class="bo-search">
        <BoIcon name="search" :size="16" />
        <input
          type="search"
          :value="q"
          data-test="list-search"
          :placeholder="t('recipes.list.search')"
          :aria-label="t('recipes.list.search')"
          @input="emit('search', $event.target.value)"
        />
      </label>
      <div class="bo-recipe-list__filters" role="group" :aria-label="t('recipes.list.filterLabel')">
        <BoChip v-for="f in FILTERS" :key="f" filter :tone="f === filter ? 'on' : 'default'" :data-test="`filter-${f}`" @click="emit('filter', f)">{{ t(`recipes.list.filters.${f}`) }}</BoChip>
      </div>
    </div>

    <div class="bo-recipe-list__body">
      <div
        v-for="row in rows"
        :key="row.id"
        class="bo-recipe-row"
        :class="{ 'is-selected': row.id === selectedId }"
        :data-test="`recipe-${row.id}`"
        @click="emit('select', row.id)"
      >
        <button type="button" class="bo-recipe-row__main" :aria-pressed="row.id === selectedId ? 'true' : 'false'">
          <span class="bo-recipe-row__top">
            <span class="bo-recipe-row__name" data-test="name">{{ row.name }}</span>
            <span class="bo-recipe-row__cost" data-test="cost">{{ row.cost }}</span>
          </span>
          <span class="bo-recipe-row__sub">
            <span class="bo-recipe-row__meta" data-test="meta">{{ row.meta }}</span>
            <span :class="{ 'is-warn': row.sub.warn }" data-test="sub">{{ row.sub.text }}</span>
          </span>
        </button>
      </div>
      <BoEmpty v-if="rows.length === 0 && claims" data-test="list-empty">{{ t('recipes.list.empty') }}</BoEmpty>
    </div>

    <template v-if="claims">
      <p v-if="unlinkedCount > 0" class="bo-recipe-list__foot is-warn" data-test="unlinked-note">{{ plural('recipes.list.unlinked', unlinkedCount) }}</p>
      <p v-else class="bo-recipe-list__foot" data-test="all-linked">{{ t('recipes.list.allLinked') }}</p>
    </template>
  </aside>
</template>
