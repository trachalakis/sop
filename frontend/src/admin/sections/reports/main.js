import { createApp } from 'vue'
import ReportsApp from './ReportsApp.vue'

const el = document.getElementById('bo-app')
createApp(ReportsApp, JSON.parse(el.dataset.props)).mount(el)
