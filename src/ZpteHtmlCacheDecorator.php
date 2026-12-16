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
 *   tplDir | 模板名 | 页键 | 视图数据摘要 | 主模板内容哈希 | 依赖链签名 | 配置签名
 *   —— 数据摘要保证跨用户隔离（不同数据分键，互不串扰）；主模板内容哈希
 *   保证主文件任意改写（含同秒/保留 mtime）即失效；依赖链签名保证改写静态
 *   依赖（extends/embed/component）即失效；配置签名含「装饰器显式配置优先、
 *   否则当前生效全局值」的有效默认转义与验证开关，保证配置切换即失效。
 *   键计算只读宿主全局状态（命中/invalidate 零全局副作用）。
 *
 * 缓存禁用条件（不写池，直接渲染回退，仍返回正确 HTML）：
 *   - 视图数据含对象/Closure/资源（无法安全哈希，禁用缓存）
 *   - 渲染结果含未闭合 defer 占位或 ESI 签名 include（无法形成请求无关
 *     缓存——签名会过期，与引擎组件缓存的 zpte_defer_cache_guard_check
 *     同契约）
 *
 * 配置应用语义（仅未命中渲染时）：显式 engineConfig['default_escape'] /
 *   validation 临时应用并在 finally 恢复进入前的静态值与 siteConf 值——不把
 *   继承的全局转义值提升为静态/siteConf 配置，跨装饰器互不污染。
 *
 * 边界声明（架构事实，勿误用）：
 *   - 编译产物缓存（outCache）不可外置：产物是 PHP 文件，include() 与
 *     opcache 都要求真实文件路径——PSR-16 只适用于**渲染结果缓存**
 *   - 片段/组件缓存（fragment）PSR-16 化由 FragmentStorePsr16 承接
 *     （引擎 setFragmentCacheStore 三钩子），不在本装饰器层面伪造
 *   - 本装饰器缓存**整页**渲染结果；内层组件/片段缓存在引擎内部运行，
 *     其 TTL 与本装饰器 TTL 相互独立（整页命中不重执行内层组件）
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
        // 主模板内容哈希直接读盘（不受 stat 缓存陈旧影响）——同秒/保留 mtime
        // 改写也能检出（filemtime 秒精度无法兜底）
        $mainMd5 = @md5_file($tplFile);

        // 对象/Closure/资源：禁用缓存，直接渲染回退
        $dataHash = $this->dataDigest($data);
        if ($dataHash === false) {
            return $this->renderViaEngine($template, $data);
        }

        // 键计算只读宿主状态（不修改任何全局值）——命中路径零全局副作用
        $key = $this->poolKey($template, '', $dataHash, $mainMd5);

        $item = $this->pool->get($key, null);
        if (is_array($item) && isset($item['html']) && $mainMd5 !== false) {
            return $item['html'];
        }

        // 未命中/失效：引擎渲染（引擎自身文件缓存与配置照常生效），回填池
        $html = $this->renderViaEngine($template, $data);
        if ($mainMd5 !== false && $this->isCacheableHtml($html)) {
            $this->pool->set($key, array('html' => $html), $this->ttl);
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
        $mainMd5 = @md5_file($tplFile);

        $dataHash = $this->dataDigest($data);
        if ($dataHash === false) {
            return $this->renderViaEngine($template, $data);
        }

        $key = $this->poolKey($template, (string)$pageKey, $dataHash, $mainMd5);

        $item = $this->pool->get($key, null);
        if (is_array($item) && isset($item['html']) && $mainMd5 !== false) {
            return $item['html'];
        }

        $html = $this->renderViaEngine($template, $data);
        if ($mainMd5 !== false && $this->isCacheableHtml($html)) {
            $this->pool->set($key, array('html' => $html), $this->ttl);
        }
        return $html;
    }

    /**
     * 显式失效（尽力而为——PSR-16 无键扫描/标签 API）
     *
     * $data 摘要已入缓存键，本方法无法穷举该模板的全部数据变体键；改写
     * 模板（内容哈希）、静态依赖（依赖链签名）或引擎配置（配置签名）都会改变
     * 键并自动孤儿化旧条目——正常失效无需显式调用。本方法仅删除「空数据 +
     * 当前签名」形态的单键，供部署脚本强制刷新兜底。
     */
    public function invalidate($template)
    {
        $tplFile = $this->tplDir . '/' . $template;
        $mainMd5 = @md5_file($tplFile);
        // 键计算只读宿主状态（invalidate 不修改任何全局值）
        $this->pool->delete($this->poolKey($template, '', $this->dataDigest(array()), $mainMd5));
    }

    private function renderViaEngine($template, array $data)
    {
        // 路径边界三键（渲染前确保；持久，供引擎定位模板/缓存，与原行为一致）
        \Zpte::setSiteConf(array(
            'tplDir' => $this->tplDir . '/',
            'tplBaseDir' => dirname($this->tplDir) . '/',
            'tplCacheBaseDir' => $this->cacheDir,
        ));

        $hasEscape = array_key_exists('default_escape', $this->engineConfig);
        $hasValidation = array_key_exists('validation', $this->engineConfig);

        // 无显式配置：不触碰转义/验证全局值，直接用宿主当前状态渲染
        // （不把继承的全局值提升为静态/ siteConf 配置）
        if (!$hasEscape && !$hasValidation) {
            return \Zpte::outString($template, $this->tplDir . '/', $this->cacheDir, false, $data);
        }

        // 有显式配置：临时应用，finally 恢复进入前的静态值与 siteConf 值
        $prevEscape = method_exists('Zpte', 'getDefaultEscape') ? (string)\Zpte::getDefaultEscape() : '';
        $prevTplEscape = method_exists('Zpte', 'siteConfValue') ? \Zpte::siteConfValue('tpl_default_escape', null) : null;
        $prevValidation = method_exists('Zpte', 'isValidationEnabled') ? (bool)\Zpte::isValidationEnabled() : false;

        try {
            if ($hasEscape) {
                $esc = strtolower(trim((string)$this->engineConfig['default_escape']));
                // 双通道：setDefaultEscape（运行时权威值）+ tpl_default_escape
                // （纳入编译配置签名，触发编译产物按转义隔离失效）
                \Zpte::setDefaultEscape($esc);
                \Zpte::setSiteConfValue('tpl_default_escape', $esc);
            }
            if ($hasValidation) {
                \Zpte::setValidationEnabled((bool)$this->engineConfig['validation']);
            }
            return \Zpte::outString($template, $this->tplDir . '/', $this->cacheDir, false, $data);
        } finally {
            if ($hasEscape) {
                \Zpte::setDefaultEscape($prevEscape);
                if ($prevTplEscape === null) {
                    if (method_exists('Zpte', 'clearSiteConfValue')) {
                        \Zpte::clearSiteConfValue('tpl_default_escape');
                    } else {
                        \Zpte::setSiteConfValue('tpl_default_escape', '');
                    }
                } else {
                    \Zpte::setSiteConfValue('tpl_default_escape', $prevTplEscape);
                }
            }
            if ($hasValidation) {
                \Zpte::setValidationEnabled($prevValidation);
            }
        }
    }

    /**
     * 缓存键：tplDir | 模板 | 页键 | 数据摘要 | 主模板内容哈希 | 依赖链签名 | 配置签名
     * （serialize 数组后取 md5，消除字段拼接分隔符歧义）
     */
    private function poolKey($template, $pageKey, $dataHash, $mainMd5)
    {
        $tplFile = $this->tplDir . '/' . $template;
        return 'zpte_html_' . md5(serialize(array(
            'tplDir' => $this->tplDir,
            'template' => $template,
            'pageKey' => (string)$pageKey,
            'data' => (string)$dataHash,
            'mainMd5' => ($mainMd5 === false ? 'missing' : (string)$mainMd5),
            'deps' => $this->depsSignature($tplFile),
            'config' => $this->configSignature(),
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
        if (!$this->isDataCacheable($data, 0)) {
            return false;
        }
        return md5(serialize($data));
    }

    /** 递归判定：对象（含 Closure 实例）与资源禁用缓存；深度上限防自引用数组无限递归 */
    private function isDataCacheable($value, $depth)
    {
        if ($depth > 64) {
            return false; // 深度超限（疑似自引用数组）——禁用缓存
        }
        if (is_object($value) || is_resource($value)) {
            return false;
        }
        if (is_array($value)) {
            foreach ($value as $v) {
                if (!$this->isDataCacheable($v, $depth + 1)) {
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

    /**
     * 引擎编译配置签名 + 装饰器自身透传配置 + 有效默认转义与验证开关
     *
     * 有效默认转义/验证：装饰器显式配置优先，否则当前生效的全局值——捕获
     * setDefaultEscape()/setValidationEnabled() 等**不改变** getCompileConfigSignature()
     * 的全局运行期状态，避免共享进程内全局切换后命中旧缓存。
     */
    private function configSignature()
    {
        $engine = method_exists('Zpte', 'getCompileConfigSignature') ? (string)\Zpte::getCompileConfigSignature() : '';
        return md5(serialize(array(
            'engine' => $engine,
            'config' => $this->serializeSafe($this->engineConfig),
            'defaultEscape' => $this->effectiveDefaultEscape(),
            'validation' => $this->effectiveValidation() ? '1' : '0',
        )));
    }

    /** 有效默认转义：显式配置优先，否则当前生效全局值（setDefaultEscape + siteConf tpl_default_escape） */
    private function effectiveDefaultEscape()
    {
        if (array_key_exists('default_escape', $this->engineConfig)) {
            return strtolower(trim((string)$this->engineConfig['default_escape']));
        }
        if (method_exists('Zpte', 'resolveDefaultEscapeCtx')) {
            return (string)\Zpte::resolveDefaultEscapeCtx();
        }
        if (method_exists('Zpte', 'getDefaultEscape')) {
            return (string)\Zpte::getDefaultEscape();
        }
        return '';
    }

    /** 有效验证开关：显式配置优先，否则当前生效全局值 */
    private function effectiveValidation()
    {
        if (array_key_exists('validation', $this->engineConfig)) {
            return (bool)$this->engineConfig['validation'];
        }
        if (method_exists('Zpte', 'isValidationEnabled')) {
            return (bool)\Zpte::isValidationEnabled();
        }
        return false;
    }

    /** 可序列化性防护：engineConfig 若含不可序列化值（如 Closure）不致命 */
    private function serializeSafe($value)
    {
        try {
            return serialize($value);
        } catch (\Throwable $e) {
            return 'unserializable:' . gettype($value);
        }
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
