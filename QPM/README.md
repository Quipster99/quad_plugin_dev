# Quadica Purchasing Management (QPM)

A WordPress/WooCommerce plugin for internal purchasing and inventory management at Quadica Star LEDs.

## Overview

QPM is an admin-only plugin that manages the complete purchasing workflow from order intake to vendor fulfillment. It automates Bill of Materials (BOM) generation, tracks required SKUs, manages vendor relationships, and streamlines purchase order creation.

## Key Features

- **Bill of Materials (BOM) Management** - Automatic BOM generation from WooCommerce orders with component tracking and diff detection
- **Purchase Order Workflow** - Create, validate, and track purchase orders through receiving
- **Vendor Management** - Multi-vendor support with API integrations, credential management, and availability scoring
- **Required SKU Tracking** - Aggregate component requirements across orders for efficient purchasing
- **Organization Management** - Customer organization tracking and user synchronization

## Requirements

- WordPress 6.0+
- WooCommerce 7.0+
- PHP 8.0+
- Advanced Custom Fields PRO

## Repository Structure

```
wp-content/plugins/quadica-purchasing-management/   # Main plugin
docs/                                               # Documentation
  plans/                                            # Implementation plans
  project-history/                                  # Session reports
  screenshots/                                      # Development screenshots
.claude/agents/                                     # AI agent configurations
```

## Development

This plugin is developed exclusively for Quadica's internal use. See `CLAUDE.md` for development guidelines and coding standards.

### Testing

Testing is performed on a Kinsta staging environment. See `TESTING.md` for SSH access and test commands.

## License

GPL v2 or later
