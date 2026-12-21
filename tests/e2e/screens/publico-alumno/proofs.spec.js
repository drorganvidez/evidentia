import { signIn } from '../../fixtures/auth.js';
import { expect, test } from '../../fixtures/ui.js';

async function audit(page, ui) {
    await ui.noOverflow();

    for (const theme of ['light', 'dark']) {
        await ui.setTheme(theme);
        await ui.noOverflow();
        expect(await ui.axe(), `axe en ${theme}`).toEqual([]);
    }
}

// The seed gives the student seven files: six of five kinds in «Montaje del photocall», one PDF in «Cartelería del
// vestíbulo» (database/seeders/E2eSeeder.php)
test.describe('Mis pruebas', () => {
    test('lista los archivos con su evidencia y el espacio ocupado, y se filtra por tipo', async ({
        page,
        ui,
    }) => {
        await signIn(page, 'estudiante');
        await page.goto('/proof/list');

        await expect(page.getByRole('heading', { level: 1 })).toHaveText('Mis pruebas');
        await expect(page.locator('#proofs-space')).toHaveText(
            /^7 archivos ·\s+[\d,.]+ (B|KB) ocupados$/,
        );

        const table = page.getByRole('table', { name: 'Mis pruebas' });
        await expect(table.getByText('plano-del-montaje.pdf', { exact: true })).toBeVisible();
        await expect(table.getByText('cartel-vestibulo.pdf', { exact: true })).toBeVisible();
        await expect(
            table.getByRole('link', { name: 'Cartelería del vestíbulo', exact: true }),
        ).toBeVisible();
        // the evidences of a classmate stay out
        await expect(table.getByText('Atención en el registro')).toHaveCount(0);

        const kinds = page.getByRole('navigation', { name: 'Filtrar pruebas por tipo' });
        await kinds.getByRole('link', { name: /^Imágenes/ }).click();
        await expect(page).toHaveURL(/\/proof\/list\?tipo=imagenes$/);
        await expect(kinds.getByRole('link', { name: /^Imágenes/ })).toHaveAttribute(
            'aria-current',
            'page',
        );
        await expect(table.getByText('photocall-montado.png', { exact: true })).toBeVisible();
        await expect(table.getByText('plano-del-montaje.pdf', { exact: true })).toHaveCount(0);
        // the space of the header is the whole, not the one of the filter
        await expect(page.locator('#proofs-space')).toHaveText(/^7 archivos/);
        await audit(page, ui);
    });

    test('busca por evidencia, ordena por tamaño y lleva a la evidencia', async ({ page }) => {
        await signIn(page, 'estudiante');
        await page.goto('/proof/list');

        const search = page.getByRole('searchbox', { name: 'Buscar por archivo o evidencia' });
        await search.fill('cartelería');
        await search.press('Enter');

        const table = page.getByRole('table', { name: 'Mis pruebas' });
        await expect(table.getByText('cartel-vestibulo.pdf', { exact: true })).toBeVisible();
        await expect(table.getByText('photocall-montado.png', { exact: true })).toHaveCount(0);

        await page.goto('/proof/list?sort=size&dir=desc');
        // the two PDFs are the biggest files of the seed
        await expect(table.locator('tbody tr').first()).toContainText('.pdf');

        await table
            .getByRole('link', { name: 'Montaje del photocall', exact: true })
            .first()
            .click();
        await expect(page.getByRole('heading', { level: 1 })).toHaveText('Montaje del photocall');
    });

    test('descarga una prueba desde la lista', async ({ page }, testInfo) => {
        test.skip(testInfo.project.name !== 'chromium', 'La descarga solo en escritorio');
        await signIn(page, 'estudiante');
        await page.goto('/proof/list?q=turnos');

        const download = page.waitForEvent('download');
        await page.getByRole('link', { name: 'Descargar turnos-de-montaje.xlsx' }).click();
        expect((await download).suggestedFilename()).toBe('turnos-de-montaje.xlsx');
    });

    test('la evidencia agrupa sus pruebas por tipo', async ({ page, ui }) => {
        await signIn(page, 'estudiante');
        await page.goto('/evidence/list');
        await page
            .getByRole('table', { name: 'Mis evidencias' })
            .getByRole('link', { name: 'Montaje del photocall', exact: true })
            .click();

        const proofs = page.getByRole('region', { name: 'Pruebas', exact: true });
        for (const [kind, count] of [
            ['Imágenes', 2],
            ['Documentos', 1],
            ['Hojas de cálculo', 1],
            ['Presentaciones', 1],
            ['Comprimidos', 1],
        ]) {
            await expect(
                proofs.getByRole('heading', { level: 3, name: new RegExp(`^${kind}`) }),
            ).toBeVisible();
            await expect(
                proofs
                    .getByRole('list', { name: `${kind} · Pruebas de la evidencia` })
                    .getByRole('listitem'),
            ).toHaveCount(count);
        }
        await expect(
            proofs.getByRole('list', { name: 'Imágenes · Pruebas de la evidencia' }),
        ).toContainText('photocall-detalle.png');
        await audit(page, ui);
    });
});
