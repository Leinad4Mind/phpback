<script setup lang="ts">
import { computed, ref } from 'vue'
import { Eye, EyeOff } from '@lucide/vue'
import { Button } from '@/components/ui/button'

const props = defineProps<{
  inputId: string
  showLabel: string
  hideLabel: string
}>()

const visible = ref(false)
const label = computed(() => visible.value ? props.hideLabel : props.showLabel)

function toggleVisibility() {
  const input = document.getElementById(props.inputId)
  if (!(input instanceof HTMLInputElement)) return

  visible.value = input.type === 'password'
  input.type = visible.value ? 'text' : 'password'
}
</script>

<template>
  <Button
    type="button"
    variant="ghost"
    size="icon-sm"
    class="text-muted-foreground"
    :aria-controls="inputId"
    :aria-label="label"
    :title="label"
    @click="toggleVisibility"
  >
    <EyeOff v-if="visible" aria-hidden="true" />
    <Eye v-else aria-hidden="true" />
  </Button>
</template>
