import { createApp } from 'vue'
import PrintQueueApp from './PrintQueueApp.vue'

const el = document.getElementById('bo-app')
createApp(PrintQueueApp, JSON.parse(el.dataset.props)).mount(el)
