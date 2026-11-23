<?php

/**
 * Orboni for JoomShopping.
 *
 * @copyright 2026 Orboni
 * @license   GNU General Public License version 2 or later; see LICENSE
 */
\defined('_JEXEC') or exit;

// The package's classes (Orboni\JoomShopping\…), one file each in this folder.
spl_autoload_register(static function (string $class): void {
    $prefix = 'Orboni\\JoomShopping\\';
    if (strncmp($class, $prefix, \strlen($prefix)) !== 0) {
        return;
    }
    $name = substr($class, \strlen($prefix));
    if (preg_match('/^[A-Za-z]+$/', $name) === 1 && is_file(__DIR__.'/'.$name.'.php')) {
        require_once __DIR__.'/'.$name.'.php';
    }
});
