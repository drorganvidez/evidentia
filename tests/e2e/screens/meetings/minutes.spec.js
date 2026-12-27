import { signIn } from '../../fixtures/auth.js';
import { choose, expect, test } from '../../fixtures/ui.js';
import {
    alpineReady,
    auditThemes,
    confirmRemoval,
    expectNotice,
    loadFirstPreset,
    mutatesData,
    pickerReady,
    unique,
} from './helpers.js';

test.describe('Actas', () => {
    // Two themes, two audits and a reload per screen
    test.slow();

    test.beforeEach(async ({ page }) => {
        await signIn(page, 'secretario');
    });

    test('los tres pasos cumplen WCAG 2.2 AA y vuelcan la convocatoria y la hoja', async ({
        page,
        ui,
    }) => {
        await page.goto('/secretary/meeting/manage/minutes/create');
        const steps = page.getByRole('list', { name: 'Pasos del acta' });
        await expect(steps).toBeVisible();
        await auditThemes(page, ui);

        await choose(
            page.getByRole('combobox', { name: 'Convocatoria', exact: true }),
            'Convocatoria de logística',
        );
        await page.getByRole('button', { name: 'Siguiente' }).click();
        await expect(page.getByText('Hoja de firmas de logística')).toBeVisible();
        await auditThemes(page, ui);

        await page.getByRole('button', { name: 'Siguiente' }).click();
        await expect(page.getByLabel('Título', { exact: true }).first()).toHaveValue(
            'Convocatoria de logística',
        );
        await expect(page.getByLabel('Lugar')).toHaveValue('Aula A3.10');
        await expect(
            page.getByRole('list', { name: 'Seleccionados' }).getByRole('listitem'),
        ).toHaveCount(1);
        await expect(page.locator('[data-point]')).toHaveCount(1);
        await auditThemes(page, ui);
    });

    test('la edición cumple WCAG 2.2 AA en claro y oscuro', async ({ page, ui }) => {
        await page.goto('/secretary/meeting/manage/minutes/list');
        await page.getByRole('link', { name: 'Reunión de logística', exact: true }).click();

        await expect(
            page.getByRole('heading', { level: 1, name: 'Reunión de logística' }),
        ).toBeVisible();
        await expect(page.getByLabel('Horas')).toHaveValue('2');
        await expect(page.locator('[data-point]')).toHaveCount(1);
        await auditThemes(page, ui);
    });

    test('recupera el texto y los puntos del borrador de un acta nueva', async ({ page }) => {
        await page.goto('/secretary/meeting/manage/minutes/create/step1');
        await page.getByRole('button', { name: 'Siguiente' }).click();
        await page.getByRole('button', { name: 'Siguiente' }).click();

        const form = page.locator('#minutes-form');
        const key = await form.getAttribute('data-local-draft-key');

        await page.getByLabel('Título', { exact: true }).first().fill('Acta local recuperable');
        await page.getByLabel('Fecha').fill('2026-10-17');
        await page.getByLabel('Hora', { exact: true }).fill('14:25');
        await page.getByLabel('Lugar').fill('Sala de trabajo');
        await page.getByLabel('Horas').fill('3');
        await page.getByLabel('Minutos').fill('15');
        await alpineReady(page);
        await page.getByRole('button', { name: 'Añadir punto' }).click();
        const point = page.locator('[data-point]').last();
        await point.locator('[data-field="title"]').fill('Punto guardado localmente');
        await point.locator('[data-field="description"]').fill('Descripción del punto guardada.');
        await point.getByRole('button', { name: 'Añadir acuerdo' }).click();
        await point.locator('[data-field="agreement"]').fill('Acuerdo conservado tras recargar.');

        await expect
            .poll(async () =>
                page.evaluate((draftKey) => {
                    const saved = localStorage.getItem(draftKey);

                    return saved
                        ? JSON.parse(saved).points?.at(-1)?.agreements?.[0]?.description
                        : null;
                }, key),
            )
            .toBe('Acuerdo conservado tras recargar.');

        await expect
            .poll(() =>
                page.evaluate((draftKey) => {
                    const saved = localStorage.getItem(draftKey);

                    return saved ? JSON.parse(saved).context?.committee_name : null;
                }, key),
            )
            .toBe('Logística');

        await page.reload();
        const prompt = page.getByRole('alertdialog', { name: 'Hay un borrador guardado' });

        await expect(prompt).toBeVisible();
        await expect(prompt).toContainText(
            'horas, minutos, comité, fecha y hora del acta, además de sus puntos y acuerdos',
        );
        await expect(prompt).toContainText('Los adjuntos no se conservan.');
        await page.getByRole('button', { name: 'Recuperar' }).click();
        await expect(page.getByLabel('Título', { exact: true }).first()).toHaveValue(
            'Acta local recuperable',
        );
        await expect(page.getByLabel('Fecha')).toHaveValue('2026-10-17');
        await expect(page.getByLabel('Hora', { exact: true })).toHaveValue('14:25');
        await expect(page.getByLabel('Horas')).toHaveValue('3');
        await expect(page.getByLabel('Minutos')).toHaveValue('15');
        await expect(page.getByLabel('Lugar')).toHaveValue('Sala de trabajo');
        await expect(page.locator('[data-field="title"]').last()).toHaveValue(
            'Punto guardado localmente',
        );
        await expect(page.locator('[data-field="description"]').last()).toHaveValue(
            'Descripción del punto guardada.',
        );
        await expect(page.locator('[data-field="agreement"]').last()).toHaveValue(
            'Acuerdo conservado tras recargar.',
        );
    });

    test('no ofrece recuperar un borrador si el acta original cambió después', async ({ page }) => {
        await page.goto('/secretary/meeting/manage/minutes/list');

        const link = page.getByRole('link', { name: 'Reunión de logística', exact: true });
        const editUrl = await link.getAttribute('href');

        await link.click();
        const form = page.locator('#minutes-form');
        const key = await form.getAttribute('data-local-draft-key');
        const originalPlace = await page.getByLabel('Lugar').inputValue();
        const originalVersion = await form.getAttribute('data-local-draft-version');

        await page.getByLabel('Lugar').fill('Borrador local pendiente');
        await expect
            .poll(() => page.evaluate((draftKey) => localStorage.getItem(draftKey), key))
            .not.toBeNull();

        const secondContext = await page.context().browser().newContext();
        let restoreMeeting = null;
        let meetingChanged = false;

        try {
            const secondPage = await secondContext.newPage();
            await signIn(secondPage, 'secretario');
            await secondPage.goto(editUrl);

            const secondForm = secondPage.locator('#minutes-form');
            const action = await secondForm.getAttribute('action');
            const entries = await secondForm.evaluate((element) =>
                Array.from(new FormData(element).entries())
                    .filter(([, value]) => typeof value === 'string')
                    .map(([name, value]) => [name, value]),
            );
            const postPlace = (place) => {
                const data = new URLSearchParams(entries);
                data.set('place', place);

                return secondPage.request.post(action, {
                    data: data.toString(),
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    maxRedirects: 0,
                });
            };
            restoreMeeting = () => postPlace(originalPlace);

            await page.waitForTimeout(1100);
            const updateResponse = await postPlace('Sala modificada en otra sesión');
            expect(updateResponse.status()).toBe(302);
            meetingChanged = true;

            await page.reload();
            await expect(page.getByRole('alertdialog')).toHaveCount(0);
            await expect
                .poll(() => page.evaluate((draftKey) => localStorage.getItem(draftKey), key))
                .toBeNull();
            await expect(form).not.toHaveAttribute('data-local-draft-version', originalVersion);

            const restoreResponse = await restoreMeeting();
            expect(restoreResponse.status()).toBe(302);
            meetingChanged = false;
        } finally {
            if (meetingChanged && restoreMeeting) {
                await restoreMeeting();
            }
            await secondContext.close();
        }
    });

    test('aísla los borradores del acta nueva y de un acta existente', async ({ page }) => {
        await page.goto('/secretary/meeting/manage/minutes/create/step1');
        await page.getByRole('button', { name: 'Siguiente' }).click();
        await page.getByRole('button', { name: 'Siguiente' }).click();

        const newKey = await page.locator('#minutes-form').getAttribute('data-local-draft-key');

        await page.getByLabel('Título', { exact: true }).first().fill('Acta nueva aislada');
        await expect
            .poll(() => page.evaluate((draftKey) => localStorage.getItem(draftKey), newKey))
            .not.toBeNull();

        await page.goto('/secretary/meeting/manage/minutes/list');
        await page.getByRole('link', { name: 'Reunión de logística', exact: true }).click();
        const editForm = page.locator('#minutes-form');
        const editKey = await editForm.getAttribute('data-local-draft-key');

        expect(editKey).not.toBe(newKey);
        await expect(page.getByText('Hay un borrador guardado', { exact: true })).toBeHidden();
        await page.locator('[data-field="agreement"]').first().fill('Borrador de edición aislado.');
        await expect
            .poll(() => page.evaluate((draftKey) => localStorage.getItem(draftKey), editKey))
            .not.toBeNull();
        await expect
            .poll(() => page.evaluate((draftKey) => localStorage.getItem(draftKey), newKey))
            .not.toBeNull();

        await page.reload();
        await page.getByRole('button', { name: 'Recuperar' }).click();
        await expect(page.locator('[data-field="agreement"]').first()).toHaveValue(
            'Borrador de edición aislado.',
        );
        await page
            .locator('[data-field="agreement"]')
            .first()
            .fill('Borrador actualizado para descartar.');
        await expect
            .poll(async () =>
                page.evaluate((draftKey) => {
                    const saved = localStorage.getItem(draftKey);

                    return saved
                        ? JSON.parse(saved).points?.[0]?.agreements?.[0]?.description
                        : null;
                }, editKey),
            )
            .toBe('Borrador actualizado para descartar.');
        await page.reload();
        await page.getByRole('button', { name: 'Descartar' }).click();
        await expect
            .poll(() => page.evaluate((draftKey) => localStorage.getItem(draftKey), editKey))
            .toBeNull();
        await expect
            .poll(() => page.evaluate((draftKey) => localStorage.getItem(draftKey), newKey))
            .not.toBeNull();
    });

    test.describe('flujo completo', () => {
        mutatesData(test);

        test('redacta un acta con una lista predeterminada, la edita y la elimina', async ({
            page,
        }) => {
            const title = unique('Reunión de prueba');

            await page.goto('/secretary/meeting/manage/minutes/create/step1');
            await page.getByRole('button', { name: 'Siguiente' }).click();
            await page.getByRole('button', { name: 'Siguiente' }).click();

            await page.getByLabel('Título', { exact: true }).first().fill(title);
            await page.getByLabel('Fecha').fill('2026-10-16');
            await page.getByLabel('Hora', { exact: true }).fill('16:30');
            await page.getByLabel('Lugar').fill('Sala de juntas');
            await page.getByLabel('Horas').fill('1');
            await page.getByLabel('Minutos').fill('30');

            const createDraftKey = await page
                .locator('#minutes-form')
                .getAttribute('data-local-draft-key');
            await pickerReady(page);
            await loadFirstPreset(page);
            await expect(
                page.getByRole('list', { name: 'Seleccionados' }).getByRole('listitem'),
            ).toHaveCount(2);

            await alpineReady(page);
            await page.getByRole('button', { name: 'Añadir punto' }).click();
            const point = page.locator('[data-point]').first();
            await point.locator('[data-field="title"]').fill('Balance de las jornadas');
            await point.locator('[data-field="duration"]').fill('15');
            await point.getByRole('button', { name: 'Añadir acuerdo' }).click();
            await point.locator('[data-field="agreement"]').fill('Enviar la memoria');
            await page.getByRole('button', { name: 'Crear acta' }).click();

            await expectNotice(page, 'Acta de reunión creada con éxito.');
            await expect
                .poll(() => page.evaluate((key) => localStorage.getItem(key), createDraftKey))
                .toBeNull();
            const row = page.getByRole('row').filter({ hasText: title });
            await expect(row).toContainText('1,50 h');

            const pdf = await page.request.get(
                await row
                    .getByRole('link', { name: `Descargar el PDF de ${title}` })
                    .getAttribute('href'),
            );
            expect(pdf.status()).toBe(200);
            expect((await pdf.body()).subarray(0, 4).toString()).toBe('%PDF');

            await row.getByRole('link', { name: title, exact: true }).click();
            await expect(page.locator('[data-field="agreement"]')).toHaveValue('Enviar la memoria');
            const editDraftKey = await page
                .locator('#minutes-form')
                .getAttribute('data-local-draft-key');
            await page.getByLabel('Horas').fill('2');
            await page.getByLabel('Minutos').fill('0');
            await page.getByLabel('Lugar').fill('Sala actualizada');
            await expect
                .poll(() => page.evaluate((key) => localStorage.getItem(key), editDraftKey))
                .not.toBeNull();
            await page.getByRole('button', { name: 'Guardar acta' }).click();
            await expectNotice(page, 'Acta de reunión editada con éxito.');
            await expect
                .poll(() => page.evaluate((key) => localStorage.getItem(key), editDraftKey))
                .toBeNull();
            await expect(page.getByRole('row').filter({ hasText: title })).toContainText('2,00 h');

            await page.getByRole('link', { name: title, exact: true }).click();
            await confirmRemoval(
                page,
                page.getByRole('button', { name: 'Eliminar', exact: true }),
                'Eliminar el acta',
                'Acta de reunión eliminada con éxito.',
            );
            await expect(page.getByRole('row').filter({ hasText: title })).toHaveCount(0);
        });
    });
});
