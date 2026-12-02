import { createApp } from 'vue'
import OrdersApp from './OrdersApp.vue'
import './orders.css'

const el = document.getElementById('bo-app')
createApp(OrdersApp, JSON.parse(el.dataset.props)).mount(el)
