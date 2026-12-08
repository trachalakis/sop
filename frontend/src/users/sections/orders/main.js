import { createApp } from 'vue'
import OrdersApp from './OrdersApp.vue'

const el = document.getElementById('users-app')
createApp(OrdersApp, JSON.parse(el.dataset.props)).mount(el)
