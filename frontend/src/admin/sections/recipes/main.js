import { createApp } from 'vue'
import RecipesApp from './RecipesApp.vue'

const el = document.getElementById('bo-app')
createApp(RecipesApp, JSON.parse(el.dataset.props)).mount(el)
