# Session 009: Setup Staging Slash Command
- Date/Time: 2026-01-21 14:33
- Session Type(s): feature
- Primary Focus Area(s): infrastructure

## Overview
This session created a new `/setup-staging` slash command to automate staging environment configuration. The command syncs database passwords between wp-config.php and the OMS config, enables email blocking, and disables email-sending plugins. A significant portion of the session was spent solving password synchronization issues caused by special characters.

## Changes Made
### Files Modified
- `.claude/commands/setup-staging.md`: New slash command for staging environment setup

### Tasks Addressed
- Infrastructure automation for staging environment setup
- Developer experience improvement for consistent staging configuration

### New Functionality Added
- **/setup-staging slash command**: Automates staging environment configuration with 5 steps:
  1. Syncs OMS_DB_PASSWORD from wp-config.php to /om/config.php using base64-encoded PHP
  2. Verifies passwords match after sync
  3. Enables "Disable Emails" plugin
  4. Disables "Post SMTP" and "Post SMTP Pro" plugins
  5. Verifies email plugin configuration

### Problems & Bugs Fixed
- **Password sync failing with special characters**: Original sed-based approach failed when passwords contained special characters. Rewrote to use base64-encoded PHP script that transfers cleanly through multiple shell layers (local bash -> ssh -> remote bash) and uses PHP's preg_replace for reliable string replacement.
- **SSH host key mismatch**: Staging server's SSH host key had changed (likely server reprovisioning). Updated known_hosts with the new key.

### Git Commits
Key commits from this session (newest first):
- `51faba2` - Fix /setup-staging password sync with base64 approach
- `0d0445c` - Add /setup-staging slash command

## Technical Decisions
- **Base64-encoded PHP approach**: Chosen over sed/awk because passwords often contain special characters ($, !, @, etc.) that break shell escaping when passed through multiple layers. The PHP script is base64-encoded locally, transferred as a safe string via SSH, decoded on the remote server, and executed with PHP. This eliminates all escaping issues.
- **Verification step included**: Added explicit password comparison step to confirm sync succeeded, providing immediate feedback rather than discovering issues later during testing.
- **Silent failure handling for missing plugins**: Post SMTP plugins may not be installed on all staging instances, so the deactivate command uses `|| true` to prevent errors.

## Current State
The `/setup-staging` command is fully functional and tested. When invoked, Claude will execute the 5-step process to:
1. Extract DB_PASSWORD from wp-config.php
2. Update OMS_DB_PASSWORD in /om/config.php to match
3. Verify both passwords are identical
4. Enable the Disable Emails plugin (blocks all outgoing emails)
5. Deactivate Post SMTP plugins (prevents email delivery)

This ensures staging environments are safely isolated from sending real emails and can connect to the database properly after being cloned from production.

## Next Steps
### Immediate Tasks
- [ ] Consider adding more staging setup tasks (e.g., disabling analytics, clearing caches)
- [ ] Document the slash command in developer onboarding materials

### Known Issues
- None identified for this feature

## Notes for Next Session
- The base64 PHP approach is a reusable pattern for any configuration file updates that may contain special characters
- The staging server SSH host key changed recently - if connection issues occur, may need to update known_hosts again
- The OMS password sync is critical when staging is cloned from production, as wp-config.php gets updated by Kinsta but /om/config.php does not
