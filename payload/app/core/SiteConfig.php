<?php
declare(strict_types=1);

final class SiteConfig
{
    public static function load(string $file): array
    {
        $config = require $file;
        if (!is_array($config)) {
            throw new RuntimeException('Site configuration is not an array.');
        }
        return $config;
    }

    public static function save(string $file, array $config): void
    {
        $tmp = $file . '.tmp';
        $backup = $file . '.bak';
        $content = "<?php\ndeclare(strict_types=1);\n\nreturn " . var_export($config, true) . ";\n";

        if (@file_put_contents($tmp, $content, LOCK_EX) === false) {
            throw new RuntimeException('Could not write temporary site configuration.');
        }

        try {
            $candidate = require $tmp;
        } catch (Throwable $e) {
            @unlink($tmp);
            throw new RuntimeException('Temporary site configuration could not be loaded: ' . $e->getMessage());
        }
        if (!is_array($candidate)) {
            @unlink($tmp);
            throw new RuntimeException('Temporary site configuration is invalid.');
        }

        if (is_file($file) && !@copy($file, $backup)) {
            @unlink($tmp);
            throw new RuntimeException('Could not create site configuration backup.');
        }

        if (is_file($file) && !@unlink($file)) {
            @unlink($tmp);
            throw new RuntimeException('Could not replace site configuration.');
        }
        if (!@rename($tmp, $file)) {
            if (is_file($backup)) @copy($backup, $file);
            @unlink($tmp);
            throw new RuntimeException('Could not install new site configuration.');
        }
    }
}
