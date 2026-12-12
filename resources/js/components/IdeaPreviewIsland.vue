<script setup lang="ts">
import { nextTick, onBeforeUnmount, ref, shallowRef } from 'vue'
import { Eye } from '@lucide/vue'
import { csrfState, initCsrf, postForm, type JsonResponse } from '@/lib/csrf'

const props = defineProps<{
  endpoint: string
  csrfTokenName: string
  labels: {
    preview: string
    close: string
    checkLinks: string
    attachment: string
    error: string
  }
}>()

const trigger = ref<HTMLButtonElement>()
const panel = ref<HTMLElement>()
const busy = ref(false)
const failed = ref(false)
const preview = shallowRef<{ title: string; description: string; attachment: File | null }>()
const attachmentUrl = ref('')
const hasLinks = ref(false)
const imageTypes = ['image/jpeg', 'image/png', 'image/gif']

function releaseAttachment() {
  if (attachmentUrl.value) URL.revokeObjectURL(attachmentUrl.value)
  attachmentUrl.value = ''
}

function close() {
  preview.value = undefined
  releaseAttachment()
  trigger.value?.focus()
}

async function show() {
  const form = trigger.value?.form
  const csrf = form?.elements.namedItem(props.csrfTokenName)
  if (!form || !(csrf instanceof HTMLInputElement) || busy.value) return

  const fields = new FormData(form)
  const fileInput = form.elements.namedItem('attachment')
  const attachment = fileInput instanceof HTMLInputElement ? fileInput.files?.[0] ?? null : null
  initCsrf(props.csrfTokenName, csrf.value)
  busy.value = true
  failed.value = false

  try {
    const result = await postForm<JsonResponse & { description: string }>(props.endpoint, {
      description: String(fields.get('description') ?? ''),
    })
    if (!result.success) throw new Error()

    releaseAttachment()
    if (attachment && [...imageTypes, 'application/pdf'].includes(attachment.type)) {
      attachmentUrl.value = URL.createObjectURL(attachment)
    }
    preview.value = {
      title: String(fields.get('title') ?? '').trim(),
      description: result.description,
      attachment,
    }
    await nextTick()
    const links = panel.value?.querySelectorAll('div.prose a[href]')
    hasLinks.value = Boolean(links?.length)
    links?.forEach(link => {
      link.setAttribute('target', '_blank')
      link.setAttribute('rel', 'noopener noreferrer')
    })
    panel.value?.focus()
  } catch {
    failed.value = true
  } finally {
    csrf.value = csrfState().tokenHash
    busy.value = false
  }
}

onBeforeUnmount(releaseAttachment)
</script>

<template>
  <button
    ref="trigger"
    type="button"
    aria-controls="idea-preview"
    :aria-expanded="Boolean(preview)"
    :disabled="busy"
    class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-md border border-input bg-background px-4 text-sm font-medium hover:bg-accent focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-50"
    @click="show"
  >
    <Eye aria-hidden="true" class="size-4" />
    {{ labels.preview }}
  </button>
  <p v-if="failed" role="alert" class="mt-2 text-sm text-destructive">{{ labels.error }}</p>
  <section
    v-if="preview"
    id="idea-preview"
    ref="panel"
    aria-labelledby="idea-preview-heading"
    tabindex="-1"
    class="mt-3 space-y-4 rounded-md border bg-background p-4"
  >
    <div class="flex flex-wrap items-center justify-between gap-2">
      <h3 id="idea-preview-heading" class="font-semibold">{{ labels.preview }}</h3>
      <button type="button" class="rounded-sm text-sm underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring" @click="close">
        {{ labels.close }}
      </button>
    </div>
    <p v-if="preview.title" class="break-words text-xl font-bold">{{ preview.title }}</p>
    <div class="prose max-w-none break-words whitespace-pre-wrap text-muted-foreground" v-html="preview.description"></div>
    <p v-if="hasLinks" class="text-sm text-muted-foreground">{{ labels.checkLinks }}</p>
    <div v-if="preview.attachment" class="space-y-2 border-t pt-3">
      <p class="text-sm font-medium">{{ labels.attachment }}</p>
      <a v-if="attachmentUrl" :href="attachmentUrl" target="_blank" rel="noopener noreferrer" class="break-all text-sm underline">
        {{ preview.attachment.name }}
      </a>
      <p v-else class="break-all text-sm">{{ preview.attachment.name }}</p>
      <img
        v-if="attachmentUrl && imageTypes.includes(preview.attachment.type)"
        :src="attachmentUrl"
        :alt="preview.attachment.name"
        class="max-h-64 max-w-full rounded-md object-contain"
      >
    </div>
  </section>
</template>
