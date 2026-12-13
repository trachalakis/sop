import { createApp } from 'vue'
import SettingsApp from './SettingsApp.vue'
import './settings.css'

const el = document.getElementById('bo-app')
createApp(SettingsApp, JSON.parse(el.dataset.props)).mount(el)
