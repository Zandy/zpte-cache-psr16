<?php

/**
 * PSR-16 装饰器测试：ArrayCache 测试替身（实现 CacheInterface，含命中/写入计数）
 * 覆盖：池未命中渲染回填 / 池命中绕过引擎 / 模板 mtime 失效 / 同 mtime 内容哈希
 * 失效 / 跨用户数据隔离 / 对象·Closure·资源禁用缓存 / 依赖链签名失效 / 引擎配置
 * 签名分键（同池转义隔离 + 全局切换失效 + 编译配置维度）/ default_escape 透传 /
 * invalidate 空数据键删除·非空变体保留 / 页键变体 / TTL / defer·ESI 不固化 /
 * 同池同模板同数据的 Host 隔离与回访命中
 */
require __DIR__ . '/../vendor/autoload.php';

use Psr\SimpleCache\CacheInterface;

class ArrayCache implements CacheInterface
{
    public $store = array();
    public $hits = 0;
    public $misses = 0;
    public $writes = 0;
    public function get(string $key, mixed $default = null): mixed { if (array_key_exists($key, $this->store)) { $this->hits++; return $this->store[$key]; } $this->misses++; return $default; }
    public function set(string $key, mixed $value, \DateInterval|int|null $ttl = null): bool { $this->store[$key] = $value; $this->writes++; return true; }
    public function delete(string $key): bool { unset($this->store[$key]); return true; }
    public function clear(): bool { $this->store = array(); return true; }
    public function getMultiple(iterable $keys, mixed $default = null): iterable { $o = array(); foreach ($keys as $k) { $o[$k] = $this->get($k, $default); } return $o; }
    public function setMultiple(Traversable|array $values, \DateInterval|int|null $ttl = null): bool { foreach ($values as $k => $v) { $this->set($k, $v, $ttl); } return true; }
    public function deleteMultiple(iterable $keys): bool { foreach ($keys as $k) { $this->delete($k); } return true; }
    public function has(string $key): bool { return array_key_exists($key, $this->store); }
}

$pass = 0;
$fail = 0;
function t($cond, $msg)
{
    global $pass, $fail;
    echo ($cond ? '✓ ' : '✗ FAIL: ') . $msg . "\n";
    $cond ? $pass++ : $fail++;
}
function resetEscape()
{
    Zpte::setDefaultEscape('');
    Zpte::clearSiteConfValue('tpl_default_escape');
}

$root = sys_get_temp_dir() . '/zte_p16_' . uniqid() . '/';
$viewDir = $root . 'tpl';
$cacheDir = $root . 'cache';
mkdir($viewDir, 0777, true);
mkdir($cacheDir, 0777, true);
file_put_contents($viewDir . '/user.htm', '<p>你好 {$name}</p>');

$pool = new ArrayCache();
$decorator = new Zpte\Psr16\ZpteHtmlCacheDecorator($pool, $viewDir, $cacheDir, array('default_escape' => 'html'));

/* 1. 首次渲染：池 miss → 引擎 → 回填 */
$html1 = $decorator->render('user.htm', array('name' => 'Tom'));
t(strpos($html1, 'Tom') !== false, '首次渲染正确');
t($pool->misses === 1 && $pool->writes === 1 && count($pool->store) === 1, '池 miss 后回填 1 条');

/* 2. 二次渲染：池 hit 绕过引擎（同数据命中，零写入） */
$html2 = $decorator->render('user.htm', array('name' => 'Tom'));
t($html1 === $html2, '二次渲染结果一致');
t($pool->hits === 1 && $pool->writes === 1, '池命中发生且零新写入');

/* 3. 模板 mtime 失效 */
file_put_contents($viewDir . '/user.htm', '<p>你好 {$name}</p><!--V2-->');
clearstatcache();
touch($viewDir . '/user.htm', time() - 100);
$html3 = $decorator->render('user.htm', array('name' => 'Tom'));
t(strpos($html3, 'V2') !== false, '模板改写后失效重渲染（新内容可见——行为契约）');

/* 4. 跨用户数据隔离：不同数据分键，互不串扰（数据摘要入键） */
$hA = $decorator->render('user.htm', array('name' => '甲'));
$hB = $decorator->render('user.htm', array('name' => '乙'));
t(strpos($hA, '甲') !== false && strpos($hB, '乙') !== false, '不同数据各自渲染正确');
t(strpos($hA, '乙') === false && strpos($hB, '甲') === false, '不同数据互不串扰（无跨用户泄漏）');
$hA2 = $decorator->render('user.htm', array('name' => '甲'));
t($hA === $hA2, '同数据二次渲染命中（数据摘要入键稳定）');

/* 5. 对象/Closure/资源：禁用缓存（直接渲染回退，不写池）——用全新模板名，
 * 避免与前面共享旧键导致的「命中」掩盖「禁用」语义 */
