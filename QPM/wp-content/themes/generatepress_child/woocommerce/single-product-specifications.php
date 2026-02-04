<?php
/**
 * Product Specifications Template
 *
 * This template generates a standalone product specifications page that can be
 * viewed independently of the main product page. It loads product-specific 
 * templates from the pdf-template custom post type and processes any embedded
 * shortcodes while maintaining proper product context.
 *
 * Template features:
 * - Loads without header/footer for clean PDF generation
 * - Maintains WooCommerce product context throughout rendering
 * - Processes GenerateBlocks content
 * - Handles dynamic content via shortcodes
 * - Preserves styling from GeneratePress theme
 *
 * @package    LuxeonOM
 * @subpackage LuxeonOM/templates
 * @version    3.0.0
 * @author     Luxeon Star LEDs
 * @copyright  2024 Luxeon Star LEDs
 */

defined('ABSPATH') || exit;

// Initialize product context
global $post, $product;

/**
 * Ensure valid product object exists
 * Try multiple methods to get product context
 */
if (!$product || !is_a($product, 'WC_Product')) {
    $product = wc_get_product(get_queried_object_id());
}

if (!is_a($product, 'WC_Product')) {
    $product = wc_get_product($post->ID);
}

// Buffer output for clean header generation
ob_start();
?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
    <meta charset="<?php bloginfo('charset'); ?>">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php wp_head(); ?>
</head>
<body <?php body_class(); ?>>

<?php
/**
 * Load required stylesheets
 * These styles are needed for proper template rendering
 */
wp_enqueue_style('generatepress-style', get_template_directory_uri() . '/style.css');
wp_enqueue_style('generatepress-menu', get_template_directory_uri() . '/assets/css/main.min.css');
wp_enqueue_style('woocommerce-general', WC()->plugin_url() . '/assets/css/woocommerce.css');

// Output buffered head content
echo ob_get_clean();
?>

<div class="site-grid container">
    <div class="site-content">
        <article id="product-<?php the_ID(); ?>" class="product-specifications">
            <header class="spec-header">
                <?php /* Product title commented out for PDF generation
                <h1><?php echo esc_html($product->get_name()); ?> Specifications</h1>
                */ ?>
            </header>

            <div class="spec-content">
                <?php
                /**
                 * Get product-specific template
                 * Templates are stored as pdf-template custom post type
                 * Template slug is stored in ACF field 'data-template'
                 */
                $template_slug = $product->get_attribute('base-id');
                $show_default = true;
                
                if (!empty($template_slug)) {
                    $args = array(
                        'post_type'      => 'pdf-template',
                        'name'           => sanitize_title($template_slug), // Ensure slug format
                        'posts_per_page' => 1,
                        'post_status'    => 'publish'
                    );
                    $template_query = new WP_Query($args);
                    
                    if ($template_query->have_posts()) {
                        // Store original context for restoration
                        global $post, $product;
                        $original_post = $product;
                        $original_product = $product;
                
                        // Store product ID for shortcode processing
                        $GLOBALS['current_product_id'] = $original_product ? $original_product->get_id() : null;
                
                        while ($template_query->have_posts()) {
                            $template_query->the_post();
                            
                            // Get raw content from database
                            global $wpdb;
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
                            
                            // Set product context and process content
                            $GLOBALS['product'] = $original_product;
                            wc_setup_product_data($original_product->get_id());
                            
                            // Process shortcodes and content filters
                            $shortcode_processed = do_shortcode($decoded_content);
                            $final_content = apply_filters('the_content', $shortcode_processed);
                            
                            echo '<div class="generatepress-section">';
                            echo $final_content;
                            echo '</div>';
                        }
                        
                        // Cleanup global variables
                        unset($GLOBALS['current_product_id']);
                        
                        // Restore original context
                        wp_reset_postdata();
                        $post = $original_post;
                        $product = $original_product;
                        if ($original_product) {
                            wc_setup_product_data($original_product->get_id());
                        }
                    }
                }

                /**
                 * Display default content if no template found
                 * or if template processing fails
                 */
                if ($show_default) {
                    echo '<div class="generatepress-section default-specs">';
                    // Default content here
                    echo '</div>';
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
</body>
</html>