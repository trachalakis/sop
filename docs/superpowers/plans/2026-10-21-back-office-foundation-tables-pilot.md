# Back Office Foundation & Tables Pilot Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Put the new back-office design system, shell, Vue/Vite tooling and JSON API conventions in place, and rebuild the Tables section on them as the reference implementation.

**Architecture:** A `frontend/` Vite project builds one CSS/JS bundle for the shell and one JS bundle per section into `public/assets/admin/dist/`; a `vite_asset()` Twig function reads the manifest. Two Twig skeletons share one sidebar partial: the legacy one keeps Bootstrap for undesigned pages, the new `bo_skeleton.twig` mounts a Vue app with initial props embedded as JSON. Vue sections talk to plain JSON endpoints under `/admin/api/<section>` implemented as Slim actions with a `JsonResponse` helper and per-entity serializers.

**Tech Stack:** PHP 8.4, Slim 4, PHP-DI 7, Doctrine ORM 3, Twig 3, PHPUnit 11, Vue 3.5, Vite 6, Vitest 3, Node 24 (host), DDEV.

**Spec:** `docs/superpowers/specs/2026-10-21-back-office-foundation-tables-pilot-design.md`

## Global Constraints

- All PHP/Composer commands run through DDEV: `ddev exec php ...`, `ddev exec vendor/bin/phpunit ...`. Node commands run on the host from `frontend/`.
- New admin UI strings are Greek. Vue strings go through `t()` from `frontend/src/admin/messages/el.js`; Twig shell strings use the `|_` filter.
- All design-system CSS classes are prefixed `bo-`. Tokens are the exact values in spec section 2.
- JSON API paths live under `/admin/api/<section>`; error body is `{"error":{"code","message","fields"?}}` with codes `validation` 422, `not_found` 404, `conflict` 409, `bad_request` 400; auth failures on `/admin/api/*` are 401 `unauthenticated` / 403 `forbidden` JSON.
- Route patterns with an id use `{id:[0-9]+}`; fixed sub-paths (`/order`) are registered before id patterns.
- Every API write calls `apcu_clear_cache()` when the function exists.
- No new entities or columns. No disabled placeholders for design features that need missing data.
- `public/assets/admin/dist/` is gitignored; `cd frontend && npm ci && npm run build` is a deploy step and must run before PHPUnit.
- Commit after every task with the message shown; end commit messages with `Co-Authored-By: Claude Fable 5.1 <noreply@anthropic.com>`.
- Do not touch the unrelated uncommitted changes already in the working tree (`src/Application/Actions/Admin/Report.php`, `MenuItemStatistics.php`, `report.twig`, `user_scans.twig`, `.ddev/config.yaml`, `ios/`). Stage files by name.

## Review Focus

1. Table names made only of whitespace, or padded with spaces: must be trimmed, and an empty result must be a 422 with `fields.name`, never a blank table. (Task 6 tests.)
2. A reorder request listing only some ids, unknown ids, or a non-array body: unknown ids ignored, tables missing from the list keep their relative order after the listed ones, non-array body is a 400. (Task 6 tests.)
3. A session that expires while the Tables page is open: the next API call gets 401 JSON and the page must go to `/login`, not show a JSON parse error. (Task 5 middleware tests, Task 8 `api.js` test.)
4. Deleting the table that is selected in the URL: the selection and the `?table=` parameter must clear, and the card must return to the empty state. (Task 10 mount test.)
5. A legacy page (e.g. the menu editor) under the new shell on a phone-width screen: the burger must open the nav and nothing may scroll horizontally. (Task 4 manual check.)

---

### Task 1: Front-end tooling scaffold

**Files:**
- Create: `frontend/package.json`, `frontend/vite.config.js`, `frontend/src/admin/shell.js`, `frontend/src/admin/styles/index.css`, `frontend/src/admin/sections/tables/main.js` (stub), `frontend/tests/smoke.test.js`
- Modify: `.gitignore`, `CLAUDE.md`

**Interfaces:**
- Produces: manifest keys `src/admin/shell.js` and `src/admin/sections/tables/main.js`; built files under `public/assets/admin/dist/` served at `/assets/admin/dist/`.

- [ ] **Step 1: Write the failing smoke test**

`frontend/tests/smoke.test.js`:
```js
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
```

- [ ] **Step 2: Create `frontend/package.json`**

```json
{
  "name": "sop-admin-frontend",
  "private": true,
  "type": "module",
  "scripts": {
    "dev": "vite build --watch",
    "build": "vite build",
    "test": "vitest run"
  },
  "dependencies": {
    "vue": "^3.5.13"
  },
  "devDependencies": {
    "@vitejs/plugin-vue": "^5.2.1",
    "@vue/test-utils": "^2.4.6",
    "jsdom": "^26.0.0",
    "vite": "^6.1.0",
    "vitest": "^3.0.5"
  }
}
```

- [ ] **Step 3: Create `frontend/vite.config.js`**

```js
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
```

- [ ] **Step 4: Create the entries**

`frontend/src/admin/styles/index.css`:
```css
/* Back-office design system. Order matters: tokens → base → components. */
@import './tokens.css';
@import './base.css';
@import './components.css';
```
Create `tokens.css`, `base.css`, `components.css` as empty files for now (Task 3 fills them).

`frontend/src/admin/shell.js`:
```js
import './styles/index.css'

// Mobile sidebar toggle. The sidebar markup lives in src/templates/admin/partials/bo_shell.twig.
document.addEventListener('DOMContentLoaded', () => {
  const sidebar = document.querySelector('.bo-sidebar')
  const toggle = document.querySelector('.bo-sidebar__toggle')
  if (!sidebar || !toggle) return
  toggle.addEventListener('click', () => {
    const open = sidebar.classList.toggle('is-open')
    toggle.setAttribute('aria-expanded', open ? 'true' : 'false')
  })
})
```

`frontend/src/admin/sections/tables/main.js` (stub, replaced in Task 10):
```js
console.log('tables section placeholder')
```

- [ ] **Step 5: Ignore the build output and install**

Append to `.gitignore`:
```
# Vite build output (built on deploy: cd frontend && npm ci && npm run build)
public/assets/admin/dist/
frontend/node_modules/
```

Run: `cd frontend && npm install && npm run build`
Expected: `vite v6.x building for production...` and files under `public/assets/admin/dist/assets/` plus `.vite/manifest.json`.

- [ ] **Step 6: Run the smoke test**

Run: `cd frontend && npm test`
Expected: `1 passed`.

- [ ] **Step 7: Document the build in CLAUDE.md**

Replace the sentence `There is no test suite and no build step.` in `CLAUDE.md` with:

````markdown
## Tests

PHPUnit lives in `tests/` (`unit` and `functional` suites; functional tests use `tests/Support/DatabaseTestCase.php`, which wraps every test in a rolled-back transaction against the DDEV database):

```bash
ddev exec vendor/bin/phpunit                    # all suites
ddev exec vendor/bin/phpunit --testsuite unit   # one suite
```

Front-end tests use Vitest: `cd frontend && npm test`.

## Front-end build (back office)

The new back-office UI (`src/templates/admin/bo_skeleton.twig` and Vue sections) is built with Vite from `frontend/`:

```bash
cd frontend && npm ci && npm run build   # required before phpunit and on every deploy
cd frontend && npm run dev               # watch build while developing
```

Output goes to `public/assets/admin/dist/` (gitignored). Twig reads the manifest through the `vite_asset('src/admin/<entry>.js')` function; a missing build throws a RuntimeException naming the command. One entry per section lives in `frontend/src/admin/sections/<name>/main.js`.
````

- [ ] **Step 8: Commit**

```bash
git add .gitignore CLAUDE.md frontend/package.json frontend/package-lock.json frontend/vite.config.js frontend/src frontend/tests
git commit -m "build: add Vite front-end project for the back office

Co-Authored-By: Claude Fable 5.1 <noreply@anthropic.com>"
```

---

### Task 2: `vite_asset()` Twig function

**Files:**
- Create: `src/Application/Assets/ViteManifest.php`, `tests/Unit/ViteManifestTest.php`
- Modify: `app/dependencies.php:107-119` (Twig factory) and the definitions array

**Interfaces:**
- Produces: `Application\Assets\ViteManifest::resolve(string $entry): array{js: string, css: string[]}`; Twig function `vite_asset(entry)` returning the same array.

- [ ] **Step 1: Write the failing tests**

`tests/Unit/ViteManifestTest.php`:
```php
<?php

declare(strict_types=1);

namespace Tests\Unit;

use Application\Assets\ViteManifest;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ViteManifestTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/vite-manifest-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/*') ?: []);
        rmdir($this->dir);
    }

    private function write(array $manifest): string
    {
        $path = $this->dir . '/manifest.json';
        file_put_contents($path, json_encode($manifest));
        return $path;
    }

    public function test_resolves_js_and_css_including_imported_chunks(): void
    {
        $path = $this->write([
            'src/admin/shell.js' => ['file' => 'assets/shell-a1.js', 'css' => ['assets/shell-b2.css'], 'isEntry' => true],
            'src/admin/sections/tables/main.js' => ['file' => 'assets/tables-c3.js', 'css' => ['assets/tables-d4.css'], 'imports' => ['_vendor-e5.js'], 'isEntry' => true],
            '_vendor-e5.js' => ['file' => 'assets/vendor-e5.js', 'css' => ['assets/vendor-f6.css']],
        ]);
        $manifest = new ViteManifest($path, '/assets/admin/dist/');

        $this->assertSame(
            ['js' => '/assets/admin/dist/assets/shell-a1.js', 'css' => ['/assets/admin/dist/assets/shell-b2.css']],
            $manifest->resolve('src/admin/shell.js')
        );
        $this->assertSame(
            ['js' => '/assets/admin/dist/assets/tables-c3.js', 'css' => ['/assets/admin/dist/assets/tables-d4.css', '/assets/admin/dist/assets/vendor-f6.css']],
            $manifest->resolve('src/admin/sections/tables/main.js')
        );
    }

    public function test_missing_manifest_throws_with_build_command(): void
    {
        $manifest = new ViteManifest($this->dir . '/nope.json', '/assets/admin/dist/');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/npm run build/');
        $manifest->resolve('src/admin/shell.js');
    }

    public function test_unknown_entry_throws(): void
    {
        $manifest = new ViteManifest($this->write(['src/admin/shell.js' => ['file' => 'a.js']]), '/assets/admin/dist/');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/src\/admin\/other\.js/');
        $manifest->resolve('src/admin/other.js');
    }
}
```

- [ ] **Step 2: Run to verify failure**

Run: `ddev exec vendor/bin/phpunit tests/Unit/ViteManifestTest.php`
Expected: errors with `Class "Application\Assets\ViteManifest" not found`.

- [ ] **Step 3: Implement `ViteManifest`**

`src/Application/Assets/ViteManifest.php`:
```php
<?php

declare(strict_types=1);

namespace Application\Assets;

use RuntimeException;

/**
 * Resolves Vite build entries (manifest keys such as "src/admin/shell.js")
 * to the public URLs of their JS file and every CSS file they need.
 */
final class ViteManifest
{
    private ?array $manifest = null;

    public function __construct(
        private string $manifestPath,
        private string $publicBase
    ) {
    }

    /** @return array{js: string, css: string[]} */
    public function resolve(string $entry): array
    {
        $manifest = $this->load();

        if (!isset($manifest[$entry])) {
            throw new RuntimeException(sprintf(
                "Vite entry '%s' is not in %s. Add it to frontend/vite.config.js and run: cd frontend && npm run build",
                $entry,
                $this->manifestPath
            ));
        }

        $css = [];
        $seen = [];
        $this->collectCss($manifest, $entry, $css, $seen);

        return [
            'js' => $this->publicBase . $manifest[$entry]['file'],
            'css' => array_values(array_unique($css)),
        ];
    }

    private function collectCss(array $manifest, string $key, array &$css, array &$seen): void
    {
        if (isset($seen[$key]) || !isset($manifest[$key])) {
            return;
        }
        $seen[$key] = true;

        foreach ($manifest[$key]['css'] ?? [] as $file) {
            $css[] = $this->publicBase . $file;
        }
        foreach ($manifest[$key]['imports'] ?? [] as $import) {
            $this->collectCss($manifest, $import, $css, $seen);
        }
    }

    private function load(): array
    {
        if ($this->manifest !== null) {
            return $this->manifest;
        }

        if (!is_file($this->manifestPath)) {
            throw new RuntimeException(sprintf(
                'Vite manifest not found at %s. Run: cd frontend && npm ci && npm run build',
                $this->manifestPath
            ));
        }

        $data = json_decode((string) file_get_contents($this->manifestPath), true);
        if (!is_array($data)) {
            throw new RuntimeException(sprintf('Vite manifest at %s is not valid JSON', $this->manifestPath));
        }

        return $this->manifest = $data;
    }
}
```

- [ ] **Step 4: Run tests**

Run: `ddev exec vendor/bin/phpunit tests/Unit/ViteManifestTest.php`
Expected: `OK (3 tests, 5 assertions)`.

- [ ] **Step 5: Register the container binding and Twig function**

In `app/dependencies.php`, add `use Application\Assets\ViteManifest;` to the imports, and inside the definitions array add (next to `Settings::class`):

```php
        ViteManifest::class => function () {
            return new ViteManifest(
                __DIR__ . '/../public/assets/admin/dist/.vite/manifest.json',
                '/assets/admin/dist/'
            );
        },
```

In the `Twig::class` factory, after the `_` filter is added and before `return $twig;`:

```php
            $twig->getEnvironment()->addFunction(new \Twig\TwigFunction('vite_asset', function (string $entry) use ($c) {
                return $c->get(ViteManifest::class)->resolve($entry);
            }));
```

- [ ] **Step 6: Verify the container still builds**

Run: `ddev exec vendor/bin/phpunit --testsuite unit`
Expected: all green (the bootstrap builds the container).

- [ ] **Step 7: Commit**

```bash
git add src/Application/Assets/ViteManifest.php tests/Unit/ViteManifestTest.php app/dependencies.php
git commit -m "feat(admin): add vite_asset() Twig function backed by the Vite manifest

Co-Authored-By: Claude Fable 5.1 <noreply@anthropic.com>"
```

---

### Task 3: Design-system CSS

**Files:**
- Modify: `frontend/src/admin/styles/tokens.css`, `frontend/src/admin/styles/base.css`, `frontend/src/admin/styles/components.css`
- Create: `frontend/tests/styles.test.js`

**Interfaces:**
- Produces: every `bo-*` class listed in spec section 2, used by Tasks 4, 9 and 10.

- [ ] **Step 1: Write the failing test**

`frontend/tests/styles.test.js`:
```js
import { describe, it, expect } from 'vitest'
import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { fileURLToPath } from 'node:url'

const here = fileURLToPath(new URL('.', import.meta.url))
const read = (f) => readFileSync(resolve(here, '../src/admin/styles', f), 'utf8')

describe('design system css', () => {
  it('defines the design tokens', () => {
    const css = read('tokens.css')
    for (const [name, value] of [
      ['--bo-accent', '#1E6B4E'], ['--bo-accent-dark', '#14503A'], ['--bo-accent-bg', '#E8F0EC'],
      ['--bo-bg', '#F5F4F0'], ['--bo-sidebar', '#17191C'], ['--bo-sidebar-active', '#2C2F33'],
      ['--bo-ink', '#17191C'], ['--bo-ink-3', '#5B5E63'], ['--bo-muted', '#8A8C8F'],
      ['--bo-border', '#E3E1DA'], ['--bo-input-border', '#D9D7D0'], ['--bo-divider', '#ECEAE4'], ['--bo-chip', '#F0EEE8'],
      ['--bo-red', '#B4412C'], ['--bo-red-bg', '#F6E3DF'], ['--bo-red-text', '#7E2A1B'],
      ['--bo-amber-bg', '#FCEFD9'], ['--bo-amber-text', '#6E4206'],
      ['--bo-tap', '44px'], ['--bo-radius-card', '16px'],
    ]) {
      expect(css).toMatch(new RegExp(`${name}:\\s*${value.replace('#', '#')}`, 'i'))
    }
  })

  it('defines every component class the spec lists', () => {
    const css = read('components.css')
    for (const cls of [
      'bo-shell', 'bo-sidebar', 'bo-sidebar__brand', 'bo-sidebar__nav', 'bo-sidebar__link', 'bo-sidebar__group', 'bo-sidebar__user', 'bo-sidebar__toggle',
      'bo-header', 'bo-header__title', 'bo-header__summary', 'bo-header__actions', 'bo-header__status',
      'bo-tabs', 'bo-tab', 'bo-segmented', 'bo-segmented__btn', 'bo-chip', 'bo-chip--on', 'bo-chip--amber', 'bo-chip--red',
      'bo-card', 'bo-card--dashed', 'bo-table', 'bo-table__head', 'bo-table__row',
      'bo-btn', 'bo-btn--primary', 'bo-btn--outline', 'bo-btn--danger', 'bo-btn--danger-outline', 'bo-btn--dashed', 'bo-btn--ghost', 'bo-btn--icon', 'bo-btn--sm',
      'bo-field', 'bo-field__label', 'bo-input', 'bo-select', 'bo-textarea', 'bo-field__hint',
      'bo-switch', 'bo-radio-card', 'bo-toggle-row', 'bo-drawer', 'bo-drawer__backdrop', 'bo-modal', 'bo-modal__dialog',
      'bo-confirm', 'bo-bulkbar', 'bo-toast', 'bo-empty', 'bo-reorder', 'bo-progress',
    ]) {
      expect(css, `missing .${cls}`).toContain(`.${cls}`)
    }
  })
})
```

- [ ] **Step 2: Run to verify failure**

Run: `cd frontend && npm test -- styles`
Expected: both tests fail (empty files).

- [ ] **Step 3: Write `tokens.css`**

