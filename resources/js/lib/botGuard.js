// The fields BotGuard.vue fills in. Spread into useForm({ ... }) so they're sent with the form.
export const guardFields = (guard) => ({ website: '', form_started: guard?.started ?? '', 'cf-turnstile-response': '' });
