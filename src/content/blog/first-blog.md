---
title: "First Blog"
description: "This for testing"
date: 2026-12-02
slug: "first-blog"
tags: ["research"]
draft: false
confidentiality: "public"
category: "carrer"
seoTitle: "blablabla"
seoDescription: "blablabla"
---

* * *

this is a test

`OMG!!`

> -   **What Should I Do??**
>     

**_<u>test</u>_**  
[testLink](https://shadialtarsha.com/about/)

* * *

```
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

```
