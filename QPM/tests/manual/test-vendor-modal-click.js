const { chromium } = require('playwright');
const fs = require('fs');

async function testVendorModal() {
    const browser = await chromium.launch({ headless: false }); // Run visible for debugging
    const context = await browser.newContext();
    const page = await context.newPage();

    try {
        // Load auth state if exists
        if (fs.existsSync('.playwright-auth.json')) {
            const authState = JSON.parse(fs.readFileSync('.playwright-auth.json', 'utf8'));
            await context.addCookies(authState.cookies);
        }

        console.log('Navigating to candidate list...');
        await page.goto('https://env-luxeonstarleds-clux.kinsta.cloud/wp-admin/edit.php?post_type=quad_po_candidate', {
            waitUntil: 'networkidle'
        });

        // Wait for page load
        await page.waitForTimeout(2000);

        // Check if Compare Vendors button exists
        const buttonExists = await page.locator('.qpm-compare-vendors-button').count();
        console.log(`Compare Vendors buttons found: ${buttonExists}`);

        if (buttonExists === 0) {
            console.log('❌ No Compare Vendors buttons found on page');

            // Check if vendor column exists
            const vendorCells = await page.locator('td[data-colname="Vendor"]').count();
            console.log(`Vendor column cells found: ${vendorCells}`);

            // Get first vendor cell content
            if (vendorCells > 0) {
                const firstVendorCell = page.locator('td[data-colname="Vendor"]').first();
                const cellHTML = await firstVendorCell.innerHTML();
                console.log('First vendor cell HTML:', cellHTML);
            }

            await page.screenshot({ path: 'docs/screenshots/dev/modal-debug-no-button.png' });
            await browser.close();
            return;
        }

        // Click the Compare Vendors button for candidate 274683
        console.log('Looking for button for candidate 274683...');
        const button274683 = page.locator('.qpm-compare-vendors-button[data-candidate-id="274683"]');
        const buttonExists274683 = await button274683.count();

        if (buttonExists274683 === 0) {
            console.log('❌ No button found for candidate 274683, clicking first button instead');
            await page.locator('.qpm-compare-vendors-button').first().click();
        } else {
            console.log('✅ Found button for candidate 274683, clicking it');
            await button274683.click();
        }

        // Wait for modal to appear
        await page.waitForTimeout(1000);

        // Check modal visibility
        const modalVisible = await page.locator('#qpm-vendor-comparison-modal').isVisible();
        console.log(`Modal visible: ${modalVisible}`);

        // Wait for loading to finish (spinner should disappear)
        console.log('Waiting for loading spinner...');
        await page.waitForTimeout(3000);

        // Check what's displayed
        const loadingVisible = await page.locator('.qpm-modal-loading').isVisible();
        const errorVisible = await page.locator('.qpm-modal-error').isVisible();
        const emptyVisible = await page.locator('.qpm-modal-empty').isVisible();
        const offersVisible = await page.locator('.qpm-modal-offers').isVisible();

        console.log('Modal states:');
        console.log(`  Loading: ${loadingVisible}`);
        console.log(`  Error: ${errorVisible}`);
        console.log(`  Empty: ${emptyVisible}`);
        console.log(`  Offers: ${offersVisible}`);

        // Get console messages
        page.on('console', msg => console.log('BROWSER CONSOLE:', msg.text()));

        // Check for error messages
        if (errorVisible) {
            const errorText = await page.locator('.qpm-modal-error-message').textContent();
            console.log(`❌ Error message: ${errorText}`);
        }

        if (emptyVisible) {
            const emptyText = await page.locator('.qpm-modal-empty').textContent();
            console.log(`⚠️  Empty message: ${emptyText}`);
        }

        if (offersVisible) {
            const rowCount = await page.locator('#qpm-offers-tbody tr').count();
            console.log(`✅ Offers table visible with ${rowCount} rows`);
        }

        // Take screenshot
        await page.screenshot({ path: 'docs/screenshots/dev/modal-debug-after-click.png', fullPage: true });
        console.log('Screenshot saved');

        // Keep browser open for manual inspection
        console.log('\nBrowser will stay open for 30 seconds for manual inspection...');
        await page.waitForTimeout(30000);

    } catch (error) {
        console.error('Error:', error);
        await page.screenshot({ path: 'docs/screenshots/dev/modal-debug-error.png' });
    } finally {
        await browser.close();
    }
}

testVendorModal();
