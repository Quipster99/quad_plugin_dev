#!/usr/bin/env node
/**
 * Inspect HTML for PO Candidate 277065
 *
 * Determines why "Compare Vendors" button isn't appearing
 * despite _qpm_candidate_api_vendor being set to "mouser"
 */

const { chromium } = require('playwright');
const fs = require('fs');
const path = require('path');

const SITE_URL = 'https://env-luxeonstarleds-clux.kinsta.cloud';
const AUTH_STATE_FILE = path.join(__dirname, '.playwright-auth.json');

/**
 * Read credentials from wp-config.php
 */
function getCredentialsFromWpConfig() {
    const { execSync } = require('child_process');

    // Try remote wp-config.php on staging server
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

    const wpConfigCreds = getCredentialsFromWpConfig();
    const username = wpConfigCreds.username;
    const password = wpConfigCreds.password;

    if (!username || !password) {
        throw new Error('No credentials provided. Add SCREENSHOT_ADMIN_USER and SCREENSHOT_ADMIN_PASS to wp-config.php');
    }

    console.log(`Using username: ${username}`);

    await page.goto(`${SITE_URL}/wp-login.php`);
    await page.fill('#user_login', username);
    await page.fill('#user_pass', password);
    await page.click('#wp-submit');
    await page.waitForURL('**/wp-admin/**', { timeout: 30000 });

    console.log('✓ Authentication successful');

    await context.storageState({ path: AUTH_STATE_FILE });
    await context.close();
}

