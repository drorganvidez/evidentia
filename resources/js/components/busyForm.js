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
const DRAFT_LIFETIME = 3 * 24 * 60 * 60 * 1000;

function draftControls(form) {
    return Array.from(form.elements).filter((control) => {
        if (
            !control.name ||
            control.disabled ||
            control.readOnly ||
            control.type === 'hidden' ||
            control.type === 'file' ||
            control.type === 'password' ||
            ['button', 'reset', 'submit', 'image'].includes(control.type)
        ) {
            return false;
        }

        return ['INPUT', 'SELECT', 'TEXTAREA'].includes(control.tagName);
    });
}

function captureFields(controls) {
    const fields = {};
    const names = new Set(controls.map((control) => control.name));

    names.forEach((name) => {
        const group = controls.filter((control) => control.name === name);
        const first = group[0];

        if (first.type === 'radio' || first.type === 'checkbox') {
            fields[name] = group
                .filter((control) => control.checked)
                .map((control) => control.value);
        } else if (first.tagName === 'SELECT' && first.multiple) {
            fields[name] = Array.from(first.selectedOptions, (option) => option.value);
        } else if (group.length > 1) {
            fields[name] = group.map((control) => control.value);
        } else {
            fields[name] = first.value;
        }
    });

    return fields;
}

function normalizeFields(fields, numericNames) {
    return Object.fromEntries(
        Object.entries(fields)
            .sort(([left], [right]) => left.localeCompare(right))
            .map(([name, value]) => {
                const normalize = (entry) => {
                    const text = String(entry);

                    if (numericNames.has(name) && text.trim() !== '') {
                        const number = Number(text);

                        return Number.isFinite(number) ? String(number) : text.trim();
                    }

                    return text;
                };

                return [name, Array.isArray(value) ? value.map(normalize) : normalize(value)];
            }),
    );
}

