import { createApp } from 'vue'
import StaffApp from './StaffApp.vue'

const el = document.getElementById('bo-app')
createApp(StaffApp, JSON.parse(el.dataset.props)).mount(el)