file_put_contents($viewDir . '/obj.htm', '<p>你好 {$name}</p>');
$before = count($pool->store);
$hObj = $decorator->render('obj.htm', array('name' => 'Tom', 'meta' => new stdClass()));
t(strpos($hObj, 'Tom') !== false, '含对象数据仍正确渲染（回退路径）');
t(count($pool->store) === $before, '含对象数据不写池（禁用缓存）');

$hClos = $decorator->render('obj.htm', array('name' => 'Tom', 'fn' => function () { return 1; }));
t(strpos($hClos, 'Tom') !== false && count($pool->store) === $before, '含 Closure 数据不写池');

$res = fopen('php://memory', 'r');
$hRes = $decorator->render('obj.htm', array('name' => 'Tom', 'r' => $res));
fclose($res);
t(strpos($hRes, 'Tom') !== false && count($pool->store) === $before, '含资源数据不写池');

/* 6. 依赖链签名失效：改依赖模板（主模板 mtime 不变）→ 失效重渲染 */
file_put_contents($viewDir . '/dep.htm', '<em>V1</em>');
file_put_contents($viewDir . '/main.htm', 'M<!--{embed name="dep.htm"}--><!--{/embed}-->');
$hMain1 = $decorator->render('main.htm', array());
t(strpos($hMain1, 'V1') !== false, '依赖首次渲染正确');
file_put_contents($viewDir . '/dep.htm', '<em>V22</em>');
touch($viewDir . '/dep.htm', time() - 100);
clearstatcache();
$hMain2 = $decorator->render('main.htm', array());
t(strpos($hMain2, 'V22') !== false, '依赖改写后失效重渲染（依赖链签名入键）');

/* 7. 引擎配置签名分键（同池）：显式配置临时应用 + finally 恢复，不污染宿主全局状态 */
file_put_contents($viewDir . '/esc.htm', '<p>{$name}</p>');
$poolCfg = new ArrayCache();
$decEsc = new Zpte\Psr16\ZpteHtmlCacheDecorator($poolCfg, $viewDir, $cacheDir, array('default_escape' => 'html'));
$decNoEsc = new Zpte\Psr16\ZpteHtmlCacheDecorator($poolCfg, $viewDir, $cacheDir, array());

// ② 显式 html 装饰器 A：输出转义，结束后全局状态恢复（不污染）
$hEsc = $decEsc->render('esc.htm', array('name' => '<b>X</b>'));
t(strpos($hEsc, '&lt;b&gt;') !== false, '显式 default_escape=html 输出转义');
t(Zpte::getDefaultEscape() === '' && Zpte::siteConfValue('tpl_default_escape', null) === null,
   '显式配置渲染结束后全局转义状态已恢复（不污染）');

// 无配置装饰器 B：继承宿主当前（空）状态 → 未转义，且与 A 缓存隔离
$hRaw = $decNoEsc->render('esc.htm', array('name' => '<b>X</b>'));
t(strpos($hRaw, '<b>X</b>') !== false, '显式 html 装饰器后无配置装饰器输出未转义（不受污染）');
t(count($poolCfg->store) === 2, '同池内不同转义配置分键（2 条，互不串扰）');

// ① 宿主 siteConf tpl_default_escape=html 预热 → 改回 '' → 失效且未转义，siteConf 不被恢复
Zpte::setSiteConfValue('tpl_default_escape', 'html');
$hTde1 = $decNoEsc->render('esc.htm', array('name' => '<b>X</b>'));
t(strpos($hTde1, '&lt;b&gt;') !== false, '宿主 tpl_default_escape=html 下无配置装饰器转义输出');

$writesBeforeTde = $poolCfg->writes;
Zpte::setSiteConfValue('tpl_default_escape', '');
$hTde2 = $decNoEsc->render('esc.htm', array('name' => '<b>X</b>'));
t(strpos($hTde2, '<b>X</b>') !== false, '宿主改回空后失效重渲染（未转义）');
t($poolCfg->writes === $writesBeforeTde + 1, 'tpl_default_escape 改空触发新键写入（+1，未误命中旧条目）');
t(Zpte::siteConfValue('tpl_default_escape', null) === '', 'siteConf 未被装饰器恢复为 html（仍为空）');

Zpte::clearSiteConfValue('tpl_default_escape');

// ③ 无配置装饰器继承宿主静态转义：空转义预热 → setDefaultEscape('html') → 失效且转义，状态恢复
Zpte::setDefaultEscape('');
$poolCfg3 = new ArrayCache();
$decNoEsc3 = new Zpte\Psr16\ZpteHtmlCacheDecorator($poolCfg3, $viewDir, $cacheDir, array());
$hPre = $decNoEsc3->render('esc.htm', array('name' => '<b>X</b>'));
t(strpos($hPre, '<b>X</b>') !== false, '空转义预热渲染未转义');

