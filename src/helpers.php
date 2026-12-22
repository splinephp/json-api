<?php

declare(strict_types = 1);

/**
 * @author    Taylor Otwell <taylor@laravel.com>
 * @author    Maarten Thiebou
 *
 * @see       https://github.com/illuminate/support
 *
 * @copyright Taylor Otwell
 * @copyright SplinePhp
 * @license   https://opensource.org/licenses/MIT
 */

if (!function_exists('class_basename')) {
    function class_basename(object|string $class): string
    {
        $class = is_object($class) ? get_class($class) : $class;

        return basename(str_replace('\\', '/', $class));
    }
}
