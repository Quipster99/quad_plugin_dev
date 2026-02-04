# Sevalla PDF Generation Service

**Status:** Production Ready
**Version:** 1.0.0
**Last Updated:** 2026-01-30

## Overview

The Sevalla PDF Generation Service is a document-agnostic PDF generation system that converts HTML to pixel-perfect PDFs using headless Chromium via Playwright. The system consists of two components:

1. **QPDF Service** - A stateless Node.js API hosted on Sevalla (Kinsta PaaS)
2. **WordPress Integration** - PHP classes in the QPM plugin that consume the API

WordPress retains full control of templates and rendering; the service simply converts HTML→PDF.

## Architecture

```
WordPress (Kinsta)                         Sevalla (Node.js)
───────────────────                        ─────────────────────────

Trigger (PO sent, button click, etc.)      Express.js API Server
         │                                 ┌────────────────────────┐
         ▼                                 │                        │
Render HTML (existing services)            │  POST /api/generate    │
         │                                 │  - Validate API key    │
         ▼                                 │  - Load HTML content   │
SevallaPdfService::generate()              │  - Playwright → PDF    │
         │                                 │  - Return PDF binary   │
         ▼                                 │                        │
wp_remote_post() ────────────────────────► │  Health: GET /health   │
         │                                 └────────────────────────┘
         │                                           │
         ◄───────────────────────────────────────────┘
         │           PDF binary (application/pdf)
         ▼
Save to uploads / attach to email / return to browser
```

## Components

### QPDF Service (Node.js)

**Repository:** https://github.com/Quadica/QPDF

**Stack:**
- Node.js 20 LTS
- Express.js 4.x
- Playwright (headless Chromium)
- Docker (Playwright official image)

**Directory Structure:**
```
QPDF/
├── Dockerfile              # Playwright Docker image
├── package.json            # Dependencies
├── .env.example            # Environment template
├── README.md               # Service documentation
└── src/
    ├── index.js            # Express server, rate limiting
    ├── middleware/
    │   └── auth.js         # Bearer token authentication
    └── routes/
        └── generate.js     # PDF generation endpoint
```

### WordPress Integration (PHP)

**Location:** `wp-content/plugins/quadica-purchasing-management/includes/Services/Pdf/`

**Files:**
- `SevallaPdfCredentialManager.php` - Encrypted API key storage
- `SevallaPdfService.php` - HTTP client for the Sevalla API

**Modified Files:**
- `PurchaseOrderPrintService.php` - Added `get_printable_html()` method
- `PurchaseOrderAdmin.php` - Added PDF download button and handler
- `AdminManager.php` - Added connection test AJAX handler
- `admin/pages/settings.php` - Added settings UI

---

## API Reference

### Health Check

```
GET /health
```

No authentication required. Returns service status.

**Response:**
```json
{
  "status": "ok",
  "timestamp": "2026-01-30T12:00:00.000Z",
  "version": "1.0.0"
}
```

### Generate PDF

```
POST /api/generate
Authorization: Bearer {API_KEY}
Content-Type: application/json
```

**Request Body:**
```json
{
  "html": "<!DOCTYPE html><html>...</html>",
  "options": {
    "format": "Letter",
    "margin": {
      "top": "0.5in",
      "bottom": "0.5in",
      "left": "0.5in",
      "right": "0.5in"
    },
    "printBackground": true
  },
  "metadata": {
    "document_type": "purchase-order",
    "document_id": "PO-283956"
  }
}
```

**Parameters:**

| Field | Type | Required | Description |
|-------|------|----------|-------------|
| `html` | string | Yes | Complete HTML document to convert |
| `options` | object | No | PDF generation options |
| `options.format` | string | No | Page format (default: "Letter") |
| `options.margin` | object | No | Page margins |
| `options.printBackground` | boolean | No | Include backgrounds (default: true) |
| `metadata` | object | No | Logging metadata |

**Supported Formats:**
- Letter, Legal, Tabloid, Ledger
- A0, A1, A2, A3, A4, A5, A6

**Margin Units:**
- `in` (inches), `cm`, `mm`, `px`, `pt`

