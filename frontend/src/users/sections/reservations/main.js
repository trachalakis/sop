import { createApp } from 'vue'
import ReservationsApp from './ReservationsApp.vue'

const el = document.getElementById('users-app')
createApp(ReservationsApp, JSON.parse(el.dataset.props)).mount(el)