Zpte::setDefaultEscape('html');
$writes3 = $poolCfg3->writes;
$hPost = $decNoEsc3->render('esc.htm', array('name' => '<b>X</b>'));
t(strpos($hPost, '&lt;b&gt;') !== false, 'setDefaultEscape(html) 后失效重渲染转义');
t($poolCfg3->writes === $writes3 + 1, 'setDefaultEscape 切换触发新键写入（+1）');
t(Zpte::getDefaultEscape() === 'html' && Zpte::siteConfValue('tpl_default_escape', null) === null,
   '渲染结束后静态值保留 html、siteConf 恢复未设（不污染）');
Zpte::setDefaultEscape('');

/* 8. 默认转义透传（renderWithKey） */
$html4 = $decorator->renderWithKey('user.htm', array('name' => '<b>X</b>'), 'escape-check');
t(strpos($html4, '&lt;b&gt;') !== false, 'default_escape 配置透传（转义形态）');

/* 9. invalidate 语义：仅删空数据键，非空数据变体保留 */
file_put_contents($viewDir . '/inv.htm', '<p>静态</p>');
$poolInv = new ArrayCache();
$decInv = new Zpte\Psr16\ZpteHtmlCacheDecorator($poolInv, $viewDir, $cacheDir, array());
$decInv->render('inv.htm', array());
$decInv->render('inv.htm', array());
t($poolInv->hits === 1, 'invalidate 前空数据二次渲染命中');
$decInv->render('inv.htm', array('name' => 'Z'));
t(count($poolInv->store) === 2, '池内 2 条（空数据 + 非空数据变体）');

$decInv->invalidate('inv.htm');
t(count($poolInv->store) === 1, 'invalidate 删除 1 条（空数据键）');
$hitsBefore = $poolInv->hits;
$hInv2 = $decInv->render('inv.htm', array('name' => 'Z'));
t(strpos($hInv2, '静态') !== false && $poolInv->hits === $hitsBefore + 1, 'invalidate 后非空数据变体仍命中（保留）');

/* 10. 页键变体：同模板不同页键独立缓存 */
$hUser1 = $decorator->renderWithKey('user.htm', array('name' => '甲'), 'user:1');
$hUser2 = $decorator->renderWithKey('user.htm', array('name' => '乙'), 'user:2');
t(strpos($hUser1, '甲') !== false && strpos($hUser2, '乙') !== false, '页键变体独立缓存');

/* 11. TTL 透传形态（ArrayCache 不实现过期——只验调用不炸 + 条目存在） */
$d2 = new Zpte\Psr16\ZpteHtmlCacheDecorator($pool, $viewDir, $cacheDir, array(), 60);
t($d2->render('user.htm', array('name' => 'T')) !== '', 'TTL 形态调用安全');

/* 12. 同秒/保留 mtime 改写：主模板内容哈希入键，即使 mtime 不变也失效 */
file_put_contents($viewDir . '/same.htm', '<p>v1 {$name}</p>');
$hS1 = $decorator->render('same.htm', array('name' => 'T'));
t(strpos($hS1, 'v1') !== false, '同 mtime 改写前首次渲染');
$mtimeSame = filemtime($viewDir . '/same.htm');
file_put_contents($viewDir . '/same.htm', '<p>v2 {$name}</p>');
touch($viewDir . '/same.htm', $mtimeSame); // 恢复原 mtime（同秒改写）
clearstatcache();
$hS2 = $decorator->render('same.htm', array('name' => 'T'));
t(strpos($hS2, 'v2') !== false, '同 mtime 改写仍失效重渲染（内容哈希入键）');

/* 13. 编译配置维度入键：setSiteConfValue 改 auto_escape/tpl_sandbox → 键变化重渲染 */
file_put_contents($viewDir . '/conf.htm', '<p>{$name}</p>');
$poolConf = new ArrayCache();
$decConf = new Zpte\Psr16\ZpteHtmlCacheDecorator($poolConf, $viewDir, $cacheDir, array());
resetEscape();
Zpte::setSiteConfValue('auto_escape', false);
$hConf1 = $decConf->render('conf.htm', array('name' => '<b>X</b>'));
t(strpos($hConf1, '<b>X</b>') !== false, 'auto_escape 关：原始输出');
$writesBefore = $poolConf->writes;
Zpte::setSiteConfValue('auto_escape', true);
$hConf2 = $decConf->render('conf.htm', array('name' => '<b>X</b>'));
t(strpos($hConf2, '<b>X</b>') === false, 'auto_escape 开：转义输出（配置签名失效）');
t($poolConf->writes === $writesBefore + 1, 'auto_escape 切换触发重渲染（新键写入）');