**Response:**
- Success: PDF binary with `Content-Type: application/pdf`
- Error: JSON with error details

**Response Headers:**
```
Content-Type: application/pdf
Content-Length: {bytes}
Content-Disposition: attachment; filename="{document_id}.pdf"
X-Generation-Time-Ms: {milliseconds}
```

**Error Responses:**

| Code | Description |
|------|-------------|
| 400 | Invalid request (missing HTML, malformed JSON) |
| 401 | Unauthorized (missing or invalid API key) |
| 408 | Request timeout |
| 413 | Payload too large (>5MB) |
| 429 | Rate limit exceeded |
| 500 | Internal server error |

---

## Security

### Authentication
- All `/api/*` endpoints require Bearer token authentication
- API key is validated against `API_KEY` environment variable
- Keys should be cryptographically random (32+ characters)

### Rate Limiting
- 60 requests per minute per IP address
- Returns `429 Too Many Requests` when exceeded
- Headers indicate limit status:
  - `X-RateLimit-Limit`: Maximum requests per window
  - `X-RateLimit-Remaining`: Requests remaining
  - `X-RateLimit-Reset`: Unix timestamp when window resets

### Payload Limits
- Maximum request body: 5MB
- Request timeout: 30 seconds

### WordPress Credential Storage
- API key encrypted with AES-256-CBC
- Uses WordPress salts for key/IV derivation
- Stored in `wp_options` table
- Only users with `manage_woocommerce` capability can modify

---

## Configuration

### Sevalla Environment Variables

| Variable | Required | Default | Description |
|----------|----------|---------|-------------|
| `API_KEY` | Yes | - | API key for authentication |
| `PORT` | No | 3000 | Server port |
| `NODE_ENV` | No | development | Environment mode |

### WordPress Settings

Navigate to: **Purchasing Mgmt → Settings → PDF Generation Service (Sevalla)**

| Setting | Description |
|---------|-------------|
| Enable Service | Toggle to enable/disable PDF generation |
| Service URL | Base URL of Sevalla app (e.g., `https://your-app.sevalla.app`) |
| API Key | Secret key (encrypted at rest) |
| Timeout | Request timeout in seconds (5-60) |

---

## Deployment

### Sevalla Deployment

1. **Connect Repository**
   - Link https://github.com/Quadica/QPDF to Sevalla
   - Set branch to `main`

2. **Configure Build**
   - Build command: `npm ci --only=production`
   - Start command: `node src/index.js`

3. **Set Environment Variables**
   - `API_KEY`: Generate a secure random key
   - `NODE_ENV`: `production`

4. **Deploy**
   - Push to `main` triggers automatic deployment

### WordPress Configuration

1. Navigate to **Purchasing Mgmt → Settings**
2. Scroll to **PDF Generation Service (Sevalla)**
3. Enter:
   - Service URL: Your Sevalla app URL
   - API Key: Same key configured in Sevalla
4. Check **Enable Service**
5. Click **Save Settings**
6. Click **Test Connection** to verify

---

## Usage

### Download PO as PDF

**From PO Details Page:**
1. Navigate to any Purchase Order
2. Click **Edit Details**
3. Click **Download PDF** button

**From PO List:**
1. Navigate to **Purchasing Mgmt → Purchase Orders**
2. Find the PO in the list
3. Click **PDF** button in the Print column

### Programmatic Usage

```php
use QuadicaPurchasingManagement\Services\Pdf\SevallaPdfCredentialManager;
use QuadicaPurchasingManagement\Services\Pdf\SevallaPdfService;

// Initialize service
$credentials = new SevallaPdfCredentialManager();
$pdf_service = new SevallaPdfService($credentials);

// Check availability
if (!$pdf_service->is_available()) {
    // Service not configured or disabled
    return;
}

// Generate PDF from HTML
$html = '<html><body><h1>My Document</h1></body></html>';
$options = [
    'format' => 'Letter',
    'printBackground' => true,
];
$metadata = [
    'document_type' => 'custom',
    'document_id' => 'DOC-123',
];

$pdf = $pdf_service->generate_pdf($html, $options, $metadata);

if (is_wp_error($pdf)) {
    error_log('PDF generation failed: ' . $pdf->get_error_message());
    return;
}

// $pdf contains binary PDF data
file_put_contents('/path/to/output.pdf', $pdf);
```

