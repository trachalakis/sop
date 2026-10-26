import { createApp } from 'vue'
import LanguagesApp from './LanguagesApp.vue'

const el = document.getElementById('bo-app')
createApp(LanguagesApp, JSON.parse(el.dataset.props)).mount(el)
