import { defineConfig } from 'vite'
import vue from '@vitejs/plugin-vue'
import { readdirSync } from 'node:fs'
import { resolve } from 'node:path'
import { fileURLToPath } from 'node:url'

const root = fileURLToPath(new URL('.', import.meta.url))
const sectionsDir = resolve(root, 'src/admin/sections')
const sections = Object.fromEntries(
  readdirSync(sectionsDir, { withFileTypes: true })
    .filter((d) => d.isDirectory())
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
