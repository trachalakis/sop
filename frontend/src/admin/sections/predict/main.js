import { createApp } from 'vue'
import PredictApp from './PredictApp.vue'
import './predict.css'

const el = document.getElementById('bo-app')
createApp(PredictApp, JSON.parse(el.dataset.props)).mount(el)
