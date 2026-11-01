// @vitest-environment node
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
      'bo-tabs', 'bo-tab', 'bo-segmented', 'bo-segmented__btn', 'bo-chip', 'bo-chip--on', 'bo-chip--amber', 'bo-chip--red', 'bo-chip--info',
      'bo-card', 'bo-card--dashed', 'bo-table', 'bo-table__head', 'bo-table__row',
      'bo-btn', 'bo-btn--primary', 'bo-btn--outline', 'bo-btn--danger', 'bo-btn--danger-outline', 'bo-btn--dashed', 'bo-btn--ghost', 'bo-btn--icon', 'bo-btn--sm',
      'bo-field', 'bo-field__label', 'bo-input', 'bo-select', 'bo-textarea', 'bo-field__hint',
      'bo-switch', 'bo-radio-card', 'bo-toggle-row', 'bo-drawer', 'bo-drawer__backdrop', 'bo-modal', 'bo-modal__dialog',
      'bo-confirm', 'bo-bulkbar', 'bo-toast', 'bo-empty', 'bo-reorder', 'bo-progress',
    ]) {
      expect(css, `missing .${cls}`).toContain(`.${cls}`)
    }
  })

  it('tones the translation bar and the quiet chip from the tokens, and gives each tone a rule of its own', () => {
    const css = read('components.css')
    const classes = ['.bo-progress__bar--good', '.bo-progress__bar--warn', '.bo-progress__bar--bad', '.bo-chip--muted']
    const bodies = {}
    for (const cls of classes) {
      // A tone the helpers return and the CSS never defines renders as no tone at all — which is what `muted` did.
      const found = [...css.matchAll(new RegExp(`\\${cls}\\s*\\{([^}]*)\\}`, 'g'))].map((m) => m[1])
      expect(found.length, `rules for ${cls}`).toBe(1)
      expect(found[0], `${cls} spells a colour out`).not.toMatch(/#[0-9a-f]{3,8}/i)
      expect(found[0], `${cls} uses no token`).toMatch(/var\(--bo-/)
      bodies[cls] = found[0]
    }
    // The quiet chip keeps the chip background and only quietens the text; a background of its own lightens the
    // receipt row's chips below every other chip on the screen.
    expect(bodies['.bo-chip--muted']).not.toMatch(/background/)
    expect(bodies['.bo-chip--muted']).toMatch(/color:\s*var\(--bo-ink-3\)/)
    const background = (cls) => bodies[cls].match(/background:\s*([^;]+)/)[1].trim()
    const bars = classes.slice(0, 3).map(background)
    // Three tones, three tokens: a bar still accent-green at half translated is the thing this guards.
    expect(new Set(bars).size).toBe(3)
    expect(background('.bo-progress__bar--good')).toBe('var(--bo-accent)')
  })

  it('lays the string editor out in flex tracks, because the column count is the number of active languages', () => {
    const css = read('components.css')
    const row = [...css.matchAll(/\.bo-strings__row\s*\{([^}]*)\}/g)].map((m) => m[1])
    // The base rule, then the narrow one that lets it wrap.
    expect(row.length).toBe(2)
    // A grid would need a `--bo-cols` naming every column, and no stylesheet can know how many languages there are.
    expect(row[0]).toMatch(/display:\s*flex/)
    expect(row[1]).toMatch(/flex-wrap:\s*wrap/)
    for (const rule of [...css.matchAll(/\.bo-table--strings\s*\{([^}]*)\}/g)].map((m) => m[1])) {
      expect(rule, 'the string grid fixes its columns in CSS').not.toContain('--bo-cols')
    }
    // The many-language end: a cell must keep an input's automatic minimum size, because that is what overflows the
    // row and makes `.bo-table__scroll` scroll. `min-width: 0` instead squashes twelve languages to 55px each,
    // and `.bo-table--strings`' own `min-width` never engages — the container is already wider than it.
    const cell = [...css.matchAll(/\.bo-strings__cell\s*\{([^}]*)\}/g)].map((m) => m[1])
    // The base rule, then the narrow one that gives the wrapped cells a smaller basis.
    expect(cell.length).toBe(2)
    for (const rule of cell) expect(rule, 'a string cell may shrink below an input').not.toContain('min-width')
    expect(cell[0]).toMatch(/flex:\s*1 1 \d+px/)
  })

  it('lets a refused cell keep its red border while it is being saved again', () => {
    const rules = [...read('components.css').matchAll(/\.bo-strings__cell\.is-pending([^{]*)\{([^}]*)\}/g)]
    const bordered = rules.filter((m) => /border-color/.test(m[2]))
    // One rule tints and one borders: the bordering one must stand aside for a cell that is showing a refusal,
    // or `is-error`'s red — declared earlier in the file — loses to it and the message points at a green field.
    expect(bordered.length).toBe(1)
    expect(bordered[0][1]).toContain(':not(.is-error)')
  })

  it('mutes a retired string by its label alone, so the inputs beside it stay full strength', () => {
    const rules = [...read('components.css').matchAll(/\.bo-table__row\.is-retired([^{]*)\{([^}]*)\}/g)]
    expect(rules.length).toBe(1)
    // Not `> :not(.bo-table__controls) { opacity }`, which is how `is-faded` works: that would dim the inputs a
    // retired string still holds real translations in, and they are editable on purpose.
    expect(rules[0][1].trim()).toBe('.bo-strings__label')
    expect(rules[0][2]).toMatch(/color:\s*var\(--bo-ink-3\)/)
    expect(rules[0][2]).not.toMatch(/opacity/)
  })

  it('the narrow staff table is name, roles and status in three tracks, with no minimum width to scroll against', () => {
    const rules = [...read('components.css').matchAll(/\.bo-table--people\s*\{([^}]*)\}/g)].map((m) => m[1])
    const narrow = rules[rules.length - 1]
    expect(rules.length).toBeGreaterThan(1)
    expect(narrow).toContain('--bo-cols: minmax(0, 1fr) minmax(96px, 1fr) 104px')
    expect(narrow).not.toContain('min-width')
  })

  /**
   * The 390px arithmetic, because jsdom applies no stylesheet and nothing else in the suite can see a clipped row.
   *
   * A `.bo-table__row` has 324px to lay out at 390px: 390 less 32px of `.bo-page` padding, 2px of `.bo-card`
   * border and 32px of its own padding. The template this replaced asked for 36 + 104 + 104 + 44 of fixed track
   * plus four 10px gaps — 328 — so `minmax(0, 1fr)` resolved to 0, the language name disappeared and
   * `.bo-table { overflow: hidden }` clipped the rest, there being no `.bo-table__scroll` around this table.
   */
  /**
   * The 600px arithmetic, the sibling of the one below. At exactly 600px a row has 534px (600 less the same 66px of
   * padding and border), the fixed tracks and five gaps take 370, and the two flexible tracks share 164 — so a
   * `minmax(130px, 1fr)` floor under the progress bar left the name 34px, less than the 38px code chip, and the
   * who cell overflowed into the clip. Whatever the split, the floor under the bar has to stay 0: a bar can shrink,
   * a language name cannot.
   */
  it('leaves the language name room at 600px by letting the progress bar take the squeeze', () => {
    const css = read('components.css')
    const rules = [...css.matchAll(/\.bo-table--languages\s*\{([^}]*)\}/g)].map((m) => m[1])
    expect(rules.length).toBeGreaterThan(2)
    const medium = rules[rules.length - 2]
    const tracks = medium.match(/--bo-cols:\s*([^;]+)/)[1].trim().split(/\s+(?![^(]*\))/)
    const fixed = tracks.filter((track) => /^\d+px$/.test(track)).reduce((n, track) => n + parseInt(track, 10), 0)
    const floors = tracks
      .map((track) => track.match(/^minmax\((\d+)px,/))
      .filter(Boolean)
      .reduce((n, m) => n + parseInt(m[1], 10), 0)
    const gaps = (tracks.length - 1) * 10
    // 534 at 600px. The fixed tracks, the gaps and every minmax floor must leave a name column behind.
    expect(fixed + floors + gaps).toBeLessThanOrEqual(534 - 96)

    // The floors are only half the question: `minmax(0, 0.1fr)` on the name would satisfy the line above and
    // starve it just as thoroughly, because what is left over is shared out by fr weight. So the name's own share
    // is the thing to check, and the second track is the name (the first is the 36px arrows).
    const weights = tracks.map((track) => parseFloat((track.match(/([\d.]+)fr/) || [0, 0])[1]))
    const free = 534 - fixed - gaps
    const share = (index) => (free * weights[index]) / weights.reduce((a, b) => a + b, 0)
    // The 38px code chip, the 10px beside it and a readable stub of the name itself.
    expect(share(1)).toBeGreaterThanOrEqual(88)
    // And the name takes the larger share of what there is: a bar can shrink, a name cannot.
    expect(weights[1]).toBeGreaterThan(Math.max(...weights.filter((_, index) => index !== 1)))
  })

  it('fits the narrow language row inside a 390px screen, with a line for every cell', () => {
    const css = read('components.css')
    const rules = [...css.matchAll(/\.bo-table--languages\s*\{([^}]*)\}/g)].map((m) => m[1])
    expect(rules.length).toBeGreaterThan(1)
    const narrow = rules[rules.length - 1]
    const AVAILABLE = 324
    const GAP = 10
    // Split on the spaces between tracks, not the one inside `minmax(0, 1fr)`.
    const tracks = narrow.match(/--bo-cols:\s*([^;]+)/)[1].trim().split(/\s+(?![^(]*\))/)
    const fixed = tracks.filter((track) => /^\d+px$/.test(track)).reduce((n, track) => n + parseInt(track, 10), 0)
    const gaps = (tracks.length - 1) * GAP
    expect(fixed + gaps).toBeLessThan(AVAILABLE)
    // And what is left over is a column a name can live in, not the last four pixels of the row.
    expect(AVAILABLE - fixed - gaps).toBeGreaterThanOrEqual(180)

    const row = css.match(/\.bo-table--languages \.bo-table__row\s*\{([^}]*)\}/)[1]
    const lines = [...row.match(/grid-template-areas:([^;]+);/)[1].matchAll(/"([^"]+)"/g)].map((m) => m[1].trim().split(/\s+/))
    // One row of the table, laid out over four lines — it does not stack into a card.
    expect(lines).toHaveLength(4)
    for (const line of lines) expect(line, line.join(' ')).toHaveLength(tracks.length)
    const span = (name) => lines.flat().filter((cell) => cell === name).length
    // The radio, the switch and the bar each take the full width: the missing-names warning is an 85-character
    // sentence, and a 104px column wrapped it down some seven lines. The bar is here at all — at this width it
    // used to be dropped, and the owner's checklist asks for it.
    for (const cell of ['default', 'active', 'progress']) expect(span(cell), cell).toBe(2)
    // The arrows are the row's left rail rather than a line of their own.
    expect(span('order')).toBe(4)

    // The head is the caveat band at this width, and the Default header is the cell that stays: it carries the
    // note AND the `aria-describedby` target every radio points at.
    const head = css.match(/\.bo-table--languages \.bo-table__head > span:not\(\.bo-lang__head-default\)\s*\{([^}]*)\}/)
    expect(head[1]).toMatch(/display:\s*none/)
  })

  it('the person\'s name in the staff table truncates like the line under it, so a long bold name cannot run into the roles column', () => {
    const css = read('components.css')
    const rule = [...css.matchAll(/\.bo-people__who-text\s*>\s*\.bo-table__name\s*\{([^}]*)\}/g)].map((m) => m[1])
    expect(rule.length).toBe(1)
    expect(rule[0]).toMatch(/overflow:\s*hidden/)
    expect(rule[0]).toMatch(/text-overflow:\s*ellipsis/)
    expect(rule[0]).toMatch(/white-space:\s*nowrap/)
  })

  // Decision 8: the matrix takes the existing tokens, and `--bo-unrouted-bg` is the one Task 8 added for it.
  it('tints a category routed nowhere from the token, and spells no colour out', () => {
    const css = read('components.css')
    const rules = [...css.matchAll(/\.bo-routes[^{]*\{([^}]*)\}/g)].map((m) => m[1])

    expect(rules.length).toBeGreaterThan(10)
    expect(css).toMatch(/\.bo-routes__row\.is-unrouted\s*\{[^}]*background:\s*var\(--bo-unrouted-bg\)/)
    for (const body of rules) expect(body, `spells a colour out: ${body}`).not.toMatch(/#[0-9a-f]{3,8}/i)
  })

  // The Staff page's permission grid owns `.bo-matrix`. The routing grid redefined `.bo-matrix__row` and
  // `.bo-matrix__cell` under it in the same file, which silently relaid out a screen two sub-projects away.
  it('keeps the routing grid out of the Staff matrix\'s class namespace', () => {
    const css = read('components.css')
    const matrix = [...css.matchAll(/\.bo-matrix(__[a-z-]+)?[^{]*\{([^}]*)\}/g)]

    expect(matrix.length).toBeGreaterThan(10)
    for (const [, , body] of matrix) expect(body).not.toMatch(/--bo-routes-cols|--bo-unrouted-bg/)
  })

  /**
   * The other half of that grep, in the file it did not cover: a Printers **template** that wears another section's
   * class is the same coupling as a Printers rule that redefines one, and 1450 tests were green either way.
   *
   * Two real borrows, of two different shapes:
   *
   *  - `.bo-role-form*` is the Staff page's role add/edit form (`sections/staff/RolesPanel.vue`), and the drawer
   *    wore it on its role fieldset. A list of **namespaces** catches that one.
   *  - `.bo-drawer__refusal` is the Staff page's too — its only rule is declared inside the Staff block for
   *    `PersonDrawer.vue`, and `BoDrawer.vue` names it nowhere — but it reads as a class of the shared BoDrawer,
   *    so no namespace list could ever catch it. It is listed below by its own full name, which is the only way.
   *
   * **This is not every namespace in `components.css`,** and the list is not pretending to be: it is the
   * section-owned prefixes plus the specific names known to have been borrowed. Shared design-system classes
   * (`bo-card`, `bo-row`, `bo-drawer`, `bo-field`, …) are deliberately absent, because this page is meant to use
   * them.
   */
  it('keeps the Printers templates off the section-owned classes listed here', () => {
    const css = read('components.css')
    // Comments stripped FIRST, exactly as `PrinterRoleMigrationTest` strips them before its own grep: a docblock
    // that explains which class was borrowed and why must not be the thing that fails the assertion.
    const printers = ['PrinterCard.vue', 'PrinterDrawer.vue', 'PrintersApp.vue', 'RoutingMatrix.vue']
      .map((f) => readFileSync(resolve(here, '../src/admin/sections/printers', f), 'utf8'))
      .join('\n')
      .replace(/<!--[\s\S]*?-->/g, ' ')
      .replace(/\/\*[\s\S]*?\*\//g, ' ')
      .replace(/^[ \t]*\/\/.*$/gm, ' ')

    const owners = [
      // Staff
      'bo-role-form', 'bo-role-grid', 'bo-role-line', 'bo-roles', 'bo-people', 'bo-matrix', 'bo-avatar',
      'bo-pin', 'bo-scope', 'bo-table--people', 'bo-drawer__refusal',
      // Languages
      'bo-lang', 'bo-strings', 'bo-table--languages', 'bo-table--strings',
      // Recipes
      'bo-recipes', 'bo-recipe-list', 'bo-recipe-row', 'bo-ing', 'bo-cost-card', 'bo-table--ingredients',
      'bo-editor', 'bo-qty',
      // Reports
      'bo-hours', 'bo-kpi', 'bo-rep-banner', 'bo-rep-body', 'bo-rep-cancels', 'bo-rep-cats', 'bo-rep-note',
      'bo-rep-open', 'bo-rep-page', 'bo-rep-pair', 'bo-rep-panel', 'bo-rep-waiters', 'bo-rep-wd',
      'bo-reports-bar',
      // Supplies
      'bo-supplier-card', 'bo-pack-qty', 'bo-pack-unit', 'bo-day-chips', 'bo-table--suppliers',
      'bo-table--supplies', 'bo-apply-box',
      // Menus
      'bo-cats', 'bo-bulkbar', 'bo-group-card', 'bo-table--items', 'bo-col-active', 'bo-col-cost',
      'bo-col-options', 'bo-col-stock', 'bo-reorder',
      // Tables
      'bo-table--tables', 'bo-target', 'bo-picker',
    ]
    for (const owner of owners) {
      // Read back off the stylesheet: a name nothing declares could not couple two sections, so the list has to be
      // true of the CSS before it can be true of the templates.
      expect(css, `${owner} is not a declared class`).toContain(`.${owner}`)
      expect(printers, `borrows .${owner}`).not.toContain(owner)
    }

    // And the two classes this page uses instead are declared, once each: the fieldset with the reset a <fieldset>
    // needs, the refusal with the full-row stretch that keeps it from being squeezed between the footer buttons.
    const fieldset = [...css.matchAll(/\.bo-printer__role-form\s*\{([^}]*)\}/g)]
    expect(fieldset).toHaveLength(1)
    expect(fieldset[0][1]).toMatch(/border:\s*0/)

    const refusal = [...css.matchAll(/\.bo-drawer__footer \.bo-printer__refusal\s*\{([^}]*)\}/g)]
    expect(refusal).toHaveLength(1)
    expect(refusal[0][1]).toMatch(/flex:\s*1 0 100%/)
  })

  describe('the sales-by-hour card', () => {
    const css = () => read('components.css')
    // The declarations of the one top-level rule for `selector` (outside any @media), exactly as written.
    const rule = (selector) => {
      const escaped = selector.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')
      const found = [...css().matchAll(new RegExp(`(?:^|\\n)${escaped}\\s*\\{([^}]*)\\}`, 'g'))].map((m) => m[1])
      expect(found.length, selector).toBe(1)
      return found[0]
    }
    const phone = () => {
      const block = css().match(/@media \(max-width: 599\.98px\) \{\s*\.bo-hours \{[\s\S]*?\n\}/)
      expect(block, 'the phone block').not.toBeNull()
      return block[0]
    }
    // The declarations of a rule as {property: value}, so a pin can ask for a value EXACTLY: `flex: 1 0 auto` must not
    // pass for `flex: 1`, and `overflow: hidden` must not hide behind a regex that looks for something else.
    const decls = (declarations) =>
      Object.fromEntries(
        declarations
          .split(';')
          .map((d) => d.trim())
          .filter(Boolean)
          .map((d) => [d.slice(0, d.indexOf(':')).trim(), d.slice(d.indexOf(':') + 1).trim()]),
      )
    const px = (declarations, property) => {
      const match = declarations.match(new RegExp(`(?:^|[;\\s])${property}:\\s*(\\d+)px`))
      expect(match, property).not.toBeNull()
      return Number(match[1])
    }

    it('gives the plot, the y-axis and every bar the one height the component scales to', () => {
      const source = readFileSync(resolve(here, '../src/admin/sections/reports/HourChart.vue'), 'utf8')
      const scale = Number(source.match(/const PLOT_PX = (\d+)/)[1])
      // barHeights() is handed PLOT_PX and the axis ticks are laid out in the y-axis column, so a plot or a column that
      // disagrees with it draws every bar taller or shorter than the figure it carries.
      expect(px(rule('.bo-hours__plot'), 'height')).toBe(scale)
      expect(px(rule('.bo-hours__y'), 'height')).toBe(scale)
      expect(px(rule('.bo-hours__bar'), 'height')).toBe(scale)
    })

    it('makes each bar a button the height of its column, so an hour with no sales can still be hovered, clicked and focused', () => {
      const bar = rule('.bo-hours__bar')
      expect(bar).toMatch(/height:\s*180px/)
      // Exactly `1`: the columns share the plot equally and may shrink. `1 0 auto` would stop them shrinking below their
      // content and push the plot wider than its card.
      expect(decls(bar).flex).toBe('1')
      expect(bar).toMatch(/min-width:\s*0/)
      expect(bar).toMatch(/flex-direction:\s*column/)
      // The fill sits on the baseline, under its label.
      expect(bar).toMatch(/justify-content:\s*flex-end/)
      expect(bar).toMatch(/cursor:\s*pointer/)
      // Nothing in the button's own rules may shrink it: only the fill's inline height varies.
      expect(bar).not.toMatch(/max-height|\bheight:\s*0/)
      // The 0px fill is the component's inline style; the stylesheet gives it no floor that would turn it into a stub.
      expect(rule('.bo-hours__fill')).not.toMatch(/min-height/)
    })

    it('keeps a labelled bar as tall as its value: the fill and the label are flex: none, so neither gives up height to the other', () => {
      // A flex item shrinks by default. In a 180px column a 171px fill, a 4px gap and a 13px label do not fit, and
      // without `flex: none` the FILL gives up the difference: the peak is drawn shorter than the figure it carries,
      // and a bar jumps shorter the moment it is hovered and gains a label. With it, the label overflows upward into
      // the chart's 18px of padding instead.
      expect(decls(rule('.bo-hours__fill')).flex).toBe('none')
      expect(decls(rule('.bo-hours__value')).flex).toBe('none')
      const bar = decls(rule('.bo-hours__bar'))
      expect(bar['flex-direction']).toBe('column')
      expect(bar['justify-content']).toBe('flex-end')
      expect(bar['flex-shrink']).toBeUndefined()
    })

    it('clips nothing: the peak\'s label sits above the plot, so no box in the card may hide its overflow', () => {
      const rules = [...css().matchAll(/\.bo-hours[^{]*\{([^}]*)\}/g)].map((m) => [m[0], decls(m[1])])
      expect(rules.length).toBeGreaterThan(15)
      for (const [text, d] of rules) {
        for (const property of ['overflow', 'overflow-x', 'overflow-y', 'overflow-block', 'overflow-inline', 'clip-path', 'contain']) {
          expect([undefined, 'visible'], `${property} in ${text.split('{')[0].trim()}`).toContain(d[property])
        }
      }
      // And named, because these are the boxes the label has to leave: the plot and the button.
      expect(decls(rule('.bo-hours__plot')).overflow).toBeUndefined()
      expect(decls(rule('.bo-hours__bar')).overflow).toBeUndefined()
    })

    it('draws the bar to the mark spec: at most 24px thick, a 4px round data end, square on the baseline', () => {
      const fill = rule('.bo-hours__fill')
      expect(fill).toMatch(/width:\s*100%/)
      expect(fill).toMatch(/max-width:\s*24px/)
      expect(fill).toMatch(/border-radius:\s*4px 4px 0 0/)
      expect(fill).toMatch(/display:\s*block/)
    })

    it('keeps each hour label under its bar: the ticks have the bars\' padding, at every width', () => {
      const barPad = rule('.bo-hours__bar').match(/padding:\s*0 (\d+)px/)[1]
      const tickPad = rule('.bo-hours__tick').match(/padding:\s*0 (\d+)px/)[1]
      expect(tickPad).toBe(barPad)
      // The plot and the tick row start and end alike.
      expect(rule('.bo-hours__plot')).toMatch(/padding:\s*0 2px/)
      expect(rule('.bo-hours__ticks')).toMatch(/padding:\s*6px 2px 0/)
      // And on a phone both change together, in one rule, so they cannot drift apart.
      expect(phone()).toMatch(/\.bo-hours__bar,\s*\.bo-hours__tick\s*\{\s*padding:\s*0 1px/)
    })

    it('centres a label that is wider than its column on that column, instead of letting it run off to the right', () => {
      const tick = rule('.bo-hours__tick')
      expect(tick).toMatch(/display:\s*flex/)
      expect(tick).toMatch(/justify-content:\s*center/)
      expect(tick).toMatch(/white-space:\s*nowrap/)
      expect(tick).toMatch(/min-width:\s*0/)
      expect(tick).toMatch(/flex:\s*1\b/)
    })

    it('thins the hour labels: every second one past twelve bars, every second always on a phone, every fourth when dense on a phone', () => {
      expect(rule('.bo-hours__ticks--dense .bo-hours__tick--minor')).toMatch(/visibility:\s*hidden/)
      const small = phone()
      expect(small).toMatch(/\.bo-hours__tick--minor\s*\{\s*visibility:\s*hidden/)
      expect(small).toMatch(/\.bo-hours__ticks--dense \.bo-hours__tick:nth-child\(4n \+ 3\)\s*\{\s*visibility:\s*hidden/)
      // Hidden, not removed: the columns keep their width, so the labels that remain stay under their own bars.
      expect(small).not.toMatch(/display:\s*none/)
    })

    it('reserves room above the plot for the peak\'s label, and keeps a label on one line', () => {
      // 11px of text, its 4px gap and a margin: a bar that reaches the top of the axis puts its label above the plot.
      expect(px(rule('.bo-hours__chart'), 'padding-top')).toBeGreaterThanOrEqual(18)
      expect(rule('.bo-hours__value')).toMatch(/white-space:\s*nowrap/)
    })

    it('lets the chart shrink inside its card rather than push the page sideways', () => {
      for (const selector of ['.bo-hours', '.bo-hours__chart', '.bo-hours__main']) {
        const declarations = rule(selector)
        expect(declarations, selector).toMatch(/min-width:\s*0/)
      }
      expect(rule('.bo-hours__main')).toMatch(/flex:\s*1\b/)
    })

    it('shows keyboard focus on a bar, inside the column so a neighbour cannot cover it', () => {
      const focus = rule('.bo-hours__bar:focus-visible')
      expect(focus).toMatch(/outline:\s*2px solid var\(--bo-accent\)/)
      expect(focus).toMatch(/outline-offset:\s*-2px/)
    })

    it('colours the bars from the tokens: the accent, and its dark step on the hovered one', () => {
      expect(rule('.bo-hours__fill')).toMatch(/background:\s*var\(--bo-accent\)/)
      expect(rule('.bo-hours__bar--on .bo-hours__fill')).toMatch(/background:\s*var\(--bo-accent-dark\)/)
      // Text wears text tokens, never the data colour.
      for (const selector of ['.bo-hours__value', '.bo-hours__tick', '.bo-hours__y', '.bo-hours__status-text']) {
        expect(rule(selector), selector).not.toMatch(/--bo-accent/)
      }
      expect(rule('.bo-hours__tick--on')).toMatch(/color:\s*var\(--bo-ink\)/)
    })

    it('writes no raw colour anywhere in the card\'s rules', () => {
      const rules = [...css().matchAll(/\.bo-hours[^{]*\{[^}]*\}/g)].map((m) => m[0])
      expect(rules.length).toBeGreaterThan(15)
      for (const r of rules) expect(r).not.toMatch(/#[0-9a-f]{3,8}\b|rgba?\(/i)
    })

    it('draws the mid gridline at half the plot, which is where the middle tick says it is', () => {
      const plot = rule('.bo-hours__plot')
      expect(plot).toMatch(/linear-gradient\(to top,\s*transparent 49\.5%,\s*var\(--bo-divider\) 49\.5%,\s*var\(--bo-divider\) 50\.5%,\s*transparent 50\.5%\)/)
      expect(plot).toMatch(/border-bottom:\s*1px solid var\(--bo-input-border\)/)
      expect(plot).toMatch(/align-items:\s*flex-end/)
      expect(rule('.bo-hours__y')).toMatch(/justify-content:\s*space-between/)
    })
  })
  describe('the four overview panels (categories, waiters, cancellations, open tables)', () => {
    const css = () => read('components.css')
    const rule = (selector) => {
      const escaped = selector.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')
      const found = [...css().matchAll(new RegExp(`(?:^|\\n)${escaped}\\s*\\{([^}]*)\\}`, 'g'))].map((m) => m[1])
      expect(found.length, selector).toBe(1)
      return found[0]
    }
    const decls = (declarations) =>
      Object.fromEntries(
        declarations.split(';').map((d) => d.trim()).filter(Boolean).map((d) => [d.slice(0, d.indexOf(':')).trim(), d.slice(d.indexOf(':') + 1).trim()]),
      )
    // The tracks of a `grid-template-columns` value, top level only (a space inside minmax() or repeat() is not a split).
    const tracks = (value) => {
      const out = []
      let depth = 0
      let current = ''
      for (const ch of value) {
        if (ch === '(') depth++
        if (ch === ')') depth--
        if (ch === ' ' && depth === 0) {
          if (current) out.push(current)
          current = ''
        } else current += ch
      }
      if (current) out.push(current)
      return out
    }
    const panelRules = () => [...css().matchAll(/\.bo-rep-(?:panel|cats|waiters|cancels|open)[^{]*\{[^}]*\}/g)].map((m) => m[0])

    it('lays the category bars out in ONE grid whose track column is the same width on every row', () => {
      // A bar's width is a share of its track. With a grid per row the track would be as wide as that row's name and
      // amount leave it, and 20% on one row would be a different length from 20% on the next. One grid, rows that
      // vanish (`display: contents`), and a track that may shrink to zero but takes everything else.
      const list = decls(rule('.bo-rep-cats__list'))
      expect(list.display).toBe('grid')
      const columns = tracks(list['grid-template-columns'])
      expect(columns).toHaveLength(4)
      expect(columns[1]).toBe('minmax(0, 1fr)')
      expect(decls(rule('.bo-rep-cats__row')).display).toBe('contents')
      // And the phone's redefinition keeps the same shape.
      const phone = css().match(/@media \(max-width: 599\.98px\) \{\s*\.bo-rep-panel \{[\s\S]*?\n\}/)[0]
      const small = phone.match(/\.bo-rep-cats__list \{[^}]*grid-template-columns:\s*([^;]*);/)[1]
      expect(tracks(small)).toHaveLength(4)
      expect(tracks(small)[1]).toBe('minmax(0, 1fr)')
    })

    it('draws the category bar as a block inside a block track: nothing beside it can squeeze a full bar, and nothing floors or caps it', () => {
      expect(decls(rule('.bo-rep-cats__track')).display).toBe('block')
      expect(decls(rule('.bo-rep-cats__track'))['min-width']).toBe('0')
      const bar = decls(rule('.bo-rep-cats__bar'))
      expect(bar.display).toBe('block')
      expect(bar.height).toBe('14px')
      for (const property of ['width', 'min-width', 'max-width', 'flex', 'flex-shrink']) expect(bar[property], property).toBeUndefined()
      expect(bar.background).toBe('var(--bo-accent)')
    })

    it('keeps the category name on one line with an ellipsis, and every figure on one line', () => {
      const name = decls(rule('.bo-rep-cats__name'))
      expect(name.overflow).toBe('hidden')
      expect(name['text-overflow']).toBe('ellipsis')
      expect(name['white-space']).toBe('nowrap')
      expect(name['min-width']).toBe('0')
      for (const selector of ['.bo-rep-cats__pct', '.bo-rep-cats__amount']) expect(decls(rule(selector))['white-space'], selector).toBe('nowrap')
    })

    it('gives the waiter table six columns in the grid the header and every row share, and scrolls it sideways rather than clipping one', () => {
      const grid = decls(rule('.bo-rep-waiters__grid'))
      expect(grid.display).toBe('grid')
      // 1.2fr, 0.8fr and four of 1fr: six tracks, each able to shrink (minmax(0, ...)).
      const columns = tracks(grid['grid-template-columns']).flatMap((track) => {
        const repeated = track.match(/^repeat\((\d+),\s*(.*)\)$/)
        return repeated ? Array(Number(repeated[1])).fill(repeated[2]) : [track]
      })
      expect(columns).toHaveLength(6)
      for (const column of columns) expect(column).toMatch(/^minmax\(0,\s*[\d.]+fr\)$/)
      // The wrapper scrolls, and the inner box has a width the six columns fit in, so on a phone it scrolls and does not squeeze.
      expect(decls(rule('.bo-rep-waiters__table'))['overflow-x']).toBe('auto')
      expect(decls(rule('.bo-rep-waiters__table'))['min-width']).toBe('0')
      expect(Number(decls(rule('.bo-rep-waiters__inner'))['min-width'].replace('px', ''))).toBeGreaterThanOrEqual(400)
    })

    it('breaks a waiter\'s name between its words where it can, not inside a surname because the column is narrow', () => {
      expect(decls(rule('.bo-rep-waiters__name'))['overflow-wrap']).toBe('break-word')
    })

    it('makes a waiter row a tap-sized row whose name is a button stretched over all of it, with its focus ring drawn inside', () => {
      const row = decls(rule('.bo-rep-waiters__row'))
      expect(row.position).toBe('relative')
      expect(row['box-sizing']).toBe('border-box')
      expect(row['min-height']).toBe('var(--bo-tap)')
      expect(row.cursor).toBe('pointer')
      const open = decls(rule('.bo-rep-waiters__open'))
      expect(open['text-align']).toBe('inherit')
      expect(open.cursor).toBe('pointer')
      const cover = decls(rule('.bo-rep-waiters__open::after'))
      expect(cover.position).toBe('absolute')
      expect(cover.inset).toBe('0')
      expect(cover.content).toBe("''")
      expect(decls(rule('.bo-rep-waiters__open:focus-visible::after'))['outline-offset']).toBe('-2px')
    })

    it('keeps the cancellation list inside its card: it scrolls past 520px, and a long reason gives way before its count does', () => {
      const list = decls(rule('.bo-rep-cancels__list'))
      expect(list['max-height']).toBe('520px')
      expect(list['overflow-y']).toBe('auto')
      const label = decls(rule('.bo-rep-cancels__chip-label'))
      expect(label.overflow).toBe('hidden')
      expect(label['text-overflow']).toBe('ellipsis')
      expect(label['min-width']).toBe('0')
      expect(decls(rule('.bo-rep-cancels__chip-count')).flex).toBe('none')
      // The chip may shrink to its card and no further; without that its label has nothing to give way to.
      const chip = decls(rule('.bo-rep-cancels__chip'))
      expect(chip['max-width']).toBe('100%')
      expect(chip['min-width']).toBe('0')
    })

    it('lets a long item or reason wrap inside the row instead of pushing the amount out of the card', () => {
      const row = decls(rule('.bo-rep-cancels__row'))
      expect(tracks(row['grid-template-columns'])[1]).toBe('minmax(0, 1fr)')
      for (const selector of ['.bo-rep-cancels__item', '.bo-rep-cancels__sub', '.bo-rep-open__sub']) expect(decls(rule(selector))['overflow-wrap'], selector).toBe('anywhere')
      expect(decls(rule('.bo-rep-cancels__what'))['min-width']).toBe('0')
      expect(decls(rule('.bo-rep-cancels__amount'))['white-space']).toBe('nowrap')
    })

    it('wraps the three open-table tiles instead of cutting a figure when the card is narrow', () => {
      expect(decls(rule('.bo-rep-open__tiles'))['grid-template-columns']).toMatch(/^repeat\(auto-fit,\s*minmax\(\d+px,\s*1fr\)\)$/)
      expect(decls(rule('.bo-rep-open__tile'))['min-width']).toBe('0')
      expect(decls(rule('.bo-rep-open__value'))['overflow-wrap']).toBe('anywhere')
      expect(decls(rule('.bo-rep-open__row'))['grid-template-columns']).toMatch(/minmax\(0,\s*1fr\)/)
    })

    it('lets every panel shrink inside the page grid, and writes no raw colour in any of their rules', () => {
      expect(decls(rule('.bo-rep-panel'))['min-width']).toBe('0')
      const rules = panelRules()
      expect(rules.length).toBeGreaterThan(40)
      for (const r of rules) expect(r).not.toMatch(/#[0-9a-f]{3,8}\b|rgba?\(/i)
    })

    // The declarations a panel's layout RESTS ON besides its tracks and its overflow: which way a box flows, whether it
    // wraps, how its children and its text align, and what is positioned or reordered. They are pinned EXACTLY, as a map
    // over every `.bo-rep-` rule, so changing one, adding one (a `direction: rtl`, a `display: flex` where a grid is
    // wanted) or giving a new rule layout without saying so here all fail. A pin protects the declaration it names, so
    // this names all of them. `@phone ` is the rule inside the phone media block.
    it('pins every flow, wrap, alignment and positioning declaration of the panels exactly', () => {
      const LAYOUT = ['display', 'flex-direction', 'flex-wrap', 'align-items', 'justify-content', 'text-align', 'direction', 'position', 'order', 'float', 'writing-mode', 'align-self', 'justify-self', 'grid-auto-flow', 'inset']
      const found = {}
      // `@media print` blocks are read apart from the screen rules: their rules are indented like the phone block's, and
      // a print rule must neither pass for a phone rule nor collide with the screen rule of the same selector.
      const PRINT = /@media print \{[\s\S]*?\n\}/g
      const scan = (text, indented) => {
        for (const m of text.matchAll(/(?:^|\n)([ \t]*)(\.bo-rep-[^{]*)\{([^}]*)\}/g)) {
          const key = (indented ? '@print ' : m[1] ? '@phone ' : '') + m[2].trim()
          expect(found[key], `${key} is declared twice`).toBeUndefined()
          const d = decls(m[3])
          found[key] = Object.fromEntries(LAYOUT.filter((p) => p in d).map((p) => [p, d[p]]))
        }
      }
      scan(css().replace(PRINT, ''), false)
      for (const block of css().match(PRINT) || []) scan(block, true)
      const column = { display: 'flex', 'flex-direction': 'column' }
      expect(found).toEqual({
        '.bo-rep-panel': column,
        '.bo-rep-panel__head': { display: 'flex', 'flex-wrap': 'wrap', 'align-items': 'baseline', 'justify-content': 'space-between' },
        '.bo-rep-panel__title': {},
        '.bo-rep-panel__note': {},
        '.bo-rep-cats__list': { display: 'grid', 'align-items': 'center' },
        '.bo-rep-cats__row': { display: 'contents' },
        '.bo-rep-cats__name': {},
        '.bo-rep-cats__track': { display: 'block' },
        '.bo-rep-cats__bar': { display: 'block' },
        '.bo-rep-cats__pct': { 'text-align': 'right' },
        '.bo-rep-cats__amount': { 'text-align': 'right' },
        '.bo-rep-waiters__all': {},
        '.bo-rep-waiters__table': {},
        '.bo-rep-waiters__inner': column,
        '.bo-rep-waiters__grid': { display: 'grid', 'align-items': 'center' },
        '.bo-rep-waiters__header': {},
        '.bo-rep-waiters__row': { 'text-align': 'left', position: 'relative' },
        '.bo-rep-waiters__row:hover': {},
        '.bo-rep-waiters__name': {},
        '.bo-rep-waiters__open': { 'text-align': 'inherit' },
        '.bo-rep-waiters__open::after': { position: 'absolute', inset: '0' },
        '.bo-rep-waiters__open:focus-visible': {},
        '.bo-rep-waiters__open:focus-visible::after': {},
        '.bo-rep-waiters__num': { 'text-align': 'right' },
        '.bo-rep-waiters__sales': {},
        '.bo-rep-cancels__chips': { display: 'flex', 'flex-wrap': 'wrap' },
        '.bo-rep-cancels__chip': { display: 'inline-flex', 'align-items': 'center' },
        '.bo-rep-cancels__chip-label': {},
        '.bo-rep-cancels__chip-count': {},
        '.bo-rep-cancels__list': column,
        '.bo-rep-cancels__row': { display: 'grid', 'align-items': 'center' },
        '.bo-rep-cancels__when': column,
        '.bo-rep-cancels__date': {},
        '.bo-rep-cancels__what': column,
        '.bo-rep-cancels__item': {},
        '.bo-rep-cancels__sub': {},
        '.bo-rep-cancels__amount': {},
        '.bo-rep-cancels__capped': {},
        '.bo-rep-open__tiles': { display: 'grid' },
        '.bo-rep-open__tile': column,
        '.bo-rep-open__label': {},
        '.bo-rep-open__value': {},
        '.bo-rep-open__note': {},
        '.bo-rep-open__list': column,
        '.bo-rep-open__row': { display: 'grid', 'align-items': 'center' },
        '.bo-rep-open__table': {},
        '.bo-rep-open__sub': {},
        '.bo-rep-open__total': {},
        '.bo-rep-wd': { display: 'grid', 'align-items': 'start' },
        '.bo-rep-wd__picker': { position: 'sticky' },
        '.bo-rep-wd__picker-title': {},
        '.bo-rep-wd__who': { display: 'flex', 'flex-direction': 'column', 'text-align': 'left' },
        '.bo-rep-wd__who[aria-pressed="true"]': {},
        '.bo-rep-wd__who:focus-visible': {},
        '.bo-rep-wd__line': { display: 'flex', 'justify-content': 'space-between', 'align-items': 'baseline' },
        '.bo-rep-wd__name': {},
        '.bo-rep-wd__sales': {},
        '.bo-rep-wd__sub': {},
        '.bo-rep-wd__shareline': { display: 'flex', 'align-items': 'center' },
        '.bo-rep-wd__track': { display: 'block' },
        '.bo-rep-wd__fill': { display: 'block' },
        '.bo-rep-wd__pct': { 'text-align': 'right' },
        '.bo-rep-wd__note': {},
        '.bo-rep-wd__main': column,
        '.bo-rep-wd__head': { display: 'flex', 'flex-wrap': 'wrap', 'align-items': 'baseline' },
        '.bo-rep-wd__title': {},
        '.bo-rep-wd__period': {},
        '.bo-rep-wd__split': { display: 'grid', 'align-items': 'start' },
        '.bo-rep-wd__split--panels': {},
        '.bo-rep-wd__stack': column,
        '.bo-rep-wd__pace': {},
        '.bo-rep-wd__pace-row': { display: 'grid', 'align-items': 'center' },
        '.bo-rep-wd__pace-what': column,
        '.bo-rep-wd__pace-label': {},
        '.bo-rep-wd__pace-sub': {},
        '.bo-rep-wd__pace-value': { 'text-align': 'right' },
        '.bo-rep-wd__pace-value--none': {},
        '@phone .bo-rep-panel': {},
        '@phone .bo-rep-wd': {},
        '@phone .bo-rep-wd__picker': { position: 'static' },
        '@phone .bo-rep-wd__split': {},
        '@phone .bo-rep-wd__split--panels': {},
        '@phone .bo-rep-cats__list': {},
        '@phone .bo-rep-open__row': {},
        // The page itself.
        '.bo-rep-page': column,
        '.bo-rep-body': column,
        '.bo-rep-body.is-loading': {},
        '.bo-rep-pair': { display: 'grid', 'align-items': 'start' },
        '.bo-rep-note': {},
        '.bo-rep-banner': { display: 'flex', 'align-items': 'center', 'flex-wrap': 'wrap' },
        '@print .bo-rep-body.is-loading': {},
        '@print .bo-rep-cancels__list': {},
        '@print .bo-rep-page': {},
        '@print .bo-rep-pair': {},
        '@print .bo-rep-waiters__table': {},
      })
    })

    it('clips nothing a panel draws except the boxes that are meant to scroll or truncate', () => {
      const scrolling = new Set(['.bo-rep-waiters__table', '.bo-rep-cancels__list', '.bo-rep-cats__name', '.bo-rep-cancels__chip-label'])
      for (const text of panelRules()) {
        const selector = text.split('{')[0].trim()
        if (scrolling.has(selector)) continue
        const d = decls(text.slice(text.indexOf('{') + 1, text.lastIndexOf('}')))
        for (const property of ['overflow', 'overflow-x', 'overflow-y', 'clip-path']) expect([undefined, 'visible'], `${property} in ${selector}`).toContain(d[property])
      }
    })
    // The per-waiter view (WaiterDetail). The exhaustive map above pins every flow, wrap and alignment declaration of its
    // rules; these pin the numbers and the overflow behaviour that make it usable at 1280px and at 390px.
    describe('the per-waiter view', () => {
      const wd = () => [...css().matchAll(/(?:^|\n)([ \t]*)(\.bo-rep-wd[^{]*)\{([^}]*)\}/g)].map((m) => ({ phone: m[1] !== '', selector: m[2].trim(), d: decls(m[3]) }))
      const own = (selector) => {
        const found = wd().filter((r) => !r.phone && r.selector === selector)
        expect(found.length, selector).toBe(1)
        return found[0].d
      }
      const narrow = (selector) => {
        const found = wd().filter((r) => r.phone && r.selector === selector)
        expect(found.length, `${selector} in the narrow block`).toBe(1)
        return found[0].d
      }

      it('puts the picker in a 230 to 270px column beside a detail that is free to shrink', () => {
        expect(tracks(own('.bo-rep-wd')['grid-template-columns'])).toEqual(['minmax(230px, 270px)', 'minmax(0, 1fr)'])
        // The detail is a grid item and a flex column: neither may be as wide as its widest figure.
        expect(own('.bo-rep-wd__main')['min-width']).toBe('0')
        expect(own('.bo-rep-wd__stack')['min-width']).toBe('0')
        expect(own('.bo-rep-wd__pace-what')['min-width']).toBe('0')
        expect(own('.bo-rep-wd__name')['min-width']).toBe('0')
      })

      it('stacks the picker above the detail under 900px, and un-sticks it', () => {
        expect(css()).toMatch(/@media \(max-width: 899\.98px\) \{\s*\.bo-rep-wd \{/)
        expect(narrow('.bo-rep-wd')['grid-template-columns']).toBe('minmax(0, 1fr)')
        expect(narrow('.bo-rep-wd__picker').position).toBe('static')
        expect(own('.bo-rep-wd__picker').top).toBe('0')
      })

      it('lays the hours and the pace out 3:2 and the panels out in columns of at least 300px, each collapsing to one column when narrow', () => {
        expect(tracks(own('.bo-rep-wd__split')['grid-template-columns'])).toEqual(['minmax(0, 3fr)', 'minmax(260px, 2fr)'])
        expect(own('.bo-rep-wd__split--panels')['grid-template-columns']).toMatch(/^repeat\(auto-fit,\s*minmax\(300px,\s*1fr\)\)$/)
        expect(narrow('.bo-rep-wd__split')['grid-template-columns']).toBe('minmax(0, 1fr)')
        expect(narrow('.bo-rep-wd__split--panels')['grid-template-columns']).toBe('minmax(0, 1fr)')
      })

      it('gives the pace row a shrinking text column and a value that never wraps, except the "not measured" words', () => {
        expect(own('.bo-rep-wd__pace-row')['grid-template-columns']).toBe('minmax(0, 1fr) auto')
        expect(own('.bo-rep-wd__pace-value')['white-space']).toBe('nowrap')
        expect(own('.bo-rep-wd__pace-value--none')['white-space']).toBe('normal')
        expect(own('.bo-rep-wd__pace-sub')['overflow-wrap']).toBe('anywhere')
      })

      it('lets a long waiter name wrap instead of pushing the sales figure out of the picker, and keeps the figure on one line', () => {
        expect(own('.bo-rep-wd__name')['overflow-wrap']).toBe('anywhere')
        expect(own('.bo-rep-wd__title')['overflow-wrap']).toBe('anywhere')
        expect(own('.bo-rep-wd__sales').flex).toBe('none')
        expect(own('.bo-rep-wd__sales')['white-space']).toBe('nowrap')
        expect(own('.bo-rep-wd__pct').flex).toBe('none')
        expect(own('.bo-rep-wd__pct')['white-space']).toBe('nowrap')
      })

      it('draws the share bar as a block fill in a block track that takes the width the figure leaves it', () => {
        const track = own('.bo-rep-wd__track')
        expect(track.flex).toBe('1')
        expect(track['min-width']).toBe('0')
        expect(track.overflow).toBe('hidden')
        const fill = own('.bo-rep-wd__fill')
        expect(fill.height).toBe('100%')
        // The width is the component's, in style, and nothing here may floor or cap it.
        expect(fill).not.toHaveProperty('width')
        expect(fill).not.toHaveProperty('min-width')
        expect(fill).not.toHaveProperty('max-width')
      })

      it('marks the pressed waiter by its aria-pressed attribute, from the tokens, and keeps a visible focus ring', () => {
        const on = own('.bo-rep-wd__who[aria-pressed="true"]')
        expect(on['border-color']).toBe('var(--bo-accent)')
        expect(on.background).toBe('var(--bo-selected-bg)')
        expect(own('.bo-rep-wd__who:focus-visible').outline).toMatch(/var\(--bo-accent\)/)
        expect(own('.bo-rep-wd__who')['min-height']).toBe('var(--bo-tap)')
      })

      it('gives an UNpressed waiter its own surface, ink and border from the tokens, so a button never falls back to the browser\'s grey', () => {
        const who = own('.bo-rep-wd__who')
        expect(who.background).toBe('var(--bo-surface)')
        expect(who.color).toBe('var(--bo-ink)')
        expect(who.border).toMatch(/var\(--bo-border\)/)
        expect(who.font).toBe('inherit')
        expect(own('.bo-rep-wd__note').color).toBe('var(--bo-ink-3)')
        expect(own('.bo-rep-wd__sub').color).toBe('var(--bo-ink-3)')
        expect(own('.bo-rep-wd__pct').color).toBe('var(--bo-ink-3)')
        expect(own('.bo-rep-wd__track').background).toBe('var(--bo-divider)')
        expect(own('.bo-rep-wd__fill').background).toBe('var(--bo-accent)')
      })

      it('pushes the period to the right end of the heading line', () => {
        expect(own('.bo-rep-wd__period')['margin-left']).toBe('auto')
      })

      it('clips nothing but the share bar\'s own track, and writes no raw colour', () => {
        for (const { selector, d } of wd()) {
          for (const property of ['overflow', 'overflow-x', 'overflow-y', 'clip-path']) {
            if (selector === '.bo-rep-wd__track' && property === 'overflow') continue
            expect([undefined, 'visible'], `${property} in ${selector}`).toContain(d[property])
          }
          for (const [property, value] of Object.entries(d)) expect(value, `${property} in ${selector}`).not.toMatch(/#[0-9a-f]{3,8}\b|rgba?\(/i)
        }
        expect(wd().length).toBeGreaterThan(25)
      })
    })
  })

  // The page that composes the panels (ReportsApp.vue). jsdom applies no stylesheet, so what the page does when it is
  // PRINTED, and how it dims what it is replacing, can only be read here.
  describe('the reports page', () => {
    const css = () => read('components.css')
    const PRINT = /@media print \{[\s\S]*?\n\}/g
    const decls = (declarations) =>
      Object.fromEntries(
        declarations.split(';').map((d) => d.trim()).filter(Boolean).map((d) => [d.slice(0, d.indexOf(':')).trim(), d.slice(d.indexOf(':') + 1).trim()]),
      )
    const screen = () => css().replace(PRINT, '')
    const ruleIn = (text, selector) => {
      const escaped = selector.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')
      const found = [...text.matchAll(new RegExp(`(?:^|\\n)[ \\t]*${escaped}\\s*\\{([^}]*)\\}`, 'g'))].map((m) => decls(m[1]))
      expect(found.length, selector).toBe(1)
      return found[0]
    }
    const printRules = () => {
      const out = []
      for (const block of css().match(PRINT) || []) {
        for (const m of block.matchAll(/(?:^|\n)[ \t]+([^{\n]+)\{([^}]*)\}/g)) out.push({ selectors: m[1].split(',').map((x) => x.trim()), d: decls(m[2]) })
      }
      return out
    }
    const printRule = (selector) => {
      const found = printRules().filter((r) => r.selectors.includes(selector))
      expect(found.length, `${selector} in a print block`).toBe(1)
      return found[0].d
    }

    it('puts two panels side by side from 320px each and stacks them below that, without overflowing a narrower container', () => {
      expect(ruleIn(screen(), '.bo-rep-pair')['grid-template-columns']).toBe('repeat(auto-fit, minmax(min(320px, 100%), 1fr))')
      expect(ruleIn(screen(), '.bo-rep-pair').gap).toBe('16px')
    })

    it('dims the figures an answer is replacing, and neither hides nor blanks them', () => {
      const d = ruleIn(screen(), '.bo-rep-body.is-loading')
      expect(Number(d.opacity)).toBeGreaterThan(0.3)
      expect(Number(d.opacity)).toBeLessThan(1)
      for (const property of ['display', 'visibility', 'height', 'max-height', 'overflow', 'pointer-events']) expect(d, property).not.toHaveProperty(property)
    })

    it('draws the failure notice from the tokens and writes no raw colour in the page\'s own rules', () => {
      const banner = ruleIn(css(), '.bo-rep-banner')
      expect(banner.background).toBe('var(--bo-red-bg)')
      expect(banner.color).toBe('var(--bo-red-text)')
      for (const selector of ['.bo-rep-page', '.bo-rep-body', '.bo-rep-pair', '.bo-rep-note', '.bo-rep-banner']) {
        for (const [property, value] of Object.entries(ruleIn(screen(), selector))) expect(value, `${property} in ${selector}`).not.toMatch(/#[0-9a-f]{3,8}\b|rgba?\(/i)
      }
    })

    describe('the headline figure', () => {
      it('is never broken inside itself and never clipped: one line, sized to its card', () => {
        // "€269.322,80" in a 158px box broke as "€269.322," / "80", and "€1.284,60" in a phone card as "€1.284,6" / "0",
        // which a glance reads as €1.284,6. `overflow-wrap: anywhere` was the cause: nothing may allow a break in it.
        const d = ruleIn(css(), '.bo-kpi__value')
        expect(d['white-space']).toBe('nowrap')
        expect(d).not.toHaveProperty('overflow-wrap')
        expect(d).not.toHaveProperty('word-break')
        for (const property of ['overflow', 'overflow-x', 'text-overflow']) expect(d, property).not.toHaveProperty(property)
        // The size follows the card's width and the string's length, from the design's 30px down to a floor.
        expect(d['font-size']).toBe('clamp(14px, calc(100cqi / (var(--kpi-chars, 8) * 0.58)), 30px)')
        // The 30px before it is the fallback for a browser without container units.
        expect(css()).toMatch(/\.bo-kpi__value \{[^}]*font-size: 30px; font-size: clamp\(/)
        // `cqi` is the card's own width only if the card is the container.
        expect(ruleIn(css(), '.bo-kpi')['container-type']).toBe('inline-size')
        expect(ruleIn(css(), '.bo-kpi')['min-width']).toBe('0')
      })
    })

    describe('printing', () => {
      it('hides the sidebar, the toast and the overlays', () => {
        const d = printRule('.bo-sidebar')
        expect(d.display).toBe('none !important')
        for (const selector of ['.bo-toast', '.bo-drawer', '.bo-modal']) expect(printRule(selector).display, selector).toBe('none !important')
      })

      it('hides the view tabs, both header buttons, the period and menu rows, the failure and pending notices, the waiter picker and the hour chart hover hint, and says nothing else is hidden', () => {
        const hidden = printRules().filter((r) => r.d.display === 'none !important').flatMap((r) => r.selectors).sort()
        expect(hidden).toEqual([
          '.bo-drawer', '.bo-hours__status', '.bo-modal', '.bo-rep-banner', '.bo-rep-note--pending', '.bo-rep-wd__picker', '.bo-reports-bar .bo-header__actions', '.bo-reports-bar__row:not(:first-child)', '.bo-reports-bar__views', '.bo-sidebar', '.bo-toast',
        ])
      })

      it('keeps the title and the period text on the paper: only the rows after the first are hidden, never the bar or its heading', () => {
        for (const selector of ['.bo-reports-bar', '.bo-header', '.bo-header__title', '.bo-header__summary', '.bo-reports-bar__row']) {
          expect(printRules().flatMap((r) => r.selectors), selector).not.toContain(selector)
        }
        // The first row is the one with the h1, the period text and the view tabs (PeriodBar.vue's template order).
        expect(printRules().flatMap((r) => r.selectors)).toContain('.bo-reports-bar__row:not(:first-child)')
      })

      it('prints the backgrounds the charts are made of, because Chrome and Safari print with "Background graphics" off by default', () => {
        // Every bar of the hour chart, the category share and the waiter share is an element with a background, and so is
        // the mid gridline (a gradient). Without `exact` a printed report is a card with a y-axis, 21 ticks and a peak
        // label over white space. The property is inherited, so it is set once on the page that holds every one of them.
        const d = printRule('.bo-rep-page')
        expect(d['print-color-adjust']).toBe('exact')
        expect(d['-webkit-print-color-adjust']).toBe('exact')
        // Not on the screen, where it would do nothing, and not conditional on anything.
        expect(screen()).not.toMatch(/print-color-adjust/)
        // Every fill that has to print is drawn by a rule with a background, so this stays about backgrounds.
        for (const fill of ['.bo-hours__fill', '.bo-rep-cats__bar', '.bo-rep-wd__fill']) expect(ruleIn(screen(), fill).background, fill).toMatch(/var\(--bo-/)
      })

      it('hides the waiter picker on paper: it is a selection control, and a sheet of it ahead of the report is a wasted page', () => {
        expect(printRule('.bo-rep-wd__picker').display).toBe('none !important')
      })

      it('does not break a card across two pages', () => {
        const rule = printRules().find((r) => r.selectors.includes('.bo-kpi'))
        expect(rule.selectors.sort()).toEqual(['.bo-hours', '.bo-kpi', '.bo-rep-panel'])
        expect(rule.d['break-inside']).toBe('avoid')
      })

      it('prints the whole cancellation list, not the first 520px of it, and prints no dimming', () => {
        const list = printRule('.bo-rep-cancels__list')
        expect(list['max-height']).toBe('none')
        expect(list.overflow).toBe('visible')
        expect(printRule('.bo-rep-body.is-loading').opacity).toBe('1')
      })

      it('prints the waiter table whole: one column of panels, and no sideways scroll that paper cannot do', () => {
        // On paper the two panel columns are ~350px, and the table is six columns over a 440px minimum: left scrolling it
        // lost ANAPELATI and AKYROSEIS, printed a scrollbar track and broke a name mid-word.
        expect(printRule('.bo-rep-pair')['grid-template-columns']).toBe('1fr')
        expect(printRule('.bo-rep-waiters__table').overflow).toBe('visible')
        expect(Number(ruleIn(screen(), '.bo-rep-waiters__inner')['min-width'].replace('px', ''))).toBeGreaterThan(350)
      })

      it('shows the menu as text on paper and nowhere on the screen, and names the pending notice and the hint it hides', () => {
        expect(printRule('.bo-reports-bar__print-menu').display).toBe('inline')
        expect(ruleIn(screen(), '.bo-reports-bar__print-menu').display).toBe('none')
        // The truncation note shares `.bo-rep-note` and must keep printing: only the pending one is hidden.
        expect(printRules().flatMap((r) => r.selectors)).not.toContain('.bo-rep-note')
      })

      it('lets the shell paginate: a flex row does not break across pages in every browser', () => {
        expect(printRule('.bo-shell').display).toBe('block')
      })

      it('puts every one of those rules inside a print block and none of them on the screen', () => {
        const on = screen()
        expect(on).not.toMatch(/\.bo-reports-bar__views[^{]*\{[^}]*display:\s*none/)
        expect(on).not.toMatch(/\.bo-rep-banner[^{]*\{[^}]*display:\s*none/)
        expect(on).not.toMatch(/break-inside/)
        expect(ruleIn(on, '.bo-rep-cancels__list')['max-height']).toBe('520px')
      })
    })
  })
})
