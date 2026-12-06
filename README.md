English | [中文](#zpte-cache-psr-16中文版)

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

---

[English](#zpte-cache-psr-16) | 中文

# ZPTE Cache PSR-16（中文版）

[Zandy PHP Template Engine](https://zpte.dev)（ZPTE）渲染缓存的 PSR-16 装饰器：池命中直接返回（绕过引擎），未命中引擎渲染并回填。接入任意 PSR-16 实现（APCu / Redis / Memcached 池）。

## 用法

```php
use Zpte\Psr16\ZpteHtmlCacheDecorator;

$cached = new ZpteHtmlCacheDecorator(
    $redisPool,   // 任意 PSR-16 池（APCu / Redis / Memcached）
    '/path/to/templates',
    '/path/to/cache',
    array('default_escape' => 'html')   // 引擎配置（未命中渲染时应用）
);

$html = $cached->render('user.htm', array('name' => 'Tom'));            // 模板级缓存
$html = $cached->renderWithKey('user.htm', $data, 'user:42');           // 页键变体（数据参与键）
$cached->invalidate('user.htm');                                        // 显式失效
```

## 失效语义

池条目内嵌模板 `filemtime`——模板改写即失效重渲染（装饰器内定向
`clearstatcache`，长驻 worker 安全）。数据变化走 `renderWithKey` 页键
形态（数据 hash 参与键）。PSR-16 无键扫描接口：页键变体的显式失效
依赖 mtime 兜底。

## 边界声明（架构事实）

| 缓存层 | 可否 PSR-16 | 原因 |
|---|---|---|
| **渲染结果缓存**（本包） | ✅ | 纯 HTML 字符串，任意后端 |
| 编译产物缓存（outCache） | ❌ 永不 | 产物是 PHP 文件，`include()` 与 opcache 要求真实文件路径 |
| **片段缓存（fragment）** | ✅ 通过 `FragmentStorePsr16` | v1.17.0 引擎提供 `setFragmentCacheStore` 三钩子；本包适配器直接接入 |


## 片段缓存（fragment）接入

```php
use Zpte\Psr16\FragmentStorePsr16;

$frag = new FragmentStorePsr16($redisPool);   // 任意 PSR-16 池
Zandy_Template::setFragmentCacheStore($frag->hooks());
```

引擎 v1.17.0 的片段缓存存储委托——命中/写入全部走 PSR-16；
进程内 memo 在外部存储模式下自动旁路（文件 mtime 缺失）。

## 测试

```bash
composer install   # path repo 指向本地引擎仓
php tests/DecoratorTest.php   # 10 例（回填/命中/mtime 失效/转义透传/页键/TTL）
```
