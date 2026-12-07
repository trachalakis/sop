import { createApp } from 'vue'
import ShoppingListsApp from './ShoppingListsApp.vue'
import './shopping-lists.css'

const el = document.getElementById('bo-app')
createApp(ShoppingListsApp, JSON.parse(el.dataset.props)).mount(el)
