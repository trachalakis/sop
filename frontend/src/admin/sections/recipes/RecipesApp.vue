<script setup>
import { computed } from 'vue'
import { BoHeader, BoToast } from '../../components/index.js'
import { t } from '../../lib/i18n.js'
import RecipeEditor from './RecipeEditor.vue'
import RecipeList from './RecipeList.vue'
import { useRecipes } from './useRecipes.js'

const props = defineProps({
  // The list payload: {recipes, supplies, menuItems, units}.
  data: { type: Object, required: true },
  // The RecipeDetail the page action resolved from ?recipe= or ?item=, or null.
  selected: { type: Object, default: null },
})

const {
  recipes, supplies, menuItems, units, recipe, recipeId, itemId, filter, q, pickerOpen, busy, loading,
  visibleRecipes, summary, unlinkedCount, linkableItems, pickerRows,
  select, setFilter, setSearch, createRecipe, createForItem, patchRecipe, deleteRecipe, duplicateRecipe,
  addIngredient, setQuantity, removeIngredient, linkMenuItem, unlinkMenuItem,
} = useRecipes(props)

/** The handlers that toast their own failures: nothing to render, but an unhandled rejection must not escape. */
const quietly = (promise) => { Promise.resolve(promise).catch(() => {}) }

/**
 * The menu item a `?item=` link came in for while it still has no recipe. A GET must never write, so the page
 * offers the one button that makes and links it. An item the payload does not hold (archived, inactive) gets
 * no offer: there is nothing honest to name it after and nothing the list could show afterwards.
 */
const pendingItem = computed(() => {
  if (recipe.value || itemId.value === null) return null
  const item = menuItems.value.find((i) => i.id === itemId.value)
  return item && (item.recipeId === null || item.recipeId === undefined) ? item : null
})

/**
 * The list's footer ("Κάθε προϊόν μενού έχει συνταγή.") and its empty state ("Καμία συνταγή δεν ταιριάζει.")
 * are claims about what exists, and both read as true whenever the arrays are merely empty. The props arrive
 * server-rendered, so this only guards the window in which nothing has been loaded at all.
 */
const listLoaded = computed(() => !loading.value || recipes.value.length > 0 || menuItems.value.length > 0)
</script>

<template>
  <BoHeader :title="t('recipes.title')" :summary="summary">
    <template #actions>
      <button type="button" class="bo-btn bo-btn--outline" data-test="new-prep" :disabled="busy" @click="quietly(createRecipe('prep'))">{{ t('recipes.newPrep') }}</button>
      <button type="button" class="bo-btn bo-btn--primary" data-test="new-dish" :disabled="busy" @click="quietly(createRecipe('dish'))">{{ t('recipes.newDish') }}</button>
    </template>
  </BoHeader>

  <div class="bo-page">
    <div class="bo-recipes">
      <RecipeList
        v-if="listLoaded"
        :recipes="visibleRecipes"
        :selected-id="recipeId"
        :filter="filter"
        :q="q"
        :unlinked-count="unlinkedCount"
        @select="select"
        @filter="setFilter"
        @search="setSearch"
      />

      <div class="bo-recipes__main">
        <button
          v-if="pendingItem"
          type="button"
          class="bo-btn bo-btn--primary"
          data-test="create-for-item"
          :disabled="busy"
          @click="quietly(createForItem(pendingItem.id))"
        >{{ t('recipes.createFor', { item: pendingItem.name }) }}</button>

        <RecipeEditor
          v-model:picker-open="pickerOpen"
          :recipe="recipe"
          :supplies="supplies"
          :recipes="recipes"
          :units="units"
          :linkable="linkableItems"
          :picker-rows="pickerRows"
          :busy="busy"
          :on-patch="patchRecipe"
          :on-add-ingredient="addIngredient"
          :on-quantity="setQuantity"
          :on-remove-ingredient="removeIngredient"
          :on-link="linkMenuItem"
          :on-unlink="unlinkMenuItem"
          :on-delete="deleteRecipe"
          :on-duplicate="duplicateRecipe"
          @select="select"
        />
      </div>
    </div>
  </div>

  <BoToast />
</template>
