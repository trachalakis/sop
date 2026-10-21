import { createApp } from 'vue'
import TablesApp from './TablesApp.vue'

const el = document.getElementById('bo-app')
createApp(TablesApp, JSON.parse(el.dataset.props)).mount(el)