```css
:root {
  --bo-accent: #1E6B4E;
  --bo-accent-dark: #14503A;
  --bo-accent-bg: #E8F0EC;
  --bo-bg: #F5F4F0;
  --bo-surface: #FFFFFF;
  --bo-sidebar: #17191C;
  --bo-sidebar-active: #2C2F33;
  --bo-sidebar-text: #C9CBCE;
  --bo-sidebar-muted: #A3A6AB;
  --bo-ink: #17191C;
  --bo-ink-2: #3E4146;
  --bo-ink-3: #5B5E63;
  --bo-muted: #8A8C8F;
  --bo-border: #E3E1DA;
  --bo-input-border: #D9D7D0;
  --bo-input-border-strong: #C9C7C0;
  --bo-divider: #ECEAE4;
  --bo-chip: #F0EEE8;
  --bo-track: #E9E7E0;
  --bo-selected-bg: #F3F7F5;
  --bo-amber: #F2C46B;
  --bo-amber-text: #6E4206;
  --bo-amber-bg: #FCEFD9;
  --bo-red: #B4412C;
  --bo-red-bg: #F6E3DF;
  --bo-red-text: #7E2A1B;
  --bo-red-ink: #8A2E1E;
  --bo-blue-bg: #E5ECF6;
  --bo-blue-text: #1F3E66;
  --bo-purple-bg: #F1EDF9;
  --bo-purple-text: #4A3478;
  --bo-font-title: 'Bricolage Grotesque', system-ui, sans-serif;
  --bo-font-ui: 'DM Sans', system-ui, sans-serif;
  --bo-font-mono: 'DM Mono', ui-monospace, monospace;
  --bo-radius-card: 16px;
  --bo-radius-btn: 12px;
  --bo-radius-input: 12px;
  --bo-radius-sm: 10px;
  --bo-tap: 44px;
  --bo-sidebar-w: 200px;
  --bo-shadow-drawer: -8px 0 24px rgba(23, 25, 28, 0.12);
  --bo-backdrop: rgba(23, 25, 28, 0.4);
}
```

- [ ] **Step 4: Write `base.css`**

Element rules use `:where(.bo-body)` so they have the same specificity as Bootstrap's reboot. On legacy pages Bootstrap and `dashboard.css` load later and win; on new pages nothing else loads, so these apply.

```css
*, *::before, *::after { box-sizing: border-box; }

html { -webkit-text-size-adjust: 100%; }

:where(body.bo-body) {
  margin: 0;
  background: var(--bo-bg);
  color: var(--bo-ink);
  font-family: var(--bo-font-ui);
  font-size: 14px;
  line-height: 1.4;
  -webkit-font-smoothing: antialiased;
}

:where(.bo-body) h1, :where(.bo-body) h2, :where(.bo-body) h3 { margin: 0; font-weight: 700; color: var(--bo-ink); }
:where(.bo-body) h1 { font-family: var(--bo-font-title); font-size: 28px; letter-spacing: -0.3px; }
:where(.bo-body) h2 { font-size: 18px; }
:where(.bo-body) h3 { font-size: 15px; }

:where(.bo-body) a { color: var(--bo-accent); }
:where(.bo-body) a:hover { color: var(--bo-accent-dark); }

:where(.bo-body) button, :where(.bo-body) input, :where(.bo-body) select, :where(.bo-body) textarea { font-family: inherit; font-size: inherit; color: inherit; }
:where(.bo-body) button { cursor: pointer; }
:where(.bo-body) button:disabled { cursor: not-allowed; }

:where(.bo-body) :focus-visible { outline: 2px solid var(--bo-accent); outline-offset: 2px; }

:where(.bo-body) ::-webkit-scrollbar { width: 10px; height: 10px; }
:where(.bo-body) ::-webkit-scrollbar-thumb { background: rgba(0, 0, 0, 0.12); border-radius: 8px; border: 3px solid transparent; background-clip: content-box; }

.bo-sr-only { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }
```

- [ ] **Step 5: Write `components.css`**

```css
/* ===== Shell ===== */
.bo-shell { min-height: 100vh; display: flex; flex-wrap: wrap; background: var(--bo-bg); }
.bo-sidebar {
  flex: 0 0 var(--bo-sidebar-w); max-width: 100%; box-sizing: border-box;
  padding: 24px 14px; background: var(--bo-sidebar); color: #F2F1EC;
  display: flex; flex-direction: column; gap: 24px;
  position: sticky; top: 0; height: 100vh; overflow-y: auto;
}
.bo-sidebar__top { display: flex; align-items: center; justify-content: space-between; gap: 10px; }
.bo-sidebar__brand { display: flex; flex-direction: column; gap: 2px; padding: 0 10px; text-decoration: none; color: inherit; }
.bo-sidebar__brand-name { font-family: var(--bo-font-title); font-size: 19px; font-weight: 700; }
.bo-sidebar__brand-sub { font-size: 12px; color: var(--bo-sidebar-muted); text-transform: uppercase; letter-spacing: 0.6px; }
.bo-sidebar__toggle {
  display: none; width: var(--bo-tap); height: var(--bo-tap); border: none; border-radius: var(--bo-radius-sm);
  background: var(--bo-sidebar-active); color: #FFFFFF; align-items: center; justify-content: center;
}
.bo-sidebar__nav { display: flex; flex-direction: column; gap: 2px; }
.bo-sidebar__group { padding: 14px 10px 4px; font-size: 11px; font-weight: 700; letter-spacing: 0.6px; text-transform: uppercase; color: var(--bo-sidebar-muted); }
.bo-sidebar__link {
  display: flex; align-items: center; gap: 12px; min-height: var(--bo-tap); padding: 0 10px;
  border-radius: var(--bo-radius-sm); color: var(--bo-sidebar-text); font-weight: 500; font-size: 14px; text-decoration: none;
}
.bo-sidebar__link svg { flex: none; }
.bo-sidebar__link:hover { background: rgba(255, 255, 255, 0.06); color: #FFFFFF; }
.bo-sidebar__link.is-active { background: var(--bo-sidebar-active); color: #FFFFFF; font-weight: 700; }
.bo-sidebar__link.is-sub { min-height: 36px; padding-left: 40px; font-size: 13px; }
.bo-sidebar__user { margin-top: auto; padding: 0 10px; display: flex; align-items: center; gap: 10px; }
.bo-sidebar__user-meta { display: flex; flex-direction: column; gap: 2px; min-width: 0; flex: 1; }
.bo-sidebar__user-name { font-size: 13px; font-weight: 700; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.bo-sidebar__user-role { font-size: 12px; color: var(--bo-sidebar-muted); }
.bo-sidebar__logout { color: var(--bo-sidebar-text); display: flex; width: 36px; height: 36px; align-items: center; justify-content: center; border-radius: var(--bo-radius-sm); }
.bo-sidebar__logout:hover { background: rgba(255, 255, 255, 0.06); color: #FFFFFF; }
.bo-main { flex: 999 1 720px; min-width: 0; display: flex; flex-direction: column; position: relative; }

/* ===== Page header ===== */
.bo-header { padding: 22px 28px 0; background: var(--bo-surface); border-bottom: 1px solid var(--bo-border); display: flex; flex-direction: column; gap: 14px; }
.bo-header__row { display: flex; align-items: center; gap: 12px; flex-wrap: wrap; padding-bottom: 18px; }
.bo-header__row--tabs { padding-bottom: 0; align-items: flex-end; }
.bo-header__titles { display: flex; flex-direction: column; gap: 2px; }
.bo-header__title { margin: 0; font-family: var(--bo-font-title); font-size: 28px; font-weight: 700; }
.bo-header__summary { font-size: 13px; color: var(--bo-ink-3); }
.bo-header__actions { margin-left: auto; display: flex; gap: 8px; flex-wrap: wrap; }
.bo-header__status { margin-left: auto; display: flex; align-items: center; gap: 6px; font-size: 13px; font-weight: 700; color: var(--bo-accent-dark); }
.bo-page { flex: 1; min-height: 0; padding: 20px 28px 28px; }
.bo-page--split { display: grid; grid-template-columns: minmax(0, 1fr) 300px; gap: 16px; align-items: start; }
.bo-sticky { position: sticky; top: 16px; display: flex; flex-direction: column; gap: 16px; }

/* ===== Tabs & segmented ===== */
.bo-tabs { display: flex; gap: 4px; align-items: flex-end; overflow-x: auto; }
.bo-tab {
  flex: none; display: flex; align-items: center; gap: 8px; min-height: var(--bo-tap); padding: 0 14px;
  border: none; border-bottom: 3px solid transparent; background: transparent; color: var(--bo-ink-3); font-size: 15px; font-weight: 700;
}
.bo-tab.is-active { color: var(--bo-ink); border-bottom-color: var(--bo-accent); }
.bo-tab__count { height: 20px; min-width: 20px; padding: 0 6px; border-radius: 10px; background: var(--bo-chip); color: var(--bo-ink-2); font-size: 12px; display: flex; align-items: center; justify-content: center; }
.bo-segmented { display: inline-flex; gap: 4px; padding: 4px; border-radius: 14px; background: var(--bo-track); }
.bo-segmented__btn { min-height: 36px; padding: 0 14px; border-radius: var(--bo-radius-sm); border: none; background: transparent; color: var(--bo-ink); font-size: 13px; font-weight: 700; }
.bo-segmented__btn.is-active { background: var(--bo-surface); box-shadow: 0 1px 2px rgba(23, 25, 28, 0.12); }

/* ===== Chips ===== */
.bo-chip { display: inline-flex; align-items: center; gap: 6px; height: 22px; padding: 0 8px; border-radius: 11px; background: var(--bo-chip); color: var(--bo-ink-2); font-size: 11px; font-weight: 700; white-space: nowrap; }
.bo-chip--filter { height: 36px; padding: 0 14px; border-radius: 18px; border: 1px solid var(--bo-input-border); background: var(--bo-surface); color: var(--bo-ink); font-size: 13px; }
.bo-chip--on { background: var(--bo-ink); border-color: var(--bo-ink); color: #FFFFFF; }
.bo-chip--amber { background: var(--bo-amber-bg); color: var(--bo-amber-text); }
.bo-chip--red { background: var(--bo-red-bg); color: var(--bo-red-text); }
.bo-chip--blue { background: var(--bo-blue-bg); color: var(--bo-blue-text); }
.bo-chip--purple { background: var(--bo-purple-bg); color: var(--bo-purple-text); }
.bo-chip--success { background: var(--bo-accent-bg); color: var(--bo-accent-dark); }

/* ===== Cards & tables ===== */
.bo-card { background: var(--bo-surface); border: 1px solid var(--bo-border); border-radius: var(--bo-radius-card); }
.bo-card--pad { padding: 16px; display: flex; flex-direction: column; gap: 14px; }
.bo-card--dashed { border: 1.5px dashed #B9B7B0; background: transparent; }
.bo-card__title { display: flex; justify-content: space-between; align-items: center; gap: 10px; font-size: 16px; font-weight: 700; }
.bo-table { display: flex; flex-direction: column; overflow: hidden; }
.bo-table__head, .bo-table__row { display: grid; grid-template-columns: var(--bo-cols, 1fr); gap: 10px; align-items: center; padding: 8px 16px; }
.bo-table__head { padding: 12px 16px; font-size: 11px; font-weight: 700; color: var(--bo-ink-3); text-transform: uppercase; letter-spacing: 0.4px; border-bottom: 1px solid var(--bo-divider); background: var(--bo-bg); }
.bo-table__row { border-bottom: 1px solid var(--bo-divider); font-size: 14px; background: var(--bo-surface); }
.bo-table__row:last-child { border-bottom: none; }
.bo-table__row.is-clickable { cursor: pointer; }
.bo-table__row.is-selected { background: var(--bo-selected-bg); box-shadow: inset 3px 0 0 var(--bo-accent); }
.bo-table__row.is-faded > :not(.bo-table__controls) { opacity: 0.5; }
.bo-table__name { font-weight: 700; }
.bo-table__sub { font-size: 12px; color: var(--bo-ink-3); }
.bo-table__right { text-align: right; }
.bo-table__scroll { overflow-x: auto; }

/* ===== Buttons ===== */
.bo-btn {
  display: inline-flex; align-items: center; justify-content: center; gap: 6px; min-height: 40px; padding: 0 14px;
  border-radius: var(--bo-radius-btn); border: 1px solid transparent; background: transparent; color: var(--bo-ink);
  font-size: 13px; font-weight: 700; text-decoration: none; white-space: nowrap;
}
.bo-btn--primary { background: var(--bo-accent); color: #FFFFFF; }
.bo-btn--primary:hover { background: var(--bo-accent-dark); }
.bo-btn--outline { background: var(--bo-surface); border-color: var(--bo-input-border); }
.bo-btn--outline:hover { background: var(--bo-bg); }
.bo-btn--danger { background: var(--bo-red); color: #FFFFFF; }
.bo-btn--danger-outline { background: var(--bo-surface); border: 1.5px solid var(--bo-red); color: var(--bo-red-ink); }
.bo-btn--dashed { border: 1.5px dashed #9A9C9F; color: var(--bo-ink-2); }
.bo-btn--ghost { color: var(--bo-ink-3); }
.bo-btn--ghost:hover { background: var(--bo-chip); color: var(--bo-ink); }
.bo-btn--icon { width: 40px; padding: 0; }
.bo-btn--icon.bo-btn--round { border-radius: 50%; background: var(--bo-chip); border: none; }
.bo-btn--sm { min-height: 32px; padding: 0 12px; border-radius: var(--bo-radius-sm); }
.bo-btn--lg { min-height: 48px; padding: 0 18px; font-size: 14px; }
.bo-btn:disabled, .bo-btn.is-disabled { background: var(--bo-border); border-color: var(--bo-border); color: var(--bo-ink-3); }

/* ===== Fields ===== */
.bo-field { display: flex; flex-direction: column; gap: 6px; }
.bo-field__label { font-size: 13px; font-weight: 700; color: var(--bo-ink-2); }
.bo-field__label small { font-weight: 400; color: var(--bo-ink-3); }
.bo-input, .bo-select, .bo-textarea {
  width: 100%; min-height: var(--bo-tap); padding: 0 12px; border-radius: var(--bo-radius-input);
  border: 1px solid var(--bo-input-border-strong); background: var(--bo-surface); color: var(--bo-ink); font-size: 15px;
}
.bo-textarea { padding: 10px 12px; min-height: 96px; resize: vertical; }
.bo-input--strong { font-weight: 700; }
.bo-field__hint { font-size: 12px; color: var(--bo-ink-3); }
.bo-field.is-error .bo-input, .bo-field.is-error .bo-select { border-color: var(--bo-red); }
.bo-field.is-error .bo-field__hint { color: var(--bo-red-ink); }
.bo-search { display: flex; align-items: center; gap: 8px; height: 40px; padding: 0 12px; border-radius: var(--bo-radius-btn); background: var(--bo-surface); border: 1px solid var(--bo-input-border); color: var(--bo-ink-3); }
.bo-search input { flex: 1; min-width: 0; border: none; background: transparent; font-size: 14px; color: var(--bo-ink); }
.bo-search input:focus { outline: none; }

/* ===== Switch, radio card, toggle row ===== */
.bo-switch { display: inline-flex; align-items: center; gap: 8px; border: none; background: transparent; padding: 0; color: var(--bo-ink); font-size: 13px; font-weight: 500; min-height: 22px; }
.bo-switch__track { width: 36px; height: 22px; border-radius: 11px; background: var(--bo-input-border); position: relative; flex: none; transition: background 120ms; }
.bo-switch__knob { position: absolute; top: 3px; left: 3px; width: 16px; height: 16px; border-radius: 8px; background: #FFFFFF; transition: left 120ms; }
.bo-switch.is-on .bo-switch__track { background: var(--bo-accent); }
.bo-switch.is-on .bo-switch__knob { left: 17px; }
.bo-switch:disabled { opacity: 0.5; }
.bo-radio-card {
  display: flex; align-items: center; gap: 10px; min-height: 48px; padding: 0 12px; border-radius: var(--bo-radius-btn);
  border: 1px solid var(--bo-input-border); background: var(--bo-surface); text-align: left; width: 100%; cursor: pointer;
}
.bo-radio-card.is-on { border: 2px solid var(--bo-accent); background: #F3F8F5; }
.bo-radio-card__dot { width: 18px; height: 18px; border-radius: 50%; border: 2px solid var(--bo-input-border); flex: none; }
.bo-radio-card.is-on .bo-radio-card__dot { border: 5px solid var(--bo-accent); }
.bo-radio-card__text { display: flex; flex-direction: column; gap: 1px; }
.bo-radio-card__title { font-size: 14px; font-weight: 700; }
.bo-radio-card__desc { font-size: 12px; color: var(--bo-ink-3); }
.bo-toggle-row { display: flex; align-items: center; gap: 12px; min-height: 48px; padding: 10px 12px; border-radius: var(--bo-radius-btn); background: var(--bo-bg); border: none; width: 100%; text-align: left; color: var(--bo-ink); }
.bo-toggle-row__text { display: flex; flex-direction: column; gap: 1px; flex: 1; }
.bo-toggle-row__title { font-size: 14px; font-weight: 700; }
.bo-toggle-row__desc { font-size: 12px; color: var(--bo-ink-3); }

/* ===== Drawer & modal ===== */
.bo-drawer { position: absolute; inset: 0; z-index: 20; display: flex; justify-content: flex-end; }
.bo-drawer__backdrop, .bo-modal__backdrop { position: absolute; inset: 0; background: var(--bo-backdrop); border: none; padding: 0; }
.bo-drawer__panel { position: relative; width: 460px; max-width: 100%; height: 100%; background: var(--bo-surface); box-shadow: var(--bo-shadow-drawer); display: flex; flex-direction: column; }
.bo-drawer--400 .bo-drawer__panel { width: 400px; }
.bo-drawer--420 .bo-drawer__panel { width: 420px; }
.bo-drawer--520 .bo-drawer__panel { width: 520px; }
.bo-drawer__header { padding: 20px 24px 14px; border-bottom: 1px solid var(--bo-border); display: flex; align-items: flex-start; gap: 12px; }
.bo-drawer__kicker { font-size: 13px; color: var(--bo-ink-3); }
.bo-drawer__title { font-family: var(--bo-font-title); font-size: 24px; font-weight: 700; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.bo-drawer__body { flex: 1; min-height: 0; overflow-y: auto; padding: 18px 24px; display: flex; flex-direction: column; gap: 22px; }
.bo-drawer__footer { padding: 12px 24px 20px; border-top: 1px solid var(--bo-border); display: flex; gap: 10px; align-items: center; }
.bo-drawer__footer-hint { flex: 1; font-size: 12px; color: var(--bo-ink-3); }
.bo-modal { position: absolute; inset: 0; z-index: 30; display: flex; align-items: center; justify-content: center; padding: 24px; }
.bo-modal__dialog { position: relative; width: 100%; max-width: 460px; background: var(--bo-surface); border-radius: 20px; padding: 24px; display: flex; flex-direction: column; gap: 16px; }
.bo-modal__title { font-family: var(--bo-font-title); font-size: 24px; font-weight: 700; }
.bo-modal__actions { display: flex; gap: 10px; justify-content: flex-end; }

/* ===== Confirm, bulk bar, toast, empty, misc ===== */
.bo-confirm { padding: 14px; border-radius: 14px; background: var(--bo-red-bg); display: flex; flex-direction: column; gap: 10px; }
.bo-confirm__title { font-size: 14px; font-weight: 700; color: var(--bo-red-text); }
.bo-confirm__hint { font-size: 13px; color: var(--bo-red-text); }
.bo-confirm__actions { display: flex; gap: 8px; }
.bo-bulkbar { position: sticky; bottom: 0; margin-top: 12px; padding: 10px 14px; border-radius: 14px; background: var(--bo-ink); color: #FFFFFF; display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
.bo-bulkbar__text { flex: 1; font-size: 14px; font-weight: 700; }
.bo-toast { position: fixed; left: 50%; bottom: 24px; transform: translateX(-50%); z-index: 40; padding: 12px 16px; border-radius: 12px; background: var(--bo-ink); color: #FFFFFF; font-size: 14px; font-weight: 700; box-shadow: 0 8px 24px rgba(23, 25, 28, 0.25); max-width: calc(100% - 32px); }
.bo-empty { padding: 28px 16px; font-size: 14px; color: var(--bo-ink-3); text-align: center; }
.bo-reorder { display: flex; flex-direction: column; }
.bo-reorder__btn { width: 28px; height: 20px; border: none; background: transparent; color: var(--bo-ink-3); padding: 0; font-size: 11px; line-height: 1; }
.bo-reorder__btn:disabled { opacity: 0.3; }
.bo-progress { height: 6px; border-radius: 3px; background: var(--bo-divider); overflow: hidden; }
.bo-progress__bar { height: 100%; background: var(--bo-accent); }
.bo-muted { color: var(--bo-ink-3); }
.bo-mono { font-family: var(--bo-font-mono); }
.bo-stack { display: flex; flex-direction: column; gap: 14px; }
.bo-row { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }

/* ===== Responsive ===== */
@media (max-width: 899.98px) {
  .bo-shell { flex-direction: column; }
  .bo-sidebar { flex: none; width: 100%; height: auto; position: static; padding: 12px 14px; gap: 0; }
  .bo-sidebar__toggle { display: inline-flex; }
  .bo-sidebar__nav, .bo-sidebar__user { display: none; }
  .bo-sidebar.is-open .bo-sidebar__nav { display: flex; padding-top: 12px; }
  .bo-sidebar.is-open .bo-sidebar__user { display: flex; padding-top: 12px; }
  .bo-main { flex: 1 1 auto; width: 100%; }
  .bo-header { padding: 16px 16px 0; }
  .bo-page { padding: 16px; }
  .bo-page--split { grid-template-columns: minmax(0, 1fr); }
  .bo-sticky { position: static; }
  .bo-drawer__panel { width: 100% !important; }
}
```

