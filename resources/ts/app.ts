import { AskForm } from './ask/AskForm';
import { SecurityKeyRemoval } from './auth/SecurityKeyRemoval';
import { SecurityKeySignIn } from './auth/SecurityKeySignIn';
import { SecurityKeySetup } from './auth/SecurityKeySetup';
import { CytoscapeRenderer } from './explore/CytoscapeRenderer';
import { GraphExplorer } from './explore/GraphExplorer';
import { NodePicker } from './graph/NodePicker';
import { ImportMappingRows } from './imports/ImportMappingRows';
import { ImportProgress } from './imports/ImportProgress';
import { MoreSheet } from './shell/MoreSheet';
import { CaptureForm } from './notes/CaptureForm';
import { NoteSync } from './notes/NoteSync';
import { OfflineCaptureQueue } from './notes/OfflineCaptureQueue';
import { ServiceWorkerRegistrar } from './pwa/ServiceWorkerRegistrar';

new ServiceWorkerRegistrar(navigator).register(window);

const csrfToken = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';

const moreTemplate = document.querySelector<HTMLTemplateElement>('template[data-more-sheet]');

document.querySelectorAll<HTMLElement>('[data-more-trigger]').forEach((trigger) => {
    if (moreTemplate !== null) {
        new MoreSheet(trigger, moreTemplate, document).bind();
    }
});

document.querySelectorAll<HTMLElement>('[data-security-key-sign-in]').forEach((root) => {
    new SecurityKeySignIn(root, csrfToken, window).bind();
});

document.querySelectorAll<HTMLElement>('[data-security-key-setup]').forEach((root) => {
    new SecurityKeySetup(root, csrfToken, window).bind();
});

document.querySelectorAll<HTMLElement>('[data-security-key-manager]').forEach((root) => {
    new SecurityKeyRemoval(root, csrfToken, window).bind();
});

document.querySelectorAll<HTMLFormElement>('[data-capture-form]').forEach((form) => {
    const queue = new OfflineCaptureQueue(window.indexedDB);
    const userId = form.dataset.userId ? Number(form.dataset.userId) : null;

    new CaptureForm(form, {
        queue,
        sync: new NoteSync(queue, (input, init) => window.fetch(input, init), csrfToken, userId),
        storage: window.localStorage,
        window,
        pages: (input, init) => window.fetch(input, init),
        uuid: () => window.crypto.randomUUID(),
        now: () => Date.now(),
    }).bind();
});

document.querySelectorAll<HTMLFormElement>('.ask__form').forEach((form) => {
    new AskForm(form).bind();
});

document.querySelectorAll<HTMLElement>('[data-import-progress]').forEach((root) => {
    new ImportProgress(root, (input, init) => window.fetch(input, init), window).bind();
});

document.querySelectorAll<HTMLElement>('[data-graph-explorer]').forEach((root) => {
    new GraphExplorer(root, new CytoscapeRenderer(), (input, init) => window.fetch(input, init), window, window.history).bind();
});

const bindNodePickers = (scope: ParentNode): void => {
    scope.querySelectorAll<HTMLElement>('[data-node-picker]').forEach((root) => {
        new NodePicker(root, (input, init) => window.fetch(input, init), window).bind();
    });
};

document.querySelectorAll<HTMLElement>('[data-mapping-rows]').forEach((root) => {
    new ImportMappingRows(root, (row) => bindNodePickers(row)).bind();
});

bindNodePickers(document);
