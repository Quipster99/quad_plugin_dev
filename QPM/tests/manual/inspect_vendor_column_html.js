#!/usr/bin/env node
/**
 * Inspect Vendor Column HTML
 * Captures screenshot and extracts HTML to verify duplication fix
 */

const { chromium } = require('playwright');
const fs = require('fs');
const path = require('path');

const SITE_URL = 'https://luxeonstarleds.kinsta.cloud';
const AUTH_STATE_FILE = path.join(__dirname, '.playwright-auth.json');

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
        console.error('Warning: Could not fetch credentials:', error.message);
    }
    return { username: null, password: null };
}

async function authenticate(browser) {
    console.log('Authenticating with WordPress...');
    const context = await browser.newContext();
    const page = await context.newPage();

    const creds = getCredentialsFromWpConfig();
    if (!creds.username || !creds.password) {
        throw new Error('No credentials found');
    }

    await page.goto(`${SITE_URL}/wp-login.php`);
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
        await page.goto(`${SITE_URL}/wp-admin/edit.php?post_type=quad_po_candidate`, {
            waitUntil: 'networkidle'
        });

        // Wait for table to load
        await page.waitForSelector('.wp-list-table tbody tr', { timeout: 10000 });

        // Find vendor column cells
        console.log('\n=== Inspecting Vendor Column HTML ===\n');

        const rows = await page.locator('.wp-list-table tbody tr').all();
        console.log(`Found ${rows.length} rows\n`);

        let duplicateFound = false;

        for (let i = 0; i < Math.min(5, rows.length); i++) {
            const row = rows[i];

            // Find the vendor column cell (has class containing 'field_candidate_vendor')
            const vendorCell = await row.locator('td[class*="field_candidate_vendor"]').first();

            if (await vendorCell.count() > 0) {
                const html = await vendorCell.innerHTML();
                const text = await vendorCell.textContent();

                console.log(`Row ${i + 1}:`);
                console.log(`Text content: "${text.trim()}"`);

                // Check for duplication by looking for vendor name appearing twice
                const vendorDisplay = await vendorCell.locator('.qpm-vendor-display').textContent();
                const cleanVendorText = vendorDisplay.trim();

                if (cleanVendorText !== '' && cleanVendorText !== 'Selection Needed') {
                    const occurrences = (text.match(new RegExp(cleanVendorText.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'), 'g')) || []).length;
                    console.log(`Vendor "${cleanVendorText}" appears ${occurrences} time(s)`);

                    if (occurrences > 1) {
                        console.log('❌ DUPLICATION DETECTED!');
                        duplicateFound = true;
                    } else {
                        console.log('✓ No duplication');
                    }
                }

                console.log('HTML excerpt:', html.substring(0, 200) + '...');
                console.log('---\n');
            }
        }

        // Take screenshot
        const screenshotPath = 'docs/screenshots/dev/vendor-column-fix-verification.png';
        await page.screenshot({
            path: screenshotPath,
            fullPage: true
        });
        console.log(`\nScreenshot saved to ${screenshotPath}`);

        if (duplicateFound) {
            console.log('\n⚠️  FIX NOT WORKING: Duplication still present');
        } else {
            console.log('\n✓ FIX VERIFIED: No duplication detected');
        }

        await context.close();
    } catch (error) {
        console.error('Error:', error.message);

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
