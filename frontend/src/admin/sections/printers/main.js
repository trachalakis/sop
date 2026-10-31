import { createApp } from 'vue'
import PrintersApp from './PrintersApp.vue'

const el = document.getElementById('bo-app')
createApp(PrintersApp, JSON.parse(el.dataset.props)).mount(el)
