// PLACEHOLDER (Task 2): Task 4 replaces this entry with the real Orders section.
import { createApp } from 'vue'
import OrdersApp from './OrdersApp.vue'

const el = document.getElementById('bo-app')
createApp(OrdersApp, JSON.parse(el.dataset.props)).mount(el)
