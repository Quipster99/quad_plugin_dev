<?php
/**
 * Autoloader for Quadica Purchasing Management plugin
 *
 * @package QuadicaPurchasingManagement
 * @since 1.0.0
 */

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Register the autoloader for plugin classes
 */
spl_autoload_register(function ($class) {
    // Plugin namespace prefix
    $prefix = 'QuadicaPurchasingManagement\\';

    // Base directory for the namespace prefix
    $base_dir = __DIR__ . '/';

    // Check if the class uses the namespace prefix
    $len = strlen($prefix);
    if (strncmp($prefix, $class, $len) !== 0) {
        // Not our namespace, let another autoloader handle it
        return;
    }

    // Get the relative class name
    $relative_class = substr($class, $len);

    // Replace namespace separators with directory separators
    $file = $base_dir . str_replace('\\', '/', $relative_class) . '.php';

    // If the file exists, require it
    if (file_exists($file)) {
        require_once $file;
    }
});

/**
 * Helper function to load all files from a directory
 *
 * @param string $directory Directory path
 * @param bool $recursive Whether to load files recursively
 * @return void
 */
function qpm_load_directory_files(string $directory, bool $recursive = false): void {
    if (!is_dir($directory)) {
        return;
    }

    $files = scandir($directory);

    foreach ($files as $file) {
        if ($file === '.' || $file === '..') {
            continue;
        }

        $filepath = $directory . '/' . $file;

        if (is_file($filepath) && pathinfo($filepath, PATHINFO_EXTENSION) === 'php') {
            require_once $filepath;
        } elseif ($recursive && is_dir($filepath)) {
            qpm_load_directory_files($filepath, true);
        }
    }
}

/**
 * Load interface files first to ensure they're available
 */
$interfaces_dir = __DIR__ . '/Interfaces';
if (is_dir($interfaces_dir)) {
    qpm_load_directory_files($interfaces_dir);
}

/**
 * Load trait files
 */
$traits_dir = __DIR__ . '/Traits';
if (is_dir($traits_dir)) {
    qpm_load_directory_files($traits_dir);
}