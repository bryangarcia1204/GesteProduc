<template>
  <PublicPageView v-if="isBusinessPortal()" :slug="portal.business.slug" />
  <BusinessesView v-else />
</template>

<script setup>
import BusinessesView from './BusinessesView.vue'
import PublicPageView from './PublicPageView.vue'
import { portal, isBusinessPortal } from '../portal'
</script>
