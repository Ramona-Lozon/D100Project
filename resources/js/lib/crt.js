// CRT screen effect on/off, remembered per device. On by default.
import { ref } from 'vue';

const KEY = 'd100-crt';
const read = () => {
    try {
        return localStorage.getItem(KEY) !== 'off';
    } catch {
        return true;
    }
};

export const crtOn = ref(read());

export function applyCrt() {
    if (typeof document === 'undefined') return; // not in a browser (e.g. a server-side render)
    document.documentElement.classList.toggle('crt', crtOn.value);
}

export function toggleCrt() {
    crtOn.value = !crtOn.value;
    try {
        localStorage.setItem(KEY, crtOn.value ? 'on' : 'off');
    } catch {
        // private browsing: the setting just won't be remembered
    }
    applyCrt();
}
