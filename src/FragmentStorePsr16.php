<?php

namespace Zpte\Psr16;

use Psr\SimpleCache\CacheInterface;

/**
 * 片段缓存存储适配器：把引擎的三钩子存储契约桥接到任意 PSR-16 实现
 *
 * 引擎侧（v1.17.0 存储委托）：Zandy_Template::setFragmentCacheStore
 * 接受 array{exists,read,write} 三个可调用；本适配器产出该形态——
 *
 *   $adapter = new FragmentStorePsr16($redisPool);
 *   Zandy_Template::setFragmentCacheStore($adapter->hooks());
 *
 * 键映射：md5(片段缓存文件路径)。池条目值 = serialize 形态原文
 * （引擎产物内含 expire/compiler_version 校验，池不做二次过期——
 * 池驱逐即重渲染回填）。
 */
class FragmentStorePsr16
{
    /** @var CacheInterface */
    private $pool;

    public function __construct(CacheInterface $pool)
    {
        $this->pool = $pool;
    }

    /** 产出引擎三钩子形态（直接传给 setFragmentCacheStore） */
    public function hooks()
    {
        return array(
            'exists' => array($this, 'exists'),
            'read' => array($this, 'read'),
            'write' => array($this, 'write'),
        );
    }

    /** 存在性判定 */
    public function exists($file)
    {
        return $this->pool->has($this->key($file));
    }

    /** 读取 serialize 原文；未命中返回 false（引擎按缓存 miss 处理） */
    public function read($file)
    {
        $v = $this->pool->get($this->key($file), false);
        return is_string($v) ? $v : false;
    }

    /** 写入 serialize 原文 */
    public function write($file, $raw)
    {
        return (bool)$this->pool->set($this->key($file), (string)$raw, null);
    }

    private function key($file)
    {
        return 'zpte_frag_' . md5($file);
    }
}
