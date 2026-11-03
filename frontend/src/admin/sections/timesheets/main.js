import { createApp } from 'vue'
import TimesheetsApp from './TimesheetsApp.vue'

const el = document.getElementById('bo-app')
createApp(TimesheetsApp, JSON.parse(el.dataset.props)).mount(el)
