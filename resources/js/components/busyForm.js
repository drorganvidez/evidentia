/**
 * Busy state of <x-ui.form>: blocks the double submit, relabels the pressed submit control and frees
 * itself when the page comes back from the history cache or, for downloads, after a few seconds.
 * A submit that another listener cancels (a validation of its own) leaves the form free.
 *
 * The submit event only fires once the browser lets the form go (always with novalidate), so every
 * submit that reaches the handler marks the form busy. Buttons and input type=submit or image count,
 * also those outside the form that point to it with form="id".
 *
 * Blade: <form x-data="busyForm" data-busy-label="Guardando" x-on:submit="submit"
 * x-bind:aria-busy="busy ? 'true' : 'false'"> with data-download when the response is a file.
 * A submit control may carry its own data-busy-label. Every access to window and the DOM lives here.
 */
const DOWNLOAD_RELEASE = 8000;
const DRAFT_DELAY = 800;

function textNodes(button) {
    return Array.from(button.childNodes).filter(
        (node) => node.nodeType === Node.TEXT_NODE && node.nodeValue.trim() !== '',
    );
}

/** Replaces the visible text of a button and keeps its icon; an icon-only button is left alone. */
function setLabel(button, text) {
    const nodes = textNodes(button);

    nodes.forEach((node, index) => {
        node.nodeValue = index === 0 ? text : '';
    });
}

/** Submit controls of a form: buttons (submit is their default type) and inputs of type submit or image. */
function submitControls(form) {
    return Array.from(form.elements).filter(
        (element) =>
            element.type === 'submit' || (element.tagName === 'INPUT' && element.type === 'image'),
    );
}

