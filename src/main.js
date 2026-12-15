import { createApp } from 'vue'
// Fuentes alojadas en el sitio: solo los pesos que usa el proyecto (estilo normal).
// Inter: landing (400 texto, 500 pestaña activa, 600 títulos del pie, 700 <strong>).
// Lora: títulos y botones (400, 500, 600 y 700 en los títulos con font-bold).
import '@fontsource/inter/400.css'
import '@fontsource/inter/500.css'
import '@fontsource/inter/600.css'
import '@fontsource/inter/700.css'
import '@fontsource/lora/400.css'
import '@fontsource/lora/500.css'
import '@fontsource/lora/600.css'
import '@fontsource/lora/700.css'
import 'bootstrap-icons/font/bootstrap-icons.min.css'
import './style.css'
import App from './App.vue'

createApp(App).mount('#app')
