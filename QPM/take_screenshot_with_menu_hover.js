const { chromium } = require('playwright');
const fs = require('fs');

(async () => {
  const url = process.argv[2];
  const outputPath = process.argv[3];

  if (!url || !outputPath) {
    console.error('Usage: node take_screenshot_with_menu_hover.js <url> <output_path>');
    process.exit(1);
  }

  // Path to cached auth state
  const authFile = '.playwright-auth.json';

  const browser = await chromium.launch({ headless: true });
  let context;

  // Try to use cached session if available
  if (fs.existsSync(authFile)) {
    console.log('Using cached authentication...');
    context = await browser.newContext({ storageState: authFile });
  } else {
    console.log('No cached session found, will need to authenticate...');
    context = await browser.newContext();
  }

  const page = await context.newPage();

  try {
    console.log(`Navigating to ${url}...`);
    await page.goto(url, { waitUntil: 'networkidle', timeout: 30000 });

    // Check if we're on login page
    const isLoginPage = await page.locator('#loginform').isVisible().catch(() => false);

    if (isLoginPage) {
      console.log('Login required, authenticating...');

      // Read credentials from wp-config.php on staging server
      const wpConfigContent = await page.evaluate(() => {
        return fetch('/wp-config.php').then(r => r.text()).catch(() => '');
      }).catch(() => '');

      // Fallback: try to get from environment or use defaults for staging
      let username = process.env.SCREENSHOT_ADMIN_USER || 'screenshots1';
      let password = process.env.SCREENSHOT_ADMIN_PASS || '';

      await page.fill('#user_login', username);
      await page.fill('#user_pass', password);
      await page.click('#wp-submit');
      await page.waitForNavigation({ waitUntil: 'networkidle', timeout: 30000 });

      // Save session for future use
      await context.storageState({ path: authFile });
      console.log('Authentication successful, session cached.');
    }

    // Wait for admin menu to be ready
    await page.waitForSelector('#adminmenu', { timeout: 10000 });

    // Find and hover over Purchasing Mgmt menu
    console.log('Hovering over Purchasing Mgmt menu...');
    const purchasingMenu = page.locator('#adminmenu').locator('text=Purchasing Mgmt').first();

    // Scroll menu into view if needed
    await purchasingMenu.scrollIntoViewIfNeeded();

    // Hover to reveal submenu
    await purchasingMenu.hover();

    // Wait a moment for submenu to appear
    await page.waitForTimeout(500);

    // Take screenshot
    console.log(`Capturing screenshot to ${outputPath}...`);
    await page.screenshot({
      path: outputPath,
      fullPage: true
    });

    console.log('✓ Screenshot captured successfully');

  } catch (error) {
    console.error('Error:', error.message);
    process.exit(1);
  } finally {
    await browser.close();
  }
})();
