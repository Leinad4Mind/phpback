import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, expect, it, vi } from 'vitest'
import IdeaPreviewIsland from '@/components/IdeaPreviewIsland.vue'
import { resetCsrf } from '@/lib/csrf'

afterEach(() => {
  vi.unstubAllGlobals()
  resetCsrf()
  document.body.replaceChildren()
})

it('previews the current form without uploading the attachment and refreshes the publish token', async () => {
  const form = document.createElement('form')
  form.innerHTML = `
    <input type="hidden" name="csrf" value="before">
    <input name="title" value="My draft title">
    <textarea name="description"><p>My description</p></textarea>
    <input name="attachment" type="file">
    <div></div>
  `
  document.body.append(form)
  const file = new File(['report'], 'report.docx')
  Object.defineProperty(form.elements.namedItem('attachment'), 'files', { value: [file] })
  const fetch = vi.fn(async (_url: string, { body }: RequestInit) => {
    expect([...(body as FormData).entries()]).toEqual([
      ['description', '<p>My description</p>'],
      ['csrf', 'before'],
    ])
    return {
      ok: true,
      json: async () => ({
        success: true,
        description: '<a href="https://example.com">Check link</a>',
        csrfHash: 'after',
      }),
    }
  })
  vi.stubGlobal('fetch', fetch)
  const wrapper = mount(IdeaPreviewIsland, {
    attachTo: form.lastElementChild!,
    props: {
      endpoint: '/action/preview-idea',
      csrfTokenName: 'csrf',
      labels: { preview: 'Preview', close: 'Close', checkLinks: 'Check the links', attachment: 'Attachment', error: 'Error' },
    },
  })

  const trigger = wrapper.get('button')
  expect(trigger.attributes('type')).toBe('button')
  await trigger.trigger('click')
  await flushPromises()
  expect(fetch).toHaveBeenCalledOnce()
  expect(wrapper.get('section').text()).toContain('My draft title')
  expect(wrapper.get('section').text()).toContain('report.docx')
  expect(wrapper.get('section a').attributes('target')).toBe('_blank')
  expect(new FormData(form).get('csrf')).toBe('after')
  await wrapper.get('section button').trigger('click')
  expect(wrapper.find('section').exists()).toBe(false)
  wrapper.unmount()
})
