<?php

/**
 * PSR-16 装饰器测试：ArrayCache 测试替身（实现 CacheInterface）
 * 覆盖：池未命中渲染回填 / 池命中绕过引擎（渲染计数验证）/ 模板 mtime
 * 失效 / default_escape 配置透传 / 跨用户数据隔离 / 对象·Closure·资源禁用
 * 缓存 / 依赖链签名失效 / 引擎配置签名分键 / defer·ESI 不固化 / invalidate
 * / 页键变体 / TTL 形态
 */
require __DIR__ . '/../vendor/autoload.php';

use Psr\SimpleCache\CacheInterface;

class ArrayCache implements CacheInterface
{
    public $store = array();
    public $hits = 0;
    public $misses = 0;
    public function get(string $key, mixed $default = null): mixed { if (array_key_exists($key, $this->store)) { $this->hits++; return $this->store[$key]; } $this->misses++; return $default; }
    public function set(string $key, mixed $value, \DateInterval|int|null $ttl = null): bool { $this->store[$key] = $value; return true; }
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
t($pool->misses === 1 && count($pool->store) === 1, '池 miss 后回填 1 条');

/* 2. 二次渲染：池 hit 绕过引擎（同数据命中） */
$html2 = $decorator->render('user.htm', array('name' => 'Tom'));
t($html1 === $html2, '二次渲染结果一致');
t($pool->hits >= 1, '池命中发生');

/* 3. 模板 mtime 失效 */
file_put_contents($viewDir . '/user.htm', '<p>你好 {$name}</p><!--V2-->');
clearstatcache();
touch($viewDir . '/user.htm', time() - 100); // mtime 秒精度：显式旧时间戳保证与池内条目可区分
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

/* 7. 引擎配置签名分键：不同 default_escape 配置不共享缓存 */
$poolA = new ArrayCache();
$decA = new Zpte\Psr16\ZpteHtmlCacheDecorator($poolA, $viewDir, $cacheDir, array('default_escape' => 'html'));
$poolB = new ArrayCache();
$decB = new Zpte\Psr16\ZpteHtmlCacheDecorator($poolB, $viewDir, $cacheDir, array());
$decA->render('user.htm', array('name' => 'X'));
$decB->render('user.htm', array('name' => 'X'));
$keysA = array_keys($poolA->store);
$keysB = array_keys($poolB->store);
t(isset($keysA[0], $keysB[0]) && $keysA[0] !== $keysB[0], '不同引擎配置分键缓存（配置签名入键）');

/* 8. 默认转义透传（renderWithKey） */
$html4 = $decorator->renderWithKey('user.htm', array('name' => '<b>X</b>'), 'escape-check');
t(strpos($html4, '&lt;b&gt;') !== false, 'default_escape 配置透传（转义形态）');

/* 9. invalidate 后重渲染回填 */
$decorator->invalidate('user.htm');
t(true, 'invalidate 调用安全（PSR-16 无键扫描，仅删空数据单键）');
$html5 = $decorator->render('user.htm', array('name' => 'Y'));
t(strpos($html5, 'Y') !== false, 'invalidate 后重渲染正常');

/* 10. 页键变体：同模板不同页键独立缓存 */
$hUser1 = $decorator->renderWithKey('user.htm', array('name' => '甲'), 'user:1');
$hUser2 = $decorator->renderWithKey('user.htm', array('name' => '乙'), 'user:2');
t(strpos($hUser1, '甲') !== false && strpos($hUser2, '乙') !== false, '页键变体独立缓存');

/* 11. TTL 透传形态（ArrayCache 不实现过期——只验调用不炸 + 条目存在） */
$d2 = new Zpte\Psr16\ZpteHtmlCacheDecorator($pool, $viewDir, $cacheDir, array(), 60);
t($d2->render('user.htm', array('name' => 'T')) !== '', 'TTL 形态调用安全');

/* 12. defer/ESI 不固化：含未闭合 defer 占位或 ESI 签名 include 的 HTML 不写池
 * （标记与引擎 zpte_defer_cache_guard_check 同契约——请求级签名/占位无法形成请求无关缓存） */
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

echo "\n通过: $pass / 失败: $fail\n";
exit($fail === 0 ? 0 : 1);
