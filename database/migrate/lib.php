<?php
/**
 * 迁移工具库：源库只读连接 + 内容清洗 + 图片下载
 * 源站：210.216.173.157 / sql_explorersnotes_com（WordPress tsz_* + Flarum bbs_*）
 * 严禁对源库执行任何写操作。
 */
declare(strict_types=1);

final class Migrator
{
    public PDO $src;
    public string $root;
    public array $cfg;
    public int $maxBytes = 8 * 1024 * 1024;
    public array $downloaded = [];
    public array $failed = [];

    public function __construct()
    {
        $this->root = dirname(__DIR__, 2);
        $this->cfg  = [
            'host' => '210.216.173.157',
            'db'   => 'sql_explorersnotes_com',
            'user' => 'sql_explorersnotes_com',
            'pass' => '5ae3207c10d5a',
        ];

        $dsn = sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $this->cfg['host'], $this->cfg['db']);
        $this->src = new PDO($dsn, $this->cfg['user'], $this->cfg['pass'], [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_TIMEOUT            => 30,
        ]);
        // 只读会话，防止误写
        $this->src->exec('SET SESSION TRANSACTION READ ONLY');
    }

    /** 只读查询 */
    public function rows(string $sql, array $bind = []): array
    {
        $st = $this->src->prepare($sql);
        $st->execute($bind);
        return $st->fetchAll();
    }

    public function row(string $sql, array $bind = [])
    {
        $st = $this->src->prepare($sql);
        $st->execute($bind);
        return $st->fetch() ?: null;
    }

    // ---------------- 内容清洗 ----------------

    /** Flarum s9e XML → HTML */
    public function flarumXml(string $xml): string
    {
        $s = trim($xml);
        if ($s === '') {
            return '';
        }
        // 去掉最外层 <t> / <r>
        $s = preg_replace('#^\s*<(t|r)>\s*#u', '', $s);
        $s = preg_replace('#\s*</(t|r)>\s*$#u', '', $s);

        // 图片预览
        $s = preg_replace_callback('#<UPL-IMAGE-PREVIEW\b[^>]*\burl="([^"]+)"[^>]*>.*?</UPL-IMAGE-PREVIEW>#su', function ($m) {
            return "\n<img src=\"" . htmlspecialchars($m[1], ENT_QUOTES, 'UTF-8') . "\" alt=\"\" loading=\"lazy\">\n";
        }, $s);
        // 自闭合形式
        $s = preg_replace_callback('#<UPL-IMAGE-PREVIEW\b[^>]*\burl="([^"]+)"[^>]*/?>#su', function ($m) {
            return "\n<img src=\"" . htmlspecialchars($m[1], ENT_QUOTES, 'UTF-8') . "\" alt=\"\" loading=\"lazy\">\n";
        }, $s);

        // 普通链接 <URL url="x">text</URL>
        $s = preg_replace_callback('#<URL\b[^>]*\burl="([^"]+)"[^>]*>(.*?)</URL>#su', function ($m) {
            $href = htmlspecialchars($m[1], ENT_QUOTES, 'UTF-8');
            $text = trim(strip_tags($m[2])) !== '' ? $m[2] : $href;
            return '<a href="' . $href . '" target="_blank" rel="noopener nofollow">' . $text . '</a>';
        }, $s);

        // 提及
        $s = preg_replace('#<s>([^<]*)</s>#u', '<span class="mention">$1</span>', $s);
        // 代码
        $s = preg_replace('#<CODE>#u', '<pre><code>', $s);
        $s = preg_replace('#</CODE>#u', '</code></pre>', $s);
        $s = preg_replace('#<C>#u', '<code>', $s);
        $s = preg_replace('#</C>#u', '</code>', $s);
        // 引用
        $s = preg_replace('#<QUOTE([^>]*)>#u', '<blockquote>', $s);
        $s = preg_replace('#</QUOTE>#u', '</blockquote>', $s);
        // 列表
        $s = preg_replace('#<LIST([^>]*)>#u', '<ul>', $s);
        $s = preg_replace('#<LI([^>]*)>#u', '<li>', $s);
        $s = preg_replace('#</LI>#u', '</li>', $s);
        $s = preg_replace('#<UL([^>]*)>#u', '<ul>', $s);
        $s = preg_replace('#<OL([^>]*)>#u', '<ol>', $s);
        // 标题
        $s = preg_replace('#<H([1-6])>#u', '<h$1>', $s);
        $s = preg_replace('#</H([1-6])>#u', '</h$1>', $s);
        // 强调
        $s = preg_replace('#<(B|STRONG)>#u', '<strong>', $s);
        $s = preg_replace('#</(B|STRONG)>#u', '</strong>', $s);
        $s = preg_replace('#<(I|EM)>#u', '<em>', $s);
        $s = preg_replace('#</(I|EM)>#u', '</em>', $s);
        $s = preg_replace('#<DEL>#u', '<del>', $s);
        $s = preg_replace('#</DEL>#u', '</del>', $s);
        $s = preg_replace('#<INS>#u', '<ins>', $s);
        $s = preg_replace('#</INS>#u', '</ins>', $s);
        // 表情 <E>:xxx:</E>
        $s = preg_replace('#<E>([^<]*)</E>#u', '$1', $s);
        // 剧透
        $s = preg_replace('#<SPOILER[^>]*>#u', '<details><summary>展开</summary>', $s);
        $s = preg_replace('#</SPOILER>#u', '</details>', $s);
        // <br> 自闭合
        $s = preg_replace('#<br\s*/?>#iu', '<br>', $s);
        // 去掉剩余未知标签但保留内容
        $s = preg_replace('#</?([A-Z][A-Z0-9\-]*)[^>]*>#u', '', $s);

        return $this->tidy($s);
    }

    /** WP HTML → 干净 HTML */
    public function wpHtml(string $html): string
    {
        // Gutenberg 注释
        $html = preg_replace('#<!--\s*/?wp:.*?-->#su', '', $html);
        $html = preg_replace('#<!--\s*/?more.*?-->#su', '', $html);
        // 短代码
        $html = preg_replace('#\[/?[a-z_]+[^\]]*\]#iu', '', $html);
        // 去掉内联 style 中的绝对定位类杂项（保留基本语义）
        $html = preg_replace('#\s(style|class|width|height|srcset|sizes|decoding|fetchpriority)="[^"]*"#iu', '', $html);
        return $this->tidy($html);
    }

    /** 规整空白与空标签 */
    public function tidy(string $s): string
    {
        $s = str_replace(["\r\n", "\r"], "\n", $s);
        $s = preg_replace("#<p>\s*</p>#u", '', $s);
        $s = preg_replace("#<p>\s*(&nbsp;|\s)*</p>#u", '', $s);
        $s = preg_replace("#\n{3,}#u", "\n\n", $s);
        $s = preg_replace("#[ \t]+\n#u", "\n", $s);
        return trim((string) $s);
    }

    /** 正文纯文本（做摘要） */
    public function plain(string $html): string
    {
        $t = strip_tags(str_replace(['<br>', '</p>'], ' ', $html));
        $t = html_entity_decode($t, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim(preg_replace('/\s+/u', ' ', $t));
    }

    // ---------------- 图片 ----------------

    /** 从 HTML 里收集图片 URL */
    public function collectImages(string $html): array
    {
        $urls = [];
        if (preg_match_all('#<img[^>]+src="([^"]+)"#iu', $html, $m)) {
            foreach ($m[1] as $u) {
                $urls[] = html_entity_decode($u, ENT_QUOTES, 'UTF-8');
            }
        }
        if (preg_match_all('#(?:src|href)="(https?://[^"]+\.(?:jpe?g|png|gif|webp|mp4|mov))"#iu', $html, $m2)) {
            foreach ($m2[1] as $u) {
                $urls[] = $u;
            }
        }
        return array_values(array_unique($urls));
    }

    /** 下载单张图片到本地，返回相对 URL（失败返回 null） */
    public function download(string $url, int $userId, string $kind, array $meta = []): ?string
    {
        $url = trim($url);
        if ($url === '' || !preg_match('#^https?://#i', $url)) {
            return null;
        }
        if (isset($this->downloaded[$url])) {
            return $this->downloaded[$url] ?: null;
        }

        $ext = strtolower(pathinfo(parse_url($url, PHP_URL_PATH) ?: '', PATHINFO_EXTENSION));
        if (!in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'mp4', 'mov'], true)) {
            $ext = 'jpg';
        }

        $dir = sprintf('%s/public/uploads/migrated/u%d/%s', $this->root, $userId, date('Ym'));
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $name = substr(md5($url), 0, 14) . '.' . $ext;
        $path = $dir . '/' . $name;
        $rel  = sprintf('/uploads/migrated/u%d/%s/%s', $userId, date('Ym'), $name);

        if (!is_file($path) || filesize($path) < 1024) {
            $ok = $this->fetch($url, $path);
            if (!$ok) {
                $this->failed[] = $url;
                $this->downloaded[$url] = '';
                return null;
            }
        }

        $this->downloaded[$url] = $rel;

        try {
            $exists = \think\facade\Db::name('user_media')->where('origin', $url)->find();
            if (!$exists) {
                \think\facade\Db::name('user_media')->insert([
                    'user_id'    => $userId,
                    'kind'       => $kind,
                    'path'       => $rel,
                    'origin'     => $url,
                    'source'     => $meta['source'] ?? '',
                    'article_id' => (int) ($meta['article_id'] ?? 0),
                    'topic_id'   => (int) ($meta['topic_id'] ?? 0),
                    'reply_id'   => (int) ($meta['reply_id'] ?? 0),
                    'filesize'   => (int) @filesize($path),
                    'created_at' => $meta['created_at'] ?? date('Y-m-d H:i:s'),
                ]);
            }
        } catch (\Throwable $e) {
            fwrite(STDERR, "   ! 图库登记失败 {$url}: {$e->getMessage()}\n");
        }

        return $rel;
    }

    /** 下载并替换 HTML 里的图片地址 */
    public function localizeImages(string $html, int $userId, string $kind, array $meta = []): string
    {
        foreach ($this->collectImages($html) as $url) {
            $rel = $this->download($url, $userId, $kind, $meta);
            if ($rel) {
                $html = str_replace($url, $rel, $html);
                // 处理实体转义形式
                $esc = htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
                $html = str_replace($esc, $rel, $html);
            }
        }
        return $html;
    }

    /** 抓取文件 */
    public function fetch(string $url, string $dest): bool
    {
        $fp = @fopen($dest, 'wb');
        if (!$fp) {
            return false;
        }

        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_FILE           => $fp,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS      => 4,
                CURLOPT_CONNECTTIMEOUT => 12,
                CURLOPT_TIMEOUT        => 45,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => 0,
                CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/120 Safari/537.36',
                CURLOPT_REFERER        => 'https://explorersnotes.com/',
                CURLOPT_MAXFILESIZE    => $this->maxBytes,
            ]);
            $ok   = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            fclose($fp);
            if (!$ok || $code >= 400) {
                @unlink($dest);
                return false;
            }
            return true;
        }

        $ctx  = stream_context_create(['http' => ['timeout' => 30, 'user_agent' => 'Mozilla/5.0'], 'ssl' => ['verify_peer' => false]]);
        $data = @file_get_contents($url, false, $ctx);
        if ($data === false) {
            fclose($fp);
            @unlink($dest);
            return false;
        }
        fwrite($fp, $data);
        fclose($fp);
        return true;
    }
}