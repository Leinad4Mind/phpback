<script setup lang="ts">
import { nextTick, ref } from 'vue'
import { initCsrf, postForm, type JsonResponse } from '@/lib/csrf'

interface VoteResponse extends JsonResponse {
  totalVotes: number
  userVoteId: number | null
  votes: number
}

interface UnvoteResponse extends JsonResponse {
  totalVotes: number
}

const props = defineProps<{
  ideaId: number
  initialTotalVotes: number
  initialUserVoteId: number | null
  initialUserVoteAmount: number
  csrfTokenName: string
  initialCsrfHash: string
  voteUrl: string
  unvoteUrl: string
  labels?: {
    votes?: string
    vote?: string
    totalVotes?: string
    yourVotes?: string
    castOneVote?: string
    castVotes?: string
    removeVote?: string
    error?: string
  }
}>()

initCsrf(props.csrfTokenName, props.initialCsrfHash)

const totalVotes = ref(props.initialTotalVotes)
const userVoteId = ref<number | null>(props.initialUserVoteId)
const userVoteAmount = ref(props.initialUserVoteAmount)
const isLoading = ref(false)
const errorMessage = ref('')
const voteChoices = ref<HTMLElement>()
const removeButton = ref<HTMLButtonElement>()
const summaryId = `idea-vote-summary-${props.ideaId}`

function formatVotes(label: string, count: number) {
  return label.replace('%s', count.toLocaleString())
}

function voteLabel(amount: number) {
  if (amount === 1) return props.labels?.castOneVote ?? 'Cast 1 vote'
  return formatVotes(props.labels?.castVotes ?? 'Cast %s votes', amount)
}

function genericError(): string {
  return props.labels?.error || 'Something went wrong. Please try again.'
}

async function vote(amount: number) {
  if (isLoading.value || userVoteAmount.value === amount) return
  isLoading.value = true
  errorMessage.value = ''

  try {
    const data = await postForm<VoteResponse>(props.voteUrl, {
      ideaid: props.ideaId,
      votes: amount,
    })
    if (data.success) {
      totalVotes.value = data.totalVotes
      userVoteId.value = data.userVoteId
      userVoteAmount.value = data.votes
    } else {
      errorMessage.value = data.error || genericError()
    }
  } catch {
    errorMessage.value = genericError()
  } finally {
    isLoading.value = false
  }
}

async function unvote() {
  if (isLoading.value || !userVoteId.value) return
  isLoading.value = true
  errorMessage.value = ''

  try {
    const data = await postForm<UnvoteResponse>(props.unvoteUrl, {
      id: userVoteId.value,
    })
    if (data.success) {
      const returnFocus = document.activeElement === removeButton.value
      totalVotes.value = data.totalVotes
      userVoteId.value = null
      userVoteAmount.value = 0
      await nextTick()
      if (returnFocus) voteChoices.value?.querySelector('button')?.focus()
    } else {
      errorMessage.value = data.error || genericError()
    }
  } catch {
    errorMessage.value = genericError()
  } finally {
    isLoading.value = false
  }
}
</script>

<template>
  <div class="flex flex-col items-center sm:w-24 shrink-0 bg-muted/30 rounded-lg p-4 border border-dashed transition-opacity" :class="{'opacity-50 pointer-events-none': isLoading}">
    <p :id="summaryId" role="status" aria-atomic="true" class="sr-only">
      {{ formatVotes(props.labels?.totalVotes ?? 'Total votes, %s', totalVotes) }}.
      {{ formatVotes(props.labels?.yourVotes ?? 'Your votes, %s', userVoteAmount) }}.
    </p>
    <div aria-hidden="true" class="text-3xl font-bold text-primary mb-1">{{ totalVotes.toLocaleString() }}</div>
    <div aria-hidden="true" class="text-xs uppercase tracking-wider text-muted-foreground font-semibold mb-4">{{ props.labels?.votes || 'Votes' }}</div>

    <div ref="voteChoices" role="group" :aria-label="props.labels?.vote || 'Vote'" :aria-describedby="summaryId" class="flex w-full overflow-hidden rounded-md border shadow-sm transition-colors">
      <button
        v-for="amount in [1, 2, 3]"
        :key="amount"
        type="button"
        :aria-label="voteLabel(amount)"
        :aria-pressed="userVoteAmount === amount"
        :aria-disabled="isLoading || undefined"
        @click="vote(amount)"
        :class="[
          userVoteAmount === amount ? 'bg-primary text-primary-foreground' : 'bg-background hover:bg-muted text-foreground',
          amount < 3 ? 'border-r' : '',
        ]"
        class="flex-1 py-1.5 text-sm font-medium transition-colors cursor-pointer focus-visible:z-10 focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-current"
      >
        {{ amount }}
      </button>
    </div>

    <div class="text-[10px] uppercase font-semibold mt-2 min-h-[16px]">
      <button
        v-if="userVoteAmount > 0"
        ref="removeButton"
        type="button"
        :aria-disabled="isLoading || undefined"
        @click="unvote"
        class="rounded-sm text-destructive hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-current cursor-pointer"
      >
        {{ props.labels?.removeVote || 'Remove vote' }}
      </button>
      <span v-else class="text-muted-foreground">{{ props.labels?.vote || 'Vote' }}</span>
    </div>

    <p v-if="errorMessage" class="text-destructive text-xs text-center mt-2" role="alert">
      {{ errorMessage }}
    </p>
  </div>
</template>
