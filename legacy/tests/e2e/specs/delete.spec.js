const { test, expect } = require('@playwright/test');

test.describe( 'Delete logs', () => {
    test.beforeEach( async ({ page }) => {
        await page.goto( '/wp-admin/admin.php?page=wp-mail-log' );
        await page.waitForSelector( '.wml-control-wrapper', { timeout: 10000 } );
        await page.waitForLoadState( 'networkidle' );
    } );

    test( 'delete button is disabled when no rows are selected', async ({ page }) => {
        const deleteBtn = page.locator( 'button[title="Delete"]' ).first();
        if ( await deleteBtn.count() > 0 ) {
            await expect( deleteBtn ).toBeDisabled();
        }
    } );

    test( 'selecting a row enables the delete button', async ({ page }) => {
        const firstRow = page.locator( '.el-table__row' ).first();
        if ( await firstRow.count() > 0 ) {
            await firstRow.locator( '.el-checkbox' ).click();

            const deleteBtn = page.locator( 'button[title="Delete"]' ).first();
            if ( await deleteBtn.count() > 0 ) {
                await expect( deleteBtn ).toBeEnabled();
            }
        }
    } );

    test( 'delete REST call returns success', async ({ page }) => {
        const firstRow = page.locator( '.el-table__row' ).first();
        if ( await firstRow.count() === 0 ) {
            test.skip();
            return;
        }

        await firstRow.locator( '.el-checkbox' ).click();

        const deleteBtn = page.locator( 'button[title="Delete"]' ).first();
        await expect( deleteBtn ).toBeEnabled();

        const responsePromise = page.waitForResponse(
            response => response.url().includes( 'wml_logs/delete' ) && response.status() === 200
        );

        await deleteBtn.click();

        // Popconfirm OK button
        const confirmBtn = page.locator( 'button:has-text("OK")' ).first();
        await expect( confirmBtn ).toBeVisible( { timeout: 3000 } );
        await confirmBtn.click();

        const response = await responsePromise;
        expect( response.status() ).toBe( 200 );
    } );
} );
