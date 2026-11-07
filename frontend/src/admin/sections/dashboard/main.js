import { createApp } from 'vue'
import DashboardApp from './DashboardApp.vue'
import './dashboard.css'

const el = document.getElementById('bo-app')
createApp(DashboardApp, JSON.parse(el.dataset.props)).mount(el)
