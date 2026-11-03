import { createApp } from 'vue'
import AttendanceApp from './AttendanceApp.vue'

const el = document.getElementById('bo-app')
createApp(AttendanceApp, JSON.parse(el.dataset.props)).mount(el)