function sameSnapshot(left, right) {
    return JSON.stringify(left) === JSON.stringify(right);
}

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
        onLogout: null,
        draftKey: null,
        draftTimer: null,
        draftAvailable: false,
        draftReady: true,
        savedDraft: null,
        draftErrorReported: false,
        onDraftChange: null,
        initialSnapshot: null,
        numericNames: new Set(),
        recordUpdatedAt: null,
        draftContext: {},
        draftDescription: '',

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
                this.onLogout = () => {
                    clearTimeout(this.draftTimer);
                    this.draftTimer = null;
                    this.draftReady = false;
                };
                window.addEventListener('evidentia:form-drafts:logout', this.onLogout);

                this.recordUpdatedAt = this.$root.dataset.localDraftVersion || null;
                try {
                    this.draftContext = JSON.parse(this.$root.dataset.localDraftContext || '{}');
                } catch {
                    this.reportDraftError('No se pudo leer el contexto del borrador.');
                }

                const controls = draftControls(this.$root);
                this.numericNames = new Set(
                    controls
                        .filter((control) => control.type === 'number')
                        .map((control) => control.name),
                );
                this.initialSnapshot = this.normalizedSnapshot();
                this.draftDescription = this.draftKey.includes(':minutes:')
                    ? 'Se recuperarán horas, minutos, comité, fecha y hora del acta, además de sus puntos y acuerdos. Los adjuntos no se conservan.'
                    : 'Se recuperarán los campos de la evidencia. Los adjuntos no se conservan.';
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

                if (
                    !draft.baseline ||
                    typeof draft.baseline.fields !== 'object' ||
                    !Number.isFinite(draft.savedAt) ||
                    !Number.isFinite(draft.expiresAt) ||
                    !draft.context ||
                    typeof draft.context !== 'object'
                ) {
                    this.removeDraft();

                    return;
                }

                if (
                    draft.expiresAt <= Date.now() ||
                    draft.expiresAt - draft.savedAt > DRAFT_LIFETIME ||
                    draft.recordUpdatedAt !== this.recordUpdatedAt ||
                    !sameSnapshot(draft.context, this.draftContext)
                ) {
                    this.removeDraft();

                    return;
                }

                const savedSnapshot = this.normalizedSnapshot(draft.fields, draft.points);
                const baselineSnapshot = this.normalizedSnapshot(
                    draft.baseline.fields,
                    draft.baseline.points,
                );
                if (sameSnapshot(savedSnapshot, baselineSnapshot)) {
                    this.removeDraft();

                    return;
                }

                this.savedDraft = draft;
                this.draftAvailable = true;
                this.draftReady = false;
                this.$nextTick(() => this.focusDraftAction('recover'));
            } catch {
                this.reportDraftError('No se pudo leer el borrador guardado en este navegador.');
            }
        },

        normalizedSnapshot(fields = null, points = undefined) {
            const controls = draftControls(this.$root);
            let values = fields ?? captureFields(controls);

            if (fields === null) {
                this.numericNames = new Set(
                    controls
                        .filter((control) => control.type === 'number')
                        .map((control) => control.name),
                );
            }

            if (points === undefined) {
                const pointsField = this.$root.querySelector('input[name="points_json"]');
                points = null;

                if (pointsField) {
                    try {
                        points = JSON.parse(pointsField.value);
                    } catch {
                        this.reportDraftError(
                            'No se pudo guardar el contenido del editor de actas.',
                        );

                        return null;
                    }
                }
            }

            return {
                fields: normalizeFields(values, this.numericNames),
                points,
            };
        },

        recoverDraft() {
            if (!this.savedDraft) {
                return;
            }

            draftControls(this.$root).forEach((field) => {
                const value = this.savedDraft.fields[field.name];

                if (field.type === 'radio' || field.type === 'checkbox') {
                    field.checked = Array.isArray(value) && value.includes(field.value);
                } else if (field.tagName === 'SELECT' && field.multiple) {
                    const selected = Array.isArray(value) ? value : [];
                    Array.from(field.options).forEach((option) => {
                        option.selected = selected.includes(option.value);
                    });
                } else if (typeof value === 'string') {
                    field.value = value;
                }

                field.dispatchEvent(new Event('input', { bubbles: true }));
                field.dispatchEvent(new Event('change', { bubbles: true }));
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
            this.focusAfterDraftPrompt();
            this.scheduleDraftSave();
        },

        discardDraft() {
            try {
                this.removeDraft();
                this.savedDraft = null;
                this.draftAvailable = false;
                this.draftReady = true;
                this.focusAfterDraftPrompt();
            } catch {
                this.reportDraftError('No se pudo descartar el borrador de este navegador.');
            }
        },

        removeDraft() {
            localStorage.removeItem(this.draftKey);
        },

        focusDraftAction(action) {
            const button = this.$root.querySelector(`[data-draft-action="${action}"]`);
            button?.focus();
        },

        focusAfterDraftPrompt() {
            this.$nextTick(() => {
                this.$root
                    .querySelector(
                        'input:not([type="hidden"]):not([type="file"]):not(:disabled), textarea:not(:disabled), select:not(:disabled)',
                    )
                    ?.focus();
            });
        },

        handleDraftKeydown(event) {
            if (!this.draftAvailable || event.key !== 'Tab') {
                return;
            }

            const actions = Array.from(this.$root.querySelectorAll('[data-draft-action]'));
            const first = actions[0];
            const last = actions.at(-1);

            if (event.shiftKey && document.activeElement === first) {
                event.preventDefault();
                last?.focus();
            } else if (!event.shiftKey && document.activeElement === last) {
                event.preventDefault();
                first?.focus();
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
            const snapshot = this.normalizedSnapshot();
            if (!snapshot) {
                return;
            }

            if (sameSnapshot(snapshot, this.initialSnapshot)) {
                try {
                    this.removeDraft();
                } catch {
                    this.reportDraftError('No se pudo actualizar el borrador de este navegador.');
                }

                return;
            }

            const savedAt = Date.now();
            try {
                localStorage.setItem(
                    this.draftKey,
                    JSON.stringify({
                        fields: captureFields(draftControls(this.$root)),
                        points: snapshot.points,
                        baseline: this.initialSnapshot,
                        savedAt,
                        expiresAt: savedAt + DRAFT_LIFETIME,
                        recordUpdatedAt: this.recordUpdatedAt,
                        context: this.draftContext,
                    }),
                );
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

            if (this.onLogout) {
                window.removeEventListener('evidentia:form-drafts:logout', this.onLogout);
            }

            if (this.onDraftChange) {
                this.$root.removeEventListener('input', this.onDraftChange);
                this.$root.removeEventListener('change', this.onDraftChange);
                this.$root.removeEventListener('local-draft:change', this.onDraftChange);
            }
        },
    };
}
