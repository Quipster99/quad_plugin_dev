# Session 017: PO PDF Generator Using Playwright
- Date/Time: 2026-01-28 17:18
- Session Type(s): feature|infrastructure
- Primary Focus Area(s): backend|tooling

## Overview
Created a Node.js-based PDF generation system for Purchase Orders using Playwright/Chromium to produce pixel-perfect PDFs that match the browser-rendered output exactly. The solution uses a queue-based architecture where a PHP snippet on staging captures Print PO button clicks and queues them for processing by a local Node.js script that authenticates to WordPress, navigates to the PO print page, and generates PDFs.

## Changes Made
### Files Modified
- `.playwright-auth.json`: Updated authentication state (not committed - gitignored)

### Files Created
- `generate-po-pdf.js`: Node.js script for PDF generation using Playwright (391 lines)
- `pdf_output/`: Local directory for generated PDFs (gitignored)

### Files on Staging (not in repository)
- **Code Snippet #369**: "PO PDF Generation Queue" - PHP snippet that hooks into Print PO button clicks and queues PO IDs
- `/wp-content/uploads/pdf_gen_tests/`: Directory on staging for PDF output and queue file
- `/wp-content/uploads/pdf_gen_tests/.pdf_queue.json`: Queue file for pending PDF requests

### Tasks Addressed
- This session involved exploratory/utility development not directly tied to formal development plan requirements
- Created infrastructure for generating pixel-perfect Purchase Order PDFs

### New Functionality Added
- **PO PDF Generator Script (`generate-po-pdf.js`)**: Complete PDF generation system with three operating modes:
  - Single PO mode: `node generate-po-pdf.js <post_id>` - Generate PDF for specific PO
  - Queue processing: `node generate-po-pdf.js --process-queue` - Process all queued requests
  - Watch mode: `node generate-po-pdf.js --watch` - Continuously poll and process queue

- **Authentication System**: Reuses the existing `.playwright-auth.json` session state from the screenshot system. Credentials read from `wp-config.php` on staging (`SCREENSHOT_ADMIN_USER`, `SCREENSHOT_ADMIN_PASS`)

- **PDF Generation Workflow**:
  1. Authenticates to WordPress (using cached session or fresh login)
  2. Navigates to PO edit page to extract Print PO link with valid nonce
  3. Navigates to the print page (handles session expiration gracefully)
  4. Generates PDF using Playwright's PDF API with Letter format and 0.5in margins
  5. Uploads PDF to staging via SCP

- **Queue Mechanism (PHP Snippet #369)**:
  - Hooks into `admin_post_print_purchase_order` at priority 1
  - Captures PO ID when Print PO button is clicked
  - Writes to JSON queue file for Node.js processing
  - Normal print flow continues uninterrupted (wp_die removed, flow passes through)

### Problems & Bugs Fixed
- **PDF fidelity requirement**: User required pixel-perfect PDFs matching browser output exactly. PHP libraries (Dompdf, mPDF, TCPDF) cannot guarantee this as they use their own rendering engines. Solved by using Playwright which runs actual Chromium for rendering.

### Git Commits
Key commits from this session (newest first):
- `cad11ad` - Add PO PDF generator script using Playwright

## Technical Decisions
- **Playwright over PHP PDF libraries**: PHP libraries cannot produce pixel-perfect output matching browser rendering. Playwright uses actual Chromium rendering engine, guaranteeing the PDF matches what users see when they click "Print PO".

- **Queue-based architecture**: Kinsta hosting doesn't have Node.js runtime available. The solution uses PHP to queue requests (storing in a JSON file) and a local Node.js process to generate PDFs. This separation allows the heavy PDF rendering to happen outside the web server.

- **Reuse existing authentication**: Rather than create a new authentication system, the script leverages the existing `.playwright-auth.json` session state from the screenshot tool, reducing complexity and credential management.

- **SCP upload for deployment**: PDFs are generated locally and uploaded to staging via SCP. This keeps the workflow consistent with other tooling patterns in the project.

- **Nonce extraction from edit page**: Instead of constructing print URLs manually, the script navigates to the PO edit page first to extract the Print PO link with a valid WordPress nonce, ensuring proper authentication flow.

## Current State
The PO PDF generation system is fully functional on staging:

1. **Manual generation**: Run `node generate-po-pdf.js <post_id>` to generate a PDF for any Purchase Order
2. **Watch mode**: Run `node generate-po-pdf.js --watch` to automatically process any Print PO button clicks
3. **PDFs saved to**: `wp-content/uploads/pdf_gen_tests/PO-{number}.pdf` on staging
4. **Local copies saved to**: `pdf_output/PO-{number}.pdf` in project directory

Successfully tested with:
- PO-283956 (Arctic Silver vendor)
- PO-283893 (WPG vendor)

PDFs include all expected elements: Quadica logo, PO details, vendor information, line items table, signature image, and terms/conditions.

## Next Steps
### Immediate Tasks
- [ ] Test watch mode stability over extended periods
- [ ] Consider adding email notification when PDFs are generated

### Future Enhancements
- [ ] Option to email PDFs directly to vendors after generation
- [ ] Move to production once testing is complete
- [ ] Consider automating watch mode as a systemd service or cron job
- [ ] Add PDF generation for other document types (invoices, packing slips)

### Known Issues
- Watch mode requires manual start (no daemonization yet)
- Session can expire during long watch periods (script handles this with re-authentication)

## Notes for Next Session
- The PHP snippet (#369) is installed on staging only via Code Snippets Pro - it is NOT in the repository
- To use the system: start watch mode locally, then click Print PO on any Purchase Order in staging
- The `.playwright-auth.json` file caches authentication - delete it to force re-login
- PDFs use Letter format (8.5x11") with 0.5in margins matching the template design
