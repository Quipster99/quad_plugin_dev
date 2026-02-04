#!/usr/bin/env node
/**
 * Purchase Order PDF Generator
 *
 * Generates pixel-perfect PDFs of Purchase Orders using Playwright (headless Chromium).
 * Uses the same authentication mechanism as the screenshot tool.
 *
 * Usage:
 *   node generate-po-pdf.js <post_id>           - Generate PDF for specific PO
 *   node generate-po-pdf.js --process-queue     - Process all queued PO requests
 *   node generate-po-pdf.js --watch             - Watch for new requests and process them
 *
 * The PDF is saved to: wp-content/uploads/pdf_gen_tests/PO-{number}.pdf on staging
 */

const { chromium } = require('playwright');
const fs = require('fs');
const path = require('path');
const { execSync, spawn } = require('child_process');

// Configuration
const SITE_URL = 'https://env-luxeonstarleds-clux.kinsta.cloud';
const AUTH_STATE_FILE = path.join(__dirname, '.playwright-auth.json');
const LOCAL_PDF_DIR = path.join(__dirname, 'pdf_output');
const REMOTE_PDF_DIR = '/www/luxeonstarleds_546/public/wp-content/uploads/pdf_gen_tests';
const QUEUE_FILE_REMOTE = '/www/luxeonstarleds_546/public/wp-content/uploads/pdf_gen_tests/.pdf_queue.json';

// SSH configuration
const SSH_KEY = '~/.ssh/kinsta_dev_key';
const SSH_HOST = 'luxeonstarleds@34.71.83.227';
const SSH_PORT = '25730';

/**
 * Execute SSH command and return output
 */
function sshExec(command, options = {}) {
    const sshCmd = `ssh -i ${SSH_KEY} -o BatchMode=yes -o IdentitiesOnly=yes -o StrictHostKeyChecking=accept-new -p ${SSH_PORT} ${SSH_HOST} '${command}'`;
    try {
        return execSync(sshCmd, { encoding: 'utf8', timeout: options.timeout || 30000, ...options });
    } catch (error) {
        if (options.ignoreErrors) {
            return '';
        }
        throw error;
    }
}

/**
 * Upload file to staging server via SCP
 */
function scpUpload(localPath, remotePath) {
    const scpCmd = `scp -i ${SSH_KEY} -o BatchMode=yes -o IdentitiesOnly=yes -o StrictHostKeyChecking=accept-new -P ${SSH_PORT} "${localPath}" ${SSH_HOST}:"${remotePath}"`;
    execSync(scpCmd, { encoding: 'utf8', timeout: 60000 });
}

/**
 * Read credentials from wp-config.php on staging server
 */
