import { PASSWORD, signIn } from '../../fixtures/auth.js';
import { contrast, expect, test } from '../../fixtures/ui.js';

/**
 * The compact footer paints its links in ink-muted on the bare canvas, where a blob of the aurora can drop them
 * below 4.5:1 (a fix of x-ui.footer asked to the integration); the audit covers everything else.
 */
const AUDITED = 'header, main';

/** Waits for the finite animations (the count-ups and the entrances), so axe reads the final colours. */
async function settle(page) {
    await page.evaluate(() =>
        Promise.race([
            Promise.all(
                document
                    .getAnimations()
                    .filter((animation) => animation.effect.getTiming().iterations !== Infinity)
                    .map((animation) => animation.finished),
            ),
            new Promise((resolve) => setTimeout(resolve, 3000)),
        ]),
    );
}

/** Runs in the page: every visible target under 44 × 44 px, with its name and size. */
function smallTargets() {
    return Array.from(
        document.querySelectorAll('a[href], button, input:not([type="hidden"]), select, textarea'),
    )
        .filter((el) => el.checkVisibility({ checkVisibilityCSS: true, visibilityProperty: true }))
        .filter((el) => getComputedStyle(el).pointerEvents !== 'none')
        .map((el) => ({ el, box: el.getBoundingClientRect() }))
        .filter(({ box }) => box.width > 1 && box.height > 1)
        .filter(({ box }) => box.width < 43.5 || box.height < 43.5)
        .map(({ el, box }) => {
            const name =
                el.getAttribute('aria-label') || el.labels?.[0]?.textContent || el.textContent;

            return `«${name.replace(/\s+/g, ' ').trim()}» ${Math.round(box.width)} × ${Math.round(box.height)}`;
        });
}

