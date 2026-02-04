<?php
/**
 * Lightweight validation helper.
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Services;

class ValidationService {
    public function sanitize_text(string $value): string {
        return sanitize_text_field($value);
    }
}
