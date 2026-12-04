import { SecurityKeyRemoval } from './auth/SecurityKeyRemoval';
import { SecurityKeySignIn } from './auth/SecurityKeySignIn';
import { SecurityKeySetup } from './auth/SecurityKeySetup';
import { ServiceWorkerRegistrar } from './pwa/ServiceWorkerRegistrar';

new ServiceWorkerRegistrar(navigator).register(window);

const csrfToken = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';

document.querySelectorAll<HTMLElement>('[data-security-key-sign-in]').forEach((root) => {
    new SecurityKeySignIn(root, csrfToken, window).bind();
});

document.querySelectorAll<HTMLElement>('[data-security-key-setup]').forEach((root) => {
    new SecurityKeySetup(root, csrfToken, window).bind();
});

document.querySelectorAll<HTMLElement>('[data-security-key-manager]').forEach((root) => {
    new SecurityKeyRemoval(root, csrfToken, window).bind();
});
