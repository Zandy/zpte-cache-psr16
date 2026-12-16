<?php

namespace Zpte\Psr16;

use Psr\SimpleCache\CacheInterface;

/**
 * ZPTE 渲染缓存装饰器（PSR-16 后端）
 *
 * 职责：get 命中 → 直接返回池内 HTML（绕过引擎）；未命中 → 引擎渲染
 * → 回填池。
 *
 * 缓存键（安全摘要）：
 *   tplDir | 模板名 | 页键 | 视图数据摘要 | 模板依赖链签名 | 引擎配置签名
 *   —— 数据摘要保证跨用户隔离（不同数据分键，互不串扰）；依赖链签名与
 *   配置签名保证改写模板/静态依赖（extends/embed/component）/引擎配置即
 *   失效（键变化 → 旧条目孤儿化）；条目内嵌模板 filemtime 兜底主文件
 *   同秒改写。
 *
 * 缓存禁用条件（不写池，直接渲染回退，仍返回正确 HTML）：
 *   - 视图数据含对象/Closure/资源（无法安全哈希，禁用缓存）
 *   - 渲染结果含未闭合 defer 占位或 ESI 签名 include（无法形成请求无关
 *     缓存——签名会过期，与引擎组件缓存的 zpte_defer_cache_guard_check
 *     同契约）
 *
 * 边界声明（架构事实，勿误用）：
 *   - 编译产物缓存（outCache）不可外置：产物是 PHP 文件，include() 与
 *     opcache 都要求真实文件路径——PSR-16 只适用于**渲染结果缓存**
 *   - 片段/组件缓存（fragment）PSR-16 化由 FragmentStorePsr16 承接
 *     （引擎 setFragmentCacheStore 三钩子），不在本装饰器层面伪造
 *
 * 用法：
 *   $cached = new ZpteHtmlCacheDecorator(
 *       new RedisAdapter($redis),           // 任意 PSR-16 实现
 *       $tplDir, $cacheDir,
 *       array('default_escape' => 'html')   // 引擎配置（未命中渲染时应用）
 *   );
 *   $html = $cached->render('user.htm', array('name' => 'Tom'));
 */
class ZpteHtmlCacheDecorator
{
    /** @var CacheInterface */
    private $pool;

    /** @var string */
    private $tplDir;

    /** @var string */
    private $cacheDir;

    /** @var array 引擎配置（参与缓存键——不同配置隔离缓存） */
    private $engineConfig;

    /** @var int|null 池条目 TTL 秒（null=永不过期，靠签名失效） */
    private $ttl;

    public function __construct(CacheInterface $pool, $tplDir, $cacheDir, array $engineConfig = array(), $ttl = null)
    {
        $this->pool = $pool;
        $this->tplDir = rtrim((string)$tplDir, '/');
        $this->cacheDir = rtrim((string)$cacheDir, '/') . '/';
        $this->engineConfig = $engineConfig;
        $this->ttl = $ttl;
    }

    /**
     * 渲染（池优先）
     *
     * $data 纳入安全摘要缓存键——不同数据分键缓存（跨用户隔离）；
     * 含对象/Closure/资源的数据禁用缓存（直接渲染回退，不写池）。
     *
     * @param string $template 模板名（相对 tplDir，含子目录）
     * @param array  $data     视图数据
     * @return string 渲染 HTML
     */
    public function render($template, array $data = array())
    {
        $tplFile = $this->tplDir . '/' . $template;
        // 定向清 stat 缓存：长驻 worker（Octane/Swoole）进程内 mtime 判定
        // 否则可能读到陈旧 stat——失效判定失真
        clearstatcache(true, $tplFile);
        $tplMtime = @filemtime($tplFile);

        // 对象/Closure/资源：禁用缓存，直接渲染回退
        $dataHash = $this->dataDigest($data);
        if ($dataHash === false) {
            return $this->renderViaEngine($template, $data);
        }

        $key = $this->poolKey($template, '', $dataHash, $tplFile);

        $item = $this->pool->get($key, null);
        if (is_array($item) && isset($item['html'], $item['mtime']) && $tplMtime !== false && $item['mtime'] === $tplMtime) {
            return $item['html'];
        }

        // 未命中/失效：引擎渲染（引擎自身文件缓存与配置照常生效），回填池
        $html = $this->renderViaEngine($template, $data);
        if ($tplMtime !== false && $this->isCacheableHtml($html)) {
            $this->pool->set($key, array('html' => $html, 'mtime' => $tplMtime), $this->ttl);
        }
        return $html;
    }

