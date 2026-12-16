<?php

/**
 * FragmentStorePsr16 适配器测试：PSR-16 池 → 引擎三钩子契约
 *
 * 端到端：适配器钩子注册进引擎后，片段/组件缓存数据层落 PSR-16 池——
 *   1. 片段首渲染回填池
 *   2. 文件删除后池独占服务
 *   3. 池条目过期 → 失效重渲染
 *   4. 组件 cache 读写/过期（component 指令 cache 属性走同一钩子）
 * （PSR-16 v3 签名 ArrayCache 测试替身）
 */
require __DIR__ . '/../vendor/autoload.php';

use Psr\SimpleCache\CacheInterface;

class ArrayCache implements CacheInterface
{
    public $store = array();
    public $writes = 0;
    public function get(string $key, mixed $default = null): mixed { return array_key_exists($key, $this->store) ? $this->store[$key] : $default; }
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

$root = sys_get_temp_dir() . '/zte_fsa_' . uniqid() . '/';
$viewDir = $root . 'tpl';
$cacheDir = $root . 'cache';
mkdir($viewDir, 0777, true);
mkdir($cacheDir, 0777, true);

/* 适配器钩子注册进引擎 */
$pool = new ArrayCache();
$adapter = new Zpte\Psr16\FragmentStorePsr16($pool);
Zpte::setFragmentCacheStore($adapter->hooks());

$template = '<!--{cache key="psr16" time="60"}-->P1<!--{/cache}-->';
file_put_contents($viewDir . '/f.htm', $template);
$GLOBALS['siteConf'] = array(
    'tplDir' => $viewDir . '/',
    'tplBaseDir' => $root,
    'tplCacheBaseDir' => $cacheDir,
);

$code = Zpte::parse($template, $viewDir . '/', $cacheDir);

/* 1. 首渲染：miss → 渲染 → 池回填 */
ob_start();
eval($code);
$out1 = ob_get_clean();
t(strpos($out1, 'P1') !== false, '首渲染输出正确');
t(count($pool->store) >= 1, '池回填发生');

/* 2. 文件删除 → 池独占服务 */
foreach (glob($cacheDir . '/fragments/*') as $f) {
    @unlink($f);
}
ob_start();
eval($code);
$out2 = ob_get_clean();
t(strpos($out2, 'P1') !== false, '文件删除后池独占服务');

/* 3. 池条目过期 → 失效重渲染 */
foreach ($pool->store as $k => $v) {
    $data = unserialize($v);
    $data['expire'] = time() - 1;
    $pool->store[$k] = serialize($data);
}
ob_start();
eval($code);
$out3 = ob_get_clean();
t(strpos($out3, 'P1') !== false, '池条目过期失效重渲染正确');

/* 4. 组件 cache（component 指令 cache 属性）读写/过期走同一 PSR-16 池 */
$poolC = new ArrayCache();
Zpte::setFragmentCacheStore((new Zpte\Psr16\FragmentStorePsr16($poolC))->hooks());

file_put_contents($viewDir . '/comp.htm', '<b>{$t}</b>');
file_put_contents($viewDir . '/host.htm', 'A<!--{component name="comp.htm" with=["t" => "X"] cache="60"}--><!--{/component}-->Z');
$codeC = Zpte::parse(file_get_contents($viewDir . '/host.htm'), $viewDir . '/', $cacheDir);

ob_start();
eval($codeC);
$c1 = ob_get_clean();
t(strpos($c1, '<b>X</b>') !== false, '组件首渲染输出正确');
$fragKeys = array_values(array_filter(array_keys($poolC->store), function ($k) { return strpos($k, 'zpte_frag_') === 0; }));
t(count($fragKeys) === 1, '组件缓存写入池（1 条 zpte_frag_ 条目）');
t($poolC->writes === 1, '组件首渲染写池 1 次');
$entry = unserialize($poolC->store[$fragKeys[0]]);
t(is_array($entry) && isset($entry['content']) && strpos($entry['content'], '<b>X</b>') !== false, '组件池条目含 content');

ob_start();
eval($codeC);
$c2 = ob_get_clean();
t($c1 === $c2, '组件二次渲染命中池输出一致');
t($poolC->writes === 1, '组件命中零写入（写计数不变）');
$snapC = serialize($poolC->store);
ob_start();
eval($codeC);
ob_get_clean();
t(serialize($poolC->store) === $snapC, '组件命中未重写池（零副作用）');

/* 组件池条目过期 → 失效重渲染重写 */
foreach ($poolC->store as $k => $raw) {
    $d = unserialize($raw);
    $d['expire'] = time() - 1;
    $poolC->store[$k] = serialize($d);
}
ob_start();
eval($codeC);
$c4 = ob_get_clean();
t(strpos($c4, '<b>X</b>') !== false, '组件过期后重渲染输出正确');
t($poolC->writes === 2, '组件过期确实重渲染（写计数 +1）');
$d4 = unserialize(reset($poolC->store));
t(is_array($d4) && isset($d4['expire']) && (int)$d4['expire'] > time(), '组件过期后条目重写（expire 回到未来）');

Zpte::setFragmentCacheStore(null);

echo "\n通过: $pass / 失败: $fail\n";
exit($fail === 0 ? 0 : 1);
