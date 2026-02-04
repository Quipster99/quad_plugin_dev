<?php
/**
 * Debug ACP Column Object Structure
 *
 * Usage: wp eval-file debug_acp_column_object.php
 */

echo "=== Debugging Admin Columns Pro Column Object ===" . PHP_EOL . PHP_EOL;

// Hook into the filter to see what we get
add_filter('ac/column/value', function($value, $id, $column) {
    static $logged = false;

    if ($logged) {
        return $value;
    }

    $post = get_post($id);
    if (!$post || $post->post_type !== 'quad_po_candidate') {
        return $value;
    }

    echo "ac/column/value filter called:" . PHP_EOL;
    echo "  Value: '$value'" . PHP_EOL;
    echo "  Post ID: $id" . PHP_EOL;
    echo "  Post Type: {$post->post_type}" . PHP_EOL;
    echo "  Column object type: " . gettype($column) . PHP_EOL;

    if (is_object($column)) {
        echo "  Column class: " . get_class($column) . PHP_EOL;
        echo "  Column methods: " . implode(', ', get_class_methods($column)) . PHP_EOL;

        // Try different ways to get column identifier
        if (method_exists($column, 'get_name')) {
            echo "  Column->get_name(): " . $column->get_name() . PHP_EOL;
        }
        if (method_exists($column, 'get_type')) {
            echo "  Column->get_type(): " . $column->get_type() . PHP_EOL;
        }
        if (isset($column->name)) {
            echo "  Column->name: " . $column->name . PHP_EOL;
        }
        if (method_exists($column, 'get_field_key')) {
            echo "  Column->get_field_key(): " . $column->get_field_key() . PHP_EOL;
        }
    }

    $logged = true;
    return $value;
}, 5, 3); // Run at priority 5, before our filter at 10

// Trigger column rendering
$candidates = get_posts([
    'post_type' => 'quad_po_candidate',
    'posts_per_page' => 1,
]);

if (!empty($candidates)) {
    echo "Triggering column render for candidate {$candidates[0]->ID}..." . PHP_EOL . PHP_EOL;

    // This won't actually trigger ACP in CLI, but we can check if the filter exists
    do_action('manage_quad_po_candidate_posts_custom_column', '110fbb0a85e354', $candidates[0]->ID);

    echo PHP_EOL . "Note: ACP filter won't trigger in WP-CLI context." . PHP_EOL;
    echo "The filter needs to be tested in the WordPress admin interface." . PHP_EOL;
}