test.describe('Acceso', () => {
    test('al mostrar el acceso limpia solo los borradores de la última cuenta', async ({
        page,
    }) => {
        await page.addInitScript(() => {
            sessionStorage.setItem('evidentia.form-draft.user-id', '22');
            localStorage.setItem('evidentia.form-draft.v1:22:evidence:17', 'evidence');
            localStorage.setItem('evidentia.form-draft.v1:22:minutes:new', 'minutes');
            localStorage.setItem('evidence.form-draft.v1:22:17', 'evidence-v1');
            localStorage.setItem('minutes.form-draft.v1:22:17', 'minutes-v1');
            localStorage.setItem('evidentia.form-draft.v1:33:evidence:new', 'other-user');
            localStorage.setItem('other.application.data', 'keep');
        });

        await page.goto('/login');

        expect(
            await page.evaluate(() => ({
                evidence: localStorage.getItem('evidentia.form-draft.v1:22:evidence:17'),
                minutes: localStorage.getItem('evidentia.form-draft.v1:22:minutes:new'),
                evidenceV1: localStorage.getItem('evidence.form-draft.v1:22:17'),
                minutesV1: localStorage.getItem('minutes.form-draft.v1:22:17'),
                otherUser: localStorage.getItem('evidentia.form-draft.v1:33:evidence:new'),
                otherApplication: localStorage.getItem('other.application.data'),
                marker: sessionStorage.getItem('evidentia.form-draft.user-id'),
            })),
        ).toEqual({
            evidence: null,
            minutes: null,
            evidenceV1: null,
            minutesV1: null,
            otherUser: 'other-user',
            otherApplication: 'keep',
            marker: null,
        });
    });

    test('al cerrar sesión elimina los borradores de esa cuenta sin tocar otros datos', async ({
        page,
    }) => {
        await page.addInitScript(() => {
            if (window.location.pathname === '/login') {
                const userId = sessionStorage.getItem('evidentia.form-draft.user-id');
                const prefixes = [
                    `evidentia.form-draft.v1:${userId}:`,
                    `evidence.form-draft.v1:${userId}:`,
                    `minutes.form-draft.v1:${userId}:`,
                ];
                window.__logoutDraftsAtLogin = Object.keys(localStorage).filter((key) =>
                    prefixes.some((prefix) => key.startsWith(prefix)),
                );
            }
        });
        await signIn(page, 'estudiante');
        await page.goto('/evidence/create');

        const key = await page.locator('#evidence-form').getAttribute('data-local-draft-key');
        await page.getByLabel('Título').fill('Borrador antes de salir');
        await expect
            .poll(() => page.evaluate((draftKey) => localStorage.getItem(draftKey), key))
            .not.toBeNull();
        const minutesKey = `evidentia.form-draft.v1:${key.split(':')[1]}:minutes:new`;
        await page.evaluate(() => {
            localStorage.setItem('evidentia.form-draft.v1:999:minutes:new', 'other-user');
            localStorage.setItem('other.application.data', 'keep');
        });
        await page.evaluate((draftKey) => localStorage.setItem(draftKey, 'minutes'), minutesKey);

        const userMenu = page.getByRole('button', { name: /Menú de/ });

        if (await userMenu.isVisible()) {
            await userMenu.click();
        } else {
            await page.getByRole('button', { name: 'Abrir menú' }).click();
        }

        await page.locator('form[action$="/logout"] button[type="submit"]:visible').click();
        await expect(page).toHaveURL(/\/login$/);
        await expect
            .poll(() => page.evaluate(() => window.__logoutDraftsAtLogin))
            .toEqual([]);
        await expect
            .poll(() =>
                page.evaluate(
                    (draftKeys) => draftKeys.map((draftKey) => localStorage.getItem(draftKey)),
                    [key, minutesKey],
                ),
            )
            .toEqual([null, null]);
        expect(
            await page.evaluate(() => ({
                otherUser: localStorage.getItem('evidentia.form-draft.v1:999:minutes:new'),
                otherApplication: localStorage.getItem('other.application.data'),
            })),
        ).toEqual({ otherUser: 'other-user', otherApplication: 'keep' });

        await page.getByLabel('Correo electrónico').fill('estudiante@e2e.test');
        await page.getByLabel('Contraseña', { exact: true }).fill(PASSWORD);
        await page.getByRole('button', { name: 'Entrar' }).click();
        await expect(page).toHaveURL(/\/$/);
        await page.goto('/evidence/create');
        await expect(
            page.getByRole('alertdialog', { name: 'Hay un borrador guardado' }),
        ).toHaveCount(0);
        await expect
            .poll(() => page.evaluate((draftKey) => localStorage.getItem(draftKey), key))
            .toBeNull();
    });

    test('enseña el lema, las cifras y el formulario, accesible en claro y oscuro', async ({
        page,
        ui,
    }) => {
        await page.goto('/login');

        await expect(page.getByRole('heading', { level: 1 })).toContainText(
            'Lo que haces en las jornadas',
        );
        await expect(page.getByRole('list', { name: 'Cifras de la edición' })).toBeVisible();
        await expect(page.getByLabel('Correo electrónico')).toBeVisible();
        await ui.noOverflow();

        for (const theme of ['light', 'dark']) {
            await ui.setTheme(theme);
            await settle(page);
            expect(await ui.axe(AUDITED), `axe en ${theme}`).toEqual([]);
        }
    });

    test('un acceso fallido lo dice y conserva el correo', async ({ page, ui }) => {
        await page.goto('/login');
        await page.getByLabel('Correo electrónico').fill('estudiante@e2e.test');
        await page.getByLabel('Contraseña', { exact: true }).fill('no-es-la-clave');
        await page.getByRole('button', { name: 'Entrar' }).click();

        await expect(
            page
                .getByRole('alert')
                .filter({ hasText: 'El correo o la contraseña no son correctos' }),
        ).toBeVisible();
        await expect(page.getByLabel('Correo electrónico')).toHaveValue('estudiante@e2e.test');
        await ui.noOverflow();
        await settle(page);
        expect(await ui.axe(AUDITED)).toEqual([]);
    });

    test('la escena de la plataforma acompaña al lema sin llegar a los lectores de pantalla', async ({
        page,
        ui,
        isMobile,
    }) => {
        await page.goto('/login');

        const scene = page.locator('[data-scene="hero"]');

        await expect(scene).toBeVisible();
        await expect(scene).toHaveAttribute('aria-hidden', 'true');
        await expect(scene.locator('a, button, input, select, textarea, [tabindex]')).toHaveCount(
            0,
        );

        const tree = await page.locator('main').ariaSnapshot();

        expect(tree).toContain('Lo que haces en las jornadas');
        expect(tree).not.toContain('Taller de accesibilidad web');
        expect(tree).not.toContain('Mis horas');

        // The evidence with its status stays on the phone; the hours, the meeting, the bonus and the committees join it
        await expect(scene.getByText('Taller de accesibilidad web')).toBeVisible();
        await expect(scene.getByText('Aceptada')).toBeVisible();

        for (const piece of [
            'Mis horas',
            'Reunión ordinaria 3',
            'Montaje del stand',
            'Logística',
        ]) {
            await expect(scene.getByText(piece)).toBeVisible({ visible: !isMobile });
        }

        const box = await scene.boundingBox();
        const card = await page.getByRole('heading', { name: 'Iniciar sesión' }).boundingBox();

        if (isMobile) {
            expect(box.height, 'Compacta en el teléfono').toBeLessThan(160);
            expect(card.y, 'El formulario va debajo').toBeGreaterThan(box.y + box.height);
        } else {
            expect(box.x + box.width, 'A la izquierda del formulario').toBeLessThanOrEqual(card.x);
        }

        await ui.noOverflow();
    });

    for (const theme of ['light', 'dark']) {
        test(`los textos de la escena superan 4,5 a 1 sobre su fondo en tema ${theme === 'dark' ? 'oscuro' : 'claro'}`, async ({
            page,
            ui,
        }) => {
            await page.goto('/login');
            await ui.setTheme(theme);
            await settle(page);

            // Every visible element of the scene with text of its own, measured against what lies under it
            const texts = page
                .locator('[data-scene="hero"]')
                .locator('xpath=.//*[text()[normalize-space()]]')
                .filter({ visible: true });
            const count = await texts.count();

            expect(count, 'Textos medidos').toBeGreaterThan(3);

            for (let index = 0; index < count; index++) {
                const text = texts.nth(index);
                const paint = await ui.paint(text);

                expect(
                    contrast(paint.text, paint.fill),
                    `«${(await text.textContent()).trim()}»`,
                ).toBeGreaterThanOrEqual(4.5);
            }
        });
    }

    test('con puntero grueso cada objetivo del acceso mide al menos 44 × 44 px', async ({
        page,
        isMobile,
    }) => {
        test.skip(!isMobile, 'El objetivo de 44 px se exige con puntero grueso');

        for (const path of ['/login', '/password/reset']) {
            await page.goto(path);
            expect(await page.evaluate(() => matchMedia('(pointer: coarse)').matches)).toBe(true);

            const found = await page.evaluate(smallTargets);

            expect(found, `${path}\n${found.join('\n')}`).toEqual([]);
        }
    });

    test('la estudiante entra y llega al inicio', async ({ page }) => {
        await page.goto('/login');
        await page.getByLabel('Correo electrónico').fill('estudiante@e2e.test');
        await page.getByLabel('Contraseña', { exact: true }).fill(PASSWORD);
        await page.getByRole('button', { name: 'Entrar' }).click();

        await expect(page).toHaveURL(/\/$/);
        await expect(page.getByRole('heading', { level: 1 })).toBeVisible();
    });
});

