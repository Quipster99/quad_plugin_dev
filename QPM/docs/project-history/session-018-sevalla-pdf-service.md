# Session 018: Sevalla PDF Generation Service
- Date/Time: 2026-02-02 12:44
- Session Type(s): feature|infrastructure
- Primary Focus Area(s): backend|infrastructure

## Overview
Implemented a production-ready PDF generation service using Sevalla (Kinsta PaaS) hosting for a Node.js/Playwright API, with full WordPress integration. This session evolved the proof-of-concept from Session 017 (local Node.js script with queue mechanism) into a proper microservice architecture with encrypted credential storage, settings UI, and one-click PDF downloads for Purchase Orders.

## Changes Made
### Files Modified
- `wp-content/plugins/quadica-purchasing-management/admin/pages/settings.php`: Added Sevalla PDF configuration section with Service URL, API Key, Enable toggle, and Test Connection button
- `wp-content/plugins/quadica-purchasing-management/assets/js/admin/credential-settings.js`: Extended AJAX handlers to support Sevalla PDF connection testing
- `wp-content/plugins/quadica-purchasing-management/includes/Admin/AdminManager.php`: Added `ajax_test_sevalla_pdf_connection()` handler
- `wp-content/plugins/quadica-purchasing-management/includes/Modules/Purchasing/Admin/PurchaseOrderAdmin.php`: Added "Download PDF" button on PO details page and "PDF" button in PO list view, plus `handle_download_po_pdf()` action handler
- `wp-content/plugins/quadica-purchasing-management/includes/Modules/Purchasing/Services/PurchaseOrderPrintService.php`: Added `get_printable_html()` method and fixed shortcode context issues for PDF generation

### Files Created
- `wp-content/plugins/quadica-purchasing-management/includes/Services/Pdf/SevallaPdfCredentialManager.php`: Encrypted API key storage using AES-256-CBC with WordPress salts for key/IV derivation
- `wp-content/plugins/quadica-purchasing-management/includes/Services/Pdf/SevallaPdfService.php`: HTTP client with `generate_pdf()`, `test_connection()`, `is_available()` methods and configurable timeout
- `docs/sevalla-pdf-service.md`: Comprehensive documentation for the PDF generation service

### External Repository Created
- **https://github.com/Quadica/QPDF** - Node.js PDF generation microservice
  - `Dockerfile`: Based on Playwright Docker image for headless Chromium
  - `package.json`: Express.js 4.x, Playwright, express-rate-limit dependencies with postinstall script for Chromium installation
  - `src/index.js`: Express server with rate limiting (60 req/min), 5MB payload limit, 30s timeout
  - `src/middleware/auth.js`: Bearer token authentication against API_KEY environment variable
  - `src/routes/generate.js`: POST endpoint that accepts HTML and returns PDF binary

### Tasks Addressed
- This session implemented production infrastructure not tied to a specific development plan phase
- Evolved Session 017's proof-of-concept into production-ready architecture
- Related to future PO workflow automation (PDF generation for vendor emails)

### New Functionality Added

**QPDF Microservice (Sevalla)**
- Stateless Node.js API that converts HTML to PDF using Playwright/Chromium
- `POST /api/generate` endpoint accepts JSON with HTML content and PDF options
- `GET /health` endpoint for status monitoring (no auth required)
- Bearer token authentication for all `/api/*` routes
- Rate limiting: 60 requests per minute per IP
- Payload limit: 5MB, Request timeout: 30 seconds
- Returns PDF binary with Content-Type: application/pdf

**WordPress Integration**
- Encrypted credential storage using AES-256-CBC (WordPress salts for key derivation)
- Settings page section for configuring Service URL, API Key, Timeout, Enable toggle
- Test Connection button with AJAX feedback
- "Download PDF" button on PO details page (Edit Details modal)
- "PDF" button in Print column of PO list view
- Direct browser download of generated PDF files

