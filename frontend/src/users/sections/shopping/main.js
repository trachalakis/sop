import { createApp } from 'vue'
import ShoppingApp from './ShoppingApp.vue'

const el = document.getElementById('users-app')
createApp(ShoppingApp, JSON.parse(el.dataset.props)).mount(el)
