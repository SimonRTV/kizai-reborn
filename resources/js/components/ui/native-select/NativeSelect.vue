<script setup lang="ts" generic="T extends string | number = string | number">
import type { HTMLAttributes, Ref } from "vue"
import { computed, onBeforeUnmount, onMounted, ref, watch } from "vue"
import { cn } from "@/lib/utils"

/**
 * Native `<select>` that owns its selection.
 *
 * A raw `<select :value="…">` inside an Inertia `<Form>` slot is reset by Vue on every slot re-render
 * (`value` is force-patched). This component keeps the selection in state instead: bind `v-model`, or pass
 * `default-value` for an uncontrolled field. Options go in the default slot; `name`, `id`, `required`,
 * `disabled` and ARIA attributes fall through to the `<select>`.
 */
const props = defineProps<{
  class?: HTMLAttributes["class"]
  defaultValue?: T | null
  modelValue?: T
}>()

const emits = defineEmits<{
  (e: "update:modelValue", payload: T): void
}>()

const selection = ref(props.modelValue ?? props.defaultValue ?? "") as Ref<T | "">

watch(
  () => props.modelValue,
  (value) => {
    if (value !== undefined) {
      selection.value = value
    }
  },
)

const modelValue = computed({
  get: () => selection.value,
  set: (value) => {
    selection.value = value
    emits("update:modelValue", value as T)
  },
})

const select = ref<HTMLSelectElement | null>(null)
let form: HTMLFormElement | null = null

/**
 * Form resets (native or Inertia `reset-on-success`) change the DOM selection without a `change` event:
 * replay one so the state follows the form instead of restoring the previous choice on the next render.
 */
function syncAfterFormReset(): void {
  window.setTimeout(() => select.value?.dispatchEvent(new Event("change")))
}

onMounted(() => {
  form = select.value?.form ?? null
  form?.addEventListener("reset", syncAfterFormReset)
})

onBeforeUnmount(() => form?.removeEventListener("reset", syncAfterFormReset))
</script>

<template>
  <select
    ref="select"
    v-model="modelValue"
    data-native-select
    :class="cn(
      'bg-background w-full min-w-0 rounded-md border px-3 py-2 text-base outline-none transition-[color,box-shadow] disabled:cursor-not-allowed disabled:opacity-50 md:text-sm',
      'focus-visible:border-ring focus-visible:ring-ring/50 focus-visible:ring-[3px]',
      'aria-invalid:ring-destructive/20 dark:aria-invalid:ring-destructive/40 aria-invalid:border-destructive',
      props.class,
    )"
  >
    <slot />
  </select>
</template>
