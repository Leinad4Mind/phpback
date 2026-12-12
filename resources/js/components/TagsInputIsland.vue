<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { TagsInput, TagsInputInput, TagsInputItem, TagsInputItemDelete, TagsInputItemText } from '@/components/ui/tags-input'

const props = defineProps<{
  initialTags?: string
  inputName?: string
  inputId?: string
  placeholder?: string
}>()

const tags = ref<string[]>([])

if (props.initialTags) {
  tags.value = props.initialTags.split(',').map(t => t.trim()).filter(t => t.length > 0)
}

const joinedTags = computed(() => tags.value.join(','))
const field = ref<HTMLInputElement>()
watch(joinedTags, () => field.value?.dispatchEvent(new Event('input', { bubbles: true })), { flush: 'post' })
</script>

<template>
  <div>
    <!-- Hidden input that submits the comma-separated string back to CI4 -->
    <input ref="field" type="hidden" :name="props.inputName || 'tags'" :value="joinedTags">
    
    <TagsInput v-model="tags" class="w-full">
      <TagsInputItem v-for="tag in tags" :key="tag" :value="tag">
        <TagsInputItemText />
        <TagsInputItemDelete />
      </TagsInputItem>

      <TagsInputInput :id="props.inputId" :placeholder="props.placeholder || 'Add a tag...'" />
    </TagsInput>
  </div>
</template>
