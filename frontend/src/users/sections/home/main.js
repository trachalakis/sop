import { createApp } from 'vue'
import HomeApp from './HomeApp.vue'

const el = document.getElementById('users-app')
createApp(HomeApp, JSON.parse(el.dataset.props)).mount(el)
