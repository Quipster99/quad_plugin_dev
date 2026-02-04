# WooCommerce Data Queries

WP-CLI and SQL queries for finding and creating test data on staging.

## SSH Connection

Read connection variables from `CONFIG.md`:
```bash
# Non-interactive SSH (required for agents)
ssh -i ~/.ssh/KEY -o BatchMode=yes -o IdentitiesOnly=yes -o StrictHostKeyChecking=accept-new -p PORT USER@HOST 'command'

# WP-CLI via SSH
ssh -i ~/.ssh/KEY -o BatchMode=yes -o IdentitiesOnly=yes -p PORT USER@HOST 'wp --path=PATH [command]'
```

## Finding Test Data

### Orders

```bash
# Recent orders by status
wp --path=PATH db query "
  SELECT ID, post_status, post_date
  FROM wp_posts
  WHERE post_type = 'shop_order'
  AND post_status = 'wc-completed'
  ORDER BY ID DESC
  LIMIT 10"

# Orders with specific shipping country
wp --path=PATH db query "
  SELECT p.ID, pm.meta_value as country
  FROM wp_posts p
  JOIN wp_postmeta pm ON p.ID = pm.post_id
  WHERE p.post_type = 'shop_order'
  AND pm.meta_key = '_shipping_country'
  AND pm.meta_value = 'US'
  LIMIT 10"

# Orders with tracking numbers (ACF field)
wp --path=PATH db query "
  SELECT p.ID, pm.meta_value as tracking
  FROM wp_posts p
  JOIN wp_postmeta pm ON p.ID = pm.post_id
  WHERE p.post_type = 'shop_order'
  AND pm.meta_key = 'tracking_number'
  AND pm.meta_value != ''
  LIMIT 5"
```

### Products

```bash
# Active products with stock
wp --path=PATH db query "
  SELECT p.ID, p.post_title, pm.meta_value as sku
  FROM wp_posts p
  JOIN wp_postmeta pm ON p.ID = pm.post_id
  WHERE p.post_type = 'product'
  AND p.post_status = 'publish'
  AND pm.meta_key = '_sku'
  LIMIT 20"

# Products by SKU pattern
wp --path=PATH post list --post_type=product --meta_key=_sku --meta_value='LED%' --format=table

# Products with specific ACF field
wp --path=PATH db query "
  SELECT p.ID, p.post_title
  FROM wp_posts p
  JOIN wp_postmeta pm ON p.ID = pm.post_id
  WHERE p.post_type = 'product'
  AND pm.meta_key = 'country_of_origin'
  AND pm.meta_value = 'US'
  LIMIT 10"
```

### Customers

```bash
# Customer accounts (not guest)
wp --path=PATH user list --role=customer --format=table --fields=ID,user_email,display_name

# Customers with orders
wp --path=PATH db query "
  SELECT DISTINCT u.ID, u.user_email
  FROM wp_users u
  JOIN wp_postmeta pm ON u.ID = pm.meta_value
  WHERE pm.meta_key = '_customer_user'
  AND pm.meta_value > 0
  LIMIT 10"
```

## Creating Test Data

### Create Test Product

```bash
# Create simple product
wp --path=PATH wc product create \
  --name="Test Product $(date +%s)" \
  --type=simple \
  --regular_price=19.99 \
  --sku="TEST-$(date +%s)" \
  --status=publish \
  --user=1

# Get product ID from response and add meta
wp --path=PATH post meta update [PRODUCT_ID] _stock 100
wp --path=PATH post meta update [PRODUCT_ID] _stock_status instock
```

### Create Test Order

```bash
# Create order using WooCommerce CLI
wp --path=PATH wc order create \
  --customer_id=[CUSTOMER_ID] \
  --status=processing \
  --user=1

# Add line item to order
wp --path=PATH wc order_item add [ORDER_ID] \
  --type=line_item \
  --product_id=[PRODUCT_ID] \
  --quantity=1 \
  --user=1

# Update order meta
wp --path=PATH post meta update [ORDER_ID] _shipping_country US
wp --path=PATH post meta update [ORDER_ID] tracking_number "1Z12345E0205271688"
```

### Set Order Status

Reference `docs/reference/woocommerce-order-status-details.csv` for valid statuses.

```bash
# Update order status
wp --path=PATH post update [ORDER_ID] --post_status=wc-completed

# Via WooCommerce (triggers hooks)
wp --path=PATH wc order update [ORDER_ID] --status=completed --user=1
```

## Verification Queries

### Order State Verification

```sql
-- Check order meta
SELECT meta_key, meta_value
FROM wp_postmeta
WHERE post_id = [ORDER_ID]
AND meta_key LIKE '%tracking%';

-- Check order status
SELECT post_status FROM wp_posts WHERE ID = [ORDER_ID];

-- Check order notes
SELECT comment_content, comment_date
FROM wp_comments
WHERE comment_post_ID = [ORDER_ID]
ORDER BY comment_date DESC
LIMIT 5;
```

### Plugin-Specific Tables

```sql
-- Check custom plugin tables (prefix: wp_quad_)
SHOW TABLES LIKE 'wp_quad_%';

-- Example: Check submission records
SELECT * FROM wp_quad_[plugin]_[table]
WHERE order_id = [ORDER_ID];
```

## Cleanup

```bash
# Delete test product
wp --path=PATH post delete [PRODUCT_ID] --force

# Delete test order
wp --path=PATH post delete [ORDER_ID] --force

# Delete orders by status (use carefully!)
wp --path=PATH post delete $(wp --path=PATH post list --post_type=shop_order --post_status=wc-pending --format=ids) --force
```

## Batch Operations

```bash
# Update multiple orders
for id in 123 124 125; do
  wp --path=PATH post update $id --post_status=wc-completed
done

# Query and process
wp --path=PATH db query "SELECT ID FROM wp_posts WHERE post_type='shop_order' AND post_status='wc-processing'" --skip-column-names | while read id; do
  echo "Processing order $id"
done
```
