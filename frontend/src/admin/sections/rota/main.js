import { createApp } from 'vue'
import RotaApp from './RotaApp.vue'
import './rota.css'

const el = document.getElementById('bo-app')
createApp(RotaApp, JSON.parse(el.dataset.props)).mount(el)
