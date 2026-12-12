const fields = ['title', 'category', 'description', 'tags'] as const
type Field = typeof fields[number]
type Draft = Record<Field, string> & { revision: string }

function readDraft(key: string): Draft | null {
  const raw = localStorage.getItem(key)
  if (!raw) return null

  try {
    const draft: Partial<Draft> | null = JSON.parse(raw)
    if (draft && typeof draft.revision === 'string' && fields.every(field => typeof draft[field] === 'string')) {
      return draft as Draft
    }
  } catch {
    // An unreadable draft can be replaced when the user types again.
  }
  return null
}

function storageKey(account: string) {
  return `phpback:idea-draft:${account}`
}

function restoreIsland(form: HTMLFormElement, component: string, prop: string, value: string) {
  const island = form.querySelector<HTMLElement>(`[data-vue-component="${component}"]`)
  if (island) {
    const props = JSON.parse(island.dataset.props ?? '{}')
    island.dataset.props = JSON.stringify({ ...props, [prop]: value })
  }
}

export function initIdeaDraft(root: ParentNode = document) {
  const published = root.querySelector<HTMLElement>('[data-clear-idea-draft]')
  if (published?.dataset.clearIdeaDraft && published.dataset.draftRevision) {
    try {
      const key = storageKey(published.dataset.clearIdeaDraft)
      if (readDraft(key)?.revision === published.dataset.draftRevision) localStorage.removeItem(key)
    } catch {
      // Publication succeeds even when browser storage is unavailable.
    }
  }

  const form = root.querySelector<HTMLFormElement>('form[data-idea-draft]')
  const revision = form?.querySelector<HTMLInputElement>('[name="draft_revision"]')
  const status = form?.querySelector<HTMLElement>('[data-idea-draft-status]')
  const discard = form?.querySelector<HTMLButtonElement>('[data-idea-draft-discard]')
  if (!form?.dataset.ideaDraft || !revision || !status || !discard) return

  const key = storageKey(form.dataset.ideaDraft)
  const title = form.querySelector<HTMLInputElement>('[name="title"]')
  const category = form.querySelector<HTMLSelectElement>('[name="category"]')
  if (!title || !category) return

  const showState = (state: 'saved' | 'error' | '') => {
    const messages = { saved: status.dataset.savedMessage, error: status.dataset.errorMessage, '': '' }
    status.textContent = messages[state] ?? ''
    discard.hidden = state !== 'saved'
  }

  try {
    const draft = readDraft(key)
    if (draft && !form.hasAttribute('data-idea-retry')) {
      title.value = draft.title
      category.value = draft.category
      if (category.selectedIndex === -1) category.value = ''
      restoreIsland(form, 'WysiwygEditorIsland', 'initialContent', draft.description)
      restoreIsland(form, 'TagsInputIsland', 'initialTags', draft.tags)
      revision.value = draft.revision
    }
    if (draft && draft.revision === revision.value) showState('saved')
  } catch {
    showState('error')
  }

  const save = (event: Event) => {
    const field = event.target
    if (!(field instanceof HTMLElement) || !fields.some(name => name === field.getAttribute('name'))) return

    const data = new FormData(form)
    const draft = {
      title: String(data.get('title') ?? ''),
      category: String(data.get('category') ?? ''),
      description: String(data.get('description') ?? ''),
      tags: String(data.get('tags') ?? ''),
    }

    try {
      if (Object.values(draft).some(value => value.trim() !== '')) {
        const bytes = crypto.getRandomValues(new Uint8Array(16))
        const nextRevision = Array.from(bytes, byte => byte.toString(16).padStart(2, '0')).join('')
        localStorage.setItem(key, JSON.stringify({ ...draft, revision: nextRevision }))
        revision.value = nextRevision
        showState('saved')
      } else {
        if (readDraft(key)?.revision === revision.value) localStorage.removeItem(key)
        revision.value = ''
        showState('')
      }
    } catch {
      showState('error')
    }
  }

  form.addEventListener('input', save)
  form.addEventListener('change', save)
  discard.addEventListener('click', () => {
    try {
      if (readDraft(key)?.revision === revision.value) localStorage.removeItem(key)
      window.location.assign(form.dataset.draftUrl ?? window.location.href)
    } catch {
      showState('error')
    }
  })
}
