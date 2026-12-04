import { ShellWorker } from './pwa/ShellWorker';

new ShellWorker(self as unknown as ServiceWorkerGlobalScope).listen();
