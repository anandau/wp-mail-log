const { test, expect } = require('@playwright/test');

const adminScreens = [
    '/wp-admin/admin.php?page=wp-mail-log',
    '/wp-admin/index.php',
    '/wp-admin/plugins.php',
];

test.describe( 'No PHP errors on admin screens', () => {
    for ( const url of adminScreens ) {
        test( `no errors on ${url}`, async ({ page }) => {
            await page.goto( url );
            const body = await page.locator( 'body' ).textContent();
            expect( body ).not.toMatch( /Fatal error|Parse error|Warning:|Notice:/i );
        } );
    }
} );