- [ ] **Step 6: Run tests and build**

Run: `cd frontend && npm test -- styles && npm run build`
Expected: `2 passed`; build output lists a `shell-*.css` file.

- [ ] **Step 7: Commit**

```bash
git add frontend/src/admin/styles frontend/tests/styles.test.js
git commit -m "feat(admin): add bo- design-system CSS from the design tokens

Co-Authored-By: Claude Fable 5.1 <noreply@anthropic.com>"
```

---

### Task 4: Shared shell partial, new skeleton, legacy skeleton rework

**Files:**
- Create: `src/templates/admin/partials/bo_shell.twig`, `src/templates/admin/bo_skeleton.twig`, `tests/Functional/AdminShellRenderTest.php`
- Modify: `src/templates/admin/skeleton.twig` (whole `<body>` and `<head>` asset block), `public/assets/admin/css/dashboard.css`

**Interfaces:**
- Consumes: `vite_asset('src/admin/shell.js')` (Task 2); Twig globals `siteName`, `currentUser`, `menus` (set by `Globals` and `Menus` middleware).
- Produces: `bo_skeleton.twig` expecting variables `section` (string), `pageTitle` (string), `activeNavLink` (string), `props` (array); mount node `<main id="bo-app" class="bo-main" data-props="...">`.

- [ ] **Step 1: Write the failing render test**

`tests/Functional/AdminShellRenderTest.php`:
```php
<?php

declare(strict_types=1);

namespace Tests\Functional;

use PHPUnit\Framework\TestCase;
use Slim\Views\Twig;

/** Requires a Vite build: cd frontend && npm run build */
final class AdminShellRenderTest extends TestCase
{
    private Twig $twig;

    protected function setUp(): void
    {
        $this->twig = $GLOBALS['test_container']->get(Twig::class);
        $this->twig->offsetSet('siteName', 'Test Site');
        $this->twig->offsetSet('currentUser', null);
        $this->twig->offsetSet('menus', []);
    }

    public function test_bo_skeleton_mounts_app_with_props_and_assets(): void
    {
        $html = $this->twig->fetch('admin/bo_skeleton.twig', [
            'section' => 'tables',
            'pageTitle' => 'Τραπέζια',
            'activeNavLink' => 'tables',
            'props' => ['tables' => [['id' => 1, 'name' => 'A "1"']]],
        ]);

        $this->assertStringContainsString('id="bo-app"', $html);
        $this->assertStringContainsString('data-props="{&quot;tables&quot;', $html);
        $this->assertMatchesRegularExpression('#<script type="module" src="/assets/admin/dist/assets/tables-[^"]+\.js"#', $html);
        $this->assertMatchesRegularExpression('#<link rel="stylesheet" href="/assets/admin/dist/assets/shell-[^"]+\.css"#', $html);
        $this->assertStringContainsString('class="bo-sidebar__link is-active"', $html);
        $this->assertStringContainsString('<title>Τραπέζια | Test Site</title>', $html);
        $this->assertStringNotContainsString('bootstrap', $html);
    }

    public function test_legacy_skeleton_keeps_bootstrap_and_uses_shared_shell(): void
    {
        $html = $this->twig->fetch('admin/menus.twig', ['menus' => []]);

        $this->assertStringContainsString('bootstrap@5.3.3/dist/css/bootstrap.min.css', $html);
        $this->assertStringContainsString('class="bo-sidebar', $html);
        $this->assertStringContainsString('/assets/admin/css/dashboard.css', $html);
        $this->assertStringNotContainsString('admin-sidebar', $html);
    }
}
```

- [ ] **Step 2: Run to verify failure**

Run: `cd frontend && npm run build && cd .. && ddev exec vendor/bin/phpunit tests/Functional/AdminShellRenderTest.php`
Expected: first test errors (template `admin/bo_skeleton.twig` not found); second fails on `bo-sidebar`.

- [ ] **Step 3: Create the shell partial**

`src/templates/admin/partials/bo_shell.twig`:
```twig
{# Shared back-office sidebar. Expects: siteName, currentUser, menus, activeNavLink #}
{% macro link(active, current, href, label, sub, icon) %}
    <a class="bo-sidebar__link{{ active == current ? ' is-active' : '' }}{{ sub ? ' is-sub' : '' }}" href="{{ href }}"{{ active == current ? ' aria-current="page"' : '' }}>
        {% if icon is defined and icon %}{{ icon|raw }}{% endif %}<span>{{ label }}</span>
    </a>
{% endmacro %}
{% import _self as nav %}

{% set icons = {
    menus: '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 3h12v18l-3-2-3 2-3-2-3 2z"></path><path d="M9 8h6M9 12h6"></path></svg>',
    recipes: '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 11a8 8 0 0 1 16 0v1H4z"></path><path d="M3 12h18v2a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2zM12 3v2M8 20h8"></path></svg>',
    supplies: '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 7l9-4 9 4v10l-9 4-9-4z"></path><path d="M3 7l9 4 9-4M12 11v10"></path></svg>',
    tables: '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="3" width="7" height="7" rx="1.5"></rect><rect x="14" y="3" width="7" height="7" rx="1.5"></rect><rect x="3" y="14" width="7" height="7" rx="1.5"></rect><rect x="14" y="14" width="7" height="7" rx="1.5"></rect></svg>',
    staff: '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="8" r="4"></circle><path d="M4 21c1.5-4 4.5-6 8-6s6.5 2 8 6"></path></svg>',
    printers: '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M7 8V3h10v5"></path><rect x="3" y="8" width="18" height="9" rx="2"></rect><path d="M7 14h10v7H7z"></path></svg>',
    reports: '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><path d="M4 20V10M10 20V4M16 20v-8M22 20H2"></path></svg>',
    languages: '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"></circle><path d="M3 12h18M12 3c3 3.5 3 14.5 0 18M12 3c-3 3.5-3 14.5 0 18"></path></svg>',
    more: '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><circle cx="5" cy="12" r="1.5"></circle><circle cx="12" cy="12" r="1.5"></circle><circle cx="19" cy="12" r="1.5"></circle></svg>'
} %}

<aside class="bo-sidebar" aria-label="Back office">
    <div class="bo-sidebar__top">
        <a class="bo-sidebar__brand" href="/admin/">
            <span class="bo-sidebar__brand-name">{{ siteName }}</span>
            <span class="bo-sidebar__brand-sub">Back office</span>
        </a>
        <button class="bo-sidebar__toggle" type="button" aria-expanded="false" aria-controls="bo-nav" aria-label="{{ 'Μενού'|_ }}">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h16"></path></svg>
        </button>
    </div>

    <nav class="bo-sidebar__nav" id="bo-nav">
        {{ nav.link(activeNavLink, 'menus', '/admin/menus', 'Μενού'|_, false, icons.menus) }}
        {% if menus is defined %}
            {% for menu in menus|filter(m => m.getIsActive) %}
                {{ nav.link(activeNavLink, menu.getName, '/admin/menu?id=' ~ menu.getId, menu.getName, true) }}
            {% endfor %}
        {% endif %}
        {{ nav.link(activeNavLink, 'recipes', '/admin/recipes', 'Συνταγές'|_, false, icons.recipes) }}
        {{ nav.link(activeNavLink, 'supplies', '/admin/supplies', 'Προμήθειες'|_, false, icons.supplies) }}
        {{ nav.link(activeNavLink, 'suppliers', '/admin/suppliers', 'Προμηθευτές'|_, true) }}
        {{ nav.link(activeNavLink, 'tables', '/admin/tables', 'Χώρος & τραπέζια'|_, false, icons.tables) }}
        {{ nav.link(activeNavLink, 'users', '/admin/users', 'Προσωπικό'|_, false, icons.staff) }}
        {{ nav.link(activeNavLink, 'roles', '/admin/roles', 'Ρόλοι'|_, true) }}
        {{ nav.link(activeNavLink, 'permissions', '/admin/permissions', 'Άδειες'|_, true) }}
        {{ nav.link(activeNavLink, 'printers', '/admin/printers', 'Εκτυπωτές'|_, false, icons.printers) }}
        {{ nav.link(activeNavLink, 'printJobs', '/admin/print-jobs', 'Εκτυπώσεις'|_, true) }}
        {{ nav.link(activeNavLink, 'report', '/admin/report', 'Αναφορές'|_, false, icons.reports) }}
        {{ nav.link(activeNavLink, 'languages', '/admin/languages', 'Γλώσσες'|_, false, icons.languages) }}

        <div class="bo-sidebar__group">{{ 'Περισσότερα'|_ }}</div>
        {{ nav.link(activeNavLink, 'dashboard', '/admin/', 'Επισκόπηση'|_, true) }}
        {{ nav.link(activeNavLink, 'orders', '/admin/orders', 'Παραγγελίες'|_, true) }}
        {{ nav.link(activeNavLink, 'invoices', '/admin/invoices', 'Τιμολόγια'|_, true) }}
        {{ nav.link(activeNavLink, 'supply-aliases', '/admin/supply-aliases', 'Ψευδώνυμα προμηθειών'|_, true) }}
        {{ nav.link(activeNavLink, 'scans', '/admin/scans', 'Ωράρια'|_, true) }}
        {{ nav.link(activeNavLink, 'work-schedule', '/admin/work-schedule', 'Πρόγραμμα εργασίας'|_, true) }}
        {{ nav.link(activeNavLink, 'predict', '/admin/predict', 'Πρόβλεψη'|_, true) }}
    </nav>

    <div class="bo-sidebar__user">
        <span class="bo-sidebar__user-meta">
            <span class="bo-sidebar__user-name">{{ currentUser ? currentUser.getFullName : 'Διαχειριστής'|_ }}</span>
            <span class="bo-sidebar__user-role">{{ currentUser and currentUser.getRoles|length ? currentUser.getRoles[0].getLabel : 'Διαχειριστής'|_ }}</span>
        </span>
        <a class="bo-sidebar__logout" href="/logout" title="{{ 'Αποσύνδεση'|_ }}" aria-label="{{ 'Αποσύνδεση'|_ }}">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10 4H5v16h5M14 8l4 4-4 4M18 12H9"></path></svg>
        </a>
    </div>
</aside>
```

- [ ] **Step 4: Create the new skeleton**

`src/templates/admin/bo_skeleton.twig`:
```twig
{# New back-office pages. Expects: section, pageTitle, activeNavLink, props #}
{% set shellAssets = vite_asset('src/admin/shell.js') %}
{% set sectionAssets = vite_asset('src/admin/sections/' ~ section ~ '/main.js') %}
<!doctype html>
<html lang="el">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ pageTitle }} | {{ siteName }}</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Bricolage+Grotesque:opsz,wght@12..96,600;12..96,700&family=DM+Sans:opsz,wght@9..40,400;9..40,500;9..40,700&family=DM+Mono:wght@400;500&display=swap" rel="stylesheet">
    {% for css in shellAssets.css %}<link rel="stylesheet" href="{{ css }}">
    {% endfor %}
    {% for css in sectionAssets.css %}<link rel="stylesheet" href="{{ css }}">
    {% endfor %}
</head>
<body class="bo-body">
<div class="bo-shell">
    {% include 'admin/partials/bo_shell.twig' %}
    <main class="bo-main" id="bo-app" data-props="{{ props|json_encode(constant('JSON_UNESCAPED_UNICODE'))|e('html_attr') }}"></main>
</div>
<script type="module" src="{{ shellAssets.js }}"></script>
<script type="module" src="{{ sectionAssets.js }}"></script>
</body>
</html>
```

- [ ] **Step 5: Rework the legacy skeleton**

In `src/templates/admin/skeleton.twig`:

Replace the `<head>` contents from the Google Fonts `<link href=...>` line through `<link href="/assets/admin/css/dashboard.css" rel="stylesheet">` with:
```twig
    {% set shellAssets = vite_asset('src/admin/shell.js') %}
    <link href="https://fonts.googleapis.com/css2?family=Bricolage+Grotesque:opsz,wght@12..96,600;12..96,700&family=DM+Sans:opsz,wght@9..40,400;9..40,500;9..40,700&family=DM+Mono:wght@400;500&display=swap" rel="stylesheet">
    {% for css in shellAssets.css %}<link rel="stylesheet" href="{{ css }}">
    {% endfor %}
    <link
        href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
        rel="stylesheet"
        integrity="sha384-QWTKZyjpPEjISv5WaRU9OFeRpok6YctnYmDr5pNlyT2bRjXh0JMhjY6hW+ALEwIH"
        crossorigin="anonymous"
    >
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.13.1/font/bootstrap-icons.min.css">
    <link href="/assets/admin/css/dashboard.css" rel="stylesheet">
```

Replace everything from `<body>` through the closing `</div>` of `admin-shell` (i.e. the `navlink` macro, the `<aside class="admin-sidebar">`, and `<div class="admin-main">…</div>`) with:
```twig
<body class="bo-body">
<div class="bo-shell">
    {% include 'admin/partials/bo_shell.twig' %}
    <main class="bo-main">
        <div class="admin-content">
            {% block content %}{% endblock %}
        </div>
    </main>
</div>
```
Keep the `{% block javascript %}` exactly as it is, and add as the last line before `</body>`:
```twig
<script type="module" src="{{ shellAssets.js }}"></script>
```

- [ ] **Step 6: Retarget `dashboard.css`**

Replace the `:root { … }` block with:
```css
:root {
  --bg: #F5F4F0;
  --sidebar: #17191C;
  --surface: #FFFFFF;
  --ink: #17191C;
  --ink-2: #17191C;
  --muted: #5B5E63;
  --muted-2: #5B5E63;
  --muted-3: #8A8C8F;
  --accent: #1E6B4E;
  --accent-ink: #FFFFFF;
  --accent-deep: #14503A;
  --border: #E3E1DA;
  --line: #ECEAE4;
  --serif: 'Bricolage Grotesque', system-ui, sans-serif;
  --sans: 'DM Sans', system-ui, -apple-system, sans-serif;
  --mono: 'DM Mono', ui-monospace, monospace;
}
```
Delete the whole `/* ============ Shell ============ */` section (from `.admin-shell {` through the `@media (max-width: 767.98px) { … }` block inclusive) and replace it with:
```css
/* ============ Legacy page content area (shell comes from bo_shell.twig) ============ */
.admin-content { flex: 1; padding: 22px 26px 48px; min-width: 0; }
@media (max-width: 899.98px) { .admin-content { padding: 18px 16px 40px; } }
```
In the Bootstrap re-skin section, change the hover colours that reference the old amber: `.btn-primary:hover … { background: #d4922f …}` → `#14503A`, `.form-control:focus … box-shadow: 0 0 0 0.2rem rgba(226,162,58,0.18)` → `rgba(30,107,78,0.18)` (same for `.form-check-input:focus`), and `.btn-secondary` colours to `background: #F0EEE8; border-color: #E3E1DA;` with hover `#E9E7E0`. Also change `.card { border-radius: 15px }` to `16px`.

- [ ] **Step 7: Run the render tests**

Run: `cd frontend && npm run build && cd .. && ddev exec vendor/bin/phpunit tests/Functional/AdminShellRenderTest.php`
Expected: `OK (2 tests)`.

- [ ] **Step 8: Manual check (Review Focus 5)**

Start `ddev start` if needed, log in, and open `/admin/menus`, `/admin/supplies/update?id=<any>`, `/admin/work-schedule` at desktop width and at 390px wide (browser devtools). Expected: dark sidebar on the left (top bar with burger on phone; burger opens the nav), page content still styled by Bootstrap with green accent, no horizontal scrollbar. Note anything broken and fix it in `dashboard.css` before committing.

- [ ] **Step 9: Commit**