**PO HTML Extraction**
- New `get_printable_html()` method extracts complete HTML document for PDF generation
- Fixed shortcode context issues where cross-instance rendering lost PO data

### Problems & Bugs Fixed

**Playwright Browser Installation on Sevalla**
- Problem: Build failed because Playwright browsers weren't installed
- Solution: Added `postinstall` script to package.json that runs `npx playwright install chromium`

**Shortcode Context Loss During PDF Generation**
- Problem: When `handle_download_po_pdf()` creates a new PurchaseOrderPrintService instance, shortcodes rendered by that instance couldn't access the PO data set by a different instance
- Root cause: `get_current_context()` and `render_items_table_for_shortcode()` relied on instance variables that weren't set on the shortcode-rendering instance
- Solution: Added global variable fallback (`$GLOBALS['qpm_current_pdf_context']`) that persists PO context across instances during PDF generation

### Git Commits
Key commits from this session (newest first):
- `b10580f` - Fix items table shortcode for PDF generation
- `02cd5b2` - Fix shortcode context for PDF generation
- `8ddd35f` - Trigger deployment
- `4d4a53c` - Add Sevalla PDF generation service integration

## Technical Decisions

**Microservice Architecture over Local Script**
- Session 017 used a local Node.js script polling a queue file - fragile and required manual operation
- Sevalla microservice is always-on, stateless, and can be called directly from WordPress
- Cost: ~$5-10/month for Sevalla hosting

**Encrypted Credential Storage**
- API key encrypted at rest using AES-256-CBC
- Uses WordPress `AUTH_KEY` and `AUTH_SALT` for deterministic key/IV derivation
- Prevents exposure of API key even if database is compromised

**Global Variable for Shortcode Context**
- WordPress shortcode callbacks are static/global functions without access to instance state
- When PurchaseOrderPrintService calls `do_shortcode()` inside `get_printable_html()`, the shortcode handler is a separate invocation
- Global variable `$GLOBALS['qpm_current_pdf_context']` bridges this gap
- Only used during PDF generation; cleared after use

**Direct Download via wp_die()**
- PDF returned as direct download rather than saved to uploads
- Uses `header()` to set Content-Type, Content-Disposition, Content-Length
- `wp_die()` after echo prevents any additional WordPress output

## Current State

The Sevalla PDF service is deployed and operational:
- **Service URL**: https://qpdf-0w31r.kinsta.app/
- **Health check**: `GET /health` returns status ok
- **WordPress integration**: Fully configured on staging

PDF download workflow:
1. User clicks "Download PDF" or "PDF" button
2. WordPress renders PO HTML using `get_printable_html()`
3. HTML sent to Sevalla API via `wp_remote_post()`
4. Sevalla returns PDF binary
5. Browser receives PDF as attachment download

## Next Steps
### Immediate Tasks
- [ ] Verify all PO sections render correctly in PDF (user reported missing "Purchase Details" after first fix)
- [ ] Test with various PO configurations (different vendors, line item counts)
- [ ] Add error handling UI when PDF generation fails

### Future Enhancements
- [ ] Auto-generate and attach PDF when PO status changes to "sent"
- [ ] Email PDF to vendor automatically
- [ ] Extend service for other document types (commercial invoices, packing slips)
- [ ] Add PDF caching to avoid regenerating unchanged documents

### Known Issues
- User reported "Better but still missing the Purchase Details section" after first shortcode fix
- Applied second fix for `render_items_table_for_shortcode()` - awaiting confirmation

## Notes for Next Session
- The QPDF service repository is at https://github.com/Quadica/QPDF - any Node.js changes require push to that repo
- Sevalla auto-deploys from the QPDF main branch
- API key is configured in both Sevalla environment variables and WordPress settings
- The shortcode context fix uses a global variable pattern - if issues persist, trace through `get_printable_html()` -> `do_shortcode()` -> `render_items_table_for_shortcode()` flow
- Documentation at `docs/sevalla-pdf-service.md` includes full API reference and troubleshooting guide
