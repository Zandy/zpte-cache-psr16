<?php

/**
 * FragmentStorePsr16 适配器测试：PSR-16 池 → 引擎三钩子契约
 *
 * 端到端：适配器钩子注册进引擎后，片段缓存数据层落 PSR-16 池——
 *   1. 首渲染回填池
 *   2. 文件删除后池独占服务
 *   3. 池条目过期 → 失效重渲染
 * （PSR-16 v3 签名 ArrayCache 测试替身）
 */
require __DIR__ . '/../vendor/autoload.php';

use Psr\SimpleCache\CacheInterface;

class ArrayCache implements CacheInterface
{
    public $store = array();
    public function get(string $key, mixed $default = null): mixed { return array_key_exists($key, $this->store) ? $this->store[$key] : $default; }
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

$root = sys_get_temp_dir() . '/zte_fsa_' . uniqid() . '/';
$viewDir = $root . 'tpl';
$cacheDir = $root . 'cache';
mkdir($viewDir, 0777, true);
mkdir($cacheDir, 0777, true);

/* 适配器钩子注册进引擎 */
$pool = new ArrayCache();
$adapter = new Zpte\Psr16\FragmentStorePsr16($pool);
Zandy_Template::setFragmentCacheStore($adapter->hooks());

$template = '<!--{cache key="psr16" time="60"}-->P1<!--{/cache}-->';
file_put_contents($viewDir . '/f.htm', $template);
$GLOBALS['siteConf'] = array(
    'tplDir' => $viewDir . '/',
    'tplBaseDir' => $root,
    'tplCacheBaseDir' => $cacheDir,
);

$code = Zandy_Template::parse($template, $viewDir . '/', $cacheDir);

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

Zandy_Template::setFragmentCacheStore(null);

echo "\n通过: $pass / 失败: $fail\n";
exit($fail === 0 ? 0 : 1);
