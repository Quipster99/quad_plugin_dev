# Slack BOM Notifications Plan

## Overview
Centralize Slack messaging with a reusable helper and plug the Quadica Purchasing Management (QPM) BOM workflow into that helper so incomplete BOMs trigger Slack alerts instead of (or in addition to) email. References:
- Slack incoming webhook docs: https://docs.slack.dev/messaging/sending-messages-using-incoming-webhooks/
- Quadica security standards: SECURITY.md

## Components

### 1. Credential & Helper Snippet (Complete)
- File: `code-snippets/slack-incoming-webhook-helper.php` (deployed to staging)
- Responsibilities:
  - Store encrypted webhook via `quadica_store_slack_webhook_url()`.
  - Retrieve/decrypt via `quadica_get_slack_webhook_url()`.
  - Send payload via `quadica_send_slack_notification()` with fallback `text` plus optional overrides.
- Storage: `quadica_slack_settings` option (AES-256-CBC encrypted using `wp_salt()`/`wp_salt('secure_auth')`).
- Provisioning options:
  - **Admin UI (preferred)**: Enter webhook URL on QPM Settings page (see Section 4).
  - **WP-CLI (fallback)**: `wp eval 'quadica_store_slack_webhook_url("https://hooks.slack.com/services/...");'`

### 2. QPM BOM Notification Flow
- Trigger: `QuadicaPurchasingManagement\Modules\BOM\Services\EmailNotificationService::handle_boms_created()` receives `$order` and `$created_records` for incomplete BOMs.
- Manual transitions: `handle_manual_incomplete_transition()` already builds a single-record payload when `_is_incomplete` toggles from 0 → 1.
- Deduplication: `_qpm_bom_review_notification_sent` meta per BOM prevents repeat alerts; reuse this logic for Slack so email and Slack share same guardrails.

### 3. Slack Notification Service
- New class `QuadicaPurchasingManagement\Modules\BOM\Services\SlackNotificationService`.
- Methods:
  - `is_available()` – checks `function_exists('quadica_send_slack_notification')`, `quadica_get_slack_webhook_url()` non-empty, and settings toggle enabled.
  - `send_alert(WC_Order $order, array $records)` – builds Slack payload with:
    - `text`: `[Action Required] <count> BOM(s) waiting review for Order #<number>`.
    - `blocks`: header block, order metadata, and per-BOM sections (SKU, qty, placeholder flag, edit link).
    - Optional `username`, `icon_emoji`, etc.
  - Uses `quadica_send_slack_notification()` to dispatch, logging success/failure via `LoggingService`.
- Hook integration:
  - Instantiate in `BOMModule::bootstrap_email_notifications()` (rename to `bootstrap_notifications()` if clearer).
  - After email send (or independently), call Slack service when incomplete records exist.
  - Manual transition handler also calls Slack service when dedupe meta allows.

### 4. Admin Settings
Extend QPM Settings page (`admin/pages/settings.php`) with a new "Slack Integration" section:

#### 4.1 Webhook URL Field
- **Field type**: Password input (masked display)
- **Behavior**:
  - When empty: Show placeholder text "Enter Slack webhook URL"
  - When configured: Display `**********` (masked)
  - Submitting the masked placeholder leaves the stored value unchanged
- **Validation**:
  - Must be valid URL starting with `https://hooks.slack.com/services/`
  - Use `quadica_store_slack_webhook_url()` on save (handles encryption)
- **Status indicator**: Show "Configured" (green) or "Not configured" (yellow) badge next to field
- **Help text**: Link to Slack's incoming webhook setup guide

#### 4.2 Notification Channel Checkboxes
- **Email** checkbox (default: checked)
- **Slack** checkbox (default: unchecked)
- If Slack enabled but webhook not configured, show inline warning: "Slack notifications enabled but webhook URL not set."

#### 4.3 Test Notification Button (Optional Enhancement)
- Button: "Send Test Notification"
- Sends a simple test message to verify webhook is working
- Displays success/failure feedback inline

#### 4.4 Storage
- Webhook URL: Stored via `quadica_slack_settings` option (encrypted, managed by helper snippet)
- Channel selection: Stored in `qpm_bom_notification_channels` option (array: `['email', 'slack']`)

### 5. Testing & Validation
- **Unit Tests** (`tests/unit/Modules/BOM/SlackNotificationServiceTest.php`):
  - Mock `quadica_send_slack_notification` to verify payload structure.
  - Ensure service bails when helper missing, webhook empty, or Slack disabled.
- **Manual/Smoke**:
  - After setting webhook via admin UI, trigger BOM creation with `_is_incomplete = 1` and confirm Slack receives formatted alert.
  - Toggle settings to confirm channel selection works (Slack only, Email only, Both).
  - Verify masked password field behavior (doesn't wipe existing webhook on re-save).

### 6. Runbook & Maintenance
- Document webhook rotation procedure in `docs/project-history/` session notes.
- When rotating: Update via admin UI or CLI, optionally send test notification.
- Encourage other modules/snippets to reuse `quadica_send_slack_notification()` for future Slack alerts, keeping messaging consistent and centralized.

## Sequence Summary
1. ~~Deploy snippet helper~~ (Complete) → Configure webhook via admin UI or WP-CLI.
2. Add admin settings UI (webhook field + channel toggles).
3. Create `SlackNotificationService` class in QPM.
4. Hook Slack service into BOM creation & manual transition flows.
5. Write tests, verify on staging, document usage.
6. Roll out to production with webhook configured and toggles set per desired channel.

## Implementation Order
1. **Settings UI first** - Add webhook URL field and channel checkboxes to QPM settings
2. **SlackNotificationService class** - Create service with `is_available()` and `send_alert()` methods
3. **Hook integration** - Wire service into BOM notification flows
4. **Testing** - Unit tests and manual validation on staging