```bash
git add src/templates/admin/partials/bo_shell.twig src/templates/admin/bo_skeleton.twig src/templates/admin/skeleton.twig public/assets/admin/css/dashboard.css tests/Functional/AdminShellRenderTest.php
git commit -m "feat(admin): shared dark shell, new bo_skeleton, legacy skeleton retargeted to design tokens

Co-Authored-By: Claude Fable 5.1 <noreply@anthropic.com>"
```

---

### Task 5: JSON response helper and middleware fix

**Files:**
- Create: `src/Application/Http/JsonResponse.php`, `tests/Unit/JsonResponseTest.php`, `tests/Unit/AuthenticationMiddlewareTest.php`, `tests/Unit/AuthorizationMiddlewareTest.php`
- Modify: `src/Middleware/Authentication.php`, `src/Middleware/Authorization.php`, `public/index.php:25`

**Interfaces:**
- Produces: `Application\Http\JsonResponse::ok(Response $r, ?array $data, int $status = 200): Response`, `JsonResponse::error(Response $r, int $status, string $code, string $message, array $fields = []): Response`, `JsonResponse::isApiRequest(Request $r): bool`.

- [ ] **Step 1: Write the failing tests**

`tests/Unit/JsonResponseTest.php`:
```php
<?php

declare(strict_types=1);

namespace Tests\Unit;

use Application\Http\JsonResponse;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

final class JsonResponseTest extends TestCase
{
    public function test_ok_writes_json_with_unescaped_unicode(): void
    {
        $response = JsonResponse::ok(new Response(), ['table' => ['name' => 'Τραπέζι 1']], 201);

        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame('application/json', $response->getHeaderLine('Content-Type'));
        $this->assertSame('{"table":{"name":"Τραπέζι 1"}}', (string) $response->getBody());
    }

    public function test_ok_with_204_has_empty_body(): void
    {
        $response = JsonResponse::ok(new Response(), null, 204);
        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame('', (string) $response->getBody());
    }

    public function test_error_shape_with_and_without_fields(): void
    {
        $plain = JsonResponse::error(new Response(), 404, 'not_found', 'Δεν βρέθηκε');
        $this->assertSame(404, $plain->getStatusCode());
        $this->assertSame(['error' => ['code' => 'not_found', 'message' => 'Δεν βρέθηκε']], json_decode((string) $plain->getBody(), true));

        $fields = JsonResponse::error(new Response(), 422, 'validation', 'Μη έγκυρα στοιχεία', ['name' => 'Υποχρεωτικό']);
        $this->assertSame(
            ['error' => ['code' => 'validation', 'message' => 'Μη έγκυρα στοιχεία', 'fields' => ['name' => 'Υποχρεωτικό']]],
            json_decode((string) $fields->getBody(), true)
        );
    }

    public function test_is_api_request_matches_prefix_only(): void
    {
        $factory = new ServerRequestFactory();
        $this->assertTrue(JsonResponse::isApiRequest($factory->createServerRequest('GET', '/admin/api/tables')));
        $this->assertFalse(JsonResponse::isApiRequest($factory->createServerRequest('GET', '/admin/tables')));
        $this->assertFalse(JsonResponse::isApiRequest($factory->createServerRequest('GET', '/api/graph-ql')));
    }
}
```

`tests/Unit/AuthenticationMiddlewareTest.php`:
```php
<?php

declare(strict_types=1);

namespace Tests\Unit;

use Middleware\Authentication;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

final class RecordingHandler implements RequestHandlerInterface
{
    public bool $called = false;

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->called = true;
        $response = new Response();
        $response->getBody()->write('handled');
        return $response;
    }
}

final class AuthenticationMiddlewareTest extends TestCase
{
    protected function tearDown(): void
    {
        $_SESSION = [];
    }

    public function test_anonymous_page_request_redirects_without_running_handler(): void
    {
        $handler = new RecordingHandler();
        $response = (new Authentication())->process((new ServerRequestFactory())->createServerRequest('GET', '/admin/tables'), $handler);

        $this->assertFalse($handler->called);
        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/login', $response->getHeaderLine('Location'));
    }

    public function test_anonymous_api_request_gets_401_json(): void
    {
        $handler = new RecordingHandler();
        $response = (new Authentication())->process((new ServerRequestFactory())->createServerRequest('GET', '/admin/api/tables'), $handler);

        $this->assertFalse($handler->called);
        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame('unauthenticated', json_decode((string) $response->getBody(), true)['error']['code']);
    }

    public function test_logged_in_request_runs_handler(): void
    {
        $_SESSION['user'] = new \stdClass();
        $handler = new RecordingHandler();
        $response = (new Authentication())->process((new ServerRequestFactory())->createServerRequest('GET', '/admin/api/tables'), $handler);

        $this->assertTrue($handler->called);
        $this->assertSame('handled', (string) $response->getBody());
    }
}
```

`tests/Unit/AuthorizationMiddlewareTest.php`:
```php
<?php

declare(strict_types=1);

namespace Tests\Unit;

use Domain\Entities\Role;
use Domain\Entities\User;
use Domain\Entities\UserPermission;
use Domain\Repositories\UserPermissionsRepository;
use Middleware\Authorization;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

final class AuthorizationMiddlewareTest extends TestCase
{
    protected function tearDown(): void
    {
        $_SESSION = [];
    }

    private function middleware(array $permissions): Authorization
    {
        $repo = $this->createMock(UserPermissionsRepository::class);
        $repo->method('findAll')->willReturn(array_map(function (array $p) {
            $perm = $this->createMock(UserPermission::class);
            $perm->method('getPath')->willReturn($p[0]);
            $perm->method('getAllowedRoles')->willReturn($p[1]);
            return $perm;
        }, $permissions));
        return new Authorization($repo);
    }

    private function login(array $roleNames): void
    {
        $roles = array_map(function (string $name) {
            $role = $this->createMock(Role::class);
            $role->method('getName')->willReturn($name);
            return $role;
        }, $roleNames);
        $user = $this->createMock(User::class);
        $user->method('getRoles')->willReturn($roles);
        $_SESSION['user'] = $user;
    }

    public function test_denied_page_request_redirects_without_running_handler(): void
    {
        $this->login(['waiter']);
        $handler = new RecordingHandler();
        $response = $this->middleware([['admin/tables', ['manager']]])
            ->process((new ServerRequestFactory())->createServerRequest('GET', '/admin/tables'), $handler);

        $this->assertFalse($handler->called);
        $this->assertSame(302, $response->getStatusCode());
    }

    public function test_denied_api_request_gets_403_json(): void
    {
        $this->login(['waiter']);
        $handler = new RecordingHandler();
        $response = $this->middleware([['admin/api/tables', ['manager']]])
            ->process((new ServerRequestFactory())->createServerRequest('PUT', '/admin/api/tables/3'), $handler);

        $this->assertFalse($handler->called);
        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('forbidden', json_decode((string) $response->getBody(), true)['error']['code']);
    }

    public function test_allowed_role_and_webmaster_run_handler(): void
    {
        $this->login(['manager']);
        $handler = new RecordingHandler();
        $this->middleware([['admin/api/tables', ['manager']]])
            ->process((new ServerRequestFactory())->createServerRequest('GET', '/admin/api/tables'), $handler);
        $this->assertTrue($handler->called);

        $this->login(['webmaster']);
        $handler = new RecordingHandler();
        $this->middleware([])->process((new ServerRequestFactory())->createServerRequest('GET', '/admin/api/tables'), $handler);
        $this->assertTrue($handler->called);
    }

    public function test_anonymous_request_is_denied_without_running_handler(): void
    {
        $handler = new RecordingHandler();
        $response = $this->middleware([])->process((new ServerRequestFactory())->createServerRequest('GET', '/admin/api/tables'), $handler);
        $this->assertFalse($handler->called);
        $this->assertSame(401, $response->getStatusCode());
    }
}
```

- [ ] **Step 2: Run to verify failure**

Run: `ddev exec vendor/bin/phpunit tests/Unit/JsonResponseTest.php tests/Unit/AuthenticationMiddlewareTest.php tests/Unit/AuthorizationMiddlewareTest.php`
Expected: `JsonResponse` class not found; the "without running handler" tests fail with `called` being true.

- [ ] **Step 3: Implement `JsonResponse`**

`src/Application/Http/JsonResponse.php`:
```php
<?php

declare(strict_types=1);

namespace Application\Http;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/** Helpers for the /admin/api JSON endpoints. One body shape for every error. */
final class JsonResponse
{
    public const API_PREFIX = '/admin/api/';

    public static function ok(Response $response, ?array $data, int $status = 200): Response
    {
        if ($status === 204) {
            return $response->withStatus(204);
        }

        $response->getBody()->write(self::encode($data ?? []));

        return $response->withHeader('Content-Type', 'application/json')->withStatus($status);
    }

    public static function error(Response $response, int $status, string $code, string $message, array $fields = []): Response
    {
        $error = ['code' => $code, 'message' => $message];
        if ($fields !== []) {
            $error['fields'] = $fields;
        }

        $response->getBody()->write(self::encode(['error' => $error]));

        return $response->withHeader('Content-Type', 'application/json')->withStatus($status);
    }

    public static function isApiRequest(Request $request): bool
    {
        return str_starts_with($request->getUri()->getPath(), self::API_PREFIX);
    }

    private static function encode(array $data): string
    {
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
```

- [ ] **Step 4: Fix `Authentication`**

Replace the `process` method in `src/Middleware/Authentication.php` with:
```php
    public function process(Request $request, RequestHandler $handler): Response
    {
        if (!isset($_SESSION['user'])) {
            return self::deny($request);
        }

        return $handler->handle($request);
    }

    public static function deny(Request $request): Response
    {
        if (JsonResponse::isApiRequest($request)) {
            return JsonResponse::error(new Response(), 401, 'unauthenticated', 'Απαιτείται σύνδεση');
        }

        return (new Response())->withHeader('Location', '/login')->withStatus(302);
    }
```
and add `use Application\Http\JsonResponse;` to the imports.

- [ ] **Step 5: Fix `Authorization`**

Replace the `process` method in `src/Middleware/Authorization.php` with:
```php
    public function process(Request $request, RequestHandler $handler): Response
    {
        $user = $_SESSION['user'] ?? null;

        if ($user == null) {
            return Authentication::deny($request);
        }

        $userRoleNames = array_map(fn($r) => $r->getName(), $user->getRoles());

        if (in_array('webmaster', $userRoleNames)) {
            return $handler->handle($request);
        }

        $permissions = $this->userPermissionsRepository->findAll();
        foreach ($permissions as $permission) {
            $path = str_replace('/', '\/', $permission->getPath());
            $path = sprintf("/%s/", $path);
            if (preg_match($path, $request->getUri()->getPath())) {
                if (count(array_intersect($permission->getAllowedRoles(), $userRoleNames)) > 0) {
                    return $handler->handle($request);
                }
            }
        }

        if (JsonResponse::isApiRequest($request)) {
            return JsonResponse::error(new Response(), 403, 'forbidden', 'Δεν έχετε δικαίωμα για αυτή την ενέργεια');
        }

        return (new Response())->withHeader('Location', '/login')->withStatus(302);
    }
```
and add `use Application\Http\JsonResponse;` to the imports.

- [ ] **Step 6: Enable body parsing**

In `public/index.php`, directly after `$app->addRoutingMiddleware();` add:
```php
$app->addBodyParsingMiddleware();
```

- [ ] **Step 7: Run the tests**

Run: `ddev exec vendor/bin/phpunit --testsuite unit`
Expected: all green, including the three new files.

- [ ] **Step 8: Commit**

```bash
git add src/Application/Http/JsonResponse.php src/Middleware/Authentication.php src/Middleware/Authorization.php public/index.php tests/Unit/JsonResponseTest.php tests/Unit/AuthenticationMiddlewareTest.php tests/Unit/AuthorizationMiddlewareTest.php
git commit -m "fix(admin): deny unauthenticated/unauthorized requests before running the action; JSON errors under /admin/api

Co-Authored-By: Claude Fable 5.1 <noreply@anthropic.com>"
```

---

### Task 6: Tables JSON API

**Files:**
- Create: `src/Application/Serializers/TableSerializer.php`, `src/Application/Actions/Admin/Api/Tables/ListTables.php`, `CreateTable.php`, `UpdateTable.php`, `DeleteTable.php`, `SortTables.php` (same folder), `tests/Functional/TablesApiTest.php`
- Modify: `src/Domain/Repositories/TablesRepository.php`, `app/routes.php` (imports + admin group)

**Interfaces:**
- Consumes: `JsonResponse` (Task 5), `TablesRepository::persist/delete`.
- Produces: routes `GET /admin/api/tables`, `POST /admin/api/tables`, `PUT /admin/api/tables/order`, `PUT /admin/api/tables/{id}`, `DELETE /admin/api/tables/{id}`; `TableSerializer::toArray(Table): array{id:int,name:string,isActive:bool,position:int}`; `TablesRepository::nextPosition(): int`, `TablesRepository::findAllOrdered(): Table[]`.

- [ ] **Step 1: Write the failing functional tests**

`tests/Functional/TablesApiTest.php`:
```php
<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\Admin\Api\Tables\CreateTable;
use Application\Actions\Admin\Api\Tables\DeleteTable;
use Application\Actions\Admin\Api\Tables\ListTables;
use Application\Actions\Admin\Api\Tables\SortTables;
use Application\Actions\Admin\Api\Tables\UpdateTable;
use Domain\Entities\Table;
use Domain\Repositories\OrdersRepository;
use Domain\Repositories\TablesRepository;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Tests\Support\DatabaseTestCase;

final class TablesApiTest extends DatabaseTestCase
{
    private TablesRepository $tables;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tables = $this->container->get(TablesRepository::class);
    }

    private function call(string $actionClass, string $method, string $path, ?array $body = null, array $args = []): ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest($method, $path);
        if ($body !== null) {
            $request = $request->withParsedBody($body);
        }
        return $this->container->get($actionClass)($request, new Response(), $args);
    }

    private function json(ResponseInterface $response): array
    {
        return json_decode((string) $response->getBody(), true) ?? [];
    }

    private function makeTable(string $name, bool $active = true): Table
    {
        $table = new Table();
        $table->setName($name);
        $table->setIsActive($active);
        $table->setPosition($this->tables->nextPosition());
        $this->tables->persist($table);
        return $table;
    }

    private function unique(string $prefix): string
    {
        return $prefix . ' ' . bin2hex(random_bytes(3));
    }

    public function test_list_returns_tables_in_position_order(): void
    {
        $a = $this->makeTable($this->unique('ZZ'));
        $b = $this->makeTable($this->unique('AA'));

        $data = $this->json($this->call(ListTables::class, 'GET', '/admin/api/tables'));
        $names = array_column($data['tables'], 'name');
        $this->assertGreaterThan(array_search($a->getName(), $names), array_search($b->getName(), $names));
        $row = $data['tables'][array_search($a->getName(), $names)];
        $this->assertSame(['id', 'name', 'isActive', 'position'], array_keys($row));
        $this->assertIsInt($row['id']);
        $this->assertTrue($row['isActive']);
    }

    public function test_create_trims_name_and_returns_201(): void
    {
        $name = $this->unique('Νέο');
        $response = $this->call(CreateTable::class, 'POST', '/admin/api/tables', ['name' => "  {$name}  ", 'isActive' => true]);

        $this->assertSame(201, $response->getStatusCode());
        $table = $this->json($response)['table'];
        $this->assertSame($name, $table['name']);
        $this->assertTrue($table['isActive']);
        $this->assertNotNull($this->tables->find($table['id']));
    }

    public function test_create_rejects_blank_and_overlong_names(): void
    {
        $blank = $this->call(CreateTable::class, 'POST', '/admin/api/tables', ['name' => '   ']);
        $this->assertSame(422, $blank->getStatusCode());
        $this->assertSame('validation', $this->json($blank)['error']['code']);
        $this->assertArrayHasKey('name', $this->json($blank)['error']['fields']);

        $long = $this->call(CreateTable::class, 'POST', '/admin/api/tables', ['name' => str_repeat('α', 65)]);
        $this->assertSame(422, $long->getStatusCode());

        $noBody = $this->call(CreateTable::class, 'POST', '/admin/api/tables', null);
        $this->assertSame(400, $noBody->getStatusCode());
        $this->assertSame('bad_request', $this->json($noBody)['error']['code']);
    }

    public function test_create_duplicate_name_is_409_with_field(): void
    {
        $existing = $this->makeTable($this->unique('Dup'));
        $response = $this->call(CreateTable::class, 'POST', '/admin/api/tables', ['name' => $existing->getName()]);

        $this->assertSame(409, $response->getStatusCode());
        $error = $this->json($response)['error'];
        $this->assertSame('conflict', $error['code']);
        $this->assertArrayHasKey('name', $error['fields']);
    }

    public function test_update_changes_name_and_active_flag(): void
    {
        $table = $this->makeTable($this->unique('Upd'));
        $newName = $this->unique('Upd2');

        $response = $this->call(UpdateTable::class, 'PUT', '/admin/api/tables/' . $table->getId(), ['name' => $newName, 'isActive' => false], ['id' => (string) $table->getId()]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($newName, $this->json($response)['table']['name']);
        $this->assertFalse($this->json($response)['table']['isActive']);

        $only = $this->call(UpdateTable::class, 'PUT', '/admin/api/tables/' . $table->getId(), ['isActive' => true], ['id' => (string) $table->getId()]);
        $this->assertSame($newName, $this->json($only)['table']['name']);
        $this->assertTrue($this->json($only)['table']['isActive']);
    }

    public function test_update_unknown_id_is_404_and_duplicate_is_409(): void
    {
        $missing = $this->call(UpdateTable::class, 'PUT', '/admin/api/tables/999999', ['name' => 'x'], ['id' => '999999']);
        $this->assertSame(404, $missing->getStatusCode());

        $a = $this->makeTable($this->unique('A'));
        $b = $this->makeTable($this->unique('B'));
        $dup = $this->call(UpdateTable::class, 'PUT', '/admin/api/tables/' . $b->getId(), ['name' => $a->getName()], ['id' => (string) $b->getId()]);
        $this->assertSame(409, $dup->getStatusCode());
    }

    public function test_delete_returns_204_and_removes_row(): void
    {
        $table = $this->makeTable($this->unique('Del'));
        $id = $table->getId();

        $response = $this->call(DeleteTable::class, 'DELETE', '/admin/api/tables/' . $id, null, ['id' => (string) $id]);

        $this->assertSame(204, $response->getStatusCode());
        $this->em->clear();
        $this->assertNull($this->tables->find($id));
    }

    public function test_delete_table_with_orders_is_409(): void
    {
        $orders = $this->container->get(OrdersRepository::class);
        $order = $orders->findOneBy([]);
        if ($order === null || $order->getTable() === null) {
            $this->markTestSkipped('Need an order with a table.');
        }
        $id = $order->getTable()->getId();

        $response = $this->call(DeleteTable::class, 'DELETE', '/admin/api/tables/' . $id, null, ['id' => (string) $id]);

        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame('conflict', $this->json($response)['error']['code']);
        $this->assertNotNull($this->tables->find($id));
    }

    public function test_sort_rewrites_positions_and_appends_unlisted_tables(): void
    {
        $a = $this->makeTable($this->unique('S1'));
        $b = $this->makeTable($this->unique('S2'));
        $c = $this->makeTable($this->unique('S3'));

        // Reverse b and a, leave c out, add an unknown id.
        $response = $this->call(SortTables::class, 'PUT', '/admin/api/tables/order', ['ids' => [$b->getId(), 999999, $a->getId()]]);
        $this->assertSame(204, $response->getStatusCode());

        $ordered = array_values(array_filter(
            $this->tables->findAllOrdered(),
            fn(Table $t) => in_array($t->getId(), [$a->getId(), $b->getId(), $c->getId()], true)
        ));
        $this->assertSame([$b->getId(), $a->getId(), $c->getId()], array_map(fn(Table $t) => $t->getId(), $ordered));
        $this->assertSame(1, $this->tables->findAllOrdered()[0]->getPosition());
    }

    public function test_sort_rejects_non_array_body(): void
    {
        $response = $this->call(SortTables::class, 'PUT', '/admin/api/tables/order', ['ids' => 'nope']);
        $this->assertSame(400, $response->getStatusCode());
    }
}
```