    /**
     * 带页键渲染（在数据摘要之上叠加显式页键维度——供调用方定义缓存分组）
     *
     * @param string $template 模板名
     * @param array  $data     视图数据
     * @param string $pageKey  页键（如 "user:42"——调用方定义）
     */
    public function renderWithKey($template, array $data, $pageKey)
    {
        $tplFile = $this->tplDir . '/' . $template;
        clearstatcache(true, $tplFile);
        $tplMtime = @filemtime($tplFile);

        $dataHash = $this->dataDigest($data);
        if ($dataHash === false) {
            return $this->renderViaEngine($template, $data);
        }

        $key = $this->poolKey($template, (string)$pageKey, $dataHash, $tplFile);

        $item = $this->pool->get($key, null);
        if (is_array($item) && isset($item['html'], $item['mtime']) && $tplMtime !== false && $item['mtime'] === $tplMtime) {
            return $item['html'];
        }

        $html = $this->renderViaEngine($template, $data);
        if ($tplMtime !== false && $this->isCacheableHtml($html)) {
            $this->pool->set($key, array('html' => $html, 'mtime' => $tplMtime), $this->ttl);
        }
        return $html;
    }

    /**
     * 显式失效（尽力而为——PSR-16 无键扫描/标签 API）
     *
     * $data 摘要已入缓存键，本方法无法穷举该模板的全部数据变体键；改写
     * 模板（mtime）、静态依赖（依赖链签名）或引擎配置（配置签名）都会改变
     * 键并自动孤儿化旧条目——正常失效无需显式调用。本方法仅删除「空数据 +
     * 当前签名」形态的单键，供部署脚本强制刷新兜底。
     */
    public function invalidate($template)
    {
        $tplFile = $this->tplDir . '/' . $template;
        $this->pool->delete($this->poolKey($template, '', $this->dataDigest(array()), $tplFile));
    }

    private function renderViaEngine($template, array $data)
    {
        // 引擎配置（default_escape/validation）在渲染前应用——幂等
        if (isset($this->engineConfig['default_escape'])) {
            \Zpte::setDefaultEscape($this->engineConfig['default_escape']);
        }
        if (array_key_exists('validation', $this->engineConfig)) {
            \Zpte::setValidationEnabled((bool)$this->engineConfig['validation']);
        }
        // 引擎路径边界三键（每次渲染前确保——幂等；与框架桥同语义：
        // tplBaseDir = 模板根的父目录，tplDir 必须位于边界内）
        \Zpte::setSiteConf(array(
            'tplDir' => $this->tplDir . '/',
            'tplBaseDir' => dirname($this->tplDir) . '/',
            'tplCacheBaseDir' => $this->cacheDir,
        ));
        return \Zpte::outString($template, $this->tplDir . '/', $this->cacheDir, false, $data);
    }

    /**
     * 缓存键：tplDir | 模板 | 页键 | 数据摘要 | 依赖链签名 | 配置签名
     */
    private function poolKey($template, $pageKey, $dataHash, $tplFile)
    {
        return 'zpte_html_' . md5(implode('|', array(
            $this->tplDir,
            $template,
            (string)$pageKey,
            (string)$dataHash,
            $this->depsSignature($tplFile),
            $this->configSignature(),
        )));
    }

    /**
     * 视图数据安全摘要
     *
     * 仅当数据可安全哈希（无对象/Closure/资源）时返回 md5 摘要；
     * 否则返回 false——调用方禁用缓存（直接渲染回退）。
     */
    private function dataDigest(array $data)
    {
        if (!$this->isDataCacheable($data)) {
            return false;
        }
        return md5(serialize($data));
    }

    /** 递归判定：对象（含 Closure 实例）与资源禁用缓存 */
    private function isDataCacheable($value)
    {
        if (is_object($value) || is_resource($value)) {
            return false;
        }
        if (is_array($value)) {
            foreach ($value as $v) {
                if (!$this->isDataCacheable($v)) {
                    return false;
                }
            }
        }
        return true;
    }

    /** 模板静态依赖链签名（引擎 v1.22.0；旧引擎无此 API 时回退空串） */
    private function depsSignature($tplFile)
    {
        if (!method_exists('Zpte', 'getTemplateDepsSignature')) {
            return '';
        }
        return (string)\Zpte::getTemplateDepsSignature($tplFile, $this->tplDir);
    }

    /** 引擎编译配置签名 + 装饰器自身透传配置（不同配置隔离缓存） */
    private function configSignature()
    {
        $engine = method_exists('Zpte', 'getCompileConfigSignature') ? (string)\Zpte::getCompileConfigSignature() : '';
        return md5($engine . '|' . serialize($this->engineConfig));
    }

    /**
     * 判定渲染结果是否可写入池
     *
     * 含未闭合 defer 占位（<!--zpte-defer: 注释占位 或 <div id="zpte-defer-）
     * 或 ESI 签名 include（sig 会过期）的 HTML 无法形成请求无关缓存，
     * 不写池（与引擎组件缓存的 zpte_defer_cache_guard_check 同契约）。
     */
    private function isCacheableHtml($html)
    {
        // ESI 签名 include（sig 会过期）
        if (preg_match('/<!--esi:include\s+src="[^"]*sig=[0-9a-f]{64}/', $html)) {
            return false;
        }
        // 未闭合 defer 占位（注释占位 或 script 模式 div 占位）
        if (strpos($html, '<!--zpte-defer:') !== false || strpos($html, '<div id="zpte-defer-') !== false) {
            return false;
        }
        return true;
    }
}
