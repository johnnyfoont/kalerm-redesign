import { defineConfig } from 'astro/config';
import sitemap from '@astrojs/sitemap';

export default defineConfig({
  // Основной адрес сайта: canonical, Open Graph, sitemap.
  // При сборке можно переопределить переменной окружения SITE_URL.
  site: process.env.SITE_URL || 'https://kalerm.ru',
  integrations: [
    sitemap({
      filter: (page) => !/\/(cart|checkout)\/?$/.test(page),
    }),
  ],
  build: {
    inlineStylesheets: 'auto',
  },
});
