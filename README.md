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

$html = $cached->render('user.htm', array('name' => 'Tom'));            // data joins the key (cross-user isolation)
$html = $cached->renderWithKey('user.htm', $data, 'user:42');           // explicit page-key variant (extra grouping)
$cached->invalidate('user.htm');                                        // best-effort invalidation (see limitations)
```

## Caching key & invalidation

The cache key is a safe digest of:

| Dimension | Source | Effect |
|---|---|---|
| Template | `tplDir` + template name | base identity |
| Host | `$_SERVER['HTTP_HOST']` as a string, or `cli` when unset | shared-pool site/tenant isolation — different hosts never share an entry |
| Page key | `renderWithKey` argument (optional) | explicit grouping |
| View data | digest of `$data` | cross-user isolation — different data never shares an entry |
| Main template | `md5_file` content hash | any rewrite (incl. same-second / preserved `mtime`) invalidates |
| Dependency chain | `Zpte::getTemplateDepsSignature()` (v1.22.0) | rewriting an `extends`/`embed`/`component` target invalidates |
| Engine config | `Zpte::getCompileConfigSignature()` + decorator `engineConfig` + effective default escape & validation | config changes (auto_escape / sandbox / escape / validation) invalidate |

`render()`, `renderWithKey()`, and `invalidate()` all use this same centralized
key. Sites remain isolated by host even when they share a PSR-16 pool, template
paths, and identical view data; requests without `HTTP_HOST` use the `cli` host.

The effective default escape is the decorator's explicit `default_escape` config if
present, otherwise the currently-active global value (`setDefaultEscape()` /
`tpl_default_escape`). Any of the above changing orphans the old entry, so
explicit invalidation is normally unnecessary.

### Non-cacheable data & HTML

`render()` **disables caching** (renders through the engine and writes nothing) when:

- `$data` contains an object, `Closure`, or resource (cannot be hashed safely), or
- the rendered HTML contains an unclosed defer placeholder or an ESI signature
  include (a request-scoped signature would expire — same contract as the
  engine's component-cache guard).

### PSR-16 limitations

PSR-16 has no key-scan or tag API. `invalidate($template)` can only delete the
empty-data form of a template's key — it cannot enumerate data variants. Prefer
key-driven invalidation (rewrite the template/dependency/config) or a full pool
`clear()` (which also drops unrelated entries).

### Full-page vs component TTL boundary

This decorator caches the **full-page** render result under an optional `$ttl`
passed to the pool's `set()`. Inner **component** caches
(`<!--{component cache="60"}-->`) and fragment caches (`<!--{cache time="60"}-->`)
run inside the engine and are bridged separately by `FragmentStorePsr16` (below).
Their TTLs are independent of the page-level TTL: a page-level **hit** returns the
previously rendered HTML without invoking the engine, so inner components do not
run and their TTLs are irrelevant for that request; inner caches only re-evaluate
on a page-level miss.

## Boundary statement (architectural facts)

| Cache layer | PSR-16? | Reason |
|---|---|---|
| **Render-result cache** (this package) | ✅ | Pure HTML strings, any backend |
| Compiled-output cache (outCache) | ❌ never | Artifacts are PHP files; `include()` and opcache require real file paths |
| **Fragment cache (fragment)** | ✅ via `FragmentStorePsr16` | Engine v1.17.0 provides the `setFragmentCacheStore` three hooks; this package's adapter plugs in directly |

## Fragment cache integration

```php
use Zpte\Psr16\FragmentStorePsr16;

$frag = new FragmentStorePsr16($redisPool);   // any PSR-16 pool
Zpte::setFragmentCacheStore($frag->hooks());
```

Delegation store for the engine's v1.17.0 fragment cache — hits/writes all go through
PSR-16; the in-process memo is bypassed automatically in external-store mode (no file mtime).

## Tests

```bash
composer install   # path repo points to the local engine repo
php tests/DecoratorTest.php           # 49 cases (backfill / hit / mtime / same-mtime content hash / data & host isolation / non-cacheable data / deps / config / defer-ESI / invalidate / page keys / TTL)
php tests/FragmentStoreAdapterTest.php  # 14 cases (fragment + component cache read/write/expiry)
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

