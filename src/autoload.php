<?php

declare(strict_types=1);

spl_autoload_register(static function (string $class): void {
    $prefix = 'Sync\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    if (str_starts_with($relative, 'Import\\')) {
        $relative = 'Imports\\' . substr($relative, strlen('Import\\'));
    }
    $file = __DIR__ . '/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($file)) {
        require $file;
    }
});