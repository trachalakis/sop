import { defineConfig } from 'vite'
import vue from '@vitejs/plugin-vue'
import { existsSync, readdirSync } from 'node:fs'
import { resolve } from 'node:path'
import { fileURLToPath } from 'node:url'

const root = fileURLToPath(new URL('.', import.meta.url))
const sectionsDir = resolve(root, 'src/admin/sections')
// Only a directory that already has an entry point: a section under construction — helpers and copy landed, the
// Vue entry still to come — would otherwise fail the whole build, and `vite_asset()` throws on a missing manifest,
// so one unfinished section would take every admin page down. A finished section that forgets its `main.js` is
// still caught, by its own page refusing to render.
const sections = Object.fromEntries(
  readdirSync(sectionsDir, { withFileTypes: true })
    .filter((d) => d.isDirectory() && existsSync(resolve(sectionsDir, d.name, 'main.js')))
    .map((d) => [`sections/${d.name}`, resolve(sectionsDir, d.name, 'main.js')])
)

export default defineConfig({
  plugins: [vue()],
  base: '/assets/admin/dist/',
  build: {
    manifest: true,
    outDir: resolve(root, '../public/assets/admin/dist'),
    emptyOutDir: true,
    rollupOptions: {
      input: { shell: resolve(root, 'src/admin/shell.js'), ...sections },
    },
  },
  test: {
    environment: 'jsdom',
    include: ['tests/**/*.test.js', 'src/**/*.test.js'],
  },
})
