<?php
/**
 * Email template for incomplete Order BOM notifications.
 *
 * Variables available in this template:
 * @var WC_Order $order
 * @var array<int, array<string, mixed>> $incomplete_records
 *
 * @package QuadicaPurchasingManagement
 */

if (!defined('ABSPATH')) {
    exit;
}

$order_number = $order->get_order_number();
$order_id = $order->get_id();
$customer_name = trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name());
$customer_email = $order->get_billing_email();
$customer_id = $order->get_customer_id();
$bom_count = count($incomplete_records);
?>
<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php esc_html_e('Order BOMs Waiting Review', 'quadica-purchasing'); ?></title>
    <style>
        body {
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Oxygen-Sans, Ubuntu, Cantarell, "Helvetica Neue", sans-serif;
            line-height: 1.6;
            color: #333;
            max-width: 600px;
            margin: 0 auto;
            padding: 20px;
            background-color: #f5f5f5;
        }
        .email-container {
            background-color: #ffffff;
            border-radius: 8px;
            padding: 30px;
            box-shadow: 0 2px 4px rgba(0,0,0,0.1);
        }
        h1 {
            color: #1e3a8a;
            font-size: 24px;
            margin-bottom: 10px;
            border-bottom: 3px solid #3b82f6;
            padding-bottom: 10px;
        }
        .alert-box {
            background-color: #fef3c7;
            border-left: 4px solid #f59e0b;
            padding: 15px;
            margin: 20px 0;
            border-radius: 4px;
        }
        .info-section {
            background-color: #f3f4f6;
            padding: 15px;
            border-radius: 4px;
            margin: 20px 0;
        }
        .info-section strong {
            color: #1f2937;
            display: inline-block;
            min-width: 100px;
        }
        .bom-list {
            list-style: none;
            padding: 0;
            margin: 20px 0;
        }
        .bom-item {
            background-color: #fff;
            border: 1px solid #e5e7eb;
            border-radius: 4px;
            padding: 15px;
            margin-bottom: 10px;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .bom-item-info {
            flex: 1;
        }
        .bom-sku {
            font-weight: 600;
            color: #1e3a8a;
            font-size: 16px;
        }
        .bom-quantity {
            color: #6b7280;
            font-size: 14px;
            margin-top: 4px;
        }
        .btn {
            display: inline-block;
            padding: 10px 20px;
            background-color: #3b82f6;
            color: #ffffff !important;
            text-decoration: none;
            border-radius: 4px;
            font-weight: 500;
            transition: background-color 0.2s;
        }
        .btn:hover {
            background-color: #2563eb;
        }
        .btn-secondary {
            background-color: #6b7280;
        }
        .btn-secondary:hover {
            background-color: #4b5563;
        }
        .actions {
            margin-top: 30px;
            text-align: center;
            padding-top: 20px;
            border-top: 1px solid #e5e7eb;
        }
        .footer {
            margin-top: 30px;
            padding-top: 20px;
            border-top: 1px solid #e5e7eb;
            font-size: 12px;
            color: #6b7280;
            text-align: center;
        }
    </style>
</head>
<body>
    <div class="email-container">
        <h1><?php esc_html_e('Action Required: Order BOMs Waiting Review', 'quadica-purchasing'); ?></h1>

        <div class="alert-box">
            <strong>⚠️ <?php esc_html_e('Attention Needed', 'quadica-purchasing'); ?></strong><br>
            <?php
            echo esc_html(
                sprintf(
                    _n(
                        '%d Order BOM has been marked incomplete and requires manual review before the order can be processed.',
                        '%d Order BOMs have been marked incomplete and require manual review before the order can be processed.',
                        $bom_count,
                        'quadica-purchasing'
                    ),
                    $bom_count
                )
            );
            ?>
        </div>

        <div class="info-section">
            <p style="margin: 0 0 10px 0;">
                <strong><?php esc_html_e('Order Number:', 'quadica-purchasing'); ?></strong>
                #<?php echo esc_html($order_number); ?>
            </p>
            <p style="margin: 0 0 10px 0;">
                <strong><?php esc_html_e('Customer:', 'quadica-purchasing'); ?></strong>
                <?php echo esc_html($customer_name); ?>
                <?php if ($customer_email) : ?>
                    (<a href="mailto:<?php echo esc_attr($customer_email); ?>"><?php echo esc_html($customer_email); ?></a>)
                <?php endif; ?>
            </p>
            <?php if ($customer_id > 0) : ?>
                <p style="margin: 0;">
                    <strong><?php esc_html_e('Customer ID:', 'quadica-purchasing'); ?></strong>
                    <?php echo esc_html($customer_id); ?>
                </p>
            <?php endif; ?>
        </div>

        <h2 style="font-size: 18px; color: #1f2937; margin-top: 30px;">
            <?php esc_html_e('Incomplete BOMs Requiring Review:', 'quadica-purchasing'); ?>
        </h2>

        <ul class="bom-list">
            <?php foreach ($incomplete_records as $record) : ?>
                <li class="bom-item">
                    <div class="bom-item-info">
                        <div class="bom-sku"><?php echo esc_html($record['sku']); ?></div>
                        <div class="bom-quantity">
                            <?php echo esc_html(sprintf(__('Quantity: %d', 'quadica-purchasing'), $record['quantity'])); ?>
                        </div>
                    </div>
                    <div>
                        <a href="<?php echo esc_url(admin_url('post.php?post=' . $record['bom_id'] . '&action=edit')); ?>" class="btn">
                            <?php esc_html_e('Edit BOM', 'quadica-purchasing'); ?>
                        </a>
                    </div>
                </li>
            <?php endforeach; ?>
        </ul>

        <div class="actions">
            <a href="<?php echo esc_url(admin_url('post.php?post=' . $order_id . '&action=edit')); ?>" class="btn">
                <?php esc_html_e('View Order Details', 'quadica-purchasing'); ?>
            </a>
            &nbsp;&nbsp;
            <a href="<?php echo esc_url(admin_url('edit.php?post_type=quad_order_bom')); ?>" class="btn btn-secondary">
                <?php esc_html_e('View All Order BOMs', 'quadica-purchasing'); ?>
            </a>
        </div>

        <div class="footer">
            <p>
                <?php
                echo esc_html(
                    sprintf(
                        /* translators: %s: Site name */
                        __('This is an automated notification from %s', 'quadica-purchasing'),
                        get_bloginfo('name')
                    )
                );
                ?><br>
                <?php esc_html_e('Please do not reply to this email.', 'quadica-purchasing'); ?>
            </p>
        </div>
    </div>
</body>
</html>
