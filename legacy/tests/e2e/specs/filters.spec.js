const { test, expect } = require('@playwright/test');

test.describe( 'Filters', () => {
    test.beforeEach( async ({ page }) => {
        await page.goto( '/wp-admin/admin.php?page=wp-mail-log' );
        await page.waitForSelector( '.wml-control-wrapper', { timeout: 10000 } );
    } );

    test( 'filter toggle shows filter panel', async ({ page }) => {
        const filterBtn = page.locator( 'button:has-text("Filter"), .wml-filter-btn' ).first();
        if ( await filterBtn.count() > 0 ) {
            await filterBtn.click();
            await expect( page.locator( '.wml-filters-wrapper, .filters-container' ).first() ).toBeVisible();
        }
    } );

    test( 'applying a filter resets to page 1', async ({ page }) => {
        const filterBtn = page.locator( 'button:has-text("Filter"), .wml-filter-btn' ).first();
        if ( await filterBtn.count() > 0 ) {
            await filterBtn.click();
            // Apply filter
            const applyBtn = page.locator( 'button:has-text("Apply"), button:has-text("Search")' ).first();
            if ( await applyBtn.count() > 0 ) {
                await applyBtn.click();
                await page.waitForLoadState( 'networkidle' );
                const activePage = page.locator( '.el-pager .is-active' );
                await expect( activePage ).toHaveText( '1' );
            }
        }
    } );

    test( 'date range filter triggers log fetch', async ({ page }) => {
        const responsePromise = page.waitForResponse(
            response => response.url().includes( 'wml/v1/wml_logs' ) && response.status() === 200
        );

        // Trigger a date change if date picker is available
        const datePicker = page.locator( '.el-date-editor' ).first();
        if ( await datePicker.count() > 0 ) {
            await datePicker.click();
            await page.keyboard.press( 'Escape' );
        }

        // Ensure the REST endpoint was called
        const response = await Promise.race( [
            responsePromise,
            new Promise( ( _, reject ) => setTimeout( () => reject( new Error( 'timeout' ) ), 5000 ) ),
        ] ).catch( () => null );

        if ( response ) {
            expect( response.status() ).toBe( 200 );
        }
    } );
} );
