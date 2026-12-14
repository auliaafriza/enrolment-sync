<?php

declare(strict_types=1);

// The application has no runtime dependencies, so it runs without `composer install`.
spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'EnrolmentSync\\')) {
        $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, strlen('EnrolmentSync\\'))) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});
