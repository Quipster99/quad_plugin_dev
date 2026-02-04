# Self-Hosted Playwright PDF Server - Concept Summary

**Status:** Concept / Under Consideration
**Date:** 2026-01-28
**Purpose:** Automated server-side PDF generation for Purchase Orders and other documents

---

## Problem Statement

We need to automatically generate pixel-perfect PDFs of Purchase Orders that will be attached to emails and sent to vendors. The generation must happen server-side without manual intervention.

**Constraints:**
- Kinsta (WordPress host) doesn't have Node.js/Playwright
- PHP PDF libraries (Dompdf, mPDF) can't guarantee pixel-perfect output
- Must integrate seamlessly with WordPress email automation

---

## Proposed Solution

### Overview

We propose deploying a lightweight **Playwright PDF API Server** on Quadica's existing server infrastructure. This server will accept HTTP requests containing rendered HTML and return pixel-perfect PDF documents generated using headless Chromium—the same rendering engine used by Google Chrome.

This approach solves the fundamental problem: Kinsta's managed WordPress hosting doesn't support Node.js or headless browsers, but we need browser-quality PDF rendering for professional vendor communications. By offloading PDF generation to a dedicated service, we get the best of both worlds: WordPress handles content and templates, while a specialized service handles the pixel-perfect conversion to PDF.

### Why Playwright?

Playwright is a modern browser automation library developed by Microsoft that controls headless Chromium, Firefox, or WebKit browsers. For PDF generation, it offers significant advantages:

1. **True Browser Rendering**: Unlike PHP-based PDF libraries (Dompdf, mPDF, TCPDF) that attempt to interpret HTML/CSS with varying degrees of success, Playwright uses an actual browser engine. The PDF output is identical to what you'd see if you printed the page from Chrome.

2. **Full CSS Support**: Modern CSS features like Flexbox, Grid, custom fonts, and complex selectors work exactly as expected. No need to maintain a separate "PDF-compatible" stylesheet or rewrite templates with table-based layouts.

3. **Proven at Scale**: Playwright is used by thousands of companies for testing and PDF generation. It's actively maintained, well-documented, and handles edge cases gracefully.

4. **Print-Specific Features**: Playwright's `page.pdf()` method supports all the options you'd expect: page size, margins, headers/footers, background graphics, and page ranges.

### Integration with Existing PDF Templates

Quadica already maintains PDF templates using the **WooCommerce PDF Invoice Builder Pro** plugin. These templates are stored as a custom post type (`pdf-template`) and use shortcodes to dynamically insert Purchase Order data:

- `[po_vendor]` – Vendor name
- `[po_vendor_address]` – Vendor address block
- `[po_item_list]` – Line items table with quantities, prices, and totals
- `[po_number]`, `[po_order_date]`, `[po_terms]`, `[po_delivery_date]`
- And more...

The QPM plugin's `PurchaseOrderPrintService` already processes these templates: it fetches the template content, runs shortcode processing with the specific PO's data, and renders complete HTML for the browser's print view.

**The Playwright server leverages this existing infrastructure.** WordPress continues to own the templates and rendering logic. The PDF server simply receives the fully-rendered HTML and converts it to PDF. This means:

- **No duplicate templates** – Edit once in WordPress, changes apply everywhere
- **No migration effort** – Existing templates work immediately
- **WordPress stays in control** – Template logic, shortcodes, and styling remain in WordPress
- **Clean separation of concerns** – WordPress handles content; the PDF server handles conversion

### How It Works

```
┌─────────────────────────────────────────────────────────────────────────────┐
│                              WORDPRESS (KINSTA)                             │
├─────────────────────────────────────────────────────────────────────────────┤
│                                                                             │
│   1. Trigger: PO status changes to "Sent" or user clicks "Email Vendor"    │
│                                      │                                      │
│                                      ▼                                      │
│   2. Fetch PDF Template (post_type: pdf-template, slug: purchase-order)    │
│                                      │                                      │
│                                      ▼                                      │
│   3. Process shortcodes with PO data ([po_vendor] → "Arctic Silver", etc.) │
│                                      │                                      │
│                                      ▼                                      │
│   4. Render complete HTML with inline CSS and base64-encoded images        │
│                                      │                                      │
└──────────────────────────────────────┼──────────────────────────────────────┘
                                       │
                                       │  HTTPS POST
                                       │  { html: "<complete document>" }
                                       ▼
┌─────────────────────────────────────────────────────────────────────────────┐
│                         PLAYWRIGHT PDF SERVER                               │
├─────────────────────────────────────────────────────────────────────────────┤
│                                                                             │
│   5. Receive HTML payload                                                   │
│                                      │                                      │
│                                      ▼                                      │
│   6. Load HTML into headless Chromium (page.setContent)                    │
│                                      │                                      │
│                                      ▼                                      │
│   7. Generate PDF (page.pdf with Letter size, margins, backgrounds)        │
│                                      │                                      │
│                                      ▼                                      │
│   8. Return PDF binary in HTTP response                                     │
│                                                                             │
└──────────────────────────────────────┼──────────────────────────────────────┘
                                       │
                                       │  PDF binary (application/pdf)
                                       ▼
┌─────────────────────────────────────────────────────────────────────────────┐
│                              WORDPRESS (KINSTA)                             │
├─────────────────────────────────────────────────────────────────────────────┤
│                                                                             │
│   9. Save PDF to wp-content/uploads/purchase-orders/PO-12345.pdf           │
│                                      │                                      │
│                                      ▼                                      │
│   10. Attach PDF to email and send to vendor                               │
│                                                                             │
└─────────────────────────────────────────────────────────────────────────────┘
```

### Key Design Decisions

**Self-Contained HTML**: When WordPress sends HTML to the PDF server, it must be fully self-contained. This means:
- CSS is inlined or embedded in `<style>` tags (not external stylesheets)
- Images are base64-encoded data URIs (not external URLs)
- No external JavaScript dependencies

This ensures the PDF server can render the document without making additional network requests, which improves reliability and performance.

**Stateless API**: The PDF server is stateless—it knows nothing about Purchase Orders, vendors, or WordPress. It simply converts HTML to PDF. This simplicity makes it robust, easy to maintain, and reusable for other document types in the future (invoices, packing slips, certificates, etc.).

**Synchronous Processing**: For typical document sizes, PDF generation takes 1-3 seconds. The API processes requests synchronously and returns the PDF directly. For bulk operations, WordPress could queue requests and process them sequentially.

### Use Cases Beyond Purchase Orders

Once deployed, the PDF server can generate any document that WordPress can render as HTML:

| Document Type | Trigger | Recipient |
|--------------|---------|-----------|
| Purchase Orders | PO sent to vendor | Vendor email |
| Commercial Invoices | Order shipped internationally | Attached to shipment |
| Packing Slips | Order fulfilled | Printed in warehouse |
| Certificates of Conformance | Order completed | Customer email |
| Custom Quotes | Quote approved | Customer email |

The same API, same server, same process—just different HTML input.

---

## Technical Architecture

### Server Components

| Component | Purpose |
|-----------|---------|
| **Server** | Quadica-owned server (existing infrastructure) |
| **Node.js** | Runtime environment (v18+ recommended) |
| **Express.js** | HTTP API framework |
| **Playwright** | Headless Chromium for rendering |
| **Nginx** | Reverse proxy with SSL termination |
| **PM2** | Process manager for Node.js (auto-restart, logging) |

### API Endpoint

```
POST https://pdf.quadica.com/api/generate
Authorization: Bearer {API_KEY}
Content-Type: application/json

{
  "template": "purchase-order",
  "po_id": 283956,
  "html": "<html>...</html>",    // Option A: Send full HTML
  "data": { ... }                // Option B: Send data, render template on server
}

Response: application/pdf (binary)
```

### Two Rendering Approaches

**Approach A: Send HTML from WordPress**
- WordPress renders the PO HTML using existing template
- Sends complete HTML to PDF server
- Server just converts HTML → PDF
- Pros: Uses existing templates, WordPress controls rendering
- Cons: Larger payloads, HTML must be self-contained (inline CSS/images)

**Approach B: Server renders from data**
- WordPress sends PO data (vendor, items, totals, etc.)
- PDF server has its own template, renders HTML, converts to PDF
- Pros: Smaller payloads, template versioning on server
- Cons: Duplicate template maintenance

**Recommendation:** Approach A - leverage existing WordPress templates

---

## WordPress Integration

### PHP Helper Class

```php
class Quadica_PDF_Service {
    private const API_URL = 'https://pdf.quadica.com/api/generate';

    public static function generate_po_pdf(int $po_id): string|WP_Error {
        // 1. Render PO HTML using existing template
        $html = self::render_po_html($po_id);

        // 2. Call PDF server
        $response = wp_remote_post(self::API_URL, [
            'headers' => [
                'Authorization' => 'Bearer ' . self::get_api_key(),
                'Content-Type' => 'application/json',
            ],
            'body' => wp_json_encode([
                'template' => 'purchase-order',
                'html' => $html,
            ]),
            'timeout' => 30,
        ]);

        // 3. Return PDF binary or error
        if (is_wp_error($response)) {
            return $response;
        }

        return wp_remote_retrieve_body($response);
    }

    public static function save_po_pdf(int $po_id): string|WP_Error {
        $pdf = self::generate_po_pdf($po_id);
        if (is_wp_error($pdf)) {
            return $pdf;
        }

        // Save to uploads
        $upload_dir = wp_upload_dir();
        $filename = sprintf('PO-%s.pdf', get_post_meta($po_id, 'po', true) ?: $po_id);
        $filepath = $upload_dir['basedir'] . '/purchase-orders/' . $filename;

        file_put_contents($filepath, $pdf);

        return $filepath;
    }
}
```

