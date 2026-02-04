<?php
/**
 * Menu badge service for displaying count indicators in WordPress admin menu.
 *
 * Displays badge counts for:
 * - Incomplete BOMs (placeholders requiring completion)
 * - PO Candidates (pending purchase order generation)
 *
 * Uses BadgeCountCache for performance optimization (5-minute TTL).
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Admin;

use QuadicaPurchasingManagement\Services\LoggingService;

class MenuBadgeService {
    private BadgeCountCache $cache;
    private ?LoggingService $logger;

    /**
     * Constructor.
     *
     * @param BadgeCountCache $cache Badge count cache instance
     * @param LoggingService|null $logger Optional logging service
     */
    public function __construct(BadgeCountCache $cache, ?LoggingService $logger = null) {
        $this->cache = $cache;
        $this->logger = $logger;
    }

    /**
     * Register hooks for menu badge display.
     */
    public function register_hooks(): void {
        // Admin menu badge display
        add_action('admin_menu', [$this, 'add_menu_badges'], 999);
    }

    /**
     * Add badge counts to admin menu items.
     *
     * Runs at priority 999 to ensure menu items exist before we modify them.
     *
     * NOTE: CPTs are registered with show_in_menu => false and added as submenu items
     * under 'edit.php?post_type=quad_bom_template', so we must target that submenu array,
     * not the top-level $menu array.
     *
     * @global array $submenu WordPress global submenu array
     */
    public function add_menu_badges(): void {
        global $submenu;

        $parent_slug = 'edit.php?post_type=quad_bom_template';

        if (!isset($submenu[$parent_slug]) || !is_array($submenu[$parent_slug])) {
            return;
        }

        // Add badge to Order BOMs menu item (incomplete placeholders needing attention)
        $incomplete_count = $this->get_incomplete_bom_count();
        if ($incomplete_count > 0) {
            $this->add_badge_to_submenu_item($submenu[$parent_slug], 'edit.php?post_type=quad_order_bom', $incomplete_count);
        }

        // Add badge to PO Candidates menu item
        $candidate_count = $this->get_po_candidate_count();
        if ($candidate_count > 0) {
            $this->add_badge_to_submenu_item($submenu[$parent_slug], 'edit.php?post_type=quad_po_candidate', $candidate_count);
        }
    }

    /**
     * Get count of incomplete BOMs (placeholders).
     *
     * Uses cache to avoid expensive queries on every admin page load.
     *
     * @return int Number of incomplete BOMs
     */
    public function get_incomplete_bom_count(): int {
        return $this->cache->get_or_set('incomplete_boms', function () {
            return $this->query_incomplete_bom_count();
        });
    }

    /**
     * Get count of PO candidates.
     *
     * Uses cache to avoid expensive queries on every admin page load.
     *
     * @return int Number of PO candidates
     */
    public function get_po_candidate_count(): int {
        return $this->cache->get_or_set('po_candidates', function () {
            return $this->query_po_candidate_count();
        });
    }

    /**
     * Query database for incomplete BOM count.
     *
     * Counts order BOMs where is_incomplete = true (placeholders).
     *
     * @return int Count of incomplete BOMs
     */
    private function query_incomplete_bom_count(): int {
        $args = [
            'post_type' => 'quad_order_bom',
            'post_status' => 'publish',
            'posts_per_page' => -1,
            'fields' => 'ids',
            'meta_query' => [
                [
                    'key' => 'is_incomplete',
                    'value' => '1',
                    'compare' => '=',
                ],
            ],
            'no_found_rows' => true,
            'update_post_meta_cache' => false,
            'update_post_term_cache' => false,
        ];

        $query = new \WP_Query($args);
        $count = is_array($query->posts) ? count($query->posts) : 0;

        $this->log("Incomplete BOM count query: {$count} results", 'debug');

        return $count;
    }

    /**
     * Query database for PO candidate count.
     *
     * Counts published PO candidates with required_qty > 0.
     * Zero-quantity candidates are excluded as they don't require ordering.
     *
     * @return int Count of actionable PO candidates
     */
    private function query_po_candidate_count(): int {
        $args = [
            'post_type' => 'quad_po_candidate',
            'post_status' => 'publish',
            'posts_per_page' => -1,
            'fields' => 'ids',
            'no_found_rows' => true,
            'update_post_meta_cache' => false,
            'update_post_term_cache' => false,
            'meta_query' => [
                [
                    'key' => 'required_qty',
                    'value' => '0',
                    'compare' => '>',
                    'type' => 'NUMERIC',
                ],
            ],
        ];

        $query = new \WP_Query($args);
        $count = is_array($query->posts) ? count($query->posts) : 0;

        $this->log("PO candidate count query: {$count} results (excluding zero-qty)", 'debug');

        return $count;
    }

    /**
     * Add badge HTML to a submenu item.
     *
     * Submenu items have structure: [0] => title, [1] => capability, [2] => slug
     *
     * @param array $submenu_items Submenu items array for parent (passed by reference)
     * @param string $submenu_slug Submenu item slug to add badge to
     * @param int $count Badge count to display
     */
    private function add_badge_to_submenu_item(array &$submenu_items, string $submenu_slug, int $count): void {
        if ($count <= 0) {
            return;
        }

        foreach ($submenu_items as $key => $item) {
            // Submenu item structure: [0] => title, [1] => capability, [2] => slug
            if (isset($item[2]) && $item[2] === $submenu_slug) {
                // Add badge HTML to submenu title
                // WordPress automatically handles the styling via update-plugins class
                $badge_html = sprintf(
                    ' <span class="update-plugins count-%d"><span class="plugin-count">%d</span></span>',
                    $count,
                    $count
                );

                $submenu_items[$key][0] .= $badge_html;

                $this->log("Added badge ({$count}) to submenu item: {$submenu_slug}", 'debug');
                break;
            }
        }
    }

    /**
     * Invalidate incomplete BOM count cache.
     *
     * Call this when BOMs are created, updated, or deleted.
     */
    public function invalidate_incomplete_bom_cache(): void {
        $invalidated = $this->cache->invalidate('incomplete_boms');
        $this->log('Invalidated incomplete BOM count cache', 'debug');
    }

    /**
     * Invalidate PO candidate count cache.
     *
     * Call this when candidates are created or deleted.
     */
    public function invalidate_po_candidate_cache(): void {
        $invalidated = $this->cache->invalidate('po_candidates');
        $this->log('Invalidated PO candidate count cache', 'debug');
    }

    /**
     * Log a message using the logging service.
     *
     * @param string $message Message to log
     * @param string $level Log level: 'info', 'warn', 'error', or 'debug'
     */
    private function log(string $message, string $level = 'info'): void {
        if (!$this->logger instanceof LoggingService) {
            return;
        }

        $prefixed_message = '[MenuBadgeService] ' . $message;

        if ($level === 'error') {
            $this->logger->error($prefixed_message);
        } elseif ($level === 'warn') {
            $this->logger->warn($prefixed_message);
        } elseif ($level === 'debug') {
            $this->logger->debug($prefixed_message);
        } else {
            $this->logger->info($prefixed_message);
        }
    }
}
