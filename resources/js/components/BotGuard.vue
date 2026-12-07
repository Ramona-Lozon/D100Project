<script setup>
// Bot checks for account forms: a honeypot field people never see, the signed "form started" time,
// and Cloudflare's "I am human" widget when the server has Turnstile keys. The form must be created with
// guardFields() (useForm only sends the fields it starts with); this component fills them in.
import { onBeforeUnmount, onMounted, ref } from 'vue';

const props = defineProps({ guard: Object, form: Object, error: String });
const box = ref(null);
let widgetId = null;


const loadScript = () =>
    new Promise((resolve) => {
        if (window.turnstile) return resolve();
        const s = document.createElement('script');
        s.src = 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit';
        s.async = true;
        s.onload = resolve;
        document.head.appendChild(s);
    });

onMounted(async () => {
    if (!props.guard?.turnstile) return;
    await loadScript();
    widgetId = window.turnstile.render(box.value, {
        sitekey: props.guard.turnstile,
        theme: 'dark',
        callback: (token) => (props.form['cf-turnstile-response'] = token),
        'expired-callback': () => (props.form['cf-turnstile-response'] = ''),
    });
});
onBeforeUnmount(() => widgetId !== null && window.turnstile?.remove(widgetId));

/** after a failed submit the widget's token is spent: get a fresh one */
const reset = () => {
    props.form['cf-turnstile-response'] = '';
    if (widgetId !== null) window.turnstile?.reset(widgetId);
};
defineExpose({ reset });
</script>

<template>
    <!-- honeypot: off-screen, not focusable, ignored by screen readers and password managers -->
    <div class="absolute -left-[9999px] h-px w-px overflow-hidden" aria-hidden="true">
        <label for="website">Leave this empty</label>
        <input id="website" v-model="form.website" name="website" type="text" tabindex="-1" autocomplete="off" />
    </div>
    <div v-if="guard?.turnstile" ref="box" class="min-h-[65px]"></div>
    <p v-if="error" class="error">{{ error }}</p>
</template>
