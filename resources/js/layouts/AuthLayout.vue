<script setup>
import Flash from '@/components/Flash.vue';
</script>

<template>
    <div class="grid min-h-screen place-items-center px-4">
        <div class="w-full max-w-sm">
            <div class="mb-6 text-center">
                <div class="mx-auto mb-3 grid h-14 w-14 place-items-center rounded-lg border border-pip-500/60 font-mono text-xl font-bold text-pip-400">
                    D%
                </div>
                <h1 class="font-mono text-lg font-semibold tracking-[0.25em] text-vault-200 uppercase">D100 Terminal</h1>
                <p class="mt-1 text-sm text-vault-400">Vault Dwellers Survival Guide · game manager</p>
            </div>
            <Flash />
            <div class="panel p-6">
                <slot />
            </div>
        </div>
    </div>
</template>
