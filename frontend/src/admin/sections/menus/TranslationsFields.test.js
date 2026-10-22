import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import TranslationsFields from './TranslationsFields.vue'

const languages = [{ id: 2, code: 'el', name: 'Ελληνικά' }, { id: 1, code: 'en', name: 'English' }, { id: 3, code: 'de', name: 'Deutsch' }]
const value = { el: { name: 'Χωριάτικη', description: 'Με φέτα' }, en: { name: 'Greek salad', description: '' }, de: { name: '', description: '' } }

describe('TranslationsFields', () => {
  it('shows the default-language fields, the summary and placeholders from the default values', async () => {
    const w = mount(TranslationsFields, { props: { modelValue: value, languages, defaultLanguage: 'el', withDescription: true, errors: {} } })
    expect(w.find('[data-test="name-default"]').element.value).toBe('Χωριάτικη')
    expect(w.find('.bo-field__label').text()).toBe('Όνομα (EL)')
    expect(w.find('[data-test="description-default"]').element.value).toBe('Με φέτα')
    expect(w.find('[data-test="others-summary"]').text()).toBe('EN ✓ · DE λείπει')
    expect(w.find('[data-test="name-en"]').exists()).toBe(false)
    await w.find('[data-test="others-toggle"]').trigger('click')
    expect(w.find('[data-test="name-de"]').attributes('placeholder')).toBe('Χωριάτικη')
    expect(w.find('[data-test="description-de"]').attributes('placeholder')).toBe('Με φέτα')
    expect(w.text()).toContain('οι πελάτες βλέπουν το EL κείμενο')
  })

  it('emits a new object on input and renders the name error', async () => {
    const w = mount(TranslationsFields, { props: { modelValue: value, languages, defaultLanguage: 'el', withDescription: false, errors: { name: 'Δώστε όνομα' } } })
    expect(w.find('[data-test="description-default"]').exists()).toBe(false)
    expect(w.find('.bo-field.is-error .bo-field__hint').text()).toBe('Δώστε όνομα')
    await w.find('[data-test="name-default"]').setValue('Νέο')
    const emitted = w.emitted('update:modelValue')[0][0]
    expect(emitted.el.name).toBe('Νέο')
    expect(emitted).not.toBe(value)
    expect(value.el.name).toBe('Χωριάτικη')
  })

  it('hides the collapsible when only the default language is active', () => {
    const w = mount(TranslationsFields, { props: { modelValue: { el: { name: 'A' } }, languages: [languages[0]], defaultLanguage: 'el', withDescription: false, errors: {} } })
    expect(w.find('[data-test="others-toggle"]').exists()).toBe(false)
  })
})
