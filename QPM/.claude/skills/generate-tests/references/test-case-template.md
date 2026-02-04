# [Plugin Name] - [Feature Name] Test Cases

**Date:** [YYYY-MM-DD]
**Version:** 1.0
**Purpose:** [One-line description of what is being tested]

## Prerequisites

1. [Environment requirement - e.g., WooCommerce active]
2. [Configuration requirement - e.g., API credentials configured]
3. [Access requirement - e.g., Admin access to orders]

## Test Data Setup

### Finding Test Data

```bash
# Find orders with [criteria]
wp --path=PATH db query "
  SELECT ID, post_status
  FROM wp_posts
  WHERE post_type = 'shop_order'
  AND [condition]
  LIMIT 5"
```

### Creating Test Data (if needed)

```bash
# Create test product
wp --path=PATH wc product create --name="Test [Feature]" --type=simple --regular_price=9.99 --sku="TEST-[feature]" --user=1

# Create test order
wp --path=PATH wc order create --customer_id=[ID] --status=processing --user=1
```

## Test Cases

### Test 1: [Primary Functionality]

**Objective:** Verify [what this test confirms]

**Steps:**
1. [Action to take]
2. [Action to take]
3. [Action to take]

**Expected Results:**
- [Specific outcome]
- [Another outcome]

---

### Test 2: [Secondary Functionality]

**Objective:** Verify [what this test confirms]

**Steps:**
1. [Action to take]
2. [Action to take]

**Expected Results:**
- [Specific outcome]

---

### Test 3: [Edge Case]

**Objective:** Verify [boundary condition or error handling]

**Steps:**
1. [Setup edge condition]
2. [Trigger functionality]

**Expected Results:**
- [How system should handle it]
- [Error message or fallback behavior]

---

### Test 4: [Error Handling]

**Objective:** Test behavior when [error condition]

**Steps:**
1. [Create error condition]
2. [Attempt operation]

**Expected Results:**
- [Graceful failure]
- [Appropriate error message]
- [No data corruption]

## Performance Testing

### Load Test

1. [Setup multiple records]
2. [Trigger bulk operation]
3. Monitor response

**Expected Results:**
- Operation completes without timeout
- Server remains responsive

## Verification Queries

```sql
-- Check [specific state]
SELECT [columns]
FROM [table]
WHERE [condition];

-- Verify [another state]
SELECT [columns]
FROM [table]
WHERE [condition];
```

## Troubleshooting

### Common Issues

1. **[Issue Name]**
   - Symptom: [What you see]
   - Cause: [Why it happens]
   - Solution: [How to fix]

2. **[Another Issue]**
   - Symptom: [What you see]
   - Cause: [Why it happens]
   - Solution: [How to fix]

## Success Criteria

- [ ] [Primary functionality works]
- [ ] [Edge cases handled correctly]
- [ ] [Errors produce appropriate messages]
- [ ] [No performance degradation]
- [ ] [Data integrity maintained]
