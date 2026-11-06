import { createApp } from 'vue'
import TakeoutApp from './TakeoutApp.vue'

const el = document.getElementById('users-app')
createApp(TakeoutApp, JSON.parse(el.dataset.props)).mount(el)
