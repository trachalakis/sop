import { defineConfig } from 'vite'
import vue from '@vitejs/plugin-vue'
import { existsSync, readdirSync } from 'node:fs'
import { resolve } from 'node:path'
import { fileURLToPath } from 'node:url'

const root = fileURLToPath(new URL('.', import.meta.url))
// Two namespaces of sections, each `<dir>/<name>/main.js`: the back office (entry key `sections/<name>`) and the
// employee app (entry key `users/<name>`). The Twig side asks the manifest by SOURCE path
// (`vite_asset('src/users/sections/hours/main.js')`); the entry key only names the emitted chunk.
// Only a directory that already has an entry point: a section under construction — helpers and copy landed, the
// Vue entry still to come — would otherwise fail the whole build, and `vite_asset()` throws on a missing manifest,
// so one unfinished section would take every page down. A finished section that forgets its `main.js` is
// still caught, by its own page refusing to render.
export function sectionEntries(base, namespace) {
  const dir = resolve(base, 'src', namespace === 'sections' ? 'admin' : 'users', 'sections')
  if (!existsSync(dir)) return {}
  return Object.fromEntries(
    readdirSync(dir, { withFileTypes: true })
      .filter((d) => d.isDirectory() && existsSync(resolve(dir, d.name, 'main.js')))
      .map((d) => [`${namespace}/${d.name}`, resolve(dir, d.name, 'main.js')])
  )
}
const sections = { ...sectionEntries(root, 'sections'), ...sectionEntries(root, 'users') }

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
