<?php
/**
 * Organizations module admin page - redirects to CPT list.
 *
 * @package QuadicaPurchasingManagement
 */

if (!defined('ABSPATH')) {
    exit;
}

// Redirect to the actual organizations list
wp_redirect(admin_url('edit.php?post_type=quad_organization'));
exit;