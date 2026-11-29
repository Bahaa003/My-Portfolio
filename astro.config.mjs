// @ts-check
import { defineConfig } from 'astro/config';
import mdx from '@astrojs/mdx';
import sitemap from '@astrojs/sitemap';
import { SITE } from './src/config/site.ts';

export default defineConfig({
  site: process.env.PUBLIC_SITE_URL ?? SITE.url,
  base: process.env.PUBLIC_BASE_PATH ?? (process.env.NETLIFY ? '' : '/My-Portfolio'),
  output: 'static',
  integrations: [mdx(), sitemap()],
  vite: {
    define: {
      'import.meta.env.PUBLIC_ADMIN_BACKEND': JSON.stringify(
        process.env.PUBLIC_ADMIN_BACKEND ?? 'netlify',
      ),
    },
  },
  markdown: {
    shikiConfig: {
      theme: 'github-dark-default',
      wrap: true,
    },
  },
});
