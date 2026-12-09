import { createApp } from 'vue'
import StaffOrdersApp from './StaffOrdersApp.vue'

const el = document.getElementById('users-app')
createApp(StaffOrdersApp, JSON.parse(el.dataset.props)).mount(el)
