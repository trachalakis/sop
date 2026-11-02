import { createApp } from 'vue'
import HoursApp from './HoursApp.vue'

const el = document.getElementById('users-app')
createApp(HoursApp, JSON.parse(el.dataset.props)).mount(el)
