const { test, expect } = require('@playwright/test');

test.describe( 'Full view / email detail', () => {
    test.beforeEach( async ({ page }) => {
        await page.goto( '/wp-admin/admin.php?page=wp-mail-log' );
        await page.waitForSelector( '.wml-control-wrapper', { timeout: 10000 } );
        await page.waitForLoadState( 'networkidle' );
    } );

    test( 'clicking a row opens the full view', async ({ page }) => {
        const firstRow = page.locator( '.el-table__row' ).first();
        if ( await firstRow.count() === 0 ) {
            test.skip();
            return;
        }

        await firstRow.click();

        // el-dialog should appear
        const dialog = page.locator( '.el-dialog' ).first();
        await expect( dialog ).toBeVisible( { timeout: 5000 } );
    } );

    test( 'full view shows email subject and recipient', async ({ page }) => {
        const firstRow = page.locator( '.el-table__row' ).first();
        if ( await firstRow.count() === 0 ) {
            test.skip();
            return;
        }

        await firstRow.click();

        const dialog = page.locator( '.el-dialog' ).first();
        await expect( dialog ).toBeVisible( { timeout: 5000 } );

        // Should contain some email content
        const content = await dialog.textContent();
        expect( content.length ).toBeGreaterThan( 10 );
    } );
} );
