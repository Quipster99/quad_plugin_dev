<?php
/**
 * Renders printable purchase orders and exposes legacy shortcodes.
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Modules\Purchasing\Services;

use WP_Post;
use WP_Query;

class PurchaseOrderPrintService {
    private const TEMPLATE_SLUG = 'purchase-order';

    private PurchaseOrderWorkflow $workflow;

    /**
     * @var array<int, array<string, mixed>>
     */
    private array $context_cache = [];

    private ?int $current_po_id = null;

    private bool $debug = true;

    private string $template_source = 'default';

    public function __construct(PurchaseOrderWorkflow $workflow) {
        $this->workflow = $workflow;
    }

    public function register_hooks(): void {
        add_action('admin_post_print_purchase_order', [$this, 'handle_print_purchase_order']);
        add_action('admin_post_nopriv_print_purchase_order', [$this, 'handle_unauthorised_print']);
        add_action('init', [$this, 'register_shortcodes']);
    }

    public function handle_unauthorised_print(): void {
        wp_die(esc_html__('You must be logged in to view this purchase order.', 'quadica-purchasing'));
    }

    public function handle_print_purchase_order(): void {
        if (!isset($_GET['post_id'], $_GET['_wpnonce'])) {
            wp_die(esc_html__('Invalid print request.', 'quadica-purchasing'));
        }

        $post_id = isset($_GET['post_id']) ? absint($_GET['post_id']) : 0;
        if ($post_id <= 0) {
            wp_die(esc_html__('Invalid purchase order.', 'quadica-purchasing'));
        }

        $nonce = isset($_GET['_wpnonce']) ? sanitize_text_field(wp_unslash((string) $_GET['_wpnonce'])) : '';
        if (!wp_verify_nonce($nonce, 'print_purchase_order_' . $post_id)) {
            wp_die(esc_html__('Security check failed. Please try again.', 'quadica-purchasing'));
        }

        if (!current_user_can('edit_post', $post_id)) {
            wp_die(esc_html__('You do not have permission to print this purchase order.', 'quadica-purchasing'));
        }

        $po = get_post($post_id);
        if (!$po instanceof WP_Post || $po->post_type !== 'quad_purchase_order') {
            wp_die(esc_html__('The requested purchase order could not be found.', 'quadica-purchasing'));
        }

        $this->debug('Handling print request', ['po_id' => $post_id]);

        $this->render_printable_purchase_order($po);
        exit;
    }

    public function register_shortcodes(): void {
        $this->maybe_add_shortcode('po_order_date', [$this, 'shortcode_po_order_date']);
        $this->maybe_add_shortcode('po_number', [$this, 'shortcode_po_number']);
        $this->maybe_add_shortcode('po_ship_via', [$this, 'shortcode_po_ship_via']);
        $this->maybe_add_shortcode('po_terms', [$this, 'shortcode_po_terms']);
        $this->maybe_add_shortcode('po_delivery_date', [$this, 'shortcode_po_delivery_date']);
        $this->maybe_add_shortcode('po_item_list', [$this, 'shortcode_po_item_list']);
        $this->maybe_add_shortcode('po_vendor_notes', [$this, 'shortcode_po_vendor_notes']);
        $this->maybe_add_shortcode('po_vendor', [$this, 'shortcode_po_vendor']);
        $this->maybe_add_shortcode('po_vendor_address', [$this, 'shortcode_po_vendor_address']);
        $this->maybe_add_shortcode('po_vendor_city', [$this, 'shortcode_po_vendor_city']);
        $this->maybe_add_shortcode('po_vendor_state', [$this, 'shortcode_po_vendor_state']);
        $this->maybe_add_shortcode('po_vendor_postal_code', [$this, 'shortcode_po_vendor_postal_code']);
        $this->maybe_add_shortcode('po_vendor_country', [$this, 'shortcode_po_vendor_country']);
        $this->maybe_add_shortcode('po_contact_name', [$this, 'shortcode_po_contact_name']);
        $this->maybe_add_shortcode('po_vendor_email', [$this, 'shortcode_po_vendor_email']);
    }

    private function maybe_add_shortcode(string $tag, callable $callback): void {
        if (!shortcode_exists($tag)) {
            add_shortcode($tag, $callback);
        }
    }

    /**
     * Get the printable HTML for a purchase order without outputting it.
     *
     * Used by SevallaPdfService to generate PDFs.
     *
     * @param WP_Post $po The purchase order post.
     * @param bool $include_print_script Whether to include the auto-print JavaScript (default false).
     *
     * @return string The complete HTML document.
     */
    public function get_printable_html(WP_Post $po, bool $include_print_script = false): string {
        global $post, $wpdb;

        $post_id = $po->ID;

        $this->debug('Generating printable HTML', [
            'po_id' => $post_id,
        ]);

        // Store original context for restoration
        $original_post = $post;

        // Start output buffering to capture all output
        ob_start();
        ?>
        <!DOCTYPE html>
        <html <?php language_attributes(); ?>>
        <head>
            <meta charset="<?php bloginfo('charset'); ?>">
            <meta name="viewport" content="width=device-width, initial-scale=1">
            <title><?php echo esc_html(sprintf('Quadica PO %s.pdf', get_field('po', $post_id))); ?></title>
            <?php
            // Enqueue styles BEFORE wp_head()
            wp_enqueue_style('generatepress-style', get_template_directory_uri() . '/style.css');
            wp_enqueue_style('generatepress-menu', get_template_directory_uri() . '/assets/css/main.min.css');
            wp_head();
            $this->render_print_styles();
            ?>
        </head>
        <body class="purchase-order-print-page">

        <?php
        if (function_exists('wp_body_open')) {
            wp_body_open();
        }
        ?>

        <div class="site-grid container">
            <div class="site-content">
                <article id="purchase-order-<?php echo esc_attr($post_id); ?>" class="purchase-order-print">
                    <header class="po-header">
                    </header>

                    <div class="po-content">
                        <?php
                        $template_slug = 'purchase-order';

                        if (!empty($template_slug)) {
                            $args = array(
                                'post_type'      => 'pdf-template',
                                'name'           => sanitize_title($template_slug),
                                'posts_per_page' => 1,
                                'post_status'    => 'publish'
                            );
                            $template_query = new WP_Query($args);

                            if ($template_query->have_posts()) {
                                $this->debug('Found purchase-order template in PDF Templates');

                                $GLOBALS['current_purchase_order_id'] = $post_id;
                                $this->current_po_id = $post_id;

                                while ($template_query->have_posts()) {
                                    $template_query->the_post();

                                    $raw_content = $wpdb->get_var($wpdb->prepare(
                                        "SELECT post_content FROM {$wpdb->posts} WHERE ID = %d",
                                        get_the_ID()
                                    ));

                                    $blocks = parse_blocks($raw_content);
                                    $processed_blocks = '';
                                    foreach ($blocks as $block) {
                                        $processed_blocks .= render_block($block);
                                    }

                                    $decoded_content = str_replace(
                                        ['&#91;', '&#93;', '&quot;', '&#8221;', '&#8243;', '&amp;', '&#038;'],
                                        ['[', ']', '"', '"', '"', '&', '&'],
                                        $processed_blocks
                                    );

                                    $post = $original_post;
                                    setup_postdata($post);

                                    $shortcode_processed = do_shortcode($decoded_content);
                                    $final_content = apply_filters('the_content', $shortcode_processed);

                                    echo '<div class="generatepress-section">';
                                    echo $final_content;
                                    echo '</div>';
                                }

                                $this->current_po_id = null;
                                unset($GLOBALS['current_purchase_order_id']);

                                wp_reset_postdata();
                                $post = $original_post;
                                setup_postdata($post);
                            } else {
                                $this->debug("No 'purchase-order' template found in pdf-template CPT.");

                                $GLOBALS['current_purchase_order_id'] = $post_id;
                                $this->current_po_id = $post_id;

                                $default_markup = $this->build_default_markup($post_id);
                                echo '<div class="generatepress-section">';
                                echo $default_markup;
                                echo '</div>';

                                $this->current_po_id = null;
                                unset($GLOBALS['current_purchase_order_id']);
                            }
                        }
                        ?>
                    </div>
                </article>
            </div>
        </div>

        <?php
        wp_footer();

        if ($include_print_script) :
        ?>
        <script type="text/javascript">
            window.addEventListener('load', function() {
                window.print();
            });
        </script>
        <?php endif; ?>
        </body>
        </html>
        <?php

        // Restore original post context
        $post = $original_post;
        if ($original_post instanceof WP_Post) {
            setup_postdata($original_post);
        }

        $html = ob_get_clean();

        return is_string($html) ? $html : '';
    }

    private function render_printable_purchase_order(WP_Post $po): void {
        global $post, $wpdb;

        $post_id = $po->ID;

        $this->debug('Rendering printable purchase order', [
            'po_id' => $post_id,
        ]);

        // Store original context for restoration
        $original_post = $post;

        // Buffer output for clean header generation
        ob_start();
        ?>
        <!DOCTYPE html>
        <html <?php language_attributes(); ?>>
        <head>
            <meta charset="<?php bloginfo('charset'); ?>">
            <meta name="viewport" content="width=device-width, initial-scale=1">
            <title><?php echo esc_html(sprintf('Quadica PO %s.pdf', get_field('po', $post_id))); ?></title>
            <?php
            // Enqueue styles BEFORE wp_head()
            wp_enqueue_style('generatepress-style', get_template_directory_uri() . '/style.css');
            wp_enqueue_style('generatepress-menu', get_template_directory_uri() . '/assets/css/main.min.css');
            wp_head();
            $this->render_print_styles();
            ?>
        </head>
        <body class="purchase-order-print-page">

        <?php
        // Output buffered head content
        echo ob_get_clean();

        if (function_exists('wp_body_open')) {
            wp_body_open();
        }
        ?>

        <div class="site-grid container">
            <div class="site-content">
                <article id="purchase-order-<?php echo esc_attr($post_id); ?>" class="purchase-order-print">
                    <header class="po-header">
                    </header>

                    <div class="po-content">
                        <?php
                        /**
                         * Get purchase order template
                         * Templates are stored as pdf-template custom post type
                         * We're looking for a specific template with slug 'purchase-order'
                         */
                        $template_slug = 'purchase-order';

                        if (!empty($template_slug)) {
                            $args = array(
                                'post_type'      => 'pdf-template',
                                'name'           => sanitize_title($template_slug),
                                'posts_per_page' => 1,
                                'post_status'    => 'publish'
                            );
                            $template_query = new WP_Query($args);

                            if ($template_query->have_posts()) {
                                $this->debug('Found purchase-order template in PDF Templates');

                                // Store purchase order ID for shortcode processing
                                $GLOBALS['current_purchase_order_id'] = $post_id;
                                $this->current_po_id = $post_id;

                                while ($template_query->have_posts()) {
                                    $template_query->the_post();

                                    // Get raw content from database
                                    $raw_content = $wpdb->get_var($wpdb->prepare(
                                        "SELECT post_content FROM {$wpdb->posts} WHERE ID = %d",
                                        get_the_ID()
                                    ));

                                    // Process Gutenberg blocks
                                    $blocks = parse_blocks($raw_content);
                                    $processed_blocks = '';
                                    foreach ($blocks as $block) {
                                        $processed_blocks .= render_block($block);
                                    }

                                    /**
                                     * Decode HTML entities in shortcodes
                                     * WordPress may encode shortcode brackets and quotes
                                     * which need to be decoded for processing
                                     */
                                    $decoded_content = str_replace(
                                        ['&#91;', '&#93;', '&quot;', '&#8221;', '&#8243;', '&amp;', '&#038;'],
                                        ['[', ']', '"', '"', '"', '&', '&'],
                                        $processed_blocks
                                    );

                                    // Set purchase order context for shortcodes
                                    $post = $original_post;
                                    setup_postdata($post);

                                    // Process shortcodes and content filters
                                    $shortcode_processed = do_shortcode($decoded_content);
                                    $final_content = apply_filters('the_content', $shortcode_processed);

                                    echo '<div class="generatepress-section">';
                                    echo $final_content;
                                    echo '</div>';
                                }

                                // Cleanup global variables
                                $this->current_po_id = null;
                                unset($GLOBALS['current_purchase_order_id']);

                                // Restore original context
                                wp_reset_postdata();
                                $post = $original_post;
                                setup_postdata($post);
                            } else {
                                $this->debug("No 'purchase-order' template found in pdf-template CPT.");

                                // Fallback to default markup if template not found
                                $GLOBALS['current_purchase_order_id'] = $post_id;
                                $this->current_po_id = $post_id;

                                $default_markup = $this->build_default_markup($post_id);
                                echo '<div class="generatepress-section">';
                                echo $default_markup;
                                echo '</div>';

                                $this->current_po_id = null;
                                unset($GLOBALS['current_purchase_order_id']);
                            }
                        }
                        ?>
                    </div>
                </article>
            </div>
        </div>

        <?php
        // Load footer scripts without footer content
        wp_footer();
        ?>
        <script type="text/javascript">
            // Auto-print when the page is loaded
            window.addEventListener('load', function() {
                window.print();
            });
        </script>
        </body>
        </html>
        <?php
        exit; // Prevent the rest of WordPress from loading
    }

    private function render_print_styles(): void {
        ?>
        <style type="text/css">
            /* Text alignment classes - available both on screen and print */
            .text-right {
                text-align: right !important;
            }
            .text-center {
                text-align: center !important;
            }

            /* Base table styling */
            .po-items {
                width: 100%;
                border-collapse: collapse;
                margin-bottom: 20px;
            }
            .po-items th, .po-items td {
                border: 1px solid #ddd;
                padding: 8px;
                text-align: left;
            }
            .po-items th {
                background-color: #e6e9f0;
            }

            /* Specific column alignments */
            .po-items th:nth-child(3), /* Quantity header */
            .po-items td:nth-child(3)  /* Quantity cells */ {
                text-align: center !important;
            }
            .po-items th:nth-child(4), /* Unit Price header */
            .po-items td:nth-child(4)  /* Unit Price cells */ {
                text-align: center !important; /* Header centered */
            }
            .po-items td:nth-child(4) { /* Unit Price values right-aligned */
                text-align: right !important;
            }
            .po-items th:nth-child(5), /* Total header */
            .po-items td:nth-child(5)  /* Total cells */ {
                text-align: center !important; /* Header centered */
            }
            .po-items td:nth-child(5) { /* Total values right-aligned */
                text-align: right !important;
            }

            /* Footer row - ensure "Total" text is right-aligned */
            .po-items tfoot th {
                text-align: right !important;
            }
            .po-items tfoot td {
                text-align: right !important;
            }

            /* Print-specific styles */
            @media print {
                body {
                    background: white;
                    font-size: 12pt;
                }
                .no-print, .no-print * {
                    display: none !important;
                }
                #seopress-beacon-universal-metabox {
                    display: none !important;
                }
            }

            .qpm-po-default__header {
                display: flex;
                justify-content: space-between;
                align-items: flex-start;
                margin-bottom: 24px;
                gap: 24px;
            }

            .qpm-po-default__section {
                margin-bottom: 24px;
            }

            .qpm-po-default__section-title {
                font-size: 14px;
                font-weight: 600;
                letter-spacing: 0.03em;
                text-transform: uppercase;
                margin: 0 0 8px;
            }

            .qpm-po-items {
                width: 100%;
                border-collapse: collapse;
                margin-bottom: 16px;
            }

            .qpm-po-items th,
            .qpm-po-items td {
                border: 1px solid #d2d6dc;
                padding: 8px;
                font-size: 12px;
            }

            .qpm-po-items th {
                background: #f1f3f5;
                text-align: left;
            }

            .qpm-po-items td:nth-child(3),
            .qpm-po-items td:nth-child(4),
            .qpm-po-items td:nth-child(5) {
                text-align: right;
            }

            .qpm-po-items tfoot th {
                text-align: right;
            }

            .qpm-po-default__notes {
                white-space: pre-wrap;
            }

            @media print {
                body.qpm-po-print {
                    padding: 0;
                    font-size: 12pt;
                }

                a {
                    color: inherit;
                }
            }
        </style>
        <?php
    }

    private function get_template_markup(int $post_id): string {
        $this->template_source = 'default';

        $args = [
            'post_type' => 'pdf-template',
            'post_status' => ['publish'],
            'name' => self::TEMPLATE_SLUG,
            'posts_per_page' => 1,
            'no_found_rows' => true,
            'update_post_meta_cache' => false,
            'update_post_term_cache' => false,
        ];

        $query = new WP_Query($args);

        if ($query->have_posts()) {
            $template_post = $query->posts[0];
            $markup = $this->prepare_template_content($template_post);
            wp_reset_postdata();

            if ($markup !== '') {
                $this->template_source = 'wp_query';
                $this->debug('Loaded template via WP_Query', ['po_id' => $post_id]);
                return $markup;
            }
        }

        wp_reset_postdata();

        $raw_content = $this->fetch_template_content_direct(self::TEMPLATE_SLUG);
        if ($raw_content !== '') {
            $this->template_source = 'direct';
            $this->debug('Loaded template via direct query', ['po_id' => $post_id]);
            return $this->prepare_raw_template_content($raw_content, self::TEMPLATE_SLUG);
        }

        $this->debug('Falling back to default markup', ['po_id' => $post_id]);

        return $this->build_default_markup($post_id);
    }

    private function prepare_template_content(WP_Post $template_post): string {
        global $wpdb;

        $raw_content = $wpdb->get_var($wpdb->prepare(
            "SELECT post_content FROM {$wpdb->posts} WHERE ID = %d",
            $template_post->ID
        ));

        if (!is_string($raw_content) || $raw_content === '') {
            return '';
        }

        return $this->prepare_raw_template_content($raw_content, $template_post->post_name);
    }

    private function prepare_raw_template_content(string $content, string $slug): string {
        if ($content === '') {
            return '';
        }

        if (has_blocks($content)) {
            $blocks = parse_blocks($content);
            $rendered = '';
            foreach ($blocks as $block) {
                $rendered .= render_block($block);
            }
            $content = $rendered;
        }

        $search = ['&#91;', '&#93;', '&quot;', '&#8221;', '&#8243;', '&amp;', '&#038;'];
        $replace = ['[', ']', '"', '"', '"', '&', '&'];

        return str_replace($search, $replace, $content);
    }

    private function fetch_template_content_direct(string $slug): string {
        global $wpdb;

        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT post_content FROM {$wpdb->posts} WHERE post_name = %s AND post_type = %s AND post_status = 'publish' LIMIT 1",
                $slug,
                'pdf-template'
            )
        );

        if (!is_object($row) || !property_exists($row, 'post_content')) {
            return '';
        }

        return (string) $row->post_content;
    }

    private function render_markup_with_context(string $markup, int $post_id): string {
        $content = $markup !== '' ? $markup : $this->build_default_markup($post_id);

        $content = do_shortcode($content);
        $content = apply_filters('the_content', $content);

        return $content;
    }

    private function build_default_markup(int $post_id): string {
        $context = $this->get_context($post_id);
        $items = $context['items'];

        ob_start();
        ?>
        <div class="qpm-po-default">
            <header class="qpm-po-default__header">
                <div>
                    <h1><?php esc_html_e('Purchase Order', 'quadica-purchasing'); ?> #<?php echo esc_html($context['po_number']); ?></h1>
                    <p>
                        <strong><?php esc_html_e('Date:', 'quadica-purchasing'); ?></strong>
                        <?php echo esc_html($context['po_date']); ?>
                    </p>
                    <?php if ($context['ship_via'] !== '') : ?>
                        <p><strong><?php esc_html_e('Ship Via:', 'quadica-purchasing'); ?></strong> <?php echo esc_html($context['ship_via']); ?></p>
                    <?php endif; ?>
                    <?php if ($context['terms'] !== '') : ?>
                        <p><strong><?php esc_html_e('Terms:', 'quadica-purchasing'); ?></strong> <?php echo esc_html($context['terms']); ?></p>
                    <?php endif; ?>
                    <?php if ($context['delivery_date'] !== '') : ?>
                        <p><strong><?php esc_html_e('Delivery Date:', 'quadica-purchasing'); ?></strong> <?php echo esc_html($context['delivery_date']); ?></p>
                    <?php endif; ?>
                </div>
                <div>
                    <h2 class="qpm-po-default__section-title"><?php esc_html_e('Vendor', 'quadica-purchasing'); ?></h2>
                    <p><strong><?php echo esc_html($context['vendor']); ?></strong></p>
                    <?php if ($context['vendor_address'] !== '') : ?>
                        <p><?php echo nl2br(esc_html($context['vendor_address'])); ?></p>
                    <?php endif; ?>
                    <?php if ($context['contact_name'] !== '') : ?>
                        <p><?php esc_html_e('Contact:', 'quadica-purchasing'); ?> <?php echo esc_html($context['contact_name']); ?></p>
                    <?php endif; ?>
                    <?php if ($context['vendor_email'] !== '') : ?>
                        <p><?php esc_html_e('Email:', 'quadica-purchasing'); ?> <?php echo esc_html($context['vendor_email']); ?></p>
                    <?php endif; ?>
                </div>
            </header>

            <section class="qpm-po-default__section">
                <?php echo $this->render_items_table($items); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
            </section>

            <?php if ($context['note_to_vendor'] !== '' || $context['internal_notes'] !== '') : ?>
                <section class="qpm-po-default__section">
                    <?php if ($context['note_to_vendor'] !== '') : ?>
                        <h2 class="qpm-po-default__section-title"><?php esc_html_e('Vendor Notes', 'quadica-purchasing'); ?></h2>
                        <div class="qpm-po-default__notes"><?php echo wp_kses_post(wpautop($context['note_to_vendor'])); ?></div>
                    <?php endif; ?>
                    <?php if ($context['internal_notes'] !== '') : ?>
                        <h2 class="qpm-po-default__section-title"><?php esc_html_e('Internal Notes', 'quadica-purchasing'); ?></h2>
                        <div class="qpm-po-default__notes"><?php echo wp_kses_post(wpautop($context['internal_notes'])); ?></div>
                    <?php endif; ?>
                </section>
            <?php endif; ?>
        </div>
        <?php
        $markup = ob_get_clean();

        return is_string($markup) ? $markup : '';
    }

    private function render_items_table(array $items): string {
        if (empty($items)) {
            return '<p>' . esc_html__('No items found.', 'quadica-purchasing') . '</p>';
        }

        $grand_total = 0.0;

        ob_start();
        ?>
        <table class="po-items qpm-po-items">
            <thead>
            <tr>
                <th><?php esc_html_e('Item', 'quadica-purchasing'); ?></th>
                <th><?php esc_html_e('Description', 'quadica-purchasing'); ?></th>
                <th><?php esc_html_e('Quantity', 'quadica-purchasing'); ?></th>
                <th><?php esc_html_e('Unit Price', 'quadica-purchasing'); ?></th>
                <th><?php esc_html_e('Line Total', 'quadica-purchasing'); ?></th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($items as $row) :
                $qty = (float) ($row['order_qty'] ?? 0);
                $price = (float) ($row['vendor_price'] ?? 0);
                $line_total = isset($row['line_total']) ? (float) $row['line_total'] : $qty * $price;
                $grand_total += $line_total;
                ?>
                <tr>
                    <td><?php echo esc_html($row['sku'] ?? ''); ?></td>
                    <td><?php echo esc_html($row['product_description'] ?? ''); ?></td>
                    <td><?php echo esc_html(number_format($qty, 2, '.', '')); ?></td>
                    <td><?php echo esc_html($price > 0 ? '$' . number_format($price, 4, '.', ',') : ''); ?></td>
                    <td><?php echo esc_html('$' . number_format($line_total, 2, '.', ',')); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
            <tfoot>
            <tr>
                <th colspan="4"><?php esc_html_e('Total', 'quadica-purchasing'); ?></th>
                <td><?php echo esc_html('$' . number_format($grand_total, 2, '.', ',')); ?></td>
            </tr>
            </tfoot>
        </table>
        <?php

        $table = ob_get_clean();

        return is_string($table) ? $table : '';
    }

    private function render_items_table_for_shortcode(): string {
        $post_id = $this->current_po_id;

        // Fallback to global variable for cross-instance shortcode support
        if (!$post_id && isset($GLOBALS['current_purchase_order_id'])) {
            $post_id = (int) $GLOBALS['current_purchase_order_id'];
        }

        if (!$post_id) {
            return '';
        }

        return $this->render_items_table($this->get_context($post_id)['items']);
    }

    /**
     * @return array<string, mixed>
     */
    private function get_context(int $post_id): array {
        if (isset($this->context_cache[$post_id])) {
            return $this->context_cache[$post_id];
        }

        $po_number = $this->get_meta_value($post_id, 'po');
        if ($po_number === '') {
            $po_number = (string) $post_id;
        }

        $po_date_raw = $this->get_meta_value($post_id, 'po_date');
        $ship_via = $this->get_meta_value($post_id, 'ship_via');
        $terms = $this->resolve_terms_value($post_id);
        $delivery_date_raw = $this->get_meta_value($post_id, 'delivery_date');
        $note_to_vendor = $this->get_meta_value($post_id, 'note_to_vendor', true);
        $legacy_vendor_notes = $this->get_meta_value($post_id, 'vendor_notes', true);
        if ($note_to_vendor === '' && $legacy_vendor_notes !== '') {
            $note_to_vendor = $legacy_vendor_notes;
        }

        $vendor = $this->get_meta_value($post_id, 'vendor');
        $contact_name = $this->get_meta_value($post_id, 'contact_name');
        $vendor_email = $this->get_meta_value($post_id, 'vendor_email');
        $internal_notes = $this->get_meta_value($post_id, 'internal_notes', true);
        $vendor_address = $this->resolve_vendor_address($post_id, $vendor);
        $vendor_city = $this->get_meta_value($post_id, 'vendor_city');
        $vendor_state = $this->get_meta_value($post_id, 'vendor_state');
        $vendor_postal_code = $this->get_meta_value($post_id, 'vendor_postal_code');
        $vendor_country = $this->get_meta_value($post_id, 'vendor_country');

        $items = $this->workflow->get_purchase_order_item_rows($post_id);

        $context = [
            'po_number' => $po_number,
            'po_date_raw' => $po_date_raw,
            'po_date' => $this->format_date($po_date_raw),
            'ship_via' => $ship_via,
            'terms' => $terms,
            'delivery_date' => $this->format_date($delivery_date_raw),
            'note_to_vendor' => $note_to_vendor,
            'vendor_notes' => $legacy_vendor_notes,
            'vendor' => $vendor,
            'vendor_address' => $vendor_address,
            'vendor_city' => $vendor_city,
            'vendor_state' => $vendor_state,
            'vendor_postal_code' => $vendor_postal_code,
            'vendor_country' => $vendor_country,
            'items' => $items,
            'contact_name' => $contact_name,
            'vendor_email' => $vendor_email,
            'internal_notes' => $internal_notes,
        ];

        $this->debug('Context generated', [
            'po_id' => $post_id,
            'vendor' => $vendor,
            'note_to_vendor_length' => strlen($note_to_vendor),
            'legacy_vendor_notes_length' => strlen($legacy_vendor_notes),
            'vendor_address_length' => strlen($vendor_address),
            'item_count' => count($items),
        ]);

        $this->context_cache[$post_id] = $context;

        return $context;
    }

    private function resolve_vendor_address(int $post_id, string $vendor_name): string {
        $address = $this->get_meta_value($post_id, 'vendor_address', true);
        if ($address !== '') {
            return $address;
        }

        $meta_address = get_post_meta($post_id, '_qpm_po_vendor_address', true);
        if (is_string($meta_address) && $meta_address !== '') {
            return $meta_address;
        }

        $candidate_addresses = [];

        $vendor_id = (int) get_post_meta($post_id, '_qpm_po_vendor_id', true);
        if ($vendor_id > 0) {
            $candidate_addresses[] = $this->build_vendor_address_from_post($vendor_id);
        }

        if ($vendor_name !== '') {
            $new_vendor_id = $this->find_vendor_id_by_name($vendor_name);
            if ($new_vendor_id > 0) {
                $candidate_addresses[] = $this->build_vendor_address_from_post($new_vendor_id);
            }

            $legacy_vendor_id = $this->find_legacy_vendor_id_by_name($vendor_name);
            if ($legacy_vendor_id > 0) {
                $candidate_addresses[] = $this->build_legacy_vendor_address($legacy_vendor_id);
            }
        }

        foreach ($candidate_addresses as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                $this->debug('Resolved vendor address', ['po_id' => $post_id, 'source' => 'candidate']);
                return trim($candidate);
            }
        }

        $this->debug('Vendor address unresolved', ['po_id' => $post_id, 'vendor' => $vendor_name]);

        return '';
    }

    private function find_vendor_id_by_name(string $vendor_name): int {
        $vendor_name = trim($vendor_name);
        if ($vendor_name === '') {
            return 0;
        }

        $query = new WP_Query([
            'post_type' => 'quad_vendor',
            'post_status' => ['publish'],
            'posts_per_page' => 1,
            'fields' => 'ids',
            'meta_query' => [
                [
                    'key' => 'vendor_name',
                    'value' => $vendor_name,
                    'compare' => '=',
                ],
            ],
        ]);

        if (empty($query->posts)) {
            return 0;
        }

        return (int) $query->posts[0];
    }

    private function find_legacy_vendor_id_by_name(string $vendor_name): int {
        $vendor_name = trim($vendor_name);
        if ($vendor_name === '') {
            return 0;
        }

        $query = new WP_Query([
            'post_type' => 'vendor-list',
            'post_status' => ['publish'],
            'posts_per_page' => 1,
            'fields' => 'ids',
            'meta_query' => [
                [
                    'key' => 'vendor_name',
                    'value' => $vendor_name,
                    'compare' => '=',
                ],
            ],
        ]);

        if (empty($query->posts)) {
            return 0;
        }

        return (int) $query->posts[0];
    }

    private function build_vendor_address_from_post(int $post_id): string {
        $parts = [];

        foreach (['address', 'address_line_2'] as $field) {
            $value = get_post_meta($post_id, $field, true);
            if (is_string($value) && $value !== '') {
                $parts[] = $value;
            }
        }

        $city_state = array_filter([
            (string) get_post_meta($post_id, 'city', true),
            (string) get_post_meta($post_id, 'state', true),
            (string) get_post_meta($post_id, 'postal_code', true),
        ], static fn($part) => is_string($part) && $part !== '');

        if (!empty($city_state)) {
            $parts[] = implode(', ', $city_state);
        }

        $country = get_post_meta($post_id, 'country', true);
        if (is_string($country) && $country !== '') {
            $parts[] = $country;
        }

        return trim(implode("\n", $parts));
    }

    private function build_legacy_vendor_address(int $post_id): string {
        if (!function_exists('get_field')) {
            return $this->build_vendor_address_from_post($post_id);
        }

        $parts = [];

        $address = get_field('address', $post_id);
        if (is_string($address) && $address !== '') {
            $parts[] = $address;
        }

        $address_line_2 = get_field('address_line_2', $post_id);
        if (is_string($address_line_2) && $address_line_2 !== '') {
            $parts[] = $address_line_2;
        }

        $city_state = array_filter([
            (string) get_field('city', $post_id),
            (string) get_field('state', $post_id),
            (string) get_field('postal_code', $post_id),
        ], static fn($part) => is_string($part) && $part !== '');

        if (!empty($city_state)) {
            $parts[] = implode(', ', $city_state);
        }

        $country = get_field('country', $post_id);
        if (is_string($country) && $country !== '') {
            $parts[] = $country;
        }

        return trim(implode("\n", $parts));
    }

    private function get_meta_value(int $post_id, string $field_name, bool $allow_unfiltered = false): string {
        $value = '';

        if (function_exists('get_field')) {
            $field_value = get_field($field_name, $post_id);
            if (is_string($field_value) || is_numeric($field_value)) {
                $value = (string) $field_value;
            }
        }

        if ($value === '') {
            $meta_value = get_post_meta($post_id, $field_name, true);
            if (is_string($meta_value) || is_numeric($meta_value)) {
                $value = (string) $meta_value;
            }
        }

        if ($field_name === 'note_to_vendor' && $value === '') {
            $meta_value = get_post_meta($post_id, '_qpm_po_notes', true);
            if (is_string($meta_value)) {
                $value = $meta_value;
            }
        }

        if (!$allow_unfiltered) {
            $value = sanitize_text_field($value);
        }

        return (string) $value;
    }

    private function resolve_terms_value(int $post_id): string {
        // Legacy mapping for old select field values
        $terms_map = [
            'net30' => 'Net 30',
            'net60' => 'Net 60',
            'prepaid' => 'Prepaid',
            'none' => '',
        ];

        // Get directly from post meta to avoid ACF field key issues
        $value = get_post_meta($post_id, 'terms', true);
        if (!is_string($value)) {
            $value = '';
        }
        $value = sanitize_text_field($value);

        // Map legacy select values to labels
        if (isset($terms_map[$value])) {
            return $terms_map[$value];
        }

        return $value;
    }

    private function format_date(string $raw_date): string {
        $raw_date = trim($raw_date);
        if ($raw_date === '') {
            return '';
        }

        // Handle YYYYMMDD or YYYY-MM-DD.
        if (preg_match('/^\d{8}$/', $raw_date)) {
            $timestamp = strtotime($raw_date) ?: false;
        } else {
            $timestamp = strtotime($raw_date);
        }

        if ($timestamp === false) {
            return $raw_date;
        }

        return wp_date(get_option('date_format', 'Y-m-d'), $timestamp);
    }

    private function get_current_context(): array {
        $post_id = $this->current_po_id;

        // Fallback to global variable for cross-instance shortcode support
        // (e.g., when PDF generation creates a new instance but shortcodes
        // were registered on a different instance during plugin boot)
        if (!$post_id && isset($GLOBALS['current_purchase_order_id'])) {
            $post_id = (int) $GLOBALS['current_purchase_order_id'];
        }

        if (!$post_id) {
            return [];
        }

        return $this->get_context($post_id);
    }

    public function shortcode_po_order_date(): string {
        $context = $this->get_current_context();
        if (empty($context)) {
            return '';
        }

        return esc_html($context['po_date']);
    }

    public function shortcode_po_number(): string {
        $context = $this->get_current_context();
        if (empty($context)) {
            return '';
        }

        return esc_html($context['po_number']);
    }

    public function shortcode_po_ship_via(): string {
        $context = $this->get_current_context();
        if (empty($context)) {
            return '';
        }

        return esc_html($context['ship_via']);
    }

    public function shortcode_po_terms(): string {
        $context = $this->get_current_context();
        if (empty($context)) {
            return '';
        }

        return esc_html($context['terms'] ?? '');
    }

    public function shortcode_po_delivery_date(): string {
        $context = $this->get_current_context();
        if (empty($context)) {
            return '';
        }

        return esc_html($context['delivery_date']);
    }

    public function shortcode_po_item_list(): string {
        return $this->render_items_table_for_shortcode();
    }

    public function shortcode_po_vendor_notes(): string {
        $context = $this->get_current_context();
        if (empty($context)) {
            return '';
        }

        $notes = $context['note_to_vendor'] !== '' ? $context['note_to_vendor'] : $context['vendor_notes'];
        if ($notes === '') {
            return '';
        }

        return wp_kses_post(wpautop($notes));
    }

    public function shortcode_po_vendor(): string {
        $context = $this->get_current_context();
        if (empty($context)) {
            return '';
        }

        return esc_html($context['vendor']);
    }

    public function shortcode_po_vendor_address(): string {
        $context = $this->get_current_context();
        if (empty($context) || $context['vendor_address'] === '') {
            return '';
        }

        return nl2br(esc_html($context['vendor_address']));
    }

    public function shortcode_po_vendor_city(): string {
        $context = $this->get_current_context();
        if (empty($context) || ($context['vendor_city'] ?? '') === '') {
            return '';
        }

        return esc_html($context['vendor_city']);
    }

    public function shortcode_po_vendor_state(): string {
        $context = $this->get_current_context();
        if (empty($context) || ($context['vendor_state'] ?? '') === '') {
            return '';
        }

        return esc_html($context['vendor_state']);
    }

    public function shortcode_po_vendor_postal_code(): string {
        $context = $this->get_current_context();
        if (empty($context) || ($context['vendor_postal_code'] ?? '') === '') {
            return '';
        }

        return esc_html($context['vendor_postal_code']);
    }

    public function shortcode_po_vendor_country(): string {
        $context = $this->get_current_context();
        if (empty($context) || ($context['vendor_country'] ?? '') === '') {
            return '';
        }

        return esc_html($context['vendor_country']);
    }

    public function shortcode_po_contact_name(): string {
        $context = $this->get_current_context();
        if (empty($context) || ($context['contact_name'] ?? '') === '') {
            return '';
        }

        return esc_html($context['contact_name']);
    }

    public function shortcode_po_vendor_email(): string {
        $context = $this->get_current_context();
        if (empty($context) || ($context['vendor_email'] ?? '') === '') {
            return '';
        }

        return esc_html($context['vendor_email']);
    }

    private function debug(string $message, array $context = []): void {
        if (!$this->debug) {
            return;
        }

        $line = '[QPM Print] ' . $message;
        if (!empty($context)) {
            $encoded = wp_json_encode($context);
            if (is_string($encoded) && $encoded !== '') {
                $line .= ' ' . $encoded;
            }
        }

        error_log($line);
    }
}