- [ ] **Step 2: Run to verify failure**

Run: `ddev exec vendor/bin/phpunit tests/Functional/TablesApiTest.php`
Expected: errors, classes not found.

- [ ] **Step 3: Extend the repository**

Add to `src/Domain/Repositories/TablesRepository.php`:
```php
	/** @return Table[] ordered by position, then id */
	public function findAllOrdered(): array
	{
		return $this->findBy([], ['position' => 'asc', 'id' => 'asc']);
	}

	public function nextPosition(): int
	{
		$max = $this->getEntityManager()->createQueryBuilder()
			->select('MAX(t.position)')
			->from(Table::class, 't')
			->getQuery()
			->getSingleScalarResult();

		return ((int) $max) + 1;
	}

	public function existsWithName(string $name, ?int $exceptId = null): bool
	{
		$qb = $this->getEntityManager()->createQueryBuilder()
			->select('COUNT(t.id)')
			->from(Table::class, 't')
			->where('LOWER(t.name) = LOWER(:name)')
			->setParameter('name', $name);
		if ($exceptId !== null) {
			$qb->andWhere('t.id <> :id')->setParameter('id', $exceptId);
		}

		return ((int) $qb->getQuery()->getSingleScalarResult()) > 0;
	}
```

- [ ] **Step 4: Write the serializer**

`src/Application/Serializers/TableSerializer.php`:
```php
<?php

declare(strict_types=1);

namespace Application\Serializers;

use Domain\Entities\Table;

final class TableSerializer
{
    /** @return array{id:int,name:string,isActive:bool,position:int} */
    public static function toArray(Table $table): array
    {
        return [
            'id' => (int) $table->getId(),
            'name' => $table->getName(),
            'isActive' => $table->getIsActive(),
            'position' => $table->getPosition(),
        ];
    }

    /** @param Table[] $tables */
    public static function collection(array $tables): array
    {
        return array_map([self::class, 'toArray'], array_values($tables));
    }
}
```

- [ ] **Step 5: Write the five actions**

`src/Application/Actions/Admin/Api/Tables/ListTables.php`:
```php
<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Tables;

use Application\Http\JsonResponse;
use Application\Serializers\TableSerializer;
use Domain\Repositories\TablesRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class ListTables
{
    public function __construct(private TablesRepository $tables)
    {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        return JsonResponse::ok($response, ['tables' => TableSerializer::collection($this->tables->findAllOrdered())]);
    }
}
```

`src/Application/Actions/Admin/Api/Tables/TableInput.php` (shared validation, same folder):
```php
<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Tables;

final class TableInput
{
    public const NAME_MAX = 64;

    /** @return array{name?: string, isActive?: bool, errors: array<string,string>} */
    public static function parse(array $body): array
    {
        $out = ['errors' => []];

        if (array_key_exists('name', $body)) {
            $name = trim((string) $body['name']);
            if ($name === '') {
                $out['errors']['name'] = 'Δώστε ένα όνομα στο τραπέζι';
            } elseif (mb_strlen($name) > self::NAME_MAX) {
                $out['errors']['name'] = sprintf('Το όνομα δεν μπορεί να ξεπερνά τους %d χαρακτήρες', self::NAME_MAX);
            } else {
                $out['name'] = $name;
            }
        }

        if (array_key_exists('isActive', $body)) {
            $out['isActive'] = filter_var($body['isActive'], FILTER_VALIDATE_BOOLEAN);
        }

        return $out;
    }

    public static function duplicateMessage(): string
    {
        return 'Υπάρχει ήδη τραπέζι με αυτό το όνομα';
    }

    public static function clearCache(): void
    {
        if (function_exists('apcu_clear_cache')) {
            apcu_clear_cache();
        }
    }
}
```

`src/Application/Actions/Admin/Api/Tables/CreateTable.php`:
```php
<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Tables;

use Application\Http\JsonResponse;
use Application\Serializers\TableSerializer;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Domain\Entities\Table;
use Domain\Repositories\TablesRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class CreateTable
{
    public function __construct(private TablesRepository $tables)
    {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return JsonResponse::error($response, 400, 'bad_request', 'Αναμενόταν JSON σώμα');
        }

        $input = TableInput::parse($body + ['name' => $body['name'] ?? '']);
        if ($input['errors'] !== []) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', $input['errors']);
        }

        if ($this->tables->existsWithName($input['name'])) {
            return JsonResponse::error($response, 409, 'conflict', TableInput::duplicateMessage(), ['name' => TableInput::duplicateMessage()]);
        }

        $table = new Table();
        $table->setName($input['name']);
        $table->setIsActive($input['isActive'] ?? true);
        $table->setPosition($this->tables->nextPosition());

        try {
            $this->tables->persist($table);
        } catch (UniqueConstraintViolationException) {
            return JsonResponse::error($response, 409, 'conflict', TableInput::duplicateMessage(), ['name' => TableInput::duplicateMessage()]);
        }

        TableInput::clearCache();

        return JsonResponse::ok($response, ['table' => TableSerializer::toArray($table)], 201);
    }
}
```

`src/Application/Actions/Admin/Api/Tables/UpdateTable.php`:
```php
<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Tables;

use Application\Http\JsonResponse;
use Application\Serializers\TableSerializer;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Domain\Repositories\TablesRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class UpdateTable
{
    public function __construct(private TablesRepository $tables)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $table = $this->tables->find((int) ($args['id'] ?? 0));
        if ($table === null) {
            return JsonResponse::error($response, 404, 'not_found', 'Το τραπέζι δεν βρέθηκε');
        }

        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return JsonResponse::error($response, 400, 'bad_request', 'Αναμενόταν JSON σώμα');
        }

        $input = TableInput::parse($body);
        if ($input['errors'] !== []) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', $input['errors']);
        }

        if (isset($input['name'])) {
            if ($this->tables->existsWithName($input['name'], (int) $table->getId())) {
                return JsonResponse::error($response, 409, 'conflict', TableInput::duplicateMessage(), ['name' => TableInput::duplicateMessage()]);
            }
            $table->setName($input['name']);
        }
        if (isset($input['isActive'])) {
            $table->setIsActive($input['isActive']);
        }

        try {
            $this->tables->persist($table);
        } catch (UniqueConstraintViolationException) {
            return JsonResponse::error($response, 409, 'conflict', TableInput::duplicateMessage(), ['name' => TableInput::duplicateMessage()]);
        }

        TableInput::clearCache();

        return JsonResponse::ok($response, ['table' => TableSerializer::toArray($table)]);
    }
}
```

`src/Application/Actions/Admin/Api/Tables/DeleteTable.php`:
```php
<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Tables;

use Application\Http\JsonResponse;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Domain\Repositories\OrdersRepository;
use Domain\Repositories\TablesRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class DeleteTable
{
    private const IN_USE = 'Το τραπέζι χρησιμοποιείται σε παραγγελίες και δεν μπορεί να διαγραφεί';

    public function __construct(
        private TablesRepository $tables,
        private OrdersRepository $orders
    ) {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $table = $this->tables->find((int) ($args['id'] ?? 0));
        if ($table === null) {
            return JsonResponse::error($response, 404, 'not_found', 'Το τραπέζι δεν βρέθηκε');
        }

        if ($this->orders->count(['table' => $table]) > 0) {
            return JsonResponse::error($response, 409, 'conflict', self::IN_USE);
        }

        try {
            $this->tables->delete($table);
        } catch (ForeignKeyConstraintViolationException) {
            return JsonResponse::error($response, 409, 'conflict', self::IN_USE);
        }

        TableInput::clearCache();

        return JsonResponse::ok($response, null, 204);
    }
}
```

`src/Application/Actions/Admin/Api/Tables/SortTables.php`:
```php
<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Tables;

use Application\Http\JsonResponse;
use Domain\Repositories\TablesRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class SortTables
{
    public function __construct(private TablesRepository $tables)
    {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody();
        if (!is_array($body) || !isset($body['ids']) || !is_array($body['ids'])) {
            return JsonResponse::error($response, 400, 'bad_request', 'Αναμενόταν λίστα ids');
        }

        $wanted = array_values(array_unique(array_map('intval', $body['ids'])));
        $byId = [];
        foreach ($this->tables->findAllOrdered() as $table) {
            $byId[(int) $table->getId()] = $table;
        }

        $ordered = [];
        foreach ($wanted as $id) {
            if (isset($byId[$id])) {
                $ordered[] = $byId[$id];
                unset($byId[$id]);
            }
        }
        // Tables not in the request keep their relative order after the listed ones.
        foreach ($byId as $table) {
            $ordered[] = $table;
        }

        $position = 1;
        foreach ($ordered as $table) {
            $table->setPosition($position++);
        }
        $this->tables->persist($ordered[0] ?? null);

        TableInput::clearCache();

        return JsonResponse::ok($response, null, 204);
    }
}
```
`persist(null)` would fail the type hint, so change `TablesRepository::persist` to accept `?Table $table = null` and call `flush()` regardless; this flushes every managed entity:
```php
	public function persist(?Table $table = null)
	{
		if ($table !== null) {
			$this->getEntityManager()->persist($table);
		}
	   	$this->getEntityManager()->flush();
	}
```

- [ ] **Step 6: Register the routes**

In `app/routes.php` add to the imports:
```php
use Application\Actions\Admin\Api\Tables\ListTables as ApiListTables;
use Application\Actions\Admin\Api\Tables\CreateTable as ApiCreateTable;
use Application\Actions\Admin\Api\Tables\UpdateTable as ApiUpdateTable;
use Application\Actions\Admin\Api\Tables\DeleteTable as ApiDeleteTable;
use Application\Actions\Admin\Api\Tables\SortTables as ApiSortTables;
```
Inside the `/admin` group, directly after the existing `$group->post('/tables/sort', SortTables::class);` line add:
```php
        // JSON API — Tables (fixed sub-paths before {id} patterns)
        $group->get('/api/tables', ApiListTables::class);
        $group->post('/api/tables', ApiCreateTable::class);
        $group->put('/api/tables/order', ApiSortTables::class);
        $group->put('/api/tables/{id:[0-9]+}', ApiUpdateTable::class);
        $group->delete('/api/tables/{id:[0-9]+}', ApiDeleteTable::class);
```

- [ ] **Step 7: Run the tests**

Run: `ddev exec vendor/bin/phpunit tests/Functional/TablesApiTest.php`
Expected: `OK` (one test may be marked skipped if the dev database has no orders).

- [ ] **Step 8: Smoke the real HTTP route**

Log in to the DDEV site in a browser, then in its devtools console run:
```js
fetch('/admin/api/tables', {headers: {Accept: 'application/json'}}).then(r => r.json()).then(console.log)
```
Expected: `{tables: [...]}`. Then in a private window (not logged in): `fetch('https://sop.ddev.site/admin/api/tables')` → status 401 with the JSON error body.

- [ ] **Step 9: Commit**

```bash
git add src/Application/Serializers/TableSerializer.php src/Application/Actions/Admin/Api src/Domain/Repositories/TablesRepository.php app/routes.php tests/Functional/TablesApiTest.php
git commit -m "feat(admin): JSON API for tables under /admin/api/tables

Co-Authored-By: Claude Fable 5.1 <noreply@anthropic.com>"
```

---

### Task 7: Permission rows for the Tables API

**Files:**
- Create: `migrations/add_api_permissions_for_tables.php`

**Interfaces:**
- Produces: a `user_permissions` row with path `admin/api/tables` carrying the same `allowed_roles` as the `admin/tables` page row.

- [ ] **Step 1: Write the migration**

`migrations/add_api_permissions_for_tables.php`:
```php
#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * Grants the /admin/api/tables JSON endpoints to the same roles that may open /admin/tables.
 * Idempotent: re-running only adds roles that are missing.
 */

$envFile = __DIR__ . '/../app/.env';
if (!file_exists($envFile)) {
    die("Error: .env file not found at {$envFile}\n");
}

foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
    if (str_starts_with(trim($line), '#') || !str_contains($line, '=')) {
        continue;
    }
    [$key, $value] = explode('=', $line, 2);
    $_ENV[trim($key)] = trim($value, " \t\n\r\0\x0B\"'");
}

$dsn = sprintf('pgsql:host=%s;dbname=%s', $_ENV['DB_HOST'] ?? '', $_ENV['DB_NAME'] ?? '');

try {
    $pdo = new PDO($dsn, $_ENV['DB_USERNAME'] ?? '', $_ENV['DB_PASSWORD'] ?? '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
} catch (PDOException $e) {
    die("Connection failed: " . $e->getMessage() . "\n");
}

$pagePath = '/admin/tables';
$apiPath = 'admin/api/tables';

$pdo->beginTransaction();

try {
    // Find every permission row whose stored regex matches the page path, union their roles.
    $roles = [];
    foreach ($pdo->query('SELECT path, allowed_roles FROM user_permissions')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $regex = '/' . str_replace('/', '\/', $row['path']) . '/';
        if (@preg_match($regex, $pagePath) === 1) {
            $roles = array_merge($roles, array_filter(explode(',', (string) $row['allowed_roles'])));
        }
    }
    $roles = array_values(array_unique(array_map('trim', $roles)));

    if ($roles === []) {
        echo "No permission row matches {$pagePath}; nothing granted (webmaster always has access).\n";
        $pdo->commit();
        exit(0);
    }

    $existing = $pdo->prepare('SELECT id, allowed_roles FROM user_permissions WHERE path = :path');
    $existing->execute(['path' => $apiPath]);
    $row = $existing->fetch(PDO::FETCH_ASSOC);

    if ($row) {
        $merged = array_values(array_unique(array_merge(array_filter(explode(',', (string) $row['allowed_roles'])), $roles)));
        $pdo->prepare('UPDATE user_permissions SET allowed_roles = :roles WHERE id = :id')
            ->execute(['roles' => implode(',', $merged), 'id' => $row['id']]);
        echo "Updated '{$apiPath}' with roles: " . implode(', ', $merged) . "\n";
    } else {
        $pdo->prepare('INSERT INTO user_permissions (path, allowed_roles) VALUES (:path, :roles)')
            ->execute(['path' => $apiPath, 'roles' => implode(',', $roles)]);
        echo "Inserted '{$apiPath}' with roles: " . implode(', ', $roles) . "\n";
    }

    $pdo->commit();
    echo "Migration completed successfully.\n";
} catch (PDOException $e) {
    $pdo->rollBack();
    die("Migration failed, rolled back. Error: " . $e->getMessage() . "\n");
}
```

- [ ] **Step 2: Run it twice**

Run: `ddev exec php migrations/add_api_permissions_for_tables.php && ddev exec php migrations/add_api_permissions_for_tables.php`
Expected: first run prints `Inserted 'admin/api/tables' with roles: …` (or the "No permission row" notice on a database with no page rows), second run prints `Updated … ` with the same roles. Verify with `ddev psql -c "select path, allowed_roles from user_permissions where path like 'admin/api/%';"`.

- [ ] **Step 3: Commit**

```bash
git add migrations/add_api_permissions_for_tables.php
git commit -m "chore(migrations): grant /admin/api/tables to the roles allowed on /admin/tables

Co-Authored-By: Claude Fable 5.1 <noreply@anthropic.com>"
```

---

### Task 8: Front-end shared library (i18n, api, url state, toast)

**Files:**
- Create: `frontend/src/admin/messages/el.js`, `frontend/src/admin/lib/i18n.js`, `frontend/src/admin/lib/api.js`, `frontend/src/admin/lib/urlState.js`, `frontend/src/admin/lib/toast.js`, `frontend/src/admin/lib/i18n.test.js`, `frontend/src/admin/lib/api.test.js`, `frontend/src/admin/lib/urlState.test.js`, `frontend/src/admin/lib/toast.test.js`

**Interfaces:**
- Produces: `t(key, params?) → string`, `plural(key, n, params?) → string`; `api.get/post/put/delete(url, body?) → Promise<any|null>` throwing `ApiError {status, code, message, fields}`; `useUrlState(keys: string[]) → {[key]: Ref<string|null>}`; `useToast() → {message: Ref<string>, show(text, ms = 4000)}`.

- [ ] **Step 1: Write the failing tests**

`frontend/src/admin/lib/i18n.test.js`:
```js
import { describe, it, expect, vi } from 'vitest'
import { t, plural } from './i18n.js'

describe('i18n', () => {
  it('returns Greek strings and interpolates params', () => {
    expect(t('common.save')).toBe('Αποθήκευση')
    expect(t('tables.toast.saved', { name: 'Τ1' })).toBe('Αποθηκεύτηκε · Τ1')
  })
  it('returns the key and warns once for a missing key', () => {
    const warn = vi.spyOn(console, 'warn').mockImplementation(() => {})
    expect(t('nope.missing')).toBe('nope.missing')
    t('nope.missing')
    expect(warn).toHaveBeenCalledTimes(1)
    warn.mockRestore()
  })
  it('picks the plural form', () => {
    expect(plural('tables.count', 1)).toBe('1 τραπέζι')
    expect(plural('tables.count', 4)).toBe('4 τραπέζια')
  })
})
```

