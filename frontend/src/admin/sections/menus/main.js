import { createApp } from 'vue'
import MenusApp from './MenusApp.vue'

const el = document.getElementById('bo-app')
createApp(MenusApp, JSON.parse(el.dataset.props)).mount(el)
