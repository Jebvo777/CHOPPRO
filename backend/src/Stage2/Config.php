<?php
declare(strict_types=1);
namespace Choppro\Stage2;

final class Config
{
    public static function load(): array
    {
        date_default_timezone_set('UTC');
        $storage = defined('CHOPPRO_STORAGE_ROOT') ? CHOPPRO_STORAGE_ROOT : (getenv('CHOPPRO_STORAGE_ROOT') ?: dirname(__DIR__, 3).'/var');
        if (defined('CHOPPRO_STORAGE_MODE') && CHOPPRO_STORAGE_MODE === 'unavailable') {
            throw new Problem(503, 'STORAGE_UNAVAILABLE', 'PHP не может записать файлы приложения в служебное хранилище.');
        }
        if (!is_dir($storage)) @mkdir($storage, 0700, true);
        if (!is_dir($storage) || !is_writable($storage)) {
            throw new Problem(503, 'STORAGE_UNAVAILABLE', 'PHP не может записать файлы приложения в служебное хранилище.');
        }
        $hosted = defined('CHOPPRO_HOST_ROOT');
        $bundled = $hosted ? CHOPPRO_HOST_ROOT.'/.loader/site-config.php' : '';
        $private = $hosted ? CHOPPRO_HOST_ROOT.'/.private/site.php' : (getenv('CHOPPRO_PRIVATE_CONFIG') ?: '');
        $hasBundled = $bundled !== '' && is_file($bundled);
        $hasPrivate = $private !== '' && is_file($private);
        $site = $hasBundled && is_readable($bundled) ? require $bundled : [];
        if ($hasPrivate && is_readable($private)) {
            $site = array_replace_recursive($site, require $private);
        } elseif (!$site && ($hasBundled || $hasPrivate)) {
            throw new Problem(503, 'DATABASE_CONFIG_UNREADABLE', 'PHP не может прочитать закрытую конфигурацию подключения к MySQL.');
        }
        $keyPath = $storage.'/key';
        if (empty($site['key']) && !is_file($keyPath)) {
            $f = @fopen($keyPath, 'x');
            if ($f) { fwrite($f, bin2hex(random_bytes(32))); fclose($f); chmod($keyPath, 0600); }
        }
        return array_replace_recursive([
            'storage' => $storage,
            'key' => $site['key'] ?? trim((string)@file_get_contents($keyPath)),
            'demo' => getenv('CHOPPRO_DEMO') !== '0',
            'demo_login_prefill' => filter_var($site['demo'] ?? getenv('CHOPPRO_DEMO'), FILTER_VALIDATE_BOOLEAN),
            'database' => ['host' => getenv('DB_HOST') ?: 'localhost', 'port' => (int)(getenv('DB_PORT') ?: 3306), 'name' => getenv('DB_DATABASE') ?: getenv('DB_NAME') ?: 'system404_chopro', 'user' => getenv('DB_USERNAME') ?: getenv('DB_USER') ?: 'system404_chopro', 'password' => getenv('DB_PASSWORD') ?: ''],
            'scanner' => ['host' => getenv('CLAMAV_HOST') ?: '', 'port' => (int)(getenv('CLAMAV_PORT') ?: 3310)],
            'otp' => ['url' => getenv('OTP_PROVIDER_URL') ?: '', 'token' => getenv('OTP_PROVIDER_TOKEN') ?: ''],
            'base' => defined('CHOPPRO_HOST_BASE') ? CHOPPRO_HOST_BASE : '',
        ], $site);
    }
}