async function inspectCandidate() {
    const browser = await chromium.launch({ headless: true });

    try {
        // Check if we need to authenticate
        if (!fs.existsSync(AUTH_STATE_FILE)) {
            await authenticate(browser);
        }

        // Create context with saved authentication
        const context = await browser.newContext({
            storageState: AUTH_STATE_FILE
        });

        const page = await context.newPage();

        // Capture console messages
        const consoleMessages = [];
        page.on('console', msg => {
            consoleMessages.push({
                type: msg.type(),
                text: msg.text()
            });
        });

        // Capture console errors
        const errors = [];
        page.on('pageerror', error => {
            errors.push(error.toString());
        });

        console.log('\nNavigating to PO Candidates list...');
        const url = `${SITE_URL}/wp-admin/edit.php?post_type=quad_po_candidate`;
        await page.goto(url, { waitUntil: 'networkidle', timeout: 60000 });

        console.log('Page loaded. Searching for candidate 277065 (LXML-PX02-0000)...\n');

        // Find the row for candidate 277065
        const candidateRow = await page.locator('tr#post-277065').first();

        if (await candidateRow.count() === 0) {
            console.log('ERROR: Could not find row for candidate 277065');

            // List all visible candidates
            const allRows = await page.locator('table.wp-list-table tbody tr[id^="post-"]').all();
            console.log(`\nFound ${allRows.length} candidate rows on page:`);
            for (const row of allRows) {
                const id = await row.getAttribute('id');
                const titleCell = await row.locator('.column-title strong a').first();
                const title = await titleCell.textContent().catch(() => 'N/A');
                console.log(`  - ${id}: ${title}`);
            }

            await context.close();
            await browser.close();
            return;
        }

        console.log('✓ Found candidate row\n');

        // First, let's see what columns exist
        const allCells = await candidateRow.locator('td').all();
        console.log(`Found ${allCells.length} table cells in this row`);

        for (let i = 0; i < allCells.length; i++) {
            const cell = allCells[i];
            const className = await cell.getAttribute('class');
            console.log(`  Cell ${i}: class="${className}"`);
        }
        console.log('');

        // Get the vendor column cell - try multiple selectors
        let vendorCell = candidateRow.locator('td.column-qpm_api_vendor').first();

        if (await vendorCell.count() === 0) {
            console.log('Column "column-qpm_api_vendor" not found, trying "column-vendor"...');
            vendorCell = candidateRow.locator('td.column-vendor').first();
        }

        if (await vendorCell.count() === 0) {
            console.log('ERROR: Could not find vendor column with either class name');

            // Show full row HTML
            const rowHtml = await candidateRow.innerHTML();
            console.log('='.repeat(80));
            console.log('FULL ROW HTML:');
            console.log('='.repeat(80));
            console.log(rowHtml);
            console.log('='.repeat(80));

            await context.close();
            await browser.close();
            return;
        }

        // Extract full HTML
        const vendorHtml = await vendorCell.innerHTML();
        console.log('='.repeat(80));
        console.log('VENDOR COLUMN HTML:');
        console.log('='.repeat(80));
        console.log(vendorHtml);
        console.log('='.repeat(80));
        console.log('');

        // Check for button existence
        const buttonExists = await vendorCell.locator('button.qpm-compare-vendors-btn').count() > 0;
        console.log(`Button HTML exists: ${buttonExists ? 'YES' : 'NO'}`);
        console.log('');

        if (buttonExists) {
            const button = vendorCell.locator('button.qpm-compare-vendors-btn').first();

            // Get computed styles
            const styles = await button.evaluate(el => {
                const computed = window.getComputedStyle(el);
                return {
                    display: computed.display,
                    visibility: computed.visibility,
                    opacity: computed.opacity,
                    width: computed.width,
                    height: computed.height,
                    position: computed.position,
                    zIndex: computed.zIndex
                };
            });

            console.log('Button computed CSS:');
            console.log(JSON.stringify(styles, null, 2));
            console.log('');
        }

        // Check for data attribute on vendor span
        const vendorSpan = vendorCell.locator('span[data-qpm-api-vendor]').first();
        if (await vendorSpan.count() > 0) {
            const dataVendor = await vendorSpan.getAttribute('data-qpm-api-vendor');
            console.log(`data-qpm-api-vendor attribute: "${dataVendor}"`);
        } else {
            console.log('data-qpm-api-vendor attribute: NOT FOUND');
        }
        console.log('');

        // Get full outer HTML of the cell
        const fullCellHtml = await vendorCell.evaluate(el => el.outerHTML);
        console.log('='.repeat(80));
        console.log('FULL VENDOR CELL OUTER HTML:');
        console.log('='.repeat(80));
        console.log(fullCellHtml);
        console.log('='.repeat(80));
        console.log('');

        // Check JavaScript errors
        if (errors.length > 0) {
            console.log('JavaScript ERRORS detected:');
            errors.forEach((err, idx) => {
                console.log(`  ${idx + 1}. ${err}`);
            });
            console.log('');
        } else {
            console.log('No JavaScript errors detected.');
            console.log('');
        }

        // Check relevant console messages
        const relevantConsole = consoleMessages.filter(msg =>
            msg.text.toLowerCase().includes('vendor') ||
            msg.text.toLowerCase().includes('button') ||
            msg.text.toLowerCase().includes('qpm') ||
            msg.text.toLowerCase().includes('277065')
        );

        if (relevantConsole.length > 0) {
            console.log('Relevant console messages:');
            relevantConsole.forEach((msg, idx) => {
                console.log(`  [${msg.type}] ${msg.text}`);
            });
            console.log('');
        }

        // Take a screenshot of just this row
        const screenshotPath = path.join(__dirname, 'docs/screenshots/dev/candidate-277065-vendor-column.png');
        await candidateRow.screenshot({ path: screenshotPath });
        console.log(`Screenshot saved: ${screenshotPath}`);

        await context.close();
    } catch (error) {
        console.error('Error:', error.message);

        // If authentication failed, remove the state file and try again
        if (error.message.includes('wp-login') && fs.existsSync(AUTH_STATE_FILE)) {
            console.log('Authentication state expired, re-authenticating...');
            fs.unlinkSync(AUTH_STATE_FILE);
            await authenticate(browser);

            // Retry
            console.log('Retrying inspection...');
            await browser.close();
            return await inspectCandidate();
        } else {
            throw error;
        }
    } finally {
        await browser.close();
    }
}

// Main execution
inspectCandidate()
    .then(() => {
        console.log('\n✓ Inspection complete');
        process.exit(0);
    })
    .catch((error) => {
        console.error('\nFatal error:', error);
        process.exit(1);
    });
