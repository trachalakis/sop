// @vitest-environment node
import { describe, it, expect } from 'vitest'
import { existsSync, readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { fileURLToPath } from 'node:url'

const here = fileURLToPath(new URL('.', import.meta.url))

describe('vite build', () => {
  it('writes a manifest with the shell and tables entries', () => {
    const path = resolve(here, '../../public/assets/admin/dist/.vite/manifest.json')
    expect(existsSync(path)).toBe(true)
    const manifest = JSON.parse(readFileSync(path, 'utf8'))
    expect(manifest['src/admin/shell.js'].isEntry).toBe(true)
    expect(manifest['src/admin/sections/tables/main.js'].isEntry).toBe(true)
  })
})
