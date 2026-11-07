import { createApp, h } from 'vue'

// Placeholder: the Dashboard's real root component replaces this. It mounts so /admin/ renders until then.
const el = document.getElementById('bo-app')
createApp({ render: () => h('div', { class: 'bo-placeholder' }) }, JSON.parse(el.dataset.props)).mount(el)
