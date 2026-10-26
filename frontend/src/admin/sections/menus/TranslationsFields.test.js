import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import TranslationsFields from './TranslationsFields.vue'

const languages = [{ id: 2, code: 'el_GR', name: 'Ελληνικά' }, { id: 1, code: 'en_EN', name: 'English' }, { id: 3, code: 'de_DE', name: 'Deutsch' }]
const value = { 2: { name: 'Χωριάτικη', description: 'Με φέτα' }, 1: { name: 'Greek salad', description: '' }, 3: { name: '', description: '' } }

describe('TranslationsFields', () => {
  it('shows the default-language fields, the summary and placeholders from the default values', async () => {
    const w = mount(TranslationsFields, { props: { modelValue: value, languages, defaultLanguageId: 2, withDescription: true, errors: {} } })
    expect(w.find('[data-test="name-default"]').element.value).toBe('Χωριάτικη')
    expect(w.find('.bo-field__label').text()).toBe('Όνομα (EL)')
    expect(w.find('[data-test="description-default"]').element.value).toBe('Με φέτα')
    expect(w.find('[data-test="others-summary"]').text()).toBe('EN ✓ · DE λείπει')
    expect(w.find('[data-test="name-en_EN"]').exists()).toBe(false)
    await w.find('[data-test="others-toggle"]').trigger('click')
    expect(w.find('[data-test="name-de_DE"]').attributes('placeholder')).toBe('Χωριάτικη')
    expect(w.find('[data-test="description-de_DE"]').attributes('placeholder')).toBe('Με φέτα')
    expect(w.text()).toContain('οι πελάτες βλέπουν το EL κείμενο')
  })

  it('emits a new object on input and renders the name error', async () => {
    const w = mount(TranslationsFields, { props: { modelValue: value, languages, defaultLanguageId: 2, withDescription: false, errors: { name: 'Δώστε όνομα' } } })
    expect(w.find('[data-test="description-default"]').exists()).toBe(false)
    expect(w.find('.bo-field.is-error .bo-field__hint').text()).toBe('Δώστε όνομα')
    await w.find('[data-test="name-default"]').setValue('Νέο')
    const emitted = w.emitted('update:modelValue')[0][0]
    expect(emitted[2].name).toBe('Νέο')
    expect(emitted).not.toBe(value)
    expect(value[2].name).toBe('Χωριάτικη')
  })

  it('hides the collapsible when only the default language is active', () => {
    const w = mount(TranslationsFields, { props: { modelValue: { 2: { name: 'A' } }, languages: [languages[0]], defaultLanguageId: 2, withDescription: false, errors: {} } })
    expect(w.find('[data-test="others-toggle"]').exists()).toBe(false)
  })

  it('gives two locales sharing a two-letter code a field each', async () => {
    const pt = [{ id: 2, code: 'el_GR', name: 'Ελληνικά' }, { id: 8, code: 'pt_PT', name: 'Portugues PT' }, { id: 9, code: 'pt_BR', name: 'Portugues BR' }]
    const model = { 2: { name: 'Ψωμί' }, 8: { name: 'Pao PT' }, 9: { name: 'Pao BR' } }
    const w = mount(TranslationsFields, { props: { modelValue: model, languages: pt, defaultLanguageId: 2, withDescription: false, errors: {} } })
    expect(w.find('[data-test="others-summary"]').text()).toBe('PT-PT ✓ · PT-BR ✓')
    await w.find('[data-test="others-toggle"]').trigger('click')
    expect(w.find('[data-test="name-pt_PT"]').element.value).toBe('Pao PT')
    expect(w.find('[data-test="name-pt_BR"]').element.value).toBe('Pao BR')
    await w.find('[data-test="name-pt_BR"]').setValue('Paozinho')
    const emitted = w.emitted('update:modelValue')[0][0]
    expect(emitted[9].name).toBe('Paozinho')
    expect(emitted[8].name).toBe('Pao PT')
  })


  it('renders an error instead of fields when the default language is missing from the list', () => {
    const w = mount(TranslationsFields, { props: { modelValue: {}, languages: [languages[1]], defaultLanguageId: 7, withDescription: true, errors: {} } })
    expect(w.find('[data-test="no-default"]').exists()).toBe(true)
    expect(w.find('[data-test="name-default"]').exists()).toBe(false)
    expect(w.find('[data-test="others-toggle"]').exists()).toBe(false)
  })

  it('renders the same error when there is no default language at all', () => {
    const w = mount(TranslationsFields, { props: { modelValue: {}, languages, defaultLanguageId: null, withDescription: false, errors: {} } })
    expect(w.find('[data-test="no-default"]').exists()).toBe(true)
    expect(w.find('[data-test="name-default"]').exists()).toBe(false)
  })

})
