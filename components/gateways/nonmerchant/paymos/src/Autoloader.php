<?php

declare(strict_types=1);

namespace PaymosBlesta;

final class Autoloader
{
    /** @var bool */
    private static $registered = false;

    public static function register(): void
    {
        if (self::$registered) {
            return;
        }

        self::$registered = true;

        spl_autoload_register(static function (string $class): void {
            $pluginPrefix = 'PaymosBlesta\\';
            if (strncmp($class, $pluginPrefix, strlen($pluginPrefix)) === 0) {
                $relative = substr($class, strlen($pluginPrefix));
                $path = __DIR__ . '/' . str_replace('\\', '/', $relative) . '.php';
                if (is_file($path)) {
                    require_once $path;
                }
                return;
            }

            $sdkPrefix = 'Paymos\\';
            if (strncmp($class, $sdkPrefix, strlen($sdkPrefix)) !== 0) {
                return;
            }

            $relative = str_replace('\\', '/', substr($class, strlen($sdkPrefix))) . '.php';

            foreach (self::resolveSdkRoots() as $root) {
                $candidate = $root . '/' . $relative;
                if (is_file($candidate)) {
                    require_once $candidate;
                    return;
                }
            }
        });
    }

    /**
     * Resolve PHP SDK source directories.
     * When the production bundled vendor directory exists, NEVER consult PAYMOS_SDK_SRC
     * or probe parent directories above the installation root.
     *
     * @return array<int, string>
     */
    public static function resolveSdkRoots(?string $gatewayDir = null): array
    {
        $baseDir = $gatewayDir !== null ? rtrim($gatewayDir, '/\\') : dirname(__DIR__);
        $bundledRoot = $baseDir . '/vendor/paymos/php-sdk/src';
        if (is_dir($bundledRoot)) {
            return array($bundledRoot);
        }

        $roots = array();
        $envSdkSrc = getenv('PAYMOS_SDK_SRC');
        if (is_string($envSdkSrc) && trim($envSdkSrc) !== '') {
            $envBase = rtrim(trim($envSdkSrc), '/\\');
            $roots[] = $envBase;
            $roots[] = $envBase . '/src';
        }

        $roots[] = dirname($baseDir, 5) . '/php-sdk/src';

        return $roots;
    }
}