### Generate PO PDF Specifically

```php
// For purchase orders, use the dedicated method
$print_service = new PurchaseOrderPrintService($workflow);
$html = $print_service->get_printable_html($po_post);

$pdf = $pdf_service->generate_po_pdf($po_id, $html);
```

---

## PHP API Reference

### SevallaPdfService

#### `is_available(): bool`
Check if the service is configured and enabled.

#### `generate_pdf(string $html, array $options = [], array $metadata = []): string|WP_Error`
Generate a PDF from HTML content.

**Parameters:**
- `$html` - Complete HTML document
- `$options` - PDF options (format, margin, printBackground)
- `$metadata` - Logging metadata (document_type, document_id)

**Returns:** PDF binary string on success, WP_Error on failure.

#### `generate_po_pdf(int $po_id, string $html): string|WP_Error`
Generate a PDF for a specific purchase order with standard options.

#### `save_po_pdf(int $po_id, string $html): string|WP_Error`
Generate and save PDF to WordPress uploads directory.

**Returns:** File path on success, WP_Error on failure.

#### `test_connection(): array`
Test connectivity and authentication.

**Returns:** `['success' => bool, 'message' => string]`

#### `get_settings(): array`
Get current service settings.

#### `update_settings(array $settings): void`
Update service settings.

### SevallaPdfCredentialManager

#### `get_credentials(): array`
Get decrypted credentials.

#### `store_credentials(array $credentials): void`
Store credentials (encrypts sensitive values).

#### `has_credentials(): bool`
Check if API key is configured.

#### `clear_credentials(): void`
Remove all stored credentials.

### PurchaseOrderPrintService

#### `get_printable_html(WP_Post $po, bool $include_print_script = false): string`
Get the complete HTML document for a purchase order.

**Parameters:**
- `$po` - Purchase order post object
- `$include_print_script` - Whether to include auto-print JavaScript

**Returns:** Complete HTML document string.

---

## Troubleshooting

### Common Issues

**"PDF service is not available"**
- Verify service is enabled in settings
- Check that Service URL is configured
- Ensure API key is set

**"Connection failed"**
- Verify the Service URL is correct
- Check that Sevalla app is running
- Test health endpoint: `curl https://your-app.sevalla.app/health`

**"Authentication failed"**
- Verify API key matches between WordPress and Sevalla
- Re-enter API key in WordPress settings
- Check `API_KEY` environment variable in Sevalla

**"Request timeout"**
- Increase timeout setting (max 60 seconds)
- Simplify HTML content (reduce external resources)
- Check Sevalla app logs for errors

**"Rate limit exceeded"**
- Wait for rate limit window to reset (1 minute)
- Reduce request frequency
- Consider batch operations via Action Scheduler

### Viewing Logs

**Sevalla Logs:**
- Access via Sevalla dashboard
- Filter by timestamp and error level

**WordPress Logs:**
- Check `wp-content/debug.log` (if WP_DEBUG_LOG enabled)
- SevallaPdfService logs with `[SevallaPDF]` prefix

---

## Future Enhancements

The service is designed to be document-agnostic. Future document types can be added by:

1. Creating an HTML rendering service for the document type
2. Calling `SevallaPdfService::generate_pdf($html)`

Potential document types:
- Commercial invoices
- Packing slips
- Certificates of conformance
- Custom quotes
- Order confirmations

---

## Cost

| Item | Estimate |
|------|----------|
| Sevalla Application Hosting | $5-10/month |
| SSL/Domain | Included |
| **Total** | **~$5-10/month** |

---

## Related Documentation

- [QPDF Repository README](https://github.com/Quadica/QPDF)
- [Sevalla Documentation](https://kinsta.com/docs/application-hosting/)
- [Playwright PDF Documentation](https://playwright.dev/docs/api/class-page#page-pdf)
