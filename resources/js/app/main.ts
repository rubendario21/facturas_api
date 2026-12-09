import { createApp } from 'vue';
import App from './App.vue';
import { router } from './router';
import { vSearch } from './searchSelect';
import '../../css/app.css';

createApp(App).use(router).directive('search', vSearch).mount('#app');