$writesBefore2 = $poolConf->writes;
Zpte::setSiteConfValue('tpl_sandbox', true);
$decConf->render('conf.htm', array('name' => 'X'));
t($poolConf->writes === $writesBefore2 + 1, 'tpl_sandbox 切换触发重渲染（新键写入）');
Zpte::setSiteConfValue('auto_escape', false);
Zpte::setSiteConfValue('tpl_sandbox', false);

/* 14. defer/ESI 不固化：含未闭合 defer 占位或 ESI 签名 include 的 HTML 不写池
 * （字面契约测试：用与引擎 zpte_defer_cache_guard_check 同形态的字面标记验证
 * 装饰器 isCacheableHtml 的检测逻辑，非真实流式 defer 管线——后者由引擎测试覆盖） */
file_put_contents($viewDir . '/defer_c.htm', 'A<!--zpte-defer:d1-->B');
$before = count($pool->store);
$hDeferC = $decorator->render('defer_c.htm', array());
t(strpos($hDeferC, '<!--zpte-defer:d1-->') !== false, '未闭合 defer 注释占位输出正常');
t(count($pool->store) === $before, '含未闭合 defer 注释占位不写池');

file_put_contents($viewDir . '/defer_d.htm', 'A<div id="zpte-defer-d1"></div>B');
$before = count($pool->store);
$hDeferD = $decorator->render('defer_d.htm', array());
t(strpos($hDeferD, '<div id="zpte-defer-') !== false, 'script 模式 div 占位输出正常');
t(count($pool->store) === $before, '含 script 模式 div 占位不写池');

$sig = str_repeat('a', 64);
file_put_contents($viewDir . '/esi.htm', '<!--esi:include src="https://x/p?sig=' . $sig . '&tpl=a" -->');
$before = count($pool->store);
$hEsi = $decorator->render('esi.htm', array());
t(strpos($hEsi, 'esi:include') !== false, 'ESI include 输出正常');
t(count($pool->store) === $before, '含 ESI 签名 include 的 HTML 不写池（不固化）');

/* 15. Host 隔离：同池、同模板、同数据按 A → B → A 访问，不得跨站点命中 */
file_put_contents($viewDir . '/host.htm', '{$_SERVER["HTTP_HOST"]}');
$poolHost = new ArrayCache();
$decHost = new Zpte\Psr16\ZpteHtmlCacheDecorator($poolHost, $viewDir, $cacheDir, array('default_escape' => 'html'));
$hadHttpHost = array_key_exists('HTTP_HOST', $_SERVER);
$originalHttpHost = $hadHttpHost ? $_SERVER['HTTP_HOST'] : null;
try {
    $_SERVER['HTTP_HOST'] = 'tenant-a.example';
    $hostA1 = $decHost->render('host.htm', array('name' => 'shared'));
    $_SERVER['HTTP_HOST'] = 'tenant-b.example';
    $hostB = $decHost->render('host.htm', array('name' => 'shared'));
    t(trim($hostA1) === 'tenant-a.example' && trim($hostB) === 'tenant-b.example',
       '同池同模板同数据下不同 Host 各自输出（无跨站点串扰）');
    t(count($poolHost->store) === 2 && $poolHost->writes === 2,
       '不同 Host 在共享池中形成独立条目（2 条）');

    $_SERVER['HTTP_HOST'] = 'tenant-a.example';
    $hitsBeforeHostA2 = $poolHost->hits;
    $writesBeforeHostA2 = $poolHost->writes;
    $hostA2 = $decHost->render('host.htm', array('name' => 'shared'));
    t($hostA2 === $hostA1 && trim($hostA2) === 'tenant-a.example',
       '再次访问 Host A 返回自己的缓存内容而非 Host B');
    t($poolHost->hits === $hitsBeforeHostA2 + 1 && $poolHost->writes === $writesBeforeHostA2,
       '再次访问 Host A 命中自身条目（零新写入）');
} finally {
    if ($hadHttpHost) {
        $_SERVER['HTTP_HOST'] = $originalHttpHost;
    } else {
        unset($_SERVER['HTTP_HOST']);
    }
}

/* 16. composer.json 引擎约束：依赖链与编译配置签名 API 自 1.22.0 起提供，禁止降级回退 */
$composerJson = json_decode(file_get_contents(dirname(__DIR__) . '/composer.json'), true);
$engineReq = isset($composerJson['require']['zandy/php-template-engine'])
    ? $composerJson['require']['zandy/php-template-engine'] : '';
t(strpos($engineReq, '^1.22.0') !== false,
   'composer.json 引擎约束收紧至 ^1.22.0（实际: ' . $engineReq . '）');

echo "\n通过: $pass / 失败: $fail\n";
exit($fail === 0 ? 0 : 1);
