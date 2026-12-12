import { afterEach, expect, it } from 'vitest'
import { initIdeaDraft } from '@/lib/ideaDraft'

afterEach(() => {
  localStorage.clear()
  document.body.replaceChildren()
})

function openDraft(account: number, retry = false) {
  document.body.innerHTML = `
    <form data-idea-draft="http://localhost/profile/${account}" ${retry ? 'data-idea-retry' : ''}>
      <input name="draft_revision">
      <input name="title" value="${retry ? 'Submitted title' : ''}">
      <select name="category"><option value=""></option><option value="5">General</option></select>
      <div data-vue-component="WysiwygEditorIsland" data-props='{"initialContent":""}'></div>
      <div data-vue-component="TagsInputIsland" data-props='{"initialTags":""}'></div>
      <textarea name="description"></textarea>
      <input name="tags" type="hidden">
      <input name="attachment" type="file">
      <p data-idea-draft-status data-saved-message="Saved" data-error-message="Error"></p>
      <button data-idea-draft-discard hidden>Discard</button>
    </form>
  `
  initIdeaDraft()
  return document.querySelector('form')!
}

function typeIn(form: HTMLFormElement, name: string, value: string) {
  const field = form.elements.namedItem(name) as HTMLInputElement
  field.value = value
  field.dispatchEvent(new Event('input', { bubbles: true }))
}

function publish(account: number, revision: FormDataEntryValue | null) {
  document.body.innerHTML = `<span data-clear-idea-draft="http://localhost/profile/${account}" data-draft-revision="${revision}"></span>`
  initIdeaDraft()
}

it('restores text and category for the same account, and prefers the submitted values on retry', () => {
  let form = openDraft(1)
  typeIn(form, 'title', 'Idea in progress')
  typeIn(form, 'category', '5')
  typeIn(form, 'description', '<p>Draft content</p>')
  typeIn(form, 'tags', 'ui')
  expect(form.querySelector('[data-idea-draft-status]')?.textContent).toBe('Saved')

  expect(new FormData(openDraft(2)).get('title')).toBe('')
  expect(new FormData(openDraft(1, true)).get('title')).toBe('Submitted title')
  form = openDraft(1)
  const data = new FormData(form)
  expect(data.get('title')).toBe('Idea in progress')
  expect(data.get('category')).toBe('5')
  expect(form.querySelector('[data-vue-component="WysiwygEditorIsland"]')?.getAttribute('data-props')).toBe('{"initialContent":"<p>Draft content</p>"}')
  expect(form.querySelector('[data-vue-component="TagsInputIsland"]')?.getAttribute('data-props')).toBe('{"initialTags":"ui"}')
})

it('clears only the saved revision that was published', () => {
  let form = openDraft(1)
  typeIn(form, 'title', 'Earlier revision')
  const earlier = new FormData(form).get('draft_revision')
  typeIn(form, 'title', 'Newer revision')
  const newer = new FormData(form).get('draft_revision')

  publish(1, earlier)
  form = openDraft(1)
  expect(new FormData(form).get('title')).toBe('Newer revision')
  publish(1, newer)
  expect(new FormData(openDraft(1)).get('title')).toBe('')
})