`frontend/src/admin/lib/api.test.js`:
```js
import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { api, ApiError } from './api.js'

function mockFetch(status, body, ok = status < 400) {
  return vi.fn().mockResolvedValue({
    ok, status,
    json: () => (body === undefined ? Promise.reject(new Error('no body')) : Promise.resolve(body)),
  })
}

describe('api', () => {
  beforeEach(() => { vi.stubGlobal('location', { assign: vi.fn() }) })
  afterEach(() => { vi.unstubAllGlobals() })

  it('sends JSON with the expected headers and returns the parsed body', async () => {
    const fetch = mockFetch(201, { table: { id: 1 } })
    vi.stubGlobal('fetch', fetch)
    const data = await api.post('/admin/api/tables', { name: 'A' })
    expect(data).toEqual({ table: { id: 1 } })
    const [url, init] = fetch.mock.calls[0]
    expect(url).toBe('/admin/api/tables')
    expect(init.method).toBe('POST')
    expect(init.credentials).toBe('same-origin')
    expect(init.headers['Content-Type']).toBe('application/json')
    expect(init.headers['X-Requested-With']).toBe('XMLHttpRequest')
    expect(init.body).toBe('{"name":"A"}')
  })

  it('returns null for 204', async () => {
    vi.stubGlobal('fetch', mockFetch(204, undefined))
    expect(await api.delete('/admin/api/tables/1')).toBeNull()
  })

  it('throws ApiError with code, message and fields from the error body', async () => {
    vi.stubGlobal('fetch', mockFetch(409, { error: { code: 'conflict', message: 'Υπάρχει ήδη', fields: { name: 'Υπάρχει ήδη' } } }))
    const err = await api.put('/admin/api/tables/1', { name: 'A' }).catch((e) => e)
    expect(err).toBeInstanceOf(ApiError)
    expect(err.status).toBe(409)
    expect(err.code).toBe('conflict')
    expect(err.message).toBe('Υπάρχει ήδη')
    expect(err.fields).toEqual({ name: 'Υπάρχει ήδη' })
  })

  it('redirects to /login on 401', async () => {
    vi.stubGlobal('fetch', mockFetch(401, { error: { code: 'unauthenticated', message: '' } }))
    await api.get('/admin/api/tables').catch(() => {})
    expect(window.location.assign).toHaveBeenCalledWith('/login')
  })

  it('wraps a network failure', async () => {
    vi.stubGlobal('fetch', vi.fn().mockRejectedValue(new TypeError('Failed to fetch')))
    const err = await api.get('/admin/api/tables').catch((e) => e)
    expect(err.code).toBe('network')
    expect(err.message).toBe('Δεν ήταν δυνατή η επικοινωνία με τον διακομιστή')
  })
})
```

`frontend/src/admin/lib/urlState.test.js`:
```js
import { describe, it, expect } from 'vitest'
import { nextTick } from 'vue'
import { useUrlState } from './urlState.js'

describe('useUrlState', () => {
  it('reads the initial value from the query string and writes changes back', async () => {
    window.history.replaceState(null, '', '/admin/tables?table=7')
    const { table } = useUrlState(['table'])
    expect(table.value).toBe('7')

    table.value = '9'
    await nextTick()
    expect(window.location.search).toBe('?table=9')

    table.value = null
    await nextTick()
    expect(window.location.search).toBe('')
  })
})
```

`frontend/src/admin/lib/toast.test.js`:
```js
import { describe, it, expect, vi } from 'vitest'
import { useToast } from './toast.js'

describe('useToast', () => {
  it('shows the last message and clears it after the delay', () => {
    vi.useFakeTimers()
    const { message, show } = useToast()
    show('Ένα')
    show('Δύο')
    expect(message.value).toBe('Δύο')
    vi.advanceTimersByTime(4000)
    expect(message.value).toBe('')
    vi.useRealTimers()
  })
})
```

- [ ] **Step 2: Run to verify failure**

Run: `cd frontend && npm test -- lib`
Expected: four files fail to import.

- [ ] **Step 3: Write the message catalogue**

`frontend/src/admin/messages/el.js`:
```js
export default {
  common: {
    save: 'Αποθήκευση',
    cancel: 'Ακύρωση',
    close: 'Κλείσιμο',
    delete: 'Διαγραφή',
    keep: 'Διατήρηση',
    ok: 'Εντάξει',
    edit: 'Επεξεργασία',
    add: 'Προσθήκη',
    search: 'Αναζήτηση',
    error: {
      network: 'Δεν ήταν δυνατή η επικοινωνία με τον διακομιστή',
      generic: 'Κάτι πήγε στραβά. Δοκιμάστε ξανά.',
    },
  },
  tables: {
    title: 'Τραπέζια',
    summary: '{n} τραπέζια · {m} κρυφά',
    count: { one: '{n} τραπέζι', other: '{n} τραπέζια' },
    add: 'Προσθήκη τραπεζιού',
    newName: 'Τραπέζι {n}',
    columns: { order: 'Σειρά', table: 'Τραπέζι', shown: 'Ορατό στους σερβιτόρους' },
    shown: 'Ορατό στους σερβιτόρους',
    shownOn: 'Ορατό',
    shownOff: 'Κρυφό',
    hiddenCaption: 'κρυφό',
    hiddenHint: 'Τα κρυφά τραπέζια παραμένουν, αλλά οι σερβιτόροι δεν μπορούν να καθίσουν πελάτες σε αυτά',
    empty: 'Δεν υπάρχουν τραπέζια ακόμη. Προσθέστε το πρώτο.',
    selectPrompt: 'Επιλέξτε ένα τραπέζι για επεξεργασία',
    selectedTitle: 'Τραπέζι',
    name: 'Όνομα',
    moveUp: 'Μετακίνηση πάνω',
    moveDown: 'Μετακίνηση κάτω',
    deselect: 'Κλείσιμο',
    confirmDelete: {
      title: 'Διαγραφή «{name}»;',
      hint: 'Αφαιρείται και από το ιστορικό αναφορών',
    },
    toast: {
      shown: 'Ορατό · {name}',
      hidden: 'Κρυφό · {name}',
      saved: 'Αποθηκεύτηκε · {name}',
      added: 'Προστέθηκε · {name}',
      deleted: 'Διαγράφηκε · {name}',
      reordered: 'Η σειρά αποθηκεύτηκε',
    },
  },
}
```

- [ ] **Step 4: Write `i18n.js`**

```js
import el from '../messages/el.js'

const warned = new Set()

function lookup(key) {
  return key.split('.').reduce((node, part) => (node && typeof node === 'object' ? node[part] : undefined), el)
}

export function t(key, params = {}) {
  const value = lookup(key)
  if (typeof value !== 'string') {
    if (!warned.has(key)) {
      console.warn(`[i18n] missing key: ${key}`)
      warned.add(key)
    }
    return key
  }
  return value.replace(/\{(\w+)\}/g, (match, name) => (name in params ? String(params[name]) : match))
}

export function plural(key, n, params = {}) {
  return t(`${key}.${n === 1 ? 'one' : 'other'}`, { n, ...params })
}
```

- [ ] **Step 5: Write `api.js`**

```js
import { t } from './i18n.js'

export class ApiError extends Error {
  constructor(status, code, message, fields = {}) {
    super(message)
    this.name = 'ApiError'
    this.status = status
    this.code = code
    this.fields = fields
  }
}

async function request(method, url, body) {
  const headers = { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
  if (body !== undefined) headers['Content-Type'] = 'application/json'

  let response
  try {
    response = await fetch(url, {
      method,
      credentials: 'same-origin',
      headers,
      body: body !== undefined ? JSON.stringify(body) : undefined,
    })
  } catch (e) {
    throw new ApiError(0, 'network', t('common.error.network'))
  }

  if (response.status === 401) {
    window.location.assign('/login')
    throw new ApiError(401, 'unauthenticated', '')
  }
  if (response.status === 204) return null

  const data = await response.json().catch(() => null)
  if (!response.ok) {
    const error = (data && data.error) || {}
    throw new ApiError(response.status, error.code || 'error', error.message || t('common.error.generic'), error.fields || {})
  }
  return data
}

export const api = {
  get: (url) => request('GET', url),
  post: (url, body) => request('POST', url, body),
  put: (url, body) => request('PUT', url, body),
  delete: (url) => request('DELETE', url),
}
```

- [ ] **Step 6: Write `urlState.js` and `toast.js`**

`urlState.js`:
```js
import { ref, watch } from 'vue'

/** Mirrors each named ref to a query-string parameter via history.replaceState. */
export function useUrlState(keys) {
  const params = new URLSearchParams(window.location.search)
  const state = {}
  for (const key of keys) {
    state[key] = ref(params.get(key))
    watch(state[key], (value) => {
      const next = new URLSearchParams(window.location.search)
      if (value === null || value === undefined || value === '') next.delete(key)
      else next.set(key, String(value))
      const qs = next.toString()
      window.history.replaceState(null, '', `${window.location.pathname}${qs ? `?${qs}` : ''}`)
    })
  }
  return state
}
```

`toast.js`:
```js
import { ref } from 'vue'

const message = ref('')
let timer = null

/** One toast for the whole app; the last message wins. */
export function useToast() {
  function show(text, ms = 4000) {
    message.value = text
    clearTimeout(timer)
    timer = setTimeout(() => { message.value = '' }, ms)
  }
  return { message, show }
}
```

- [ ] **Step 7: Run the tests**

Run: `cd frontend && npm test -- lib`
Expected: all green (4 files).

- [ ] **Step 8: Commit**

```bash
git add frontend/src/admin/messages frontend/src/admin/lib
git commit -m "feat(admin): front-end lib — Greek messages, t(), api client, url state, toast

Co-Authored-By: Claude Fable 5.1 <noreply@anthropic.com>"
```

---

### Task 9: Shared Vue components

**Files:**
- Create under `frontend/src/admin/components/`: `BoIcon.vue`, `BoHeader.vue`, `BoSwitch.vue`, `BoField.vue`, `BoToggleRow.vue`, `BoConfirmInline.vue`, `BoToast.vue`, `BoEmpty.vue`, `BoReorder.vue`, `BoTabs.vue`, `BoSegmented.vue`, `BoChip.vue`, `BoRadioCard.vue`, `BoDrawer.vue`, `BoModal.vue`, `index.js`, `components.test.js`

**Interfaces:**
- Consumes: `useToast` (Task 8), CSS classes (Task 3).
- Produces (props → emits):
  - `BoIcon { name: 'close'|'plus'|'pencil'|'trash'|'check'|'search'|'chevron-left', size = 18 }`
  - `BoHeader { title, summary }` slots `actions`, `below`
  - `BoSwitch { modelValue: bool, label?, disabled? }` → `update:modelValue`
  - `BoField { label, hint?, error?, for? }` slot default
  - `BoToggleRow { modelValue: bool, title, description? }` → `update:modelValue`
  - `BoConfirmInline { title, hint?, confirmLabel, keepLabel, busy? }` → `confirm`, `keep`
  - `BoToast` (no props; reads `useToast().message`)
  - `BoEmpty { dashed? }` slot default
  - `BoReorder { upDisabled, downDisabled, upLabel, downLabel }` → `up`, `down`
  - `BoTabs { tabs: [{id,label,count?}], modelValue }` → `update:modelValue`
  - `BoSegmented { options: [{id,label}], modelValue }` → `update:modelValue`
  - `BoChip { tone = 'default'|'on'|'amber'|'red'|'blue'|'purple'|'success', filter?: bool }` → `click`
  - `BoRadioCard { options: [{id,title,description?}], modelValue, name }` → `update:modelValue`
  - `BoDrawer { open, title, kicker?, width = 460 }` → `close`; slots default, `footer`
  - `BoModal { open, title }` → `close`; slots default, `actions`

- [ ] **Step 1: Write the failing render tests**

`frontend/src/admin/components/components.test.js`:
```js
import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import {
  BoIcon, BoHeader, BoSwitch, BoField, BoToggleRow, BoConfirmInline, BoToast, BoEmpty, BoReorder,
  BoTabs, BoSegmented, BoChip, BoRadioCard, BoDrawer, BoModal,
} from './index.js'
import { useToast } from '../lib/toast.js'

describe('components', () => {
  it('BoIcon renders an svg for a known name', () => {
    expect(mount(BoIcon, { props: { name: 'close' } }).find('svg').exists()).toBe(true)
  })

  it('BoHeader shows title, summary and slots', () => {
    const w = mount(BoHeader, { props: { title: 'Τραπέζια', summary: '3 τραπέζια' }, slots: { actions: '<button id="a">x</button>' } })
    expect(w.find('.bo-header__title').text()).toBe('Τραπέζια')
    expect(w.find('.bo-header__summary').text()).toBe('3 τραπέζια')
    expect(w.find('#a').exists()).toBe(true)
  })

  it('BoSwitch toggles and reflects aria state', async () => {
    const w = mount(BoSwitch, { props: { modelValue: false, label: 'Ορατό' } })
    expect(w.attributes('aria-checked')).toBe('false')
    await w.trigger('click')
    expect(w.emitted('update:modelValue')[0]).toEqual([true])
    await w.setProps({ modelValue: true })
    expect(w.classes()).toContain('is-on')
  })

  it('BoField shows error state', () => {
    const w = mount(BoField, { props: { label: 'Όνομα', error: 'Υποχρεωτικό' }, slots: { default: '<input class="bo-input">' } })
    expect(w.classes()).toContain('is-error')
    expect(w.find('.bo-field__hint').text()).toBe('Υποχρεωτικό')
  })

  it('BoToggleRow emits on click', async () => {
    const w = mount(BoToggleRow, { props: { modelValue: true, title: 'T' } })
    await w.trigger('click')
    expect(w.emitted('update:modelValue')[0]).toEqual([false])
  })

  it('BoConfirmInline emits confirm and keep', async () => {
    const w = mount(BoConfirmInline, { props: { title: 'Διαγραφή;', confirmLabel: 'Διαγραφή', keepLabel: 'Διατήρηση' } })
    const buttons = w.findAll('button')
    await buttons[0].trigger('click')
    await buttons[1].trigger('click')
    expect(w.emitted('confirm')).toHaveLength(1)
    expect(w.emitted('keep')).toHaveLength(1)
  })

  it('BoToast renders the shared message', async () => {
    const w = mount(BoToast)
    expect(w.find('.bo-toast').exists()).toBe(false)
    useToast().show('Γεια')
    await w.vm.$nextTick()
    expect(w.find('.bo-toast').text()).toBe('Γεια')
  })

  it('BoEmpty renders dashed card variant', () => {
    const w = mount(BoEmpty, { props: { dashed: true }, slots: { default: 'Κενό' } })
    expect(w.classes()).toContain('bo-card--dashed')
    expect(w.text()).toBe('Κενό')
  })

  it('BoReorder disables and emits', async () => {
    const w = mount(BoReorder, { props: { upDisabled: true, downDisabled: false, upLabel: 'up', downLabel: 'down' } })
    const [up, down] = w.findAll('button')
    expect(up.attributes('disabled')).toBeDefined()
    await down.trigger('click')
    expect(w.emitted('down')).toHaveLength(1)
  })

  it('BoTabs and BoSegmented emit the picked id', async () => {
    const tabs = mount(BoTabs, { props: { tabs: [{ id: 'a', label: 'A', count: 2 }, { id: 'b', label: 'B' }], modelValue: 'a' } })
    expect(tabs.find('.bo-tab.is-active').text()).toContain('A')
    await tabs.findAll('.bo-tab')[1].trigger('click')
    expect(tabs.emitted('update:modelValue')[0]).toEqual(['b'])

    const seg = mount(BoSegmented, { props: { options: [{ id: 'list', label: 'Λίστα' }, { id: 'plan', label: 'Κάτοψη' }], modelValue: 'list' } })
    await seg.findAll('.bo-segmented__btn')[1].trigger('click')
    expect(seg.emitted('update:modelValue')[0]).toEqual(['plan'])
  })

  it('BoChip applies tone classes', () => {
    expect(mount(BoChip, { props: { tone: 'red' }, slots: { default: 'x' } }).classes()).toContain('bo-chip--red')
    expect(mount(BoChip, { props: { filter: true, tone: 'on' }, slots: { default: 'x' } }).classes()).toContain('bo-chip--filter')
  })

  it('BoRadioCard marks the selected option and emits', async () => {
    const w = mount(BoRadioCard, { props: { name: 'shape', options: [{ id: 's', title: 'Τετράγωνο' }, { id: 'r', title: 'Στρογγυλό' }], modelValue: 's' } })
    expect(w.findAll('.bo-radio-card')[0].classes()).toContain('is-on')
    await w.findAll('.bo-radio-card')[1].trigger('click')
    expect(w.emitted('update:modelValue')[0]).toEqual(['r'])
  })

  it('BoDrawer and BoModal render only when open and emit close from the backdrop', async () => {
    const d = mount(BoDrawer, { props: { open: false, title: 'T' } })
    expect(d.find('.bo-drawer').exists()).toBe(false)
    await d.setProps({ open: true })
    await d.find('.bo-drawer__backdrop').trigger('click')
    expect(d.emitted('close')).toHaveLength(1)

    const m = mount(BoModal, { props: { open: true, title: 'M' } })
    await m.find('.bo-modal__backdrop').trigger('click')
    expect(m.emitted('close')).toHaveLength(1)
  })
})
```

- [ ] **Step 2: Run to verify failure**

Run: `cd frontend && npm test -- components`
Expected: fails to import `./index.js`.

- [ ] **Step 3: Write the components**

`BoIcon.vue`:
```vue
<script setup>
import { computed } from 'vue'

const ICONS = {
  close: '<path d="M6 6l12 12M18 6L6 18"/>',
  plus: '<path d="M12 5v14M5 12h14"/>',
  pencil: '<path d="M4 20h4l10-10-4-4L4 16z"/><path d="M12 6l4 4"/>',
  trash: '<path d="M4 7h16M10 11v6M14 11v6M6 7l1 13h10l1-13M9 7V4h6v3"/>',
  check: '<path d="M5 12l4 4L19 7"/>',
  search: '<circle cx="11" cy="11" r="6"/><path d="M20 20l-4.5-4.5"/>',
  'chevron-left': '<path d="M15 5l-7 7 7 7"/>',
}

const props = defineProps({ name: { type: String, required: true }, size: { type: Number, default: 18 } })
const paths = computed(() => ICONS[props.name] || '')
</script>

<template>
  <svg :width="size" :height="size" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" v-html="paths" />
</template>
```

