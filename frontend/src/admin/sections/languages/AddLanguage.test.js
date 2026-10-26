import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import AddLanguage from './AddLanguage.vue'

/**
 * The catalogue as `LanguageApiSupport::payload()` sends it: `{code, locale, native, english}`, in the catalogue's
 * own order, already without the languages that have a row. Deutsch first and Ελληνικά fourth, so neither the
 * alphabet nor the Greek alphabet can stand in for that order.
 */
const catalog = [
  { code: 'de', locale: 'de_DE', native: 'Deutsch', english: 'German' },
  { code: 'nl', locale: 'nl_NL', native: 'Nederlands', english: 'Dutch' },
  { code: 'fr', locale: 'fr_FR', native: 'Français', english: 'French' },
  { code: 'el', locale: 'el_GR', native: 'Ελληνικά', english: 'Greek' },
  { code: 'zh', locale: 'zh_CN', native: '中文', english: 'Chinese' },
]

const mountDialog = (over = {}) => mount(AddLanguage, { props: { catalog, open: true, busy: false, ...over } })
const codes = (w) => w.findAll('[data-test^="pick-"]').map((b) => b.attributes('data-test').replace('pick-', ''))

const type = async (w, hook, value) => {
  const input = w.find(`[data-test="${hook}"]`)
  await input.setValue(value)
}

