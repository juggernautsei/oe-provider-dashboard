<?php

declare(strict_types=1);

$autoload = dirname(__DIR__) . '/vendor/autoload.php';
if (is_readable($autoload)) {
    require_once $autoload;
    return;
}

// Fallback PSR-4 loader when module vendor/ is not installed
spl_autoload_register(static function (string $class): void {
    $prefix = 'Juggernaut\\ProviderDashboard\\Module\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = str_replace('\\', '/', substr($class, strlen($prefix)));
    $file = dirname(__DIR__) . '/src/' . $relative . '.php';
    if (is_readable($file)) {
        require_once $file;
    }
});

// Tests namespace
spl_autoload_register(static function (string $class): void {
    $prefix = 'Juggernaut\\ProviderDashboard\\Module\\Tests\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = str_replace('\\', '/', substr($class, strlen($prefix)));
    $file = dirname(__DIR__) . '/tests/' . $relative . '.php';
    if (is_readable($file)) {
        require_once $file;
    }
});
