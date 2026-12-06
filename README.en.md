# ZPTE Cache PSR-16

A PSR-16 decorator for the render cache of [Zandy PHP Template Engine](https://zpte.dev) (ZPTE): pool hits return directly (bypassing the engine); on a miss the engine renders and the result is backfilled. Plugs into any PSR-16 implementation (APCu / Redis / Memcached pools).

## Usage

```php
use Zpte\Psr16\ZpteHtmlCacheDecorator;

$cached = new ZpteHtmlCacheDecorator(
    $redisPool,   // any PSR-16 pool (APCu / Redis / Memcached)
    '/path/to/templates',
    '/path/to/cache',
    array('default_escape' => 'html')   // engine config (applied on miss-render)
);

$html = $cached->render('user.htm', array('name' => 'Tom'));            // template-level cache
$html = $cached->renderWithKey('user.htm', $data, 'user:42');           // page-key variant (data joins the key)
$cached->invalidate('user.htm');                                        // explicit invalidation
```

## Invalidation semantics

Pool entries embed the template `filemtime` — rewriting a template invalidates it and
triggers a re-render (the decorator issues targeted `clearstatcache` internally, safe for
long-running workers). Data changes go through the `renderWithKey` page-key form (the
data hash participates in the key). PSR-16 has no key-scan API: explicit invalidation of
page-key variants relies on the mtime fallback.

## Boundary statement (architectural facts)

| Cache layer | PSR-16? | Reason |
|---|---|---|
| **Render-result cache** (this package) | ✅ | Pure HTML strings, any backend |
| Compiled-output cache (outCache) | ❌ never | Artifacts are PHP files; `include()` and opcache require real file paths |
| **Fragment cache (fragment)** | ✅ via `FragmentStorePsr16` | Engine v1.17.0 provides the `setFragmentCacheStore` three hooks; this package's adapter plugs in directly


## Fragment cache integration

```php
use Zpte\Psr16\FragmentStorePsr16;

$frag = new FragmentStorePsr16($redisPool);   // any PSR-16 pool
Zandy_Template::setFragmentCacheStore($frag->hooks());
```

Delegation store for the engine's v1.17.0 fragment cache — hits/writes all go through
PSR-16; the in-process memo is bypassed automatically in external-store mode (no file mtime).

## Tests

```bash
composer install   # path repo points to the local engine repo
php tests/DecoratorTest.php   # 10 cases (backfill / hit / mtime invalidation / escape passthrough / page keys / TTL)
```
