<template>
  <div class="app-topbar">
    <div class="app-topbar__start">
      <PlatformLogo />
    </div>
    <div class="app-topbar__items">
      <FontResizeControls />
      <BaseAppLink
        v-if="canCreateCourseFromTopbar"
        :title="t('Create course')"
        :to="{ name: 'CourseCreate' }"
        class="item-button group"
      >
        <span class="inline-flex h-[26px] w-[26px] shrink-0 items-center justify-center">
          <BaseIcon
            icon="courses"
            badge-icon="plus"
            badge-class="-translate-x-[4px] translate-y-[4px]"
            zoom-trigger="group"
            class="item-button__icon text-success scale-[1.08]"
          />
        </span>
      </BaseAppLink>
      <button
        v-if="showTourButton"
        type="button"
        class="item-button group text-support-5 hover:text-secondary-hover disabled:cursor-wait disabled:opacity-60"
        :aria-label="t('Tour')"
        :title="t('Tour')"
        :disabled="tourBusy"
        @click="startTourFromTopbar"
      >
        <span
          class="item-button__icon mdi mdi-sign-direction text-[1.8rem] leading-none transition-transform duration-200 group-hover:scale-110"
          aria-hidden="true"
        />
      </button>
      <BaseAppLink
        v-if="showHelpLink"
        :url="helpUrl"
        :to="null"
        :title="t('Help')"
        :aria-label="t('Help')"
        target="_blank"
        rel="noopener noreferrer"
        class="item-button group"
        data-testid="topbar-help-link"
      >
        <BaseIcon
          icon="help-circle"
          zoom-trigger="group"
          class="item-button__icon"
        />
      </BaseAppLink>
      <BaseAppLink
        v-if="!isAnonymous && showTicketLink"
        :title="t('Tickets')"
        :to="ticketRoute"
        class="item-button"
      >
        <BaseIcon
          class="item-button__icon"
          icon="ticket"
        />
      </BaseAppLink>
      <BaseAppLink
        v-if="!isAnonymous && messagingEnabled"
        :class="{ 'item-button--unread': !!btnInboxBadge }"
        :title="t('Inbox')"
        :to="{ name: 'MessageList' }"
        class="item-button group"
      >
        <BaseIcon
          icon="inbox"
          zoom-trigger="group"
          class="item-button__icon"
        />
        <span
          v-if="btnInboxBadge"
          class="item-button__badge"
          v-text="btnInboxBadge"
        />
      </BaseAppLink>
    </div>
    <div class="app-topbar__end">
      <button
        v-if="!isAnonymous"
        type="button"
        class="user-avatar inline-flex items-center justify-center p-0"
        :aria-label="`${t('Menu')}: ${t('My account')}`"
        aria-haspopup="menu"
        aria-controls="user-submenu"
        @click="toggleUserMenu"
      >
        <Avatar
          :image="currentUser?.illustrationUrl"
          shape="circle"
          unstyled
          aria-hidden="true"
        />
      </button>
      <BaseAppLink
        v-else
        class="item-button"
        :url="loginUrl"
        :to="null"
        tabindex="0"
      >
        <BaseIcon
          class="item-button__icon"
          icon="login"
        />
      </BaseAppLink>
    </div>
  </div>

  <BaseMenu
    v-if="!isAnonymous"
    id="user-submenu"
    ref="elUserSubmenu"
    :model="userSubmenuItems"
    class="app-topbar__user-submenu"
  />
</template>

<script setup>
import Avatar from "primevue/avatar"
import PlatformLogo from "./PlatformLogo.vue"
import FontResizeControls from "./FontResizeControls.vue"
import BaseIcon from "../basecomponents/BaseIcon.vue"
import BaseAppLink from "../basecomponents/BaseAppLink.vue"
import BaseMenu from "../basecomponents/BaseMenu.vue"
import { useTopbarLoggedIn } from "../../composables/useTopbarLoggedIn"
import { useTopbarTour } from "../../composables/useTopbarTour"
import { useHelpLink } from "../../composables/useHelpLink"
import { useI18n } from "vue-i18n"

const props = defineProps({
  currentUser: {
    required: true,
    type: Object,
  },
})

const { t } = useI18n()

const {
  loginUrl,
  elUserSubmenu,
  canCreateCourseFromTopbar,
  showTicketLink,
  isAnonymous,
  messagingEnabled,
  ticketRoute,
  btnInboxBadge,
  userSubmenuItems,
  toggleUserMenu,
} = useTopbarLoggedIn(props)

const { tourBusy, showTourButton, startTourFromTopbar } = useTopbarTour({ isAnonymous })

const { showHelpLink, helpUrl } = useHelpLink()
</script>
