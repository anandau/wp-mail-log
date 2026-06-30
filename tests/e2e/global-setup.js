const { chromium } = require('@playwright/test');
const path = require('path');
const fs = require('fs');
require('dotenv').config({ path: 'tests/e2e/.env' });

module.exports = async function globalSetup() {
    const authDir = path.join(__dirname, '.auth');
    if ( ! fs.existsSync( authDir ) ) {
        fs.mkdirSync( authDir, { recursive: true } );
    }

    const browser = await chromium.launch();
    const page    = await browser.newPage();

    const baseURL = process.env.E2E_BASE_URL || 'http://wp-mail-log.local';
    const user    = process.env.WP_ADMIN_USER || 'admin';
    const pass    = process.env.WP_ADMIN_PASS || 'password';

    await page.goto( `${baseURL}/wp-login.php` );
    await page.fill( '#user_login', user );
    await page.fill( '#user_pass', pass );
    await page.click( '#wp-submit' );
    await page.waitForURL( '**/wp-admin/**' );

    await page.context().storageState({ path: path.join( authDir, 'admin.json' ) });
    await browser.close();
};
