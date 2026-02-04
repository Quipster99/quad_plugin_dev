# Test Case Standards

## Format Guidelines

Test cases follow the concise format demonstrated in `docs/testing/EXAMPLE-GOOD-*.md`. Avoid the bureaucratic overhead shown in `EXAMPLE-POOR-*.md`.

## Required Sections

### Header
```markdown
# [Plugin Name] - [Feature] Test Cases

**Date:** [Date]
**Version:** [Version]
**Purpose:** [One-line description]
```

### Prerequisites
Brief list of requirements:
- Environment requirements (WooCommerce, ACF, etc.)
- Configuration requirements (API credentials, settings)
- Access requirements (admin interface, specific pages)

### Test Data Setup
Describe what data is needed, with WP-CLI commands or SQL to find/create it:
```markdown
## Test Data Setup

Find suitable test orders:
```bash
wp --path=PATH db query "SELECT ID, post_status FROM wp_posts WHERE post_type='shop_order' ORDER BY ID DESC LIMIT 5"
```
```

### Individual Test Cases

Each test case follows this structure:

```markdown
### Test N: [Descriptive Name]

**Objective:** [What this test verifies - one sentence]

**Steps:**
1. [Clear action]
2. [Clear action]
3. [Clear action]

**Expected Results:**
- [Specific, verifiable outcome]
- [Another verifiable outcome]
```

### SQL Verification Queries

Include queries to verify database state:
```markdown
## Verification Queries

```sql
-- Check [what]
SELECT column FROM table WHERE condition;
```
```

### Success Criteria

End with clear pass/fail criteria:
```markdown
## Success Criteria

- [Criterion 1]
- [Criterion 2]
```

## Anti-Patterns to Avoid

From `EXAMPLE-POOR-*.md`:

1. **No "Actual Results" fields** - These create busywork; document findings separately
2. **No sign-off sections** - Internal plugins don't need formal sign-off
3. **No status tracking tables** - Track progress in session reports, not test files
4. **No version/environment matrices** - We have one environment
5. **No test case IDs like TC-001** - Use descriptive names instead

## Good Patterns

From `EXAMPLE-GOOD-*.md`:

1. **Concise objectives** - One sentence per test
2. **Numbered steps** - Easy to follow and reference
3. **SQL verification** - Database queries to confirm state changes
4. **Troubleshooting section** - Common issues and solutions
5. **Edge cases** - Cover boundary conditions
6. **Performance notes** - Basic load testing where relevant

## Order Status Reference

Always use correct WooCommerce status slugs from `docs/reference/woocommerce-order-status-details.csv`:

| Display Name | Database | WooCommerce | Slug |
|-------------|----------|-------------|------|
| Awaiting Payment | wc-pending | pending | pending |
| New | wc-on-hold | on-hold | on-hold |
| Process | wc-process | process | process |
| Ready to Ship | wc-processing | processing | processing |
| Shipped | wc-completed | completed | completed |

## Real Data Requirements

Test cases must use real data:
- **Product SKUs** - Query staging for actual SKUs
- **Order IDs** - Use existing orders or create specific test orders
- **Customer IDs** - Use real customer accounts, never guest
- **Tracking Numbers** - Use valid format (e.g., UPS: 1Z...)

## File Naming

`[plugin-name]-[feature]-tests.md`

Examples:
- `dtm-ups-submission-tests.md`
- `dtm-tracking-detection-tests.md`
- `inventory-sync-tests.md`
