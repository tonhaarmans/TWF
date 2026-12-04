<?php
declare(strict_types=1);

/**
 * Resolves page metadata in three layers:
 *   1. explicit Note metadata
 *   2. values derived from TheBrain
 *   3. site defaults
 *
 * The resolver is deliberately content-source agnostic so WOW (HTML mode)
 * and Generic Publisher sites (Note mode) can share it.
 */
final class MetadataResolver
{
    public function __construct(private array $site = []) {}

    public function resolve(array $thought, array $explicit, ?string $derivedUrl = null, bool $hasContent = true): array
    {
        $name = trim((string)($thought['Name'] ?? ''));
        $defaults = (array)($this->site['page_defaults'] ?? []);

        $home = $this->boolValue($explicit['home'] ?? false, false);
        $title = $this->stringValue($explicit['title'] ?? null, $name !== '' ? $name : (string)($defaults['title'] ?? 'Untitled'));
        $type = $this->stringValue($explicit['type'] ?? null, (string)($defaults['type'] ?? 'page'));

        $url = isset($explicit['url']) && trim((string)$explicit['url']) !== ''
            ? (string)$explicit['url']
            : ($home ? '/' : ($derivedUrl ?? '/'));

        $publishedDefault = array_key_exists('published', $defaults)
            ? $this->boolValue($defaults['published'], $hasContent)
            : $hasContent;
        $published = array_key_exists('published', $explicit)
            ? $this->boolValue($explicit['published'], $publishedDefault)
            : $publishedDefault;

        return array_replace($defaults, [
            'title' => $title,
            'type' => $type,
            'url' => $this->normaliseUrl($url),
            'summary' => $this->stringValue($explicit['summary'] ?? null, (string)($defaults['summary'] ?? '')),
            'order' => $this->orderValue($explicit['order'] ?? ($defaults['order'] ?? null)),
            'published-date' => $this->dateValue($explicit['published-date'] ?? ($defaults['published-date'] ?? null)),
            'updated' => $this->dateValue($explicit['updated'] ?? ($defaults['updated'] ?? null)),
            'published' => $published,
            'home' => $home || $this->normaliseUrl($url) === '/',
        ], $explicit, [
            // Normalise values that explicit metadata may have overridden.
            'url' => $this->normaliseUrl($url),
            'published' => $published,
            'home' => $home || $this->normaliseUrl($url) === '/',
        ]);
    }

    /**
     * Optional editorial date metadata.
     * BWP deliberately does not derive these values from filesystem timestamps:
     * the author is the authority for publication/update dates.
     */
    private function dateValue(mixed $value): ?string
    {
        if ($value === null) return null;
        $value = trim((string)$value);
        if ($value === '') return null;

        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        $errors = DateTimeImmutable::getLastErrors();
        if ($date === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            return null;
        }
        return $date->format('Y-m-d') === $value ? $value : null;
    }

    private function orderValue(mixed $value): ?float
    {
        if ($value === null || trim((string)$value) === '') return null;
        return is_numeric($value) ? (float)$value : null;
    }

    private function stringValue(mixed $value, string $fallback): string
    {
        if ($value === null) return $fallback;
        $value = trim((string)$value);
        return $value === '' ? $fallback : $value;
    }

    private function boolValue(mixed $value, bool $fallback): bool
    {
        if (is_bool($value)) return $value;
        if (is_int($value)) return $value !== 0;
        $parsed = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        return $parsed ?? $fallback;
    }

    private function normaliseUrl(string $url): string
    {
        $url = '/' . trim($url, '/');
        return $url === '/' ? '/' : $url . '/';
    }
}
