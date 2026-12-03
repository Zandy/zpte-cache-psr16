<?php

namespace Zpte\Psr16;

use Psr\SimpleCache\CacheInterface;

/**
 * ZPTE 渲染缓存装饰器（PSR-16 后端）
 *
 * 职责：get 命中 → 直接返回池内 HTML（绕过引擎）；未命中 → 引擎渲染
 * → 回填池。条目内嵌模板 filemtime 失效判定——模板改写即失效重渲染。
 *
 * 边界声明（架构事实，勿误用）：
 *   - 编译产物缓存（outCache）不可外置：产物是 PHP 文件，include() 与
 *     opcache 都要求真实文件路径——PSR-16 只适用于**渲染结果缓存**
 *   - 片段缓存（fragment）PSR-16 化为 v1.19 候选（产物级文件调用，
 *     需引擎侧存储抽象，勿在本装饰器层面伪造）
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

    /** @var array 引擎配置（装饰器键不透传——前缀防冲突） */
    private $engineConfig;

    /** @var int|null 池条目 TTL 秒（null=永不过期，靠模板 mtime 失效） */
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

        // 无可选进程内配置键参与键构造：数据不含（视图数据逐请求变——
        // 缓存的是"模板 × mtime"，数据由调用方按需自带页键，见 renderWithKey）
        $key = $this->poolKey($template);

        $item = $this->pool->get($key, null);
        if (is_array($item) && isset($item['html'], $item['mtime']) && $tplMtime !== false && $item['mtime'] === $tplMtime) {
            return $item['html'];
        }

        // 未命中/失效：引擎渲染（引擎自身文件缓存与配置照常生效），回填池
        $html = $this->renderViaEngine($template, $data);
        if ($tplMtime !== false) {
            $this->pool->set($key, array('html' => $html, 'mtime' => $tplMtime), $this->ttl);
        }
        return $html;
    }

    /**
     * 带页键渲染（视图数据参与缓存键——动态页面按数据分键缓存）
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
        $key = $this->poolKey($template . '|' . $pageKey);

        $item = $this->pool->get($key, null);
        if (is_array($item) && isset($item['html'], $item['mtime'], $item['dataHash']) && $tplMtime !== false
            && $item['mtime'] === $tplMtime && $item['dataHash'] === md5(serialize($data))) {
            return $item['html'];
        }

        $html = $this->renderViaEngine($template, $data);
        if ($tplMtime !== false) {
            $this->pool->set($key, array('html' => $html, 'mtime' => $tplMtime, 'dataHash' => md5(serialize($data))), $this->ttl);
        }
        return $html;
    }

    /** 使单模板全部池条目失效（部署脚本可调） */
    public function invalidate($template)
    {
        $this->pool->delete($this->poolKey($template));
        // 页键变体无法穷举枚举（PSR-16 无键扫描接口）——依赖 mtime 失效兜底
    }

    private function renderViaEngine($template, array $data)
    {
        // 引擎配置（default_escape/validation）在渲染前应用——幂等
        if (isset($this->engineConfig['default_escape'])) {
            \Zandy_Template::setDefaultEscape($this->engineConfig['default_escape']);
        }
        if (array_key_exists('validation', $this->engineConfig)) {
            \Zandy_Template::setValidationEnabled((bool)$this->engineConfig['validation']);
        }
        // 引擎路径边界三键（每次渲染前确保——幂等；与 Laravel/Symfony 桥同语义：
        // tplBaseDir = 模板根的父目录，tplDir 必须位于边界内）
        \Zandy_Template::setSiteConf(array(
            'tplDir' => $this->tplDir . '/',
            'tplBaseDir' => dirname($this->tplDir) . '/',
            'tplCacheBaseDir' => $this->cacheDir,
        ));
        return \Zandy_Template::outString($template, $this->tplDir . '/', $this->cacheDir, false, $data);
    }

    private function poolKey($name)
    {
        return 'zpte_html_' . md5($this->tplDir . '|' . $name);
    }
}