describe('AddLanguage', () => {
  it('renders nothing while it is closed', () => {
    const w = mountDialog({ open: false })
    expect(w.find('.bo-modal').exists()).toBe(false)
    expect(w.text()).toBe('')
  })

  it('titles the dialog and its submit with the one add key', () => {
    const w = mountDialog()
    expect(w.find('.bo-modal__title').text()).toBe('Προσθήκη γλώσσας')
    expect(w.find('[data-test="submit"]').text()).toBe('Προσθήκη γλώσσας')
  })

  it('lists every catalogue entry it is given, in the catalogue\'s order, with both names', () => {
    const w = mountDialog()
    expect(codes(w)).toEqual(['de', 'nl', 'fr', 'el', 'zh'])
    const first = w.find('[data-test="pick-de"]')
    expect(first.text()).toContain('Deutsch')
    expect(first.text()).toContain('German')
    expect(first.text()).toContain('de_DE')
  })

  it('searches the native name, the English name and the whole code or locale', async () => {
    const w = mountDialog()
    await type(w, 'search', 'deutsch')
    expect(codes(w)).toEqual(['de'])
    await type(w, 'search', 'dutch')
    expect(codes(w)).toEqual(['nl'])
    // A code matches whole, never as a fragment: "el" is inside "Nederlands".
    await type(w, 'search', 'el')
    expect(codes(w)).toEqual(['el'])
    await type(w, 'search', 'zh_CN')
    expect(codes(w)).toEqual(['zh'])
    // Accents and case are folded, as every section's search folds them.
    await type(w, 'search', 'FRANCAIS')
    expect(codes(w)).toEqual(['fr'])
    await type(w, 'search', '')
    expect(codes(w)).toEqual(['de', 'nl', 'fr', 'el', 'zh'])
  })

  it('adds a catalogue language by its code, once, and leaves the closing to the page', async () => {
    const w = mountDialog()
    await w.find('[data-test="pick-fr"]').trigger('click')
    expect(w.emitted('add')).toEqual([[{ code: 'fr' }]])
    expect(w.emitted('close')).toBeUndefined()
  })

  it('offers the free-code escape when nothing matches, and says so', async () => {
    const w = mountDialog()
    await type(w, 'search', 'κλιγκόν')
    expect(codes(w)).toEqual([])
    expect(w.find('[data-test="no-match"]').text()).toBe('Δεν βρέθηκε γλώσσα. Γράψτε τον κωδικό και το όνομά της παρακάτω.')
    expect(w.find('[data-test="code"]').exists()).toBe(true)
    expect(w.find('[data-test="name"]').exists()).toBe(true)
  })

  it('says when the catalogue is spent, and still takes a free code', () => {
    const w = mountDialog({ catalog: [] })
    expect(w.find('[data-test="all-added"]').text()).toBe('Όλες οι γλώσσες του καταλόγου έχουν ήδη προστεθεί.')
    expect(w.find('[data-test="no-match"]').exists()).toBe(false)
    expect(codes(w)).toEqual([])
    expect(w.find('[data-test="code"]').exists()).toBe(true)
  })

  it('labels the free fields as the API names them and adds a locale with a name, once', async () => {
    const w = mountDialog()
    expect(w.findAll('.bo-field__label').map((l) => l.text())).toEqual(['Κωδικός', 'Όνομα'])
    expect(w.findAll('.bo-field__hint').map((h) => h.text())).toEqual(['π.χ. pt ή pt_BR', 'στη γλώσσα της, έως 32 χαρακτήρες'])
    await type(w, 'code', ' pt_BR ')
    await type(w, 'name', ' Português ')
    await w.find('[data-test="submit"]').trigger('click')
    expect(w.emitted('add')).toEqual([[{ locale: 'pt_BR', name: 'Português' }]])
  })

  it('will not submit a free language without both a code and a name', async () => {
    const w = mountDialog()
    expect(w.find('[data-test="submit"]').attributes('disabled')).toBeDefined()
    await type(w, 'code', 'pt')
    expect(w.find('[data-test="submit"]').attributes('disabled')).toBeDefined()
    await type(w, 'name', '   ')
    expect(w.find('[data-test="submit"]').attributes('disabled')).toBeDefined()
    await w.find('[data-test="submit"]').trigger('click')
    expect(w.emitted('add')).toBeUndefined()
    await type(w, 'name', 'Português')
    expect(w.find('[data-test="submit"]').attributes('disabled')).toBeUndefined()
  })

  it('adds nothing while a write is out', async () => {
    const w = mountDialog({ busy: true })
    expect(w.find('[data-test="pick-de"]').attributes('disabled')).toBeDefined()
    await w.find('[data-test="pick-de"]').trigger('click')
    await type(w, 'code', 'pt')
    await type(w, 'name', 'Português')
    expect(w.find('[data-test="submit"]').attributes('disabled')).toBeDefined()
    await w.find('[data-test="submit"]').trigger('click')
    expect(w.emitted('add')).toBeUndefined()
  })

  it('puts a refused field under the field it refused, by the name the API uses for it', async () => {
    const w = mountDialog()
    await type(w, 'code', 'ptbr')
    await type(w, 'name', 'Português')
    await w.find('[data-test="submit"]').trigger('click')
    await w.setProps({ refusal: { fields: { locale: 'Μη έγκυρος κωδικός γλώσσας', name: 'Το όνομα υπάρχει ήδη' }, message: 'Μη έγκυρα δεδομένα' } })
    const fields = w.findAll('.bo-field')
    expect(fields[0].classes()).toContain('is-error')
    expect(fields[0].find('.bo-field__hint').text()).toBe('Μη έγκυρος κωδικός γλώσσας')
    expect(fields[1].find('.bo-field__hint').text()).toBe('Το όνομα υπάρχει ήδη')
    // The field messages say it: the generic one is not repeated beside the button, nor at the top of the dialog.
    expect(w.find('[data-test="form-error"]').exists()).toBe(false)
    expect(w.find('[data-test="dialog-error"]').exists()).toBe(false)
  })

  it('puts a refusal with no field beside the submit it came from', async () => {
    const w = mountDialog()
    await type(w, 'code', 'pt')
    await type(w, 'name', 'Português')
    await w.find('[data-test="submit"]').trigger('click')
    await w.setProps({ refusal: { fields: {}, message: 'Η γλώσσα υπάρχει ήδη' } })
    expect(w.find('[data-test="form-error"]').text()).toBe('Η γλώσσα υπάρχει ήδη')
    expect(w.find('.bo-field.is-error').exists()).toBe(false)
    // Beside the submit, once: the top of the dialog is for a refusal that has nowhere else to go.
    expect(w.find('[data-test="dialog-error"]').exists()).toBe(false)
  })

  it('puts a refused catalogue pick under the row that was clicked, not on the form', async () => {
    const w = mountDialog()
    await w.find('[data-test="pick-nl"]').trigger('click')
    await w.setProps({ refusal: { fields: {}, message: 'Η γλώσσα υπάρχει ήδη' } })
    expect(w.find('[data-test="pick-error-nl"]').text()).toBe('Η γλώσσα υπάρχει ήδη')
    expect(w.findAll('[data-test^="pick-error-"]')).toHaveLength(1)
    expect(w.find('[data-test="form-error"]').exists()).toBe(false)
  })

  it('renders a refusal it cannot pin to a row at the top of the dialog instead of nowhere', async () => {
    const w = mountDialog()
    await w.find('[data-test="pick-nl"]').trigger('click')
    await w.setProps({ refusal: { fields: {}, message: 'Η γλώσσα υπάρχει ήδη' } })
    expect(w.find('[data-test="pick-error-nl"]').exists()).toBe(true)
    expect(w.find('[data-test="dialog-error"]').exists()).toBe(false)
    // The owner types on: the row that was clicked is no longer on screen to carry the message.
    await type(w, 'search', 'deutsch')
    expect(w.findAll('[data-test^="pick-error-"]')).toHaveLength(0)
    expect(w.find('[data-test="dialog-error"]').text()).toBe('Η γλώσσα υπάρχει ήδη')
  })

  it('answers nothing it was not asked: a refusal with no submission behind it is not shown', () => {
    // The `refusal` prop outlives the attempt it describes, so an opening that has submitted nothing has nothing
    // to answer — otherwise a reopened dialog greets the owner with the last refusal.
    const fresh = mountDialog({ refusal: { fields: { locale: 'Μη έγκυρος κωδικός γλώσσας' }, message: 'Μη έγκυρα δεδομένα' } })
    expect(fresh.find('[data-test="dialog-error"]').exists()).toBe(false)
    expect(fresh.find('[data-test="form-error"]').exists()).toBe(false)
    expect(fresh.find('.bo-field.is-error').exists()).toBe(false)
    expect(fresh.text()).not.toContain('Μη έγκυρα δεδομένα')
  })

  it('forgets the search, the typing and a refusal when it is opened again', async () => {
    const w = mountDialog()
    await type(w, 'search', 'deutsch')
    await type(w, 'code', 'pt')
    await type(w, 'name', 'Português')
    await w.find('[data-test="submit"]').trigger('click')
    await w.setProps({ refusal: { fields: { locale: 'Μη έγκυρος κωδικός γλώσσας' }, message: 'Μη έγκυρα δεδομένα' } })
    expect(w.find('.bo-field.is-error').exists()).toBe(true)

    await w.setProps({ open: false })
    await w.setProps({ open: true })
    // Including the one at the top of the dialog: the refusal prop is still set, and it answers nothing now.
    expect(w.find('[data-test="dialog-error"]').exists()).toBe(false)
    expect(w.find('[data-test="form-error"]').exists()).toBe(false)
    expect(w.text()).not.toContain('Μη έγκυρος κωδικός γλώσσας')
    expect(w.find('[data-test="search"]').element.value).toBe('')
    expect(w.find('[data-test="code"]').element.value).toBe('')
    expect(w.find('[data-test="name"]').element.value).toBe('')
    expect(codes(w)).toEqual(['de', 'nl', 'fr', 'el', 'zh'])
    expect(w.find('.bo-field.is-error').exists()).toBe(false)
  })

  it('asks to be closed from the backdrop and from its own button', async () => {
    const w = mountDialog()
    await w.find('.bo-modal__backdrop').trigger('click')
    expect(w.emitted('close')).toHaveLength(1)
    await w.find('[data-test="close"]').trigger('click')
    expect(w.emitted('close')).toHaveLength(2)
  })
})