test.describe('Contraseña', () => {
    test('las piezas de la plataforma quedan en los márgenes, lejos de la tarjeta', async ({
        page,
        ui,
        isMobile,
    }) => {
        await page.goto('/password/reset');

        const sides = page.locator('[data-scene="sides"]');

        await expect(sides).toHaveAttribute('aria-hidden', 'true');

        if (isMobile) {
            await expect(sides).toBeHidden();
        } else {
            const card = await page.locator('main section').first().boundingBox();
            const pieces = sides.locator(':scope > div');

            await expect(pieces).toHaveCount(4);

            for (let index = 0; index < 4; index++) {
                const piece = await pieces.nth(index).boundingBox();
                const apart = piece.x + piece.width <= card.x || piece.x >= card.x + card.width;

                expect(apart, `Pieza ${index + 1} fuera de la tarjeta`).toBe(true);
            }

            expect(await sides.textContent()).toMatch(/^\s*$/);
        }

        await ui.noOverflow();
    });

    test('el restablecimiento pide el correo y vuelve al acceso con un aviso', async ({
        page,
        ui,
    }) => {
        await page.goto('/login');
        await page.getByRole('link', { name: 'He olvidado la contraseña' }).click();

        await expect(page.getByRole('heading', { level: 1 })).toHaveText(
            'Restablecer la contraseña',
        );
        await ui.noOverflow();

        for (const theme of ['light', 'dark']) {
            await ui.setTheme(theme);
            expect(await ui.axe(`${AUDITED}, [data-scene]`), `axe en ${theme}`).toEqual([]);
        }

        await page.getByLabel('Correo electrónico').fill('nadie@e2e.test');
        await page.getByRole('button', { name: 'Enviar el enlace' }).click();

        await expect(page).toHaveURL(/\/login$/);
        // The notice and its live region carry the same text
        await expect(
            page.getByText('Si el email se encuentra en nuestros registros').first(),
        ).toBeVisible();
    });
});