export default function busyForm() {
    const originals = new Map();

    return {
        busy: false,
        timer: null,
        onPageShow: null,
        onPageHide: null,
        draftKey: null,
        draftTimer: null,
        draftAvailable: false,
        draftReady: true,
        savedDraft: null,
        draftErrorReported: false,
        onDraftChange: null,

        init() {
            this.onPageShow = () => this.reset();
            window.addEventListener('pageshow', this.onPageShow);
            this.onPageHide = () => {
                clearTimeout(this.draftTimer);
                this.draftTimer = null;

                if (this.draftKey && this.draftReady) {
                    this.saveDraft();
                }
            };
            window.addEventListener('pagehide', this.onPageHide);

            this.draftKey = this.$root.dataset.localDraftKey ?? null;

            if (this.draftKey) {
                this.readDraft();
                this.onDraftChange = () => this.scheduleDraftSave();
                this.$root.addEventListener('input', this.onDraftChange);
                this.$root.addEventListener('change', this.onDraftChange);
                this.$root.addEventListener('local-draft:change', this.onDraftChange);
            }
        },

        submit(event) {
            if (this.busy) {
                event.preventDefault();

                return;
            }

            // Another listener (the minutes editor, the upload zone) has already cancelled the submit
            if (event.defaultPrevented) {
                return;
            }

            const form = event.target;

            if (this.draftAvailable) {
                event.preventDefault();
                this.$root.dispatchEvent(
                    new CustomEvent('ui-notice', {
                        bubbles: true,
                        detail: {
                            tone: 'notice',
                            text: 'Recupera o descarta el borrador antes de enviar el formulario.',
                        },
                    }),
                );

                return;
            }

            const label = form.dataset.busyLabel ?? 'Guardando';
            const submitter = event.submitter ?? null;
            const controls = submitControls(form);
            const relabels = (control) => submitter === null || control === submitter;

            if (this.draftKey && this.draftReady) {
                clearTimeout(this.draftTimer);
                this.saveDraft();
            }

            this.busy = true;

            controls.forEach((control) => {
                originals.set(control, {
                    texts: textNodes(control).map((node) => [node, node.nodeValue]),
                    value: control.tagName === 'INPUT' ? control.value : null,
                    disabled: control.disabled,
                });
                control.setAttribute('aria-busy', 'true');

                // The text of a button never travels; the value of an input waits for the timer below
                if (control.tagName === 'BUTTON' && relabels(control)) {
                    setLabel(control, control.dataset.busyLabel ?? label);
                }
            });

            // Once the browser has read the submitter and its value, so a named control still reaches the
            // server with what it says. By then every listener has run: if one of them cancelled the
            // submit, the form is free again.
            setTimeout(() => {
                if (event.defaultPrevented) {
                    this.reset();

                    return;
                }

                controls.forEach((control) => {
                    control.disabled = true;

                    if (
                        control.tagName === 'INPUT' &&
                        control.type === 'submit' &&
                        relabels(control)
                    ) {
                        control.value = control.dataset.busyLabel ?? label;
                    }
                });
            }, 0);

            if ('download' in form.dataset) {
                this.timer = setTimeout(() => this.reset(), DOWNLOAD_RELEASE);
            }
        },

        reset() {
            clearTimeout(this.timer);
            this.busy = false;

            originals.forEach(({ texts, value, disabled }, control) => {
                texts.forEach(([node, text]) => {
                    node.nodeValue = text;
                });

                if (value !== null) {
                    control.value = value;
                }

                control.disabled = disabled;
                control.removeAttribute('aria-busy');
            });
            originals.clear();
        },

        readDraft() {
            try {
                const raw = localStorage.getItem(this.draftKey);

                if (!raw) {
                    return;
                }

                const draft = JSON.parse(raw);
                if (
                    !draft ||
                    typeof draft !== 'object' ||
                    !draft.fields ||
                    typeof draft.fields !== 'object'
                ) {
                    throw new Error('El borrador no tiene un formato válido.');
                }

                this.savedDraft = draft;
                this.draftAvailable = true;
                this.draftReady = false;
            } catch {
                this.reportDraftError('No se pudo leer el borrador guardado en este navegador.');
            }
        },

        recoverDraft() {
            if (!this.savedDraft) {
                return;
            }

            this.$root.querySelectorAll('input[type="text"][name], textarea[name]').forEach((field) => {
                const value = this.savedDraft.fields[field.name];

                if (typeof value === 'string') {
                    field.value = value;
                    field.dispatchEvent(new Event('input', { bubbles: true }));
                }
            });

            if (Array.isArray(this.savedDraft.points)) {
                this.$root.dispatchEvent(
                    new CustomEvent('local-draft:restore', {
                        detail: { points: this.savedDraft.points },
                    }),
                );
            }

            this.draftAvailable = false;
            this.draftReady = true;
            this.savedDraft = null;
        },

        discardDraft() {
            try {
                localStorage.removeItem(this.draftKey);
                this.savedDraft = null;
                this.draftAvailable = false;
                this.draftReady = true;
            } catch {
                this.reportDraftError('No se pudo descartar el borrador de este navegador.');
            }
        },

        scheduleDraftSave() {
            if (!this.draftKey || !this.draftReady) {
                return;
            }

            clearTimeout(this.draftTimer);
            this.draftTimer = setTimeout(() => this.saveDraft(), DRAFT_DELAY);
        },

        saveDraft() {
            const fields = Object.fromEntries(
                Array.from(this.$root.querySelectorAll('input[type="text"][name], textarea[name]'))
                    .map((field) => [field.name, field.value]),
            );
            const pointsField = this.$root.querySelector('input[name="points_json"]');
            let points = null;

            if (pointsField) {
                try {
                    points = JSON.parse(pointsField.value);
                } catch {
                    this.reportDraftError('No se pudo guardar el contenido del editor de actas.');

                    return;
                }
            }

            const hasText = Object.values(fields).some((value) => value.trim() !== '');
            if (!hasText && (!Array.isArray(points) || points.length === 0)) {
                try {
                    localStorage.removeItem(this.draftKey);
                } catch {
                    this.reportDraftError('No se pudo actualizar el borrador de este navegador.');
                }

                return;
            }

            try {
                localStorage.setItem(this.draftKey, JSON.stringify({ fields, points }));
            } catch {
                this.reportDraftError('No se pudo guardar el borrador en este navegador.');
            }
        },

        reportDraftError(text) {
            if (this.draftErrorReported) {
                return;
            }

            this.draftErrorReported = true;
            this.$root.dispatchEvent(
                new CustomEvent('ui-notice', {
                    bubbles: true,
                    detail: { tone: 'rejected', text },
                }),
            );
        },

        destroy() {
            clearTimeout(this.timer);
            clearTimeout(this.draftTimer);
            window.removeEventListener('pageshow', this.onPageShow);
            window.removeEventListener('pagehide', this.onPageHide);

            if (this.onDraftChange) {
                this.$root.removeEventListener('input', this.onDraftChange);
                this.$root.removeEventListener('change', this.onDraftChange);
                this.$root.removeEventListener('local-draft:change', this.onDraftChange);
            }
        },
    };
}