### Integration Points

1. **Print PO Button** - Generate PDF on demand
2. **PO Status Change** - Auto-generate when PO is approved/sent
3. **Email Automation** - Attach PDF to vendor emails
4. **Bulk Operations** - Generate multiple POs at once

---

## Server Implementation

### Express.js API Server (Simplified)

```javascript
const express = require('express');
const { chromium } = require('playwright');

const app = express();
app.use(express.json({ limit: '5mb' }));

// Authentication middleware
app.use('/api', (req, res, next) => {
    const token = req.headers.authorization?.replace('Bearer ', '');
    if (token !== process.env.API_KEY) {
        return res.status(401).json({ error: 'Unauthorized' });
    }
    next();
});

// PDF generation endpoint
app.post('/api/generate', async (req, res) => {
    const { html, template } = req.body;

    const browser = await chromium.launch();
    const page = await browser.newPage();

    await page.setContent(html, { waitUntil: 'networkidle' });

    const pdf = await page.pdf({
        format: 'Letter',
        printBackground: true,
        margin: { top: '0.5in', bottom: '0.5in', left: '0.5in', right: '0.5in' }
    });

    await browser.close();

    res.set('Content-Type', 'application/pdf');
    res.send(pdf);
});

app.listen(3000);
```

---

## Security Considerations

| Concern | Mitigation |
|---------|------------|
| **Authentication** | API key required for all requests |
| **HTTPS** | TLS encryption via Let's Encrypt |
| **Rate Limiting** | Limit requests per minute to prevent abuse |
| **IP Whitelist** | Optional: Only accept from Kinsta IP ranges |
| **Input Validation** | Sanitize HTML input, limit payload size |
| **Firewall** | UFW rules, only expose ports 80/443 |

---

## Cost Analysis

Since Quadica has existing server infrastructure, the incremental cost is minimal:

| Item | Cost |
|------|------|
| Server resources | $0 (existing infrastructure) |
| Domain/subdomain | $0 (use existing, e.g., pdf.quadica.com) |
| SSL Certificate | $0 (Let's Encrypt) |
| **Total** | **$0/mo incremental** |

### Compared to External Services

| Service | Pricing | Notes |
|---------|---------|-------|
| DocRaptor | $15/mo (125 docs) | Browser rendering |
| PDFShift | $9/mo (500 docs) | Chrome-based |
| Browserless.io | $20/mo | Full Chrome access |
| **Self-hosted** | **$0/mo (unlimited)** | Full control, existing server |

---

## Implementation Steps

### Phase 1: Server Setup (2-3 hours)
1. Provision subdomain (e.g., pdf.quadica.com) pointing to server
2. Install Node.js (v18+), Playwright, and dependencies
3. Deploy Express.js API server
4. Configure Nginx reverse proxy with SSL (Let's Encrypt)
5. Set up PM2 for process management and auto-restart
6. Configure firewall rules (allow 443 from Kinsta IPs)

### Phase 2: WordPress Integration (2-3 hours)
1. Create PHP helper class for API calls
2. Modify existing Print PO flow to use API
3. Add PDF generation to email automation hooks
4. Test end-to-end flow

### Phase 3: Production Hardening (1-2 hours)
1. Add monitoring/alerting
2. Set up automatic restarts (PM2 or systemd)
3. Configure log rotation
4. Document API for future use

---

## Pros and Cons

### Pros
- **Pixel-perfect PDFs** - Real Chromium rendering
- **Low cost** - $6/mo unlimited documents
- **Full control** - No external service dependencies
- **Reusable** - Can generate other document types (invoices, packing slips)
- **Fast** - Dedicated server, no queue delays

### Cons
- **Server maintenance** - Updates, security patches
- **Single point of failure** - Need monitoring/alerts
- **Initial setup time** - Few hours to deploy
- **Network dependency** - Kinsta must reach the server

---

## Decision Points

1. **Which server should host the PDF service?** (Quadica has existing infrastructure)
2. **What subdomain should be used?** (e.g., pdf.quadica.com, api.quadica.com/pdf)
3. **Should the API be restricted to Kinsta IPs only, or also accessible for development?**
4. **What's the priority for additional document types after Purchase Orders?**

---

## Next Steps

If approved:
1. Identify target server and provision subdomain
2. Implement and deploy Playwright PDF server
3. Create WordPress PHP integration class
4. Test end-to-end with real Purchase Orders
5. Integrate with existing email automation workflows
6. Document API for future document types

---

*Document created: 2026-01-28*