`BoHeader.vue`:
```vue
<script setup>
defineProps({ title: { type: String, required: true }, summary: { type: String, default: '' } })
</script>

<template>
  <header class="bo-header">
    <div class="bo-header__row">
      <div class="bo-header__titles">
        <h1 class="bo-header__title">{{ title }}</h1>
        <span v-if="summary" class="bo-header__summary">{{ summary }}</span>
      </div>
      <div v-if="$slots.actions" class="bo-header__actions"><slot name="actions" /></div>
    </div>
    <div v-if="$slots.below" class="bo-header__row bo-header__row--tabs"><slot name="below" /></div>
  </header>
</template>
```

`BoSwitch.vue`:
```vue
<script setup>
const props = defineProps({ modelValue: { type: Boolean, default: false }, label: { type: String, default: '' }, disabled: { type: Boolean, default: false } })
const emit = defineEmits(['update:modelValue'])
</script>

<template>
  <button type="button" role="switch" class="bo-switch" :class="{ 'is-on': modelValue }" :aria-checked="modelValue ? 'true' : 'false'" :aria-label="label || undefined" :disabled="disabled" @click.stop="emit('update:modelValue', !modelValue)">
    <span class="bo-switch__track"><span class="bo-switch__knob" /></span>
    <span v-if="label"><slot>{{ label }}</slot></span>
  </button>
</template>
```

`BoField.vue`:
```vue
<script setup>
defineProps({ label: { type: String, required: true }, hint: { type: String, default: '' }, error: { type: String, default: '' }, for: { type: String, default: undefined } })
</script>

<template>
  <div class="bo-field" :class="{ 'is-error': !!error }">
    <label class="bo-field__label" :for="$props.for">{{ label }}</label>
    <slot />
    <span v-if="error || hint" class="bo-field__hint">{{ error || hint }}</span>
  </div>
</template>
```

`BoToggleRow.vue`:
```vue
<script setup>
import BoSwitch from './BoSwitch.vue'
const props = defineProps({ modelValue: { type: Boolean, default: false }, title: { type: String, required: true }, description: { type: String, default: '' } })
const emit = defineEmits(['update:modelValue'])
</script>

<template>
  <button type="button" class="bo-toggle-row" role="switch" :aria-checked="modelValue ? 'true' : 'false'" @click="emit('update:modelValue', !modelValue)">
    <BoSwitch :model-value="modelValue" @update:model-value="emit('update:modelValue', $event)" />
    <span class="bo-toggle-row__text">
      <span class="bo-toggle-row__title">{{ title }}</span>
      <span v-if="description" class="bo-toggle-row__desc">{{ description }}</span>
    </span>
  </button>
</template>
```

`BoConfirmInline.vue`:
```vue
<script setup>
defineProps({ title: { type: String, required: true }, hint: { type: String, default: '' }, confirmLabel: { type: String, required: true }, keepLabel: { type: String, required: true }, busy: { type: Boolean, default: false } })
const emit = defineEmits(['confirm', 'keep'])
</script>

<template>
  <div class="bo-confirm" role="alertdialog" :aria-label="title">
    <span class="bo-confirm__title">{{ title }}</span>
    <span v-if="hint" class="bo-confirm__hint">{{ hint }}</span>
    <div class="bo-confirm__actions">
      <button type="button" class="bo-btn bo-btn--danger" :disabled="busy" @click="emit('confirm')">{{ confirmLabel }}</button>
      <button type="button" class="bo-btn bo-btn--outline" :disabled="busy" @click="emit('keep')">{{ keepLabel }}</button>
    </div>
  </div>
</template>
```

`BoToast.vue`:
```vue
<script setup>
import { useToast } from '../lib/toast.js'
const { message } = useToast()
</script>

<template>
  <div v-if="message" class="bo-toast" role="status" aria-live="polite">{{ message }}</div>
</template>
```

`BoEmpty.vue`:
```vue
<script setup>
defineProps({ dashed: { type: Boolean, default: false } })
</script>

<template>
  <div class="bo-empty" :class="{ 'bo-card bo-card--dashed': dashed }"><slot /></div>
</template>
```

`BoReorder.vue`:
```vue
<script setup>
defineProps({ upDisabled: { type: Boolean, default: false }, downDisabled: { type: Boolean, default: false }, upLabel: { type: String, required: true }, downLabel: { type: String, required: true } })
const emit = defineEmits(['up', 'down'])
</script>

<template>
  <span class="bo-reorder">
    <button type="button" class="bo-reorder__btn" :disabled="upDisabled" :aria-label="upLabel" @click.stop="emit('up')">▲</button>
    <button type="button" class="bo-reorder__btn" :disabled="downDisabled" :aria-label="downLabel" @click.stop="emit('down')">▼</button>
  </span>
</template>
```

`BoTabs.vue`:
```vue
<script setup>
defineProps({ tabs: { type: Array, required: true }, modelValue: { type: [String, Number], default: null } })
const emit = defineEmits(['update:modelValue'])
</script>

<template>
  <div class="bo-tabs" role="tablist">
    <button v-for="tab in tabs" :key="tab.id" type="button" role="tab" class="bo-tab" :class="{ 'is-active': tab.id === modelValue }" :aria-selected="tab.id === modelValue ? 'true' : 'false'" @click="emit('update:modelValue', tab.id)">
      {{ tab.label }}<span v-if="tab.count !== undefined" class="bo-tab__count">{{ tab.count }}</span>
    </button>
  </div>
</template>
```

`BoSegmented.vue`:
```vue
<script setup>
defineProps({ options: { type: Array, required: true }, modelValue: { type: [String, Number], default: null } })
const emit = defineEmits(['update:modelValue'])
</script>

<template>
  <div class="bo-segmented" role="tablist">
    <button v-for="option in options" :key="option.id" type="button" role="tab" class="bo-segmented__btn" :class="{ 'is-active': option.id === modelValue }" :aria-selected="option.id === modelValue ? 'true' : 'false'" @click="emit('update:modelValue', option.id)">{{ option.label }}</button>
  </div>
</template>
```

`BoChip.vue`:
```vue
<script setup>
import { computed } from 'vue'
const props = defineProps({ tone: { type: String, default: 'default' }, filter: { type: Boolean, default: false } })
const emit = defineEmits(['click'])
const classes = computed(() => ['bo-chip', props.filter ? 'bo-chip--filter' : '', props.tone !== 'default' ? `bo-chip--${props.tone}` : ''])
</script>

<template>
  <button v-if="filter" type="button" :class="classes" :aria-pressed="tone === 'on' ? 'true' : 'false'" @click="emit('click')"><slot /></button>
  <span v-else :class="classes"><slot /></span>
</template>
```

`BoRadioCard.vue`:
```vue
<script setup>
defineProps({ options: { type: Array, required: true }, modelValue: { type: [String, Number], default: null }, name: { type: String, required: true } })
const emit = defineEmits(['update:modelValue'])
</script>

<template>
  <div role="radiogroup" class="bo-stack" style="gap: 6px">
    <button v-for="option in options" :key="option.id" type="button" role="radio" class="bo-radio-card" :class="{ 'is-on': option.id === modelValue }" :aria-checked="option.id === modelValue ? 'true' : 'false'" :name="name" @click="emit('update:modelValue', option.id)">
      <span class="bo-radio-card__dot" />
      <span class="bo-radio-card__text">
        <span class="bo-radio-card__title">{{ option.title }}</span>
        <span v-if="option.description" class="bo-radio-card__desc">{{ option.description }}</span>
      </span>
    </button>
  </div>
</template>
```

`BoDrawer.vue`:
```vue
<script setup>
import BoIcon from './BoIcon.vue'
defineProps({ open: { type: Boolean, default: false }, title: { type: String, required: true }, kicker: { type: String, default: '' }, width: { type: Number, default: 460 } })
const emit = defineEmits(['close'])
</script>

<template>
  <div v-if="open" class="bo-drawer" :class="`bo-drawer--${width}`">
    <button type="button" class="bo-drawer__backdrop" aria-hidden="true" tabindex="-1" @click="emit('close')" />
    <div class="bo-drawer__panel" role="dialog" aria-modal="true" :aria-label="title">
      <div class="bo-drawer__header">
        <div class="bo-stack" style="gap: 2px; flex: 1; min-width: 0">
          <span v-if="kicker" class="bo-drawer__kicker">{{ kicker }}</span>
          <h2 class="bo-drawer__title">{{ title }}</h2>
        </div>
        <button type="button" class="bo-btn bo-btn--icon bo-btn--round" :aria-label="'Κλείσιμο'" @click="emit('close')"><BoIcon name="close" /></button>
      </div>
      <div class="bo-drawer__body"><slot /></div>
      <div v-if="$slots.footer" class="bo-drawer__footer"><slot name="footer" /></div>
    </div>
  </div>
</template>
```

`BoModal.vue`:
```vue
<script setup>
defineProps({ open: { type: Boolean, default: false }, title: { type: String, required: true } })
const emit = defineEmits(['close'])
</script>

<template>
  <div v-if="open" class="bo-modal">
    <button type="button" class="bo-modal__backdrop" aria-hidden="true" tabindex="-1" @click="emit('close')" />
    <div class="bo-modal__dialog" role="dialog" aria-modal="true" :aria-label="title">
      <h2 class="bo-modal__title">{{ title }}</h2>
      <slot />
      <div v-if="$slots.actions" class="bo-modal__actions"><slot name="actions" /></div>
    </div>
  </div>
</template>
```

`index.js`:
```js
export { default as BoIcon } from './BoIcon.vue'
export { default as BoHeader } from './BoHeader.vue'
export { default as BoSwitch } from './BoSwitch.vue'
export { default as BoField } from './BoField.vue'
export { default as BoToggleRow } from './BoToggleRow.vue'
export { default as BoConfirmInline } from './BoConfirmInline.vue'
export { default as BoToast } from './BoToast.vue'
export { default as BoEmpty } from './BoEmpty.vue'
export { default as BoReorder } from './BoReorder.vue'
export { default as BoTabs } from './BoTabs.vue'
export { default as BoSegmented } from './BoSegmented.vue'
export { default as BoChip } from './BoChip.vue'
export { default as BoRadioCard } from './BoRadioCard.vue'
export { default as BoDrawer } from './BoDrawer.vue'
export { default as BoModal } from './BoModal.vue'
```

- [ ] **Step 4: Run the tests**

Run: `cd frontend && npm test -- components`
Expected: 13 passed.

- [ ] **Step 5: Commit**

```bash
git add frontend/src/admin/components
git commit -m "feat(admin): shared Bo* Vue components over the design-system CSS

Co-Authored-By: Claude Fable 5.1 <noreply@anthropic.com>"
```

---

### Task 10: Tables Vue section

**Files:**
- Create: `frontend/src/admin/sections/tables/tables.js`, `tables.test.js`, `useTables.js`, `TableList.vue`, `TableCard.vue`, `TablesApp.vue`, `TablesApp.test.js`
- Modify: `frontend/src/admin/sections/tables/main.js` (replace the stub)

**Interfaces:**
- Consumes: `api`, `t`, `plural`, `useUrlState`, `useToast` (Task 8); `BoHeader`, `BoSwitch`, `BoField`, `BoToggleRow`, `BoConfirmInline`, `BoToast`, `BoEmpty`, `BoReorder`, `BoIcon` (Task 9); endpoints from Task 6.
- Consumes props from the page: `{ tables: [{id, name, isActive, position}] }` (Task 11).
- Produces: `nextTableNumber(names: string[]) → number`, `moveInList(list, index, dir) → list`.

- [ ] **Step 1: Write the failing pure-logic tests**

`frontend/src/admin/sections/tables/tables.test.js`:
```js
import { describe, it, expect } from 'vitest'
import { nextTableNumber, moveInList } from './tables.js'

describe('nextTableNumber', () => {
  it('is 1 with no tables', () => expect(nextTableNumber([])).toBe(1))
  it('uses the highest trailing number across names', () => {
    expect(nextTableNumber(['Τραπέζι 3', 'Μπαρ', 'Τ 12', 'Τραπέζι 12 ', '7a'])).toBe(13)
  })
})

describe('moveInList', () => {
  it('swaps neighbours and ignores out-of-range moves', () => {
    expect(moveInList(['a', 'b', 'c'], 0, 1)).toEqual(['b', 'a', 'c'])
    expect(moveInList(['a', 'b', 'c'], 2, 1)).toEqual(['a', 'b', 'c'])
    expect(moveInList(['a', 'b', 'c'], 0, -1)).toEqual(['a', 'b', 'c'])
  })
})
```

- [ ] **Step 2: Run to verify failure**

Run: `cd frontend && npm test -- tables.test`
Expected: import failure.

- [ ] **Step 3: Write `tables.js`**

```js
/** Highest trailing integer across names + 1; 1 when none. */
export function nextTableNumber(names) {
  let max = 0
  for (const name of names) {
    const match = /(\d+)\s*$/.exec(String(name))
    if (match) max = Math.max(max, parseInt(match[1], 10))
  }
  return max + 1
}

/** Returns a copy with items at index and index+dir swapped; unchanged if out of range. */
export function moveInList(list, index, dir) {
  const target = index + dir
  if (target < 0 || target >= list.length || index < 0 || index >= list.length) return list
  const copy = list.slice()
  ;[copy[index], copy[target]] = [copy[target], copy[index]]
  return copy
}
```

- [ ] **Step 4: Run the pure tests**

Run: `cd frontend && npm test -- tables.test`
Expected: 3 passed.

- [ ] **Step 5: Write the failing app mount test**

`frontend/src/admin/sections/tables/TablesApp.test.js`:
```js
import { describe, it, expect, vi, beforeEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'

vi.mock('../../lib/api.js', () => {
  class ApiError extends Error {
    constructor(status, code, message, fields = {}) { super(message); this.status = status; this.code = code; this.fields = fields }
  }
  return { ApiError, api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }
})

import { api, ApiError } from '../../lib/api.js'
import TablesApp from './TablesApp.vue'

const tables = () => [
  { id: 1, name: 'Τραπέζι 1', isActive: true, position: 1 },
  { id: 2, name: 'Τραπέζι 2', isActive: false, position: 2 },
  { id: 5, name: 'Μπαρ', isActive: true, position: 3 },
]

function mountApp(props = { tables: tables() }) {
  return mount(TablesApp, { props, attachTo: document.body })
}

describe('TablesApp', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    window.history.replaceState(null, '', '/admin/tables')
  })

  it('renders rows, summary and the empty card', () => {
    const w = mountApp()
    expect(w.findAll('.bo-table__row')).toHaveLength(3)
    expect(w.find('.bo-header__summary').text()).toBe('3 τραπέζια · 1 κρυφά')
    expect(w.findAll('.bo-table__row')[1].classes()).toContain('is-faded')
    expect(w.find('.bo-card--dashed').text()).toContain('Επιλέξτε ένα τραπέζι')
  })

  it('selects from the url, edits the name and saves', async () => {
    window.history.replaceState(null, '', '/admin/tables?table=5')
    api.put.mockResolvedValue({ table: { id: 5, name: 'Μπαρ 2', isActive: true, position: 3 } })
    const w = mountApp()
    expect(w.findAll('.bo-table__row')[2].classes()).toContain('is-selected')

    const input = w.find('[data-test="name"]')
    expect(input.element.value).toBe('Μπαρ')
    const save = w.find('[data-test="save"]')
    expect(save.attributes('disabled')).toBeDefined()

    await input.setValue('Μπαρ 2')
    expect(save.attributes('disabled')).toBeUndefined()
    await save.trigger('click')
    await flushPromises()

    expect(api.put).toHaveBeenCalledWith('/admin/api/tables/5', { name: 'Μπαρ 2' })
    expect(w.findAll('.bo-table__row')[2].text()).toContain('Μπαρ 2')
    expect(w.find('.bo-toast').text()).toBe('Αποθηκεύτηκε · Μπαρ 2')
  })

  it('shows the server field error on a duplicate name', async () => {
    api.put.mockRejectedValue(new ApiError(409, 'conflict', 'Υπάρχει ήδη', { name: 'Υπάρχει ήδη τραπέζι με αυτό το όνομα' }))
    const w = mountApp()
    await w.findAll('.bo-table__row')[0].trigger('click')
    await w.find('[data-test="name"]').setValue('Μπαρ')
    await w.find('[data-test="save"]').trigger('click')
    await flushPromises()
    expect(w.find('.bo-field.is-error .bo-field__hint').text()).toBe('Υπάρχει ήδη τραπέζι με αυτό το όνομα')
  })

  it('toggles the switch in the list immediately', async () => {
    api.put.mockResolvedValue({ table: { id: 2, name: 'Τραπέζι 2', isActive: true, position: 2 } })
    const w = mountApp()
    await w.findAll('.bo-table__row')[1].find('.bo-switch').trigger('click')
    await flushPromises()
    expect(api.put).toHaveBeenCalledWith('/admin/api/tables/2', { isActive: true })
    expect(w.findAll('.bo-table__row')[1].classes()).not.toContain('is-faded')
    expect(w.find('.bo-toast').text()).toBe('Ορατό · Τραπέζι 2')
  })

  it('reorders with the arrows and restores on failure', async () => {
    api.put.mockResolvedValueOnce(null)
    const w = mountApp()
    await w.findAll('.bo-table__row')[1].find('.bo-reorder__btn').trigger('click') // ▲ on row 2
    await flushPromises()
    expect(api.put).toHaveBeenCalledWith('/admin/api/tables/order', { ids: [2, 1, 5] })
    expect(w.findAll('.bo-table__row')[0].text()).toContain('Τραπέζι 2')

    api.put.mockRejectedValueOnce(new ApiError(500, 'error', 'Σφάλμα'))
    await w.findAll('.bo-table__row')[0].findAll('.bo-reorder__btn')[1].trigger('click') // ▼ on first row
    await flushPromises()
    expect(w.findAll('.bo-table__row')[0].text()).toContain('Τραπέζι 2')
    expect(w.find('.bo-toast').text()).toBe('Σφάλμα')
  })

  it('adds a table named after the highest number, selects it and focuses the name', async () => {
    api.post.mockResolvedValue({ table: { id: 9, name: 'Τραπέζι 3', isActive: true, position: 4 } })
    const w = mountApp()
    await w.find('[data-test="add"]').trigger('click')
    await flushPromises()
    expect(api.post).toHaveBeenCalledWith('/admin/api/tables', { name: 'Τραπέζι 3', isActive: true })
    expect(w.findAll('.bo-table__row')).toHaveLength(4)
    expect(w.findAll('.bo-table__row')[3].classes()).toContain('is-selected')
    expect(window.location.search).toBe('?table=9')
    expect(document.activeElement).toBe(w.find('[data-test="name"]').element)
  })

  it('deletes after the inline confirm and clears the selection and url (Review Focus 4)', async () => {
    window.history.replaceState(null, '', '/admin/tables?table=1')
    api.delete.mockResolvedValue(null)
    const w = mountApp()
    await w.find('[data-test="delete"]').trigger('click')
    expect(w.find('.bo-confirm__title').text()).toBe('Διαγραφή «Τραπέζι 1»;')
    await w.find('.bo-confirm .bo-btn--danger').trigger('click')
    await flushPromises()
    expect(api.delete).toHaveBeenCalledWith('/admin/api/tables/1')
    expect(w.findAll('.bo-table__row')).toHaveLength(2)
    expect(w.find('.bo-card--dashed').exists()).toBe(true)
    expect(window.location.search).toBe('')
  })

  it('shows the 409 message in place of the confirm box', async () => {
    api.delete.mockRejectedValue(new ApiError(409, 'conflict', 'Το τραπέζι χρησιμοποιείται σε παραγγελίες'))
    const w = mountApp()
    await w.findAll('.bo-table__row')[0].trigger('click')
    await w.find('[data-test="delete"]').trigger('click')
    await w.find('.bo-confirm .bo-btn--danger').trigger('click')
    await flushPromises()
    expect(w.find('[data-test="delete-blocked"]').text()).toContain('χρησιμοποιείται σε παραγγελίες')
    expect(w.findAll('.bo-table__row')).toHaveLength(3)
  })
})
```

