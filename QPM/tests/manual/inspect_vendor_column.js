#!/usr/bin/env node
/**
 * Inspect Vendor Column HTML
 * Captures the HTML structure of the vendor column to debug duplicate issue
 */

const { chromium } = require('playwright');
const fs = require('fs');
const path = require('path');

const AUTH_STATE_FILE = path.join(__dirname, '.playwright-auth.json');

// Read credentials from wp-config
function getCredentialsFromWpConfig() {
    const { execSync } = require('child_process');

    try {
        const sshCmd = 'ssh -i ~/.ssh/kinsta_dev -o BatchMode=yes -o IdentitiesOnly=yes -o StrictHostKeyChecking=accept-new -p 25730 luxeonstarleds@34.71.83.227 "grep -E \'SCREENSHOT_ADMIN_(USER|PASS)\' /www/luxeonstarleds_546/public/wp-config.php"';
        const output = execSync(sshCmd, { encoding: 'utf8', timeout: 10000 });

        const userMatch = output.match(/define\s*\(\s*['"]SCREENSHOT_ADMIN_USER['"]\s*,\s*['"](.*?)['"]\s*\)/);
        const passMatch = output.match(/define\s*\(\s*['"]SCREENSHOT_ADMIN_PASS['"]\s*,\s*['"](.*?)['"]\s*\)/);

        if (userMatch && passMatch) {
            return { username: userMatch[1], password: passMatch[1] };
        }
    } catch (error) {
        console.error('Warning: Could not fetch credentials from remote wp-config.php:', error.message);
    }

    return { username: null, password: null };
}

async function authenticate(browser) {
    console.log('Authenticating with WordPress...');
    const context = await browser.newContext();
    const page = await context.newPage();

    const creds = getCredentialsFromWpConfig();

    if (!creds.username || !creds.password) {
        throw new Error('No credentials found in wp-config.php');
    }

    await page.goto('https://luxeonstarleds.kinsta.cloud/wp-login.php');
    await page.fill('#user_login', creds.username);
    await page.fill('#user_pass', creds.password);
    await page.click('#wp-submit');
    await page.waitForURL('**/wp-admin/**', { timeout: 30000 });

    console.log('✓ Authentication successful');
    await context.storageState({ path: AUTH_STATE_FILE });
    await context.close();
}

async function inspectVendorColumn() {
    const browser = await chromium.launch();

    try {
        // Authenticate if needed
        if (!fs.existsSync(AUTH_STATE_FILE)) {
            await authenticate(browser);
        }

        const context = await browser.newContext({
            storageState: AUTH_STATE_FILE
        });
        const page = await context.newPage();

        console.log('Navigating to PO Candidates page...');
        await page.goto('https://luxeonstarleds.kinsta.cloud/wp-admin/edit.php?post_type=quad_po_candidate', {
            waitUntil: 'networkidle'
        });

        // Wait for the candidates table
        await page.waitForSelector('.wp-list-table', { timeout: 10000 });

        // Find vendor column header
        const vendorHeaders = await page.locator('th').all();
        let vendorHeaderIndex = -1;

        for (let i = 0; i < vendorHeaders.length; i++) {
            const text = await vendorHeaders[i].textContent();
            if (text && text.toLowerCase().includes('vendor')) {
                console.log(`Found vendor header at index ${i}: "${text.trim()}"`);
                if (vendorHeaderIndex === -1) {
                    vendorHeaderIndex = i;
                }
            }
        }

        if (vendorHeaderIndex === -1) {
            console.log('Could not find vendor column header');
            return;
        }

        // Get first few rows of vendor data
        const rows = await page.locator('.wp-list-table tbody tr').all();
        console.log(`\nFound ${rows.length} candidate rows\n`);

        for (let i = 0; i < Math.min(3, rows.length); i++) {
            const row = rows[i];
            const cells = await row.locator('td').all();

            if (cells.length > vendorHeaderIndex) {
                const vendorCell = cells[vendorHeaderIndex];
                const html = await vendorCell.innerHTML();
                const text = await vendorCell.textContent();

                console.log(`Row ${i + 1}:`);
                console.log('Text:', text.trim());
                console.log('HTML:');
                console.log(html);
                console.log('---\n');
            }
        }

        // Take a screenshot
        const screenshotPath = 'docs/screenshots/dev/vendor-column-inspect.png';
        await page.screenshot({
            path: screenshotPath,
            fullPage: true
        });
        console.log(`Screenshot saved to ${screenshotPath}`);

        await context.close();
    } catch (error) {
        console.error('Error:', error.message);

        // If authentication failed, retry
        if (error.message.includes('wp-login') && fs.existsSync(AUTH_STATE_FILE)) {
            console.log('Authentication expired, re-authenticating...');
            fs.unlinkSync(AUTH_STATE_FILE);
            return inspectVendorColumn();
        }

        throw error;
    } finally {
        await browser.close();
    }
}

inspectVendorColumn()
    .then(() => process.exit(0))
    .catch(error => {
        console.error('Fatal error:', error);
        process.exit(1);
    });
