import { SecurityKeySignIn } from './auth/SecurityKeySignIn';
import { ServiceWorkerRegistrar } from './pwa/ServiceWorkerRegistrar';

new ServiceWorkerRegistrar(navigator).register(window);

const csrfToken = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';

document.querySelectorAll<HTMLElement>('[data-security-key-sign-in]').forEach((root) => {
    new SecurityKeySignIn(root, csrfToken, window).bind();
});