function getCredentialsFromWpConfig() {
    try {
        const output = sshExec('grep -E "SCREENSHOT_ADMIN_(USER|PASS)" /www/luxeonstarleds_546/public/wp-config.php');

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

/**
 * Authenticate with WordPress and save session state
 */
async function authenticate(browser) {
    console.log('Authenticating with WordPress...');
    const context = await browser.newContext();
    const page = await context.newPage();

    const { username, password } = getCredentialsFromWpConfig();

    if (!username || !password) {
        throw new Error('No credentials found. Add SCREENSHOT_ADMIN_USER and SCREENSHOT_ADMIN_PASS to wp-config.php');
    }

    console.log(`Using username: ${username}`);

    await page.goto(`${SITE_URL}/wp-login.php`, { timeout: 60000 });
    await page.fill('#user_login', username);
    await page.fill('#user_pass', password);

    await Promise.all([
        page.waitForNavigation({ timeout: 60000 }),
        page.click('#wp-submit')
    ]);

    console.log('✓ Authentication successful');

    await context.storageState({ path: AUTH_STATE_FILE });
    await context.close();
}

/**
 * Get PO number from post ID via WP-CLI
 */
function getPoNumber(postId) {
    try {
        const output = sshExec(`wp --path=/www/luxeonstarleds_546/public post meta get ${postId} po --format=json 2>/dev/null || echo ""`);
        const poNumber = output.trim().replace(/^"|"$/g, '');
        return poNumber || postId.toString();
    } catch (error) {
        console.warn(`Could not fetch PO number for post ${postId}, using post ID`);
        return postId.toString();
    }
}

/**
 * Generate PDF for a Purchase Order
 */
async function generatePoPdf(postId) {
    console.log(`\nGenerating PDF for PO post ID: ${postId}`);

    // Get PO number for filename
    const poNumber = getPoNumber(postId);
    console.log(`PO Number: ${poNumber}`);

    const browser = await chromium.launch();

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

        // Step 1: Navigate to PO edit page to get print URL with valid nonce
        const editUrl = `${SITE_URL}/wp-admin/post.php?post=${postId}&action=edit`;
        console.log(`Navigating to edit page: ${editUrl}`);

        await page.goto(editUrl, { waitUntil: 'networkidle', timeout: 60000 });

        // Check if we got redirected to login (session expired)
        if (page.url().includes('wp-login.php')) {
            console.log('Session expired, re-authenticating...');
            await context.close();
            fs.unlinkSync(AUTH_STATE_FILE);
            await authenticate(browser);

            // Retry with fresh auth
            const newContext = await browser.newContext({
                storageState: AUTH_STATE_FILE
            });
            const newPage = await newContext.newPage();
            await newPage.goto(editUrl, { waitUntil: 'networkidle', timeout: 60000 });

            // Continue with new page
            return await generatePdfFromPage(newPage, postId, poNumber, newContext, browser);
        }

        return await generatePdfFromPage(page, postId, poNumber, context, browser);

    } catch (error) {
        console.error('Error generating PDF:', error.message);
        throw error;
    } finally {
        await browser.close();
    }
}

/**
 * Generate PDF from the edit page
 */
async function generatePdfFromPage(page, postId, poNumber, context, browser) {
    // Step 2: Find the Print PO link
    const printLink = await page.$('a[href*="action=print_purchase_order"]');

    if (!printLink) {
        throw new Error(`Print PO link not found on edit page for post ${postId}. Make sure this is a valid Purchase Order.`);
    }

    const printUrl = await printLink.getAttribute('href');
    console.log(`Found print URL: ${printUrl}`);

    // Step 3: Navigate to print page
    console.log('Navigating to print page...');
    await page.goto(printUrl, { waitUntil: 'networkidle', timeout: 60000 });

    // Wait a moment for any JavaScript to finish
    await page.waitForTimeout(1000);

    // Step 4: Generate PDF
    // Ensure local output directory exists
    if (!fs.existsSync(LOCAL_PDF_DIR)) {
        fs.mkdirSync(LOCAL_PDF_DIR, { recursive: true });
    }

    const localPdfPath = path.join(LOCAL_PDF_DIR, `PO-${poNumber}.pdf`);

    console.log(`Generating PDF: ${localPdfPath}`);

    await page.pdf({
        path: localPdfPath,
        format: 'Letter',
        printBackground: true,
        margin: {
            top: '0.5in',
            bottom: '0.5in',
            left: '0.5in',
            right: '0.5in'
        }
    });

    console.log('✓ PDF generated locally');

    // Step 5: Upload to staging server
    const remotePdfPath = `${REMOTE_PDF_DIR}/PO-${poNumber}.pdf`;
    console.log(`Uploading to staging: ${remotePdfPath}`);

    scpUpload(localPdfPath, remotePdfPath);

    console.log('✓ PDF uploaded to staging');
    console.log(`✓ Complete: PO-${poNumber}.pdf`);

    await context.close();

    return {
        postId,
        poNumber,
        localPath: localPdfPath,
        remotePath: remotePdfPath
    };
}

/**
 * Read the PDF generation queue from staging
 */
function readQueue() {
    try {
        const output = sshExec(`cat ${QUEUE_FILE_REMOTE} 2>/dev/null || echo "[]"`, { ignoreErrors: true });
        return JSON.parse(output.trim() || '[]');
    } catch (error) {
        return [];
    }
}

/**
 * Write the PDF generation queue to staging
 */
function writeQueue(queue) {
    const queueJson = JSON.stringify(queue, null, 2);
    // Use heredoc to write JSON safely
    sshExec(`cat > ${QUEUE_FILE_REMOTE} << 'QUEUEEOF'
${queueJson}
QUEUEEOF`);
}

/**
 * Process all queued PDF requests
 */
async function processQueue() {
    console.log('Reading PDF generation queue...');
    const queue = readQueue();

    if (queue.length === 0) {
        console.log('No pending PDF requests in queue.');
        return;
    }

    console.log(`Found ${queue.length} pending request(s)`);

    const processed = [];
    const failed = [];

    for (const item of queue) {
        try {
            await generatePoPdf(item.post_id);
            processed.push(item);
        } catch (error) {
            console.error(`Failed to process PO ${item.post_id}:`, error.message);
            failed.push({ ...item, error: error.message });
        }
    }

    // Update queue - remove processed items, keep failed for retry
    const remainingQueue = failed.map(f => ({ post_id: f.post_id, queued_at: f.queued_at, retries: (f.retries || 0) + 1 }))
        .filter(f => f.retries < 3); // Max 3 retries

    writeQueue(remainingQueue);

    console.log(`\nQueue processing complete:`);
    console.log(`  Processed: ${processed.length}`);
    console.log(`  Failed: ${failed.length}`);
    if (remainingQueue.length > 0) {
        console.log(`  Remaining in queue: ${remainingQueue.length}`);
    }
}

/**
 * Watch mode - poll for new queue items
 */
async function watchQueue(intervalSeconds = 10) {
    console.log(`Starting watch mode (polling every ${intervalSeconds} seconds)...`);
    console.log('Press Ctrl+C to stop.\n');

    const processOnce = async () => {
        const queue = readQueue();
        if (queue.length > 0) {
            await processQueue();
        }
    };

    // Process immediately on start
    await processOnce();

    // Then poll
    setInterval(async () => {
        try {
            const queue = readQueue();
            if (queue.length > 0) {
                console.log(`\n[${new Date().toISOString()}] Found ${queue.length} item(s) in queue`);
                await processQueue();
            }
        } catch (error) {
            console.error('Watch error:', error.message);
        }
    }, intervalSeconds * 1000);
}

// Main execution
async function main() {
    const args = process.argv.slice(2);

    if (args.length === 0) {
        console.log('Purchase Order PDF Generator');
        console.log('============================');
        console.log('');
        console.log('Usage:');
        console.log('  node generate-po-pdf.js <post_id>         Generate PDF for specific PO');
        console.log('  node generate-po-pdf.js --process-queue   Process all queued requests');
        console.log('  node generate-po-pdf.js --watch           Watch and process queue continuously');
        console.log('');
        console.log('Examples:');
        console.log('  node generate-po-pdf.js 12345');
        console.log('  node generate-po-pdf.js --watch');
        process.exit(1);
    }

    // Check credentials first
    const { username, password } = getCredentialsFromWpConfig();
    if (!username || !password) {
        console.error('ERROR: No credentials found in wp-config.php');
        console.error('Add SCREENSHOT_ADMIN_USER and SCREENSHOT_ADMIN_PASS to wp-config.php');
        process.exit(1);
    }

    if (args[0] === '--process-queue') {
        await processQueue();
    } else if (args[0] === '--watch') {
        const interval = args[1] ? parseInt(args[1], 10) : 10;
        await watchQueue(interval);
    } else {
        // Assume it's a post ID
        const postId = parseInt(args[0], 10);
        if (isNaN(postId) || postId <= 0) {
            console.error('Invalid post ID. Please provide a valid numeric post ID.');
            process.exit(1);
        }
        await generatePoPdf(postId);
    }
}

main()
    .then(() => {
        if (!process.argv.includes('--watch')) {
            process.exit(0);
        }
    })
    .catch((error) => {
        console.error('Fatal error:', error);
        process.exit(1);
    });