- [ ] **Step 6: Run to verify failure**

Run: `cd frontend && npm test -- TablesApp`
Expected: import failure.

- [ ] **Step 7: Write `useTables.js`**

```js
import { ref, computed } from 'vue'
import { api } from '../../lib/api.js'
import { t } from '../../lib/i18n.js'
import { useToast } from '../../lib/toast.js'
import { useUrlState } from '../../lib/urlState.js'
import { nextTableNumber, moveInList } from './tables.js'

const BASE = '/admin/api/tables'

export function useTables(initial) {
  const tables = ref(initial.map((x) => ({ ...x })))
  const { table: selectedParam } = useUrlState(['table'])
  const { show } = useToast()
  const busy = ref(false)

  const selected = computed(() => tables.value.find((x) => String(x.id) === selectedParam.value) || null)
  const hiddenCount = computed(() => tables.value.filter((x) => !x.isActive).length)

  function select(id) { selectedParam.value = id === null ? null : String(id) }

  function replace(updated) {
    tables.value = tables.value.map((x) => (x.id === updated.id ? { ...updated } : x))
  }

  async function run(fn) {
    busy.value = true
    try { return await fn() } finally { busy.value = false }
  }

  async function rename(id, name) {
    const { table } = await run(() => api.put(`${BASE}/${id}`, { name }))
    replace(table)
    show(t('tables.toast.saved', { name: table.name }))
    return table
  }

  async function setActive(id, isActive) {
    try {
      const { table } = await run(() => api.put(`${BASE}/${id}`, { isActive }))
      replace(table)
      show(t(isActive ? 'tables.toast.shown' : 'tables.toast.hidden', { name: table.name }))
    } catch (e) {
      show(e.message)
    }
  }

  async function move(id, dir) {
    const index = tables.value.findIndex((x) => x.id === id)
    const before = tables.value
    const after = moveInList(before, index, dir)
    if (after === before) return
    tables.value = after
    try {
      await run(() => api.put(`${BASE}/order`, { ids: after.map((x) => x.id) }))
      tables.value = after.map((x, i) => ({ ...x, position: i + 1 }))
    } catch (e) {
      tables.value = before
      show(e.message)
    }
  }

  async function add() {
    const name = t('tables.newName', { n: nextTableNumber(tables.value.map((x) => x.name)) })
    try {
      const { table } = await run(() => api.post(BASE, { name, isActive: true }))
      tables.value = [...tables.value, { ...table }]
      select(table.id)
      show(t('tables.toast.added', { name: table.name }))
      return table
    } catch (e) {
      show(e.message)
      return null
    }
  }

  async function remove(id) {
    const victim = tables.value.find((x) => x.id === id)
    await run(() => api.delete(`${BASE}/${id}`))
    tables.value = tables.value.filter((x) => x.id !== id)
    if (selectedParam.value === String(id)) select(null)
    show(t('tables.toast.deleted', { name: victim ? victim.name : '' }))
  }

  return { tables, selected, hiddenCount, busy, select, rename, setActive, move, add, remove }
}
```

- [ ] **Step 8: Write `TableList.vue`**

```vue
<script setup>
import { BoSwitch, BoReorder, BoEmpty, BoIcon } from '../../components/index.js'
import { t } from '../../lib/i18n.js'

defineProps({ tables: { type: Array, required: true }, selectedId: { type: Number, default: null } })
const emit = defineEmits(['select', 'toggle', 'move'])
</script>

<template>
  <section class="bo-card bo-table" :aria-label="t('tables.title')" style="--bo-cols: 36px minmax(0, 1fr) 190px 44px">
    <div class="bo-table__head">
      <span>{{ t('tables.columns.order') }}</span>
      <span>{{ t('tables.columns.table') }}</span>
      <span>{{ t('tables.columns.shown') }}</span>
      <span></span>
    </div>
    <BoEmpty v-if="tables.length === 0">{{ t('tables.empty') }}</BoEmpty>
    <div
      v-for="(table, index) in tables"
      :key="table.id"
      class="bo-table__row is-clickable"
      :class="{ 'is-selected': table.id === selectedId, 'is-faded': !table.isActive }"
      @click="emit('select', table.id)"
    >
      <BoReorder
        class="bo-table__controls"
        :up-disabled="index === 0"
        :down-disabled="index === tables.length - 1"
        :up-label="t('tables.moveUp')"
        :down-label="t('tables.moveDown')"
        @up="emit('move', table.id, -1)"
        @down="emit('move', table.id, 1)"
      />
      <span class="bo-stack" style="gap: 2px">
        <span class="bo-table__name">{{ table.name }}</span>
        <span v-if="!table.isActive" class="bo-table__sub">{{ t('tables.hiddenCaption') }}</span>
      </span>
      <BoSwitch class="bo-table__controls" :model-value="table.isActive" :label="table.isActive ? t('tables.shownOn') : t('tables.shownOff')" @update:model-value="emit('toggle', table.id, $event)" />
      <span class="bo-table__right bo-table__controls">
        <button type="button" class="bo-btn bo-btn--outline bo-btn--icon" :aria-label="t('common.edit')" @click.stop="emit('select', table.id)"><BoIcon name="pencil" /></button>
      </span>
    </div>
  </section>
</template>
```

- [ ] **Step 9: Write `TableCard.vue`**

`rename` and `remove` are passed as function props (not events) so the card can `await` them and show server errors in place. Vue maps `:on-rename="fn"` to the `onRename` prop.

```vue
<script setup>
import { ref, nextTick, computed } from 'vue'
import { BoField, BoToggleRow, BoConfirmInline, BoIcon } from '../../components/index.js'
import { t } from '../../lib/i18n.js'

const props = defineProps({
  table: { type: Object, required: true },
  busy: { type: Boolean, default: false },
  onRename: { type: Function, required: true }, // (id, name) => Promise<table>
  onRemove: { type: Function, required: true }, // (id) => Promise<void>
})
const emit = defineEmits(['toggle', 'close'])

const name = ref(props.table.name)
const nameError = ref('')
const confirming = ref(false)
const blocked = ref('')
const nameInput = ref(null)

const dirty = computed(() => name.value.trim() !== '' && name.value.trim() !== props.table.name)

async function save() {
  nameError.value = ''
  try {
    await props.onRename(props.table.id, name.value.trim())
  } catch (e) {
    nameError.value = (e && e.fields && e.fields.name) || (e && e.message) || t('common.error.generic')
  }
}

async function confirmDelete() {
  blocked.value = ''
  try {
    await props.onRemove(props.table.id)
  } catch (e) {
    confirming.value = false
    blocked.value = (e && e.message) || t('common.error.generic')
  }
}

async function focusName() {
  await nextTick()
  if (nameInput.value) {
    nameInput.value.focus()
    nameInput.value.select()
  }
}

defineExpose({ focusName })
</script>

<template>
  <section class="bo-card bo-card--pad" :aria-label="t('tables.selectedTitle')">
    <div class="bo-card__title">
      <h2>{{ t('tables.selectedTitle') }}</h2>
      <button type="button" class="bo-btn bo-btn--icon bo-btn--round bo-btn--sm" :aria-label="t('tables.deselect')" @click="emit('close')"><BoIcon name="close" :size="16" /></button>
    </div>

    <BoField :label="t('tables.name')" :error="nameError" for="table-name">
      <input id="table-name" ref="nameInput" v-model="name" data-test="name" class="bo-input bo-input--strong" maxlength="64" @keydown.enter.prevent="dirty && save()">
    </BoField>

    <BoToggleRow :model-value="table.isActive" :title="t('tables.shown')" :description="t('tables.hiddenHint')" @update:model-value="emit('toggle', table.id, $event)" />

    <BoConfirmInline
      v-if="confirming"
      :title="t('tables.confirmDelete.title', { name: table.name })"
      :hint="t('tables.confirmDelete.hint')"
      :confirm-label="t('common.delete')"
      :keep-label="t('common.keep')"
      :busy="busy"
      @confirm="confirmDelete"
      @keep="confirming = false"
    />
    <div v-else-if="blocked" class="bo-confirm" data-test="delete-blocked">
      <span class="bo-confirm__title">{{ blocked }}</span>
      <div class="bo-confirm__actions"><button type="button" class="bo-btn bo-btn--outline" @click="blocked = ''">{{ t('common.ok') }}</button></div>
    </div>

    <div class="bo-row" style="justify-content: space-between">
      <button type="button" class="bo-btn bo-btn--danger-outline" data-test="delete" :disabled="busy || confirming" @click="confirming = true">{{ t('common.delete') }}</button>
      <button type="button" class="bo-btn bo-btn--primary" data-test="save" :disabled="!dirty || busy" @click="save">{{ t('common.save') }}</button>
    </div>
  </section>
</template>
```

The parent remounts the card per selection with `:key="selected.id"`, so local state resets on every selection change without watchers.

- [ ] **Step 10: Write `TablesApp.vue` and `main.js`**

`TablesApp.vue`:
```vue
<script setup>
import { ref, computed, nextTick } from 'vue'
import { BoHeader, BoToast, BoEmpty, BoIcon } from '../../components/index.js'
import { t } from '../../lib/i18n.js'
import { useTables } from './useTables.js'
import TableList from './TableList.vue'
import TableCard from './TableCard.vue'

const props = defineProps({ tables: { type: Array, required: true } })

const { tables, selected, hiddenCount, busy, select, rename, setActive, move, add, remove } = useTables(props.tables)
const card = ref(null)

const summary = computed(() => t('tables.summary', { n: tables.value.length, m: hiddenCount.value }))

async function onAdd() {
  const table = await add()
  if (!table) return
  await nextTick() // the card mounts after the selection changes
  if (card.value) card.value.focusName()
}
</script>

<template>
  <BoHeader :title="t('tables.title')" :summary="summary">
    <template #actions>
      <button type="button" class="bo-btn bo-btn--primary" data-test="add" :disabled="busy" @click="onAdd"><BoIcon name="plus" :size="16" />{{ t('tables.add') }}</button>
    </template>
  </BoHeader>

  <div class="bo-page bo-page--split">
    <TableList :tables="tables" :selected-id="selected ? selected.id : null" @select="select" @toggle="setActive" @move="move" />

    <aside class="bo-sticky" :aria-label="t('tables.selectedTitle')">
      <TableCard v-if="selected" ref="card" :key="selected.id" :table="selected" :busy="busy" :on-rename="rename" :on-remove="remove" @toggle="setActive" @close="select(null)" />
      <BoEmpty v-else dashed>{{ t('tables.selectPrompt') }}</BoEmpty>
    </aside>
  </div>

  <BoToast />
</template>
```

`main.js`:
```js
import { createApp } from 'vue'
import TablesApp from './TablesApp.vue'

const el = document.getElementById('bo-app')
createApp(TablesApp, JSON.parse(el.dataset.props)).mount(el)
```

- [ ] **Step 11: Run the app tests**

Run: `cd frontend && npm test -- TablesApp`
Expected: 8 passed. The focus assertion needs `attachTo: document.body` (already set in `mountApp`).

- [ ] **Step 12: Build and commit**

Run: `cd frontend && npm run build`
Expected: `assets/tables-*.js` and `assets/tables-*.css` in the output.

```bash
git add frontend/src/admin/sections/tables
git commit -m "feat(admin): Tables section as a Vue app (list, reorder, switch, card editor, add, delete)

Co-Authored-By: Claude Fable 5.1 <noreply@anthropic.com>"
```

---

### Task 11: Wire the Tables page, remove the old pages, verify end to end

**Files:**
- Modify: `src/Application/Actions/Admin/Tables.php`, `app/routes.php`
- Delete: `src/Application/Actions/Admin/CreateTable.php`, `UpdateTable.php`, `DeleteTable.php`, `SortTables.php`, `src/templates/admin/create_table.twig`, `update_table.twig`, `tables.twig`
- Test: `tests/Functional/TablesPageTest.php`

**Interfaces:**
- Consumes: `bo_skeleton.twig` (Task 4), `TableSerializer`, `TablesRepository::findAllOrdered` (Task 6).

- [ ] **Step 1: Write the failing page test**

`tests/Functional/TablesPageTest.php`:
```php
<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\Admin\Tables;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Slim\Views\Twig;
use Tests\Support\DatabaseTestCase;

/** Requires a Vite build: cd frontend && npm run build */
final class TablesPageTest extends DatabaseTestCase
{
    public function test_renders_bo_skeleton_with_serialized_tables(): void
    {
        $twig = $this->container->get(Twig::class);
        $twig->offsetSet('siteName', 'Test Site');
        $twig->offsetSet('currentUser', null);
        $twig->offsetSet('menus', []);

        $response = $this->container->get(Tables::class)((new ServerRequestFactory())->createServerRequest('GET', '/admin/tables'), new Response());
        $html = (string) $response->getBody();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('id="bo-app"', $html);
        $this->assertStringContainsString('data-props="{&quot;tables&quot;:[', $html);
        $this->assertStringContainsString('class="bo-sidebar__link is-active" href="/admin/tables"', $html);
        $this->assertStringNotContainsString('bootstrap', $html);
    }
}
```

- [ ] **Step 2: Run to verify failure**

Run: `ddev exec vendor/bin/phpunit tests/Functional/TablesPageTest.php`
Expected: fails on `id="bo-app"`.

- [ ] **Step 3: Rewrite the page action**

`src/Application/Actions/Admin/Tables.php`:
```php
<?php

declare(strict_types=1);

namespace Application\Actions\Admin;

use Application\Serializers\TableSerializer;
use Domain\Repositories\TablesRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;

final class Tables
{
    public function __construct(
        private Twig $twig,
        private TablesRepository $tablesRepository
    ) {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        return $this->twig->render($response, 'admin/bo_skeleton.twig', [
            'section' => 'tables',
            'pageTitle' => 'Τραπέζια',
            'activeNavLink' => 'tables',
            'props' => [
                'tables' => TableSerializer::collection($this->tablesRepository->findAllOrdered()),
            ],
        ]);
    }
}
```

- [ ] **Step 4: Remove the old routes, actions and templates**

In `app/routes.php` delete these four lines from the admin group:
```php
        $group->map(['GET', 'POST'], '/tables/create', CreateTable::class);
        $group->map(['GET', 'POST'], '/tables/update', UpdateTable::class);
        $group->get('/tables/delete', DeleteTable::class);
        $group->post('/tables/sort', SortTables::class);
```
and their `use Application\Actions\Admin\CreateTable;`, `UpdateTable`, `DeleteTable`, `SortTables` imports.

```bash
git rm src/Application/Actions/Admin/CreateTable.php src/Application/Actions/Admin/UpdateTable.php src/Application/Actions/Admin/DeleteTable.php src/Application/Actions/Admin/SortTables.php src/templates/admin/create_table.twig src/templates/admin/update_table.twig src/templates/admin/tables.twig
```

Check nothing else references them: `grep -rn "tables/create\|tables/update\|tables/delete\|tables/sort\|update_table.twig" src app` must print nothing.

- [ ] **Step 5: Run the whole suite**

Run: `cd frontend && npm run build && npm test && cd .. && ddev exec vendor/bin/phpunit`
Expected: Vitest all green; PHPUnit all green (one possible skip).

- [ ] **Step 6: Manual verification**

With `ddev start` running and `cd frontend && npm run dev` in a terminal, log in and open `/admin/tables`:
1. Dark sidebar with "Χώρος & τραπέζια" active; header "Τραπέζια" with the summary and the green add button.
2. Click a row: it highlights and the card appears on the right; the URL gains `?table=<id>`; reload keeps it selected.
3. Rename and save: toast "Αποθηκεύτηκε · …", list updates. Save a name that already exists: red error under the field.
4. Toggle the list switch: row fades, caption "κρυφό", toast. Toggle it back from the card row.
5. ▲/▼: order changes, reload keeps it.
6. Add: "Τραπέζι N" appears selected with the name input focused and selected.
7. Delete: inline confirm, then toast and the dashed card. Delete a table that has orders: the blocked message with "Εντάξει".
8. Resize to 390px: single column, burger works, no horizontal scroll.
9. Open `/admin/menus`, `/admin/tables` in a private window: redirect to `/login`.

- [ ] **Step 7: Commit**

```bash
git add src/Application/Actions/Admin/Tables.php app/routes.php tests/Functional/TablesPageTest.php
git commit -m "feat(admin): serve Tables from the new shell; remove the old table forms and sort route

Co-Authored-By: Claude Fable 5.1 <noreply@anthropic.com>"
```
(The `git rm` in Step 4 is already staged and goes into this commit.)

---

## Done when

- `cd frontend && npm test` and `ddev exec vendor/bin/phpunit` are green after `npm run build`.
- `/admin/tables` is the new Vue section; every other admin page renders inside the new sidebar with Bootstrap intact.
- Unauthenticated or unauthorized requests never execute an action.
- CLAUDE.md documents the build and test commands.
