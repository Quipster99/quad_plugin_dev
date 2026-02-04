# Generate Tests Skill

**Invocation:** `/generate-tests`

## Purpose

Generate comprehensive test cases for WooCommerce/WordPress plugins. Creates manual acceptance tests with automation potential using real order, customer, and product data from your staging environment.

## Capabilities

1. **Test Case Generation** - Create structured test documentation following the concise format in `docs/testing/EXAMPLE-GOOD-*.md`
2. **Real Data Integration** - Query staging site for actual SKUs, customers, and orders (never placeholders)
3. **WP-CLI Test Data** - Generate commands to create test products/orders when needed
4. **Comprehensive Coverage** - Functional tests, edge cases, performance checks, security basics

## Input Sources

The skill works flexibly from any available source:
- **PRD documents** (`*-prd.md`) - Generate tests from requirements
- **DEVELOPMENT-PLAN.md** - Generate tests from phased implementation plans
- **Existing code** - Analyze implemented plugins to generate test coverage

## Output

- Test cases saved to `docs/testing/[plugin-name]-[feature]-tests.md`
- Uses real data from staging (products, orders, customers)
- Includes SQL verification queries
- References `docs/reference/woocommerce-order-status-details.csv` for status values

## Usage

```
/generate-tests [plugin-name] [feature-name]
/generate-tests                              # Interactive mode - prompts for details
/generate-tests --from-prd docs/my-prd.md    # Generate from specific PRD
/generate-tests --from-code wp-content/plugins/my-plugin/
```

## Workflow

1. **Analyze Input** - Read PRD, plan, or code to understand functionality
2. **Query Staging Data** - Find suitable real products/orders for test scenarios
3. **Generate Test Cases** - Create concise, actionable test documentation
4. **Include Verification** - Add SQL queries and WP-CLI commands for validation
5. **Output Report** - Save to `docs/testing/` with proper naming

## Test Case Format

Each test case includes:
- **Objective** - What is being tested
- **Prerequisites** - Required setup
- **Steps** - Clear, numbered actions
- **Expected Results** - Specific, verifiable outcomes
- **SQL Verification** - Database queries to confirm state

## Integration

- **SSH Auto-Detect** - Reads connection config from `TESTING.md` and `CONFIG.md`
- **Testing Specialist Agent** - Pairs with `.claude/agents/testing-specialist.md` for execution
- **Order Status Reference** - Uses `docs/reference/woocommerce-order-status-details.csv`

## Related Files

- `.claude/agents/testing-specialist.md` - Agent for running tests
- `.claude/skills/generate-tests/references/test-case-standards.md` - Format guidelines
- `.claude/skills/generate-tests/references/woocommerce-data-queries.md` - WP-CLI examples
- `docs/testing/EXAMPLE-GOOD-*.md` - Reference for good test case format
- `docs/testing/EXAMPLE-POOR-*.md` - Anti-patterns to avoid

## Important Rules

1. **Never use placeholder data** - Always query for real SKUs, order IDs, customer emails
2. **Never use guest accounts** - Use real customer accounts from staging
3. **Reference order status CSV** - Use correct WooCommerce status slugs
4. **Follow GOOD example format** - Concise, no bureaucratic overhead
5. **Treat test data as confidential** - Staging contains cloned production data
