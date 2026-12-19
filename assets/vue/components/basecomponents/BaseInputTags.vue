<template>
  <div class="input-tags">
    <div class="input-tags__list">
      <div
        v-for="(tag, index) in tags"
        :key="index"
        class="input-tags__tag"
      >
        {{ tag }}
        <span
          class="input-tags__remove"
          @click.stop="removeTag(index)"
          >&times;</span
        >
      </div>
      <input
        ref="tagInput"
        v-model="newTag"
        class="input-tags__input"
        placeholder="Add a tag"
        @keyup="checkInputKey"
        @keydown.delete="deleteLastTag"
      />
    </div>
  </div>
</template>

<script setup>
import { onMounted, ref } from "vue"

const tags = ref([])
const newTag = ref("")
const tagInput = ref(null)

function focusInput() {
  tagInput.value.focus()
}

function addTag() {
  if (newTag.value.trim() && !tags.value.includes(newTag.value.trim())) {
    tags.value.push(newTag.value.trim())
    newTag.value = ""
  }
}

function removeTag(index) {
  tags.value.splice(index, 1)
}

function deleteLastTag(event) {
  if (newTag.value === "" && event.key === "Backspace" && tags.value.length > 0) {
    tags.value.pop()
  }
}

function checkInputKey(event) {
  if (event.key === "Enter" || event.key === " ") {
    event.preventDefault()
    addTag()
  }
}

onMounted(() => {
  focusInput()
})
</script>
