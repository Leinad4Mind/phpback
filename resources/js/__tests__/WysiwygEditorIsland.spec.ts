import { flushPromises, mount } from '@vue/test-utils'
import { expect, it } from 'vitest'
import WysiwygEditorIsland from '@/components/WysiwygEditorIsland.vue'

it('focuses and identifies the rich-text field when a required description is blank', async () => {
  const wrapper = mount(WysiwygEditorIsland, {
    attachTo: document.body,
    props: { name: 'description', required: true, labelledBy: 'description-label' },
  })

  try {
    await flushPromises()
    const textarea = wrapper.get('textarea')
    const editor = wrapper.get('[role="textbox"]')
    expect(editor.attributes('aria-labelledby')).toBe('description-label')
    expect(editor.attributes('aria-required')).toBe('true')

    expect(textarea.element.checkValidity()).toBe(false)
    await flushPromises()
    expect(document.activeElement).toBe(editor.element)
    expect(editor.attributes('aria-invalid')).toBe('true')
    expect(wrapper.get('[role="alert"]').text()).not.toBe('')
  } finally {
    wrapper.unmount()
  }
})
