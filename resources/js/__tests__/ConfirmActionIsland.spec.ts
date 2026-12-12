import { flushPromises, mount } from '@vue/test-utils'
import { expect, it, vi } from 'vitest'
import ConfirmActionIsland from '@/components/ConfirmActionIsland.vue'

it('returns focus to the confirmation button after Escape', async () => {
  const wrapper = mount(ConfirmActionIsland, {
    attachTo: document.body,
    props: { triggerText: 'Delete idea', title: 'Delete idea?', description: 'Confirm deletion.' },
  })

  try {
    const trigger = wrapper.get('button')
    trigger.element.focus()
    await trigger.trigger('click')
    await flushPromises()
    await vi.waitFor(() => expect(document.activeElement?.textContent?.trim()).toBe('Cancel'))

    document.activeElement?.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }))
    await vi.waitFor(() => expect(document.querySelector('[role="alertdialog"]')).toBeNull())
    await vi.waitFor(() => expect(document.activeElement).toBe(trigger.element))
  } finally {
    wrapper.unmount()
  }
})
