import { createApp } from 'vue'
import SuppliesApp from './SuppliesApp.vue'

const el = document.getElementById('bo-app')
createApp(SuppliesApp, JSON.parse(el.dataset.props)).mount(el)