$html = $cached->render('user.htm', array('name' => 'Tom'));            // 数据参与键（跨用户隔离）
$html = $cached->renderWithKey('user.htm', $data, 'user:42');           // 显式页键变体（额外分组）
$cached->invalidate('user.htm');                                        // 尽力失效（见限制）
```

## 缓存键与失效

缓存键是以下维度的安全摘要：

| 维度 | 来源 | 作用 |
|---|---|---|
| 模板 | `tplDir` + 模板名 | 基础身份 |
| Host | `$_SERVER['HTTP_HOST']` 字符串，未设置时为 `cli` | 共享池站点/租户隔离——不同 Host 永不共享条目 |
| 页键 | `renderWithKey` 参数（可选） | 显式分组 |
| 视图数据 | `$data` 摘要 | 跨用户隔离——不同数据永不共享条目 |
| 主模板 | `md5_file` 内容哈希 | 任意改写（含同秒/保留 mtime）即失效 |
| 依赖链 | `Zpte::getTemplateDepsSignature()`（v1.22.0） | 改写 extends/embed/component 目标即失效 |
| 引擎配置 | `Zpte::getCompileConfigSignature()` + 装饰器 `engineConfig` + 有效默认转义与验证 | 配置变化（auto_escape/沙箱/转义/验证）即失效 |

`render()`、`renderWithKey()`、`invalidate()` 统一经过这一集中式缓存键。
即使多个站点共用 PSR-16 池、模板路径及完全相同的视图数据，也会按 Host
隔离；未设置 `HTTP_HOST` 的请求使用 `cli` 主机标识。

有效默认转义 = 装饰器显式 `default_escape` 配置优先，否则当前生效全局值
（`setDefaultEscape()` / `tpl_default_escape`）。以上任一维度变化都会使旧条目
孤儿化，正常失效无需显式调用。

### 不可缓存的数据与 HTML

`render()` 在以下情况**禁用缓存**（走引擎渲染、不写池）：

- `$data` 含对象、`Closure` 或资源（无法安全哈希）；
- 渲染结果含未闭合 defer 占位或 ESI 签名 include（请求级签名会过期——
  与引擎组件缓存守卫同契约）。

### PSR-16 限制

PSR-16 无键扫描/标签 API。`invalidate($template)` 只能删除「空数据」形态的
单键，无法穷举数据变体键。优先用键驱动失效（改写模板/依赖/配置），或全量
`clear()`（会连带清掉无关条目）。

### 外层整页缓存与内层组件 TTL 边界

本装饰器以可选 `$ttl` 缓存**整页**渲染结果（传给池的 `set()`）。内层**组件**缓存
（`<!--{component cache="60"}-->`）与片段缓存（`<!--{cache time="60"}-->`）
在引擎内部运行，由 `FragmentStorePsr16`（见下）单独桥接。二者 TTL 与整页 TTL
相互独立：整页**命中**直接返回先前渲染的 HTML、不调用引擎，故内层组件不执行、
其 TTL 对本次请求无关；内层缓存仅在整页未命中时重新求值。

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
Zpte::setFragmentCacheStore($frag->hooks());
```

引擎 v1.17.0 的片段缓存存储委托——命中/写入全部走 PSR-16；
进程内 memo 在外部存储模式下自动旁路（文件 mtime 缺失）。

## 测试

```bash
composer install   # path repo 指向本地引擎仓
php tests/DecoratorTest.php           # 49 例（回填/命中/mtime/同 mtime 内容哈希/数据与 Host 隔离/不可缓存数据/依赖/配置/defer-ESI/invalidate/页键/TTL）
php tests/FragmentStoreAdapterTest.php  # 14 例（片段 + 组件缓存读写/过期）
```
