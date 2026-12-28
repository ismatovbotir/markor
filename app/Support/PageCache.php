<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;

/**
 * Cached public pages (home page): the rendered HTML per language, kept for 6 hours.
 *  - only for visitors who are not logged in (logged-in users see their own header);
 *  - the per-visitor CSRF token is cut out before storing and put back on every request,
 *    so forms on the cached page (order requests) keep working;
 *  - any change of settings, SEO texts, Marketplace items or label templates clears it at once
 *    (bump()), so an edit never waits 6 hours;
 *  - a changed verification / analytics code in .env starts a new cache key too;
 *  - a deploy that changes the page templates, translations or built CSS starts a new cache key (codeVersion()).
 */
class PageCache
{
    public const TTL_HOURS = 6;
    private const TOKEN = '__MARKOR_CSRF__';

    public static function enabled(): bool
    {
        // tests opt in explicitly, so other tests always see a freshly rendered page
        return !auth()->check() && (!app()->runningUnitTests() || config('cache.pages_in_tests', false));
    }

    /** @param \Closure(): string $render */
    public static function remember(string $page, \Closure $render): array
    {
        // the scheme is in the key: a page rendered for an http request must never be served on https (blocked CSS/JS)
        $key = 'page.' . $page . '.' . app()->getLocale() . '.' . request()->getScheme() . '.v' . self::version() . '.' . self::codeVersion()
            . '.' . substr(md5(json_encode(config('seo.codes'))), 0, 8);
        $hit = Cache::has($key);
        $html = $hit ? Cache::get($key) : null;

        if ($html === null) {
            $html = str_replace(csrf_token(), self::TOKEN, $render());
            Cache::put($key, $html, now()->addHours(self::TTL_HOURS));
        }

        return [str_replace(self::TOKEN, csrf_token(), $html), $hit];
    }

    /** Forget every cached page (new version number = old entries are never read again and expire). */
    public static function bump(): void
    {
        Cache::forever('page.version', self::version() + 1);
    }

    /** Newest modification time of the files the cached pages are built from (views, translations, CSS manifest). */
    private static function codeVersion(): int
    {
        $files = array_merge(
            [resource_path('views/home.blade.php'), public_path('build/manifest.json')],
            glob(resource_path('views/partials/*.blade.php')) ?: [],
            glob(lang_path('*.json')) ?: [],
        );

        return max(array_map(fn ($f) => is_file($f) ? filemtime($f) : 0, $files));
    }

    private static function version(): int
    {
        return (int) Cache::get('page.version', 1);
    }
}
