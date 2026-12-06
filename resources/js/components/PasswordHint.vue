<script setup>
// Live password guidance: 12+ characters; the server also refuses passwords found in data breaches.
defineProps({ password: String });
</script>

<template>
    <p class="mt-1 text-xs" :class="(password || '').length >= 12 ? 'text-pip-400' : 'text-vault-500'">
        {{ (password || '').length }}/12 characters minimum. A few unrelated words make a strong, memorable password. Passwords found in known data breaches are refused.
    </p>
</template>
