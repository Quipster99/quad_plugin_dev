# Session 014: BOM Completion Status Column Fix
- Date/Time: 2026-01-27 10:50
- Session Type(s): bugfix
- Primary Focus Area(s): backend

## Overview
This session focused on investigating and fixing a bug where Order BOMs with 0 components and 0 LEDs were showing "Ready" instead of "Requires Review" in the admin list view, even though incomplete BOM notifications were being sent correctly. The root cause was discovered to be an ACF field name collision where ACF's auto-generated meta key was overwriting QPM's `_is_incomplete` value.

## Changes Made
### Files Modified
- `/home/chris/Documents/Quadica Plugin Dev/QPM/wp-content/plugins/quadica-purchasing-management/includes/Modules/BOM/Services/BOMCompletionHelper.php`: Updated meta key references from `_is_incomplete` to `_qpm_bom_incomplete` and `_previous_is_incomplete` to `_qpm_bom_incomplete_prev`; added documentation about ACF collision
- `/home/chris/Documents/Quadica Plugin Dev/QPM/wp-content/plugins/quadica-purchasing-management/includes/Modules/BOM/Admin/AdminUI.php`: Updated column rendering and filter queries to use new meta key names
- `/home/chris/Documents/Quadica Plugin Dev/QPM/wp-content/plugins/quadica-purchasing-management/includes/Modules/BOM/Admin/DiffTracker.php`: Updated baseline comparison meta keys
- `/home/chris/Documents/Quadica Plugin Dev/QPM/wp-content/plugins/quadica-purchasing-management/includes/Modules/BOM/Services/EmailNotificationService.php`: Updated transition detection meta keys
- `/home/chris/Documents/Quadica Plugin Dev/QPM/wp-content/plugins/quadica-purchasing-management/includes/Modules/BOM/Services/BOMRepository.php`: Updated meta key writes
- `/home/chris/Documents/Quadica Plugin Dev/QPM/wp-content/plugins/quadica-purchasing-management/includes/Modules/BOM/BOMModule.php`: Updated Slack notification transition detection
- `/home/chris/Documents/Quadica Plugin Dev/QPM/wp-content/plugins/quadica-purchasing-management/includes/Modules/BOM/Automation/OrderAutomation.php`: Updated BOM record building meta key
- `/home/chris/Documents/Quadica Plugin Dev/QPM/wp-content/plugins/quadica-purchasing-management/includes/Modules/BOM/Strategies/PlaceholderStrategy.php`: Updated initial meta key write
- `/home/chris/Documents/Quadica Plugin Dev/QPM/wp-content/plugins/quadica-purchasing-management/includes/Modules/BOM/Strategies/TemplateCopyStrategy.php`: Updated initial meta key write
- `/home/chris/Documents/Quadica Plugin Dev/QPM/wp-content/plugins/quadica-purchasing-management/includes/Modules/BOM/CLI/BOMCompletionCliCommand.php`: Updated CLI status command meta key references
- `/home/chris/Documents/Quadica Plugin Dev/QPM/wp-content/plugins/quadica-purchasing-management/tests/smoke/test-bom-completion-sync.php`: Updated test assertions for new meta keys
- `/home/chris/Documents/Quadica Plugin Dev/QPM/wp-content/plugins/quadica-purchasing-management/tests/smoke/test-bom-review-notifications.php`: Updated test assertions for new meta keys
- `/home/chris/Documents/Quadica Plugin Dev/QPM/docs/testing/manual-test-bugs-2026-01-26.md`: Added to repository (created in session 13)
- `/home/chris/Documents/Quadica Plugin Dev/QPM/docs/screenshots/dev/session-start-test-2026-01-27-session14.png`: Session start screenshot
- `/home/chris/Documents/Quadica Plugin Dev/QPM/docs/screenshots/dev/phone-orders-add-order-2026-01-26.png`: Screenshot from session 13 Phone Orders testing

### Tasks Addressed
- `docs/qom-prd.md` - REQ-002: QPM BOM Integration - Bugfix for BOM completion status display
- BOM Module Admin UI - Status column rendering fix

### New Functionality Added
None - this was a bugfix session.

### Problems & Bugs Fixed
- **BUG: Order BOM status column showing "Ready" for incomplete BOMs**
  - **Symptom**: A placeholder BOM (for SKU SZ-05-W7) created via Phone Orders was showing "Ready" status in the Order BOM list even though it had 0 components and 0 LEDs
  - **Root Cause Analysis**:
    1. The `_is_incomplete` meta key was storing the ACF field key string `'field_bom_custom_incomplete'` instead of the expected `0` or `1` integer value
    2. ACF auto-creates underscore-prefixed meta keys (`_fieldname`) to store field key references for its own internal tracking
    3. Since QPM had an ACF field named `is_incomplete`, ACF was overwriting our `_is_incomplete` meta value with its field key reference
    4. When the admin list rendered, `(int)'field_bom_custom_incomplete'` evaluated to `0` (falsy string cast to int), causing "Ready" to display instead of "Requires Review"
  - **Solution**: Renamed meta keys to avoid ACF collision:
    - `_is_incomplete` -> `_qpm_bom_incomplete`
    - `_previous_is_incomplete` -> `_qpm_bom_incomplete_prev`
  - **Files Changed**: 12 files across the BOM module

### Git Commits
Key commits from this session (newest first):
- `7a74528` - Add session screenshots and test documentation
- `8b79f65` - Fix BOM completion status column showing Ready instead of Incomplete

## Technical Decisions
- **Meta key prefix `_qpm_`**: Used `_qpm_bom_incomplete` prefix to ensure uniqueness and avoid any future ACF field name collisions. The `_qpm_` prefix clearly identifies this as a QPM-managed meta key rather than an ACF-managed one.
- **No migration script**: Existing corrupted meta values will be corrected on the next BOM save or can be fixed manually via WP-CLI. A migration script was deemed unnecessary since this primarily affects staging/testing data.

## Current State
The BOM completion status system now correctly displays "Requires Review" for BOMs that are missing components or LEDs:
- The admin list view Status column accurately reflects the BOM's actual completion state
- Status filtering (Ready/Requires Review dropdown) works correctly
- Email notifications for incomplete BOMs continue to work as expected (they were already working because they use the computed value, not the cached meta)
- The fix has been deployed to staging and the existing corrupted BOM meta was corrected

## Next Steps
### Immediate Tasks
- [ ] User to test creating new orders with LED modules that have no template BOM
- [ ] Verify the Order BOM list shows "Requires Review" correctly for new placeholder BOMs
- [ ] Verify filtering by status (Ready/Requires Review dropdown) works correctly
- [ ] Remove debug logging from session 13 once the Phone Orders fix is confirmed working

### Known Issues
- **Debug logging in production**: Temporary debug logging statements from session 13 remain in the codebase. These write to WooCommerce logs (`wc_get_logger()` with source 'qpm-bom-debug') and should be removed after confirming the Phone Orders fix works.

## Notes for Next Session
- ACF naming convention to avoid: Do not use field names that, when prefixed with underscore, could conflict with QPM meta keys. ACF creates `_fieldname` meta keys automatically.
- The BOM module has two completion tracking systems:
  1. **Cached meta** (`_qpm_bom_incomplete`): Used for fast list queries and filtering
  2. **Computed value** (`BOMCompletionHelper::compute_is_incomplete()`): Calculated from actual component/LED counts
- The cached meta is synced with the computed value on BOM save via `sync_meta_incomplete()` in BOMCompletionHelper
- If status appears incorrect for a BOM, re-saving it will correct the cached meta value
