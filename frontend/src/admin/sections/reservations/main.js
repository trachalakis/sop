import { createApp } from 'vue'
import ReservationsApp from './ReservationsApp.vue'
import './reservations.css'

const el = document.getElementById('bo-app')
createApp(ReservationsApp, JSON.parse(el.dataset.props)).mount(el)
