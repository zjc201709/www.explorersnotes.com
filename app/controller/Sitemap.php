<?php
declare (strict_types = 1);

namespace app\controller;

use app\BaseController;
use think\facade\Db;

/**
 * 网站地图
 * - /sitemap.xml 给出全部文章、帖子、分类、标签的链接（单文件，不做 sitemap 索引套娃）
 * - /sitemap 给人看的同款页面
 */
class Sitemap extends BaseController
{
    /** 汇总所有链接 */
    private function allLinks(): array
    {
        $base = rtrim(site_base(), '/');

        $cats = [];
        try {
            foreach (Db::name('categories')->order('sort asc,id asc')->select()->toArray() as $r) {
                if ((string) $r['slug'] === '') {
                    continue;
                }
                $cats[] = ['name' => (string) $r['name'], 'url' => '/archives/category/' . $r['slug']];
            }
        } catch (\Throwable $e) {
        }

        $tags = [];
        try {
            foreach (Db::name('tags')->order('sort asc,id asc')->select()->toArray() as $r) {
                if ((string) $r['slug'] === '') {
                    continue;
                }
                $tags[] = ['name' => (string) $r['name'], 'url' => '/bbs/tag/' . $r['slug']];
            }
        } catch (\Throwable $e) {
        }

        $boards = [];
        try {
            foreach (Db::name('boards')->order('sort asc,id asc')->select()->toArray() as $r) {
                if ((string) $r['slug'] === '') {
                    continue;
                }
                $boards[] = ['name' => (string) $r['name'], 'url' => '/bbs/t/' . $r['slug']];
            }
        } catch (\Throwable $e) {
        }

        $articles = [];
        try {
            foreach (Db::name('articles')->where('status', 1)
                ->field('id,title,created_at')->order('created_at desc,id desc')->select()->toArray() as $r) {
                $articles[] = [
                    'name' => (string) $r['title'],
                    'url'  => '/archives/' . (int) $r['id'],
                    'date' => mb_substr((string) $r['created_at'], 0, 10),
                ];
            }
        } catch (\Throwable $e) {
        }

        $topics = [];
        try {
            foreach (Db::name('topics')->where('status', 1)
                ->field('id,title,created_at')->order('created_at desc,id desc')->select()->toArray() as $r) {
                $topics[] = [
                    'name' => (string) $r['title'],
                    'url'  => '/bbs/d/' . (int) $r['id'],
                    'date' => mb_substr((string) $r['created_at'], 0, 10),
                ];
            }
        } catch (\Throwable $e) {
        }

        return [
            'base'     => $base,
            'cats'     => $cats,
            'tags'     => $tags,
            'boards'   => $boards,
            'articles' => $articles,
            'topics'   => $topics,
        ];
    }

    /** 人类可读的网站地图页面 */
    public function index()
    {
        $data = $this->allLinks();
        return view('sitemap/index', [
            'map'    => $data,
            'active' => 'blog',
            'menu'   => '',
        ]);
    }

    /** sitemap.xml：一个文件装下所有链接 */
    public function xml()
    {
        $data = $this->allLinks();
        $base = $data['base'];
        $now  = date('Y-m-d');

        $urls = [];
        $urls[] = ['loc' => $base . '/', 'lastmod' => $now, 'changefreq' => 'daily', 'priority' => '1.0'];
        $urls[] = ['loc' => $base . '/bbs', 'lastmod' => $now, 'changefreq' => 'daily', 'priority' => '0.9'];

        foreach ($data['cats'] as $c) {
            $urls[] = ['loc' => $base . $c['url'], 'lastmod' => $now, 'changefreq' => 'weekly', 'priority' => '0.8'];
        }
        foreach ($data['boards'] as $b) {
            $urls[] = ['loc' => $base . $b['url'], 'lastmod' => $now, 'changefreq' => 'daily', 'priority' => '0.8'];
        }
        foreach ($data['tags'] as $t) {
            $urls[] = ['loc' => $base . $t['url'], 'lastmod' => $now, 'changefreq' => 'weekly', 'priority' => '0.6'];
        }
        foreach ($data['articles'] as $a) {
            $urls[] = ['loc' => $base . $a['url'], 'lastmod' => $a['date'] ?: $now, 'changefreq' => 'monthly', 'priority' => '0.7'];
        }
        foreach ($data['topics'] as $t) {
            $urls[] = ['loc' => $base . $t['url'], 'lastmod' => $t['date'] ?: $now, 'changefreq' => 'weekly', 'priority' => '0.7'];
        }

        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
        foreach ($urls as $u) {
            $xml .= '  <url>';
            $xml .= '<loc>' . htmlspecialchars($u['loc'], ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</loc>';
            $xml .= '<lastmod>' . $u['lastmod'] . '</lastmod>';
            $xml .= '<changefreq>' . $u['changefreq'] . '</changefreq>';
            $xml .= '<priority>' . $u['priority'] . '</priority>';
            $xml .= '</url>' . "\n";
        }
        $xml .= '</urlset>' . "\n";

        return response($xml)->contentType('application/xml');
    }
}