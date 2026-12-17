const { test, expect } = require('@playwright/test');

test.describe( 'Mail log list', () => {
    test.beforeEach( async ({ page }) => {
        await page.goto( '/wp-admin/admin.php?page=wp-mail-log' );
        // Wait for the Vue app to mount
        await page.waitForSelector( '.wml-control-wrapper', { timeout: 10000 } );
    } );

    test( 'loads without errors', async ({ page }) => {
        const body = await page.locator( 'body' ).textContent();
        expect( body ).not.toMatch( /Fatal error|Parse error|Warning:/i );
        await expect( page.locator( '.wml-control-wrapper' ) ).toBeVisible();
    } );

    test( 'table renders with column headers', async ({ page }) => {
        await expect( page.locator( '.el-table' ) ).toBeVisible();
        await expect( page.locator( '.el-table__header' ) ).toBeVisible();
    } );

    test( 'pagination controls are visible', async ({ page }) => {
        await expect( page.locator( '.el-pagination' ) ).toBeVisible();
    } );

    test( 'page size change resets to page 1', async ({ page }) => {
        // Change page size
        await page.locator( '.el-select .el-input__inner' ).first().click();
        await page.locator( '.el-select-dropdown__item' ).first().click();

        // Should be on page 1
        const activePage = page.locator( '.el-pager .is-active' );
        await expect( activePage ).toHaveText( '1' );
    } );

    test( 'refresh button resets to page 1', async ({ page }) => {
        const refreshBtn = page.locator( 'button:has-text("Refresh"), .wml-refresh-btn' ).first();
        if ( await refreshBtn.count() > 0 ) {
            await refreshBtn.click();
            await page.waitForLoadState( 'networkidle' );
            const activePage = page.locator( '.el-pager .is-active' );
            await expect( activePage ).toHaveText( '1' );
        }
    } );
} );
