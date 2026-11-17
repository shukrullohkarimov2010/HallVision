import '@fontsource-variable/onest/index.css'
import { createPinia } from 'pinia'
import { createApp } from 'vue'
import App from './App.vue'
import { i18n } from './i18n'
import { initMobile } from './mobile'
import { initPwa } from './pwa/register'
import { router } from './router'
import './style.css'

createApp(App).use(createPinia()).use(router).use(i18n).mount('#app')
void initPwa(router)
void initMobile(router)
