<template>
  <div>
    <SectionHeader
      :show-student-view-button="false"
      :title="t('Tasks')"
      size="3"
    >
      <BaseButton
        :label="t('Assign task')"
        icon="user-add"
        only-icon
        type="secondary-text"
        @click="showAssign = true"
      />
      <BaseButton
        :label="t('New task')"
        icon="plus"
        type="success"
        @click="openCreate"
      />
    </SectionHeader>

    <div class="grid gap-8 md:grid-cols-2">
      <section>
        <SectionHeader
          :show-student-view-button="false"
          :title="t('Task list')"
          size="4"
        />
        <p
          v-if="!tasks.length"
          class="text-gray-90"
        >
          {{ t("No tasks") }}
        </p>
        <ul class="divide-y divide-gray-25">
          <li
            v-for="task in tasks"
            :key="task.id"
            class="flex items-start justify-between gap-4 py-3"
          >
            <div class="min-w-0">
              <div class="truncate font-semibold">{{ task.title }}</div>
              <div class="whitespace-pre-wrap text-body-2 text-gray-90">{{ task.description }}</div>
              <div class="mt-1 text-caption text-gray-90">#{{ task.id }}</div>
            </div>

            <div class="flex shrink-0 flex-col items-end gap-2">
              <span
                :style="{ background: task.color }"
                class="rounded px-2 py-1 text-caption text-white"
              >
                {{ task.system ? t("System") : t("Task") }}
              </span>

              <div
                v-if="canEditTask(task) || canDeleteTask(task)"
                class="flex"
              >
                <BaseButton
                  v-if="canEditTask(task)"
                  :label="t('Edit')"
                  icon="edit"
                  only-icon
                  size="small"
                  type="secondary-text"
                  @click="openEdit(task)"
                />
                <BaseButton
                  v-if="canDeleteTask(task)"
                  :label="t('Delete')"
                  icon="delete"
                  only-icon
                  size="small"
                  type="danger-text"
                  @click="removeTask(task)"
                />
              </div>
            </div>
          </li>
        </ul>
      </section>

      <section>
        <SectionHeader
          :show-student-view-button="false"
          :title="t('Assignments')"
          size="4"
        />
        <p
          v-if="!assignments.length"
          class="text-gray-90"
        >
          {{ t("No assignments available") }}
        </p>
        <ul class="divide-y divide-gray-25">
          <li
            v-for="a in assignments"
            :key="a.id"
            class="flex items-center justify-between gap-4 py-3"
          >
            <div class="min-w-0">
              <div class="truncate font-semibold">{{ taskTitle(a.taskId) }}</div>
              <div class="text-body-2 text-gray-90">{{ t("Assigned to") }} {{ a.user.name }}</div>
              <div class="text-caption text-gray-90">{{ a.targetDate }}</div>
            </div>

            <!-- Assignee can change their status; teacher/creator too -->
            <div
              v-if="canChangeAssignmentStatus(a)"
              class="w-48 shrink-0"
            >
              <BaseSelect
                :id="`assignment-status-${a.id}`"
                :label="t('Change status')"
                :model-value="Number(a.status)"
                :options="statusOptions"
                name="status"
                @change="onChangeStatus(a, $event.value)"
              />
            </div>
            <BaseTag
              v-else
              :label="statusLabel(a.status)"
              :type="taskStatusType(a.status)"
            />
          </li>
        </ul>
      </section>
    </div>

    <!-- Dialogs -->
    <TaskCreateDialog
      v-if="showCreate"
      mode="create"
      @close="showCreate=false"
      @created="reloadTasks"
    />
    <TaskCreateDialog
      v-if="editingTask"
      mode="edit"
      :task-id="editingTask.id"
      :initial="editingTask"
      :can-edit-status-template="isTeacherOrAdmin || isCreator(editingTask)"
      @close="editingTask=null"
      @saved="onEdited"
    />
    <AssignTaskDialog
      v-if="showAssign"
      :tasks="tasks"
      :members="membersForSelect"
      @close="showAssign=false"
      @assigned="reloadAssignments"
    />
  </div>
</template>

<script setup>
import { computed, onMounted, ref } from "vue"
import { useI18n } from "vue-i18n"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import service from "../../services/blogs"
import TaskCreateDialog from "../../components/blog/TaskCreateDialog.vue"
import AssignTaskDialog from "../../components/blog/AssignTaskDialog.vue"
import BaseSelect from "../../components/basecomponents/BaseSelect.vue"
import BaseTag from "../../components/basecomponents/BaseTag.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import { useConfirmation } from "../../composables/useConfirmation"
import { useNotification } from "../../composables/notification"
import { taskStatusType } from "../../components/blog/taskStatus"
import { useSecurityStore } from "../../store/securityStore"

const { t } = useI18n()
const { requireConfirmation } = useConfirmation()
const { showErrorNotification } = useNotification()
const securityStore = useSecurityStore()
const currentUserId = computed(() => securityStore.user?.id || null)
const isTeacherOrAdmin = computed(() => securityStore.isTeacher || securityStore.isAdmin)

const tasks = ref([])
const assignments = ref([])
const members = ref([])
const showCreate = ref(false)
const showAssign = ref(false)
const editingTask = ref(null)

const membersForSelect = computed(() => members.value.map(m => ({ id: m.userId ?? m.id, name: m.name })))

function taskTitle(id){ return tasks.value.find(t=>t.id===id)?.title || `#${id}` }
function statusLabel(s){
  switch(Number(s)){
    case 1: return t("In progress")
    case 2: return t("Waiting for validation")
    case 3: return t("Done")
    default: return t("Open")
  }
}

const statusOptions = computed(() => [0, 1, 2, 3].map((value) => ({ label: statusLabel(value), value })))

// Permissions
function isCreator(task){
  return task?.authorId && currentUserId.value && task.authorId === currentUserId.value
}
function canEditTask(task){
  return isTeacherOrAdmin.value || isCreator(task)
}
function canDeleteTask(task){
  // Students cannot delete; only creator/teacher/admin
  return isTeacherOrAdmin.value || isCreator(task)
}
function canChangeAssignmentStatus(a){
  // Assignee can change; teacher/admin and creator of the task can change anyone's status
  if (isTeacherOrAdmin.value) return true
  const task = tasks.value.find(t => t.id === a.taskId)
  if (task && isCreator(task)) return true
  return a.user?.id && currentUserId.value && a.user.id === currentUserId.value
}

// Loaders
async function reloadTasks(){ tasks.value = await service.listTasks() }
async function reloadAssignments(){ assignments.value = await service.listAssignments() }
async function reloadMembers(){ members.value = await service.listMembers() }

onMounted(async () => {
  await reloadTasks()
  await reloadAssignments()
  await reloadMembers()
})

// Actions
function openCreate(){ showCreate.value = true }
function openEdit(task){ editingTask.value = { ...task } }
async function onEdited(){ editingTask.value = null; await reloadTasks() }

/**
 * Asks for confirmation, then deletes the task.
 *
 * @param {Object} task
 * @returns {void}
 */
function removeTask(task) {
  if (!canDeleteTask(task)) return

  requireConfirmation({
    message: t("Delete this task?"),
    accept: async () => {
      try {
        await service.deleteTask(task.id)
        await reloadTasks()
        await reloadAssignments()
      } catch {
        showErrorNotification(t("Failed to delete the task."))
      }
    },
  })
}

async function onChangeStatus(a, val){
  try {
    await service.updateAssignment(a.id, { status: Number(val) })
    a.status = Number(val)
  } catch {
    showErrorNotification(t("Failed to update status."))
  }
}
</script>
