import { ServiceWorkerRegistrar } from './pwa/ServiceWorkerRegistrar';

new ServiceWorkerRegistrar(navigator).register(window);
