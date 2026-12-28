<?php
declare (strict_types = 1);

namespace app\service;

use think\facade\Cache;
use think\facade\Db;
use think\facade\Log;

/**
 * 站内统计（对齐百度统计口径）
 *
 * PV   页面浏览量        每次页面加载 +1
 * UV   独立访客          按 visitor_id（cookie）去重
 * VV   访问次数          按会话（30 分钟无动作算结束）去重
 * 新访客                  该 visitor_id 首次出现
 * 跳出率                  只看了 1 个页面且没有事件的会话占比
 * 访问时长                会话时长（首末次动作差），平均访问时长 = 会话时长总和 / 会话数
 *
 * 存储：Redis 做实时计数与会话热数据（不可用时自动降级为文件缓存/纯 MySQL），
 *       MySQL 存 PV 明细、会话、访客、日聚合、事件明细与事件聚合。
 */
class Stat
{
    /** 会话空闲多久算结束（秒） */
    public const SESSION_TTL = 1800;

    /** 明细保留天数（聚合后清理） */
    public const KEEP_DAYS = 180;

    private static ?\Redis $redis = null;
    private static bool $redisReady = false;
    private static bool $tablesReady = false;

    /* ---------------- 连接 / 建表 ---------------- */

    public static function redis(): ?\Redis
    {
        if (self::$redisReady) {
            return self::$redis;
        }
        self::$redisReady = true;
        self::$redis = null;
        if (!class_exists('\Redis') || !extension_loaded('redis')) {
            return null;
        }
        try {
            $r = new \Redis();
            $host = (string) (env('REDIS_HOST', '127.0.0.1') ?: '127.0.0.1');
            $port = (int) (env('REDIS_PORT', 6379) ?: 6379);
            $auth = (string) env('REDIS_PASSWORD', '');
            $db   = (int) (env('REDIS_DB', 0) ?: 0);
            if (!$r->connect($host, $port, 1.2)) {
                return null;
            }
            if ($auth !== '') {
                $r->auth($auth);
            }
            if ($db > 0) {
                $r->select($db);
            }
            $r->ping();
            self::$redis = $r;
        } catch (\Throwable $e) {
            self::$redis = null;
        }
        return self::$redis;
    }

    public static function ensureTables(): void
    {
        if (self::$tablesReady) {
            return;
        }
        self::$tablesReady = true;
        try {
            Db::execute("CREATE TABLE IF NOT EXISTS `stat_visits` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `visitor_id` CHAR(32) NOT NULL DEFAULT '',
                `session_id` CHAR(32) NOT NULL DEFAULT '',
                `user_id` INT NOT NULL DEFAULT 0,
                `url` VARCHAR(255) NOT NULL DEFAULT '',
                `title` VARCHAR(255) NOT NULL DEFAULT '',
                `referer` VARCHAR(255) NOT NULL DEFAULT '',
                `source` VARCHAR(20) NOT NULL DEFAULT 'direct',
                `source_host` VARCHAR(120) NOT NULL DEFAULT '',
                `ip` VARCHAR(45) NOT NULL DEFAULT '',
                `country` VARCHAR(40) NOT NULL DEFAULT '',
                `province` VARCHAR(40) NOT NULL DEFAULT '',
                `city` VARCHAR(40) NOT NULL DEFAULT '',
                `device` VARCHAR(12) NOT NULL DEFAULT 'desktop',
                `os` VARCHAR(20) NOT NULL DEFAULT '',
                `browser` VARCHAR(20) NOT NULL DEFAULT '',
                `screen` VARCHAR(16) NOT NULL DEFAULT '',
                `is_new` TINYINT NOT NULL DEFAULT 0,
                `stay` INT NOT NULL DEFAULT 0,
                `stat_date` DATE NOT NULL,
                `created_at` DATETIME NOT NULL,
                PRIMARY KEY (`id`),
                KEY `d_sid` (`stat_date`, `session_id`),
                KEY `d_vid` (`stat_date`, `visitor_id`),
                KEY `d_src` (`stat_date`, `source`),
                KEY `d_url` (`stat_date`, `url`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

            Db::execute("CREATE TABLE IF NOT EXISTS `stat_sessions` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `session_id` CHAR(32) NOT NULL,
                `visitor_id` CHAR(32) NOT NULL DEFAULT '',
                `user_id` INT NOT NULL DEFAULT 0,
                `entry_url` VARCHAR(255) NOT NULL DEFAULT '',
                `exit_url` VARCHAR(255) NOT NULL DEFAULT '',
                `pageviews` INT NOT NULL DEFAULT 0,
                `events` INT NOT NULL DEFAULT 0,
                `duration` INT NOT NULL DEFAULT 0,
                `bounced` TINYINT NOT NULL DEFAULT 1,
                `source` VARCHAR(20) NOT NULL DEFAULT 'direct',
                `source_host` VARCHAR(120) NOT NULL DEFAULT '',
                `device` VARCHAR(12) NOT NULL DEFAULT 'desktop',
                `os` VARCHAR(20) NOT NULL DEFAULT '',
                `browser` VARCHAR(20) NOT NULL DEFAULT '',
                `ip` VARCHAR(45) NOT NULL DEFAULT '',
                `province` VARCHAR(40) NOT NULL DEFAULT '',
                `city` VARCHAR(40) NOT NULL DEFAULT '',
                `started_at` DATETIME NOT NULL,
                `ended_at` DATETIME NOT NULL,
                `stat_date` DATE NOT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `sid` (`session_id`),
                KEY `d` (`stat_date`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

            Db::execute("CREATE TABLE IF NOT EXISTS `stat_visitors` (
                `visitor_id` CHAR(32) NOT NULL,
                `user_id` INT NOT NULL DEFAULT 0,
                `visits` INT NOT NULL DEFAULT 1,
                `first_at` DATETIME NOT NULL,
                `last_at` DATETIME NOT NULL,
                `first_date` DATE NOT NULL,
                `ip` VARCHAR(45) NOT NULL DEFAULT '',
                PRIMARY KEY (`visitor_id`),
                KEY `fd` (`first_date`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

            Db::execute("CREATE TABLE IF NOT EXISTS `stat_ip_geo` (
                `ip` VARCHAR(45) NOT NULL,
                `country` VARCHAR(60) NOT NULL DEFAULT '',
                `province` VARCHAR(60) NOT NULL DEFAULT '',
                `updated_at` DATETIME NOT NULL,
                PRIMARY KEY (`ip`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

            Db::execute("CREATE TABLE IF NOT EXISTS `stat_daily` (
                `stat_date` DATE NOT NULL,
                `pv` INT NOT NULL DEFAULT 0,
                `uv` INT NOT NULL DEFAULT 0,
                `vv` INT NOT NULL DEFAULT 0,
                `new_visitors` INT NOT NULL DEFAULT 0,
                `bounced` INT NOT NULL DEFAULT 0,
                `duration_sum` INT NOT NULL DEFAULT 0,
                `events` INT NOT NULL DEFAULT 0,
                `updated_at` DATETIME NOT NULL,
                PRIMARY KEY (`stat_date`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

            Db::execute("CREATE TABLE IF NOT EXISTS `stat_daily_source` (
                `stat_date` DATE NOT NULL,
                `source` VARCHAR(20) NOT NULL DEFAULT '',
                `pv` INT NOT NULL DEFAULT 0,
                `uv` INT NOT NULL DEFAULT 0,
                `sessions` INT NOT NULL DEFAULT 0,
                PRIMARY KEY (`stat_date`, `source`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

            Db::execute("CREATE TABLE IF NOT EXISTS `stat_daily_page` (
                `stat_date` DATE NOT NULL,
                `url` VARCHAR(255) NOT NULL DEFAULT '',
                `title` VARCHAR(255) NOT NULL DEFAULT '',
                `pv` INT NOT NULL DEFAULT 0,
                `uv` INT NOT NULL DEFAULT 0,
                `duration_sum` INT NOT NULL DEFAULT 0,
                PRIMARY KEY (`stat_date`, `url`),
                KEY `pv` (`stat_date`, `pv`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

            Db::execute("CREATE TABLE IF NOT EXISTS `stat_daily_device` (
                `stat_date` DATE NOT NULL,
                `device` VARCHAR(12) NOT NULL DEFAULT '',
                `pv` INT NOT NULL DEFAULT 0,
                `uv` INT NOT NULL DEFAULT 0,
                PRIMARY KEY (`stat_date`, `device`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

            Db::execute("CREATE TABLE IF NOT EXISTS `stat_daily_region` (
                `stat_date` DATE NOT NULL,
                `region` VARCHAR(60) NOT NULL DEFAULT '',
                `pv` INT NOT NULL DEFAULT 0,
                `uv` INT NOT NULL DEFAULT 0,
                PRIMARY KEY (`stat_date`, `region`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

            Db::execute("CREATE TABLE IF NOT EXISTS `stat_events` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `visitor_id` CHAR(32) NOT NULL DEFAULT '',
                `session_id` CHAR(32) NOT NULL DEFAULT '',
                `name` VARCHAR(60) NOT NULL DEFAULT '',
                `params` VARCHAR(500) NOT NULL DEFAULT '',
                `url` VARCHAR(255) NOT NULL DEFAULT '',
                `stat_date` DATE NOT NULL,
                `created_at` DATETIME NOT NULL,
                PRIMARY KEY (`id`),
                KEY `d_name` (`stat_date`, `name`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

            Db::execute("CREATE TABLE IF NOT EXISTS `stat_daily_event` (
                `stat_date` DATE NOT NULL,
                `name` VARCHAR(60) NOT NULL DEFAULT '',
                `total` INT NOT NULL DEFAULT 0,
                `uv` INT NOT NULL DEFAULT 0,
                PRIMARY KEY (`stat_date`, `name`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        } catch (\Throwable $e) {
            Log::record('[stat] create tables failed: ' . $e->getMessage(), 'warning');
        }
    }

    /* ---------------- UA / 来源 / 地区 ---------------- */

    private const BOT_PATTERN = '/bot|crawl|spider|slurp|bingpreview|facebookexternalhit|embedly|quora link preview|'
        . 'outbrain|pinterest\/0|vkShare|W3C_Validator|redditbot|applebot|semrush|ahrefs|mj12|dotbot|petalbot|'
        . 'yandex|baiduspider|sogou|so360|google-inspectiontool|headlesschrome|phantomjs|python-requests|'
        . 'python-urllib|curl\/|wget\/|scrapy|httpclient|go-http-client|okhttp|libwww-perl|apache-httpclient|'
        . 'sitesucker|httrack|feedly|rss|sparkler|teoma|exabot|ia_archiver|archive\.org|'
        . 'powershell|invoke-webrequest|invoke-restmethod|postmanruntime|httpie|axios\/|node-fetch|'
        . 'undici|guzzle|java\/|libcurl|winhttp|windows-?update|monitor|uptime|pingdom|statuscake/i';
    public static function isBot(string $ua): bool
    {
        if ($ua === '') {
            return true;
        }
        return (bool) preg_match(self::BOT_PATTERN, $ua);
    }

    /**
     * 手工排除的 IP（后台「统计排除」里配置）
     * 支持写法：完整 IP、前缀（1.2.3.）、通配（1.2.3.*）、CIDR（1.2.3.0/24）；换行/逗号/分号分隔
     */
    public static function isExcludedIp(string $ip): bool
    {
        $ip = trim($ip);
        if ($ip === '') {
            return false;
        }
        $list = (string) setting('stat_exclude_ips', '');
        if (trim($list) === '') {
            return false;
        }
        foreach (preg_split('/[\s,;]+/', $list) as $rule) {
            $rule = trim($rule);
            if ($rule === '') {
                continue;
            }
            if ($rule === $ip) {
                return true;
            }
            if (str_ends_with($rule, '*')) {
                if (str_starts_with($ip, rtrim($rule, '*'))) {
                    return true;
                }
            } elseif (str_ends_with($rule, '.')) {
                if (str_starts_with($ip, $rule)) {
                    return true;
                }
            } elseif (str_contains($rule, '/') && self::ipInCidr($ip, $rule)) {
                return true;
            }
        }
        return false;
    }

    /** IPv4 CIDR 判断（IPv6 不做 CIDR 匹配） */
    private static function ipInCidr(string $ip, string $cidr): bool
    {
        if (!str_contains($ip, '.') || !str_contains($cidr, '/')) {
            return false;
        }
        [$net, $bits] = explode('/', $cidr, 2);
        $bits = (int) $bits;
        if ($bits < 0 || $bits > 32) {
            return false;
        }
        $ipLong  = ip2long($ip);
        $netLong = ip2long($net);
        if ($ipLong === false || $netLong === false) {
            return false;
        }
        $mask = $bits === 0 ? 0 : (~((1 << (32 - $bits)) - 1)) & 0xFFFFFFFF;
        return ($ipLong & $mask) === ($netLong & $mask);
    }

    /**
     * 本机 / 内网 / 测试环境来源：这类访问不计入统计
     * （本地开发用 127.0.0.1:8899 调试时会连线上库，不拦住就会污染报表）
     */
    public static function isLocalSource(string $ip, string $host = ''): bool
    {
        $host = strtolower(trim($host));
        $host = preg_replace('/:\d+$/', '', $host);
        if ($host !== '' && (in_array($host, ['localhost', '127.0.0.1', '::1', '0.0.0.0'], true)
            || str_ends_with($host, '.local') || str_ends_with($host, '.test') || str_ends_with($host, '.localhost'))) {
            return true;
        }

        $ip = trim($ip);
        if ($ip === '' || $ip === 'unknown') {
            return false;
        }
        if ($ip === '::1' || $ip === '0.0.0.0') {
            return true;
        }
        // IPv6 回环 / 内网
        if (str_contains($ip, ':')) {
            $low = strtolower($ip);
            if ($low === '::1' || str_starts_with($low, 'fc') || str_starts_with($low, 'fd') || str_starts_with($low, 'fe80')) {
                return true;
            }
            return false;
        }
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            return false;
        }
        return !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
    }

    /** 解析设备 / 系统 / 浏览器 */
    public static function ua(string $ua): array
    {
        $ua = $ua === '' ? '' : $ua;
        $low = strtolower($ua);

        $device = 'desktop';
        if (preg_match('/ipad|tablet|playbook|silk|kindle/i', $ua)) {
            $device = 'tablet';
        } elseif (preg_match('/mobile|iphone|ipod|android.*mobile|windows phone|blackberry|opera mini|micromessenger/i', $ua)) {
            $device = 'mobile';
        } elseif (preg_match('/android/i', $ua)) {
            $device = 'tablet';
        }

        $os = '其他';
        $map = [
            'Windows NT 10' => 'Windows 10/11',
            'Windows NT 6.3' => 'Windows 8.1',
            'Windows NT 6.1' => 'Windows 7',
            'Windows' => 'Windows',
            'iPhone' => 'iOS',
            'iPad' => 'iPadOS',
            'Mac OS X' => 'macOS',
            'Android' => 'Android',
            'HarmonyOS' => 'HarmonyOS',
            'Linux' => 'Linux',
        ];
        foreach ($map as $needle => $label) {
            if (strpos($ua, $needle) !== false) {
                $os = $label;
                break;
            }
        }

        $browser = '其他';
        $bmap = [
            'MicroMessenger' => '微信',
            'QQBrowser' => 'QQ浏览器',
            'Edg' => 'Edge',
            'OPR' => 'Opera',
            'Firefox' => 'Firefox',
            'Chrome' => 'Chrome',
            'Safari' => 'Safari',
            'MSIE' => 'IE',
            'Trident' => 'IE',
        ];
        foreach ($bmap as $needle => $label) {
            if (stripos($ua, $needle) !== false) {
                $browser = $label;
                break;
            }
        }
        if ($browser === 'Chrome' && stripos($ua, 'Safari') !== false && stripos($ua, 'Chrome') === false) {
            $browser = 'Safari';
        }

        return ['device' => $device, 'os' => $os, 'browser' => $browser, 'ua' => $low];
    }

    /** 来源归类：direct / search / social / external / internal */
    public static function source(string $referer, string $selfHost, string $utm = ''): array
    {
        $referer = trim($referer);
        if ($utm !== '') {
            $utm = strtolower(substr($utm, 0, 40));
            return ['source' => 'campaign', 'host' => $utm];
        }
        if ($referer === '') {
            return ['source' => 'direct', 'host' => ''];
        }
        $host = strtolower((string) parse_url($referer, PHP_URL_HOST));
        if ($host === '') {
            return ['source' => 'direct', 'host' => ''];
        }
        if ($selfHost !== '' && (str_contains($host, $selfHost) || str_contains($selfHost, $host))) {
            return ['source' => 'internal', 'host' => $host];
        }
        $search = ['baidu.com', 'google.', 'bing.com', 'sogou.com', 'so.com', 'sm.cn', 'yahoo.com', 'yandex.', 'duckduckgo.com', 'naver.com'];
        foreach ($search as $s) {
            if (str_contains($host, $s)) {
                return ['source' => 'search', 'host' => $host];
            }
        }
        $social = ['weibo.com', 't.cn', 'zhihu.com', 'douyin.com', 'tiktok.com', 'qq.com', 'weixin.qq.com', 'tieba.baidu.com',
            'xiaohongshu.com', 'xhslink.com', 'bilibili.com', 'jianshu.com', 'toutiao.com', 'facebook.com', 'twitter.com',
            'x.com', 'instagram.com', 'telegram', 't.me', 'reddit.com', 'youtube.com', 'wechat'];
        foreach ($social as $s) {
            if (str_contains($host, $s)) {
                return ['source' => 'social', 'host' => $host];
            }
        }
        return ['source' => 'external', 'host' => $host];
    }

    /** 来源中文名 */
    public static function sourceLabel(string $s): string
    {
        return [
            'direct'   => '直接访问',
            'search'   => '搜索引擎',
            'social'   => '社交媒体',
            'external' => '外部链接',
            'internal' => '站内跳转',
            'campaign' => '推广活动',
        ][$s] ?? $s;
    }

    /** 设备中文名 */
    public static function deviceLabel(string $d): string
    {
        return ['desktop' => '电脑', 'mobile' => '手机', 'tablet' => '平板'][$d] ?? $d;
    }

    private const COUNTRY = [
        'CN' => '中国', 'HK' => '中国香港', 'TW' => '中国台湾', 'MO' => '中国澳门',
        'US' => '美国', 'JP' => '日本', 'KR' => '韩国', 'SG' => '新加坡', 'MY' => '马来西亚',
        'TH' => '泰国', 'VN' => '越南', 'PH' => '菲律宾', 'ID' => '印度尼西亚', 'IN' => '印度',
        'GB' => '英国', 'DE' => '德国', 'FR' => '法国', 'RU' => '俄罗斯', 'CA' => '加拿大',
        'AU' => '澳大利亚', 'NZ' => '新西兰', 'BR' => '巴西', 'NL' => '荷兰', 'IT' => '意大利',
        'ES' => '西班牙', 'SE' => '瑞典', 'CH' => '瑞士', 'AE' => '阿联酋', 'SA' => '沙特',
        'TR' => '土耳其', 'MX' => '墨西哥', 'AR' => '阿根廷', 'ZA' => '南非', 'EG' => '埃及',
        'PK' => '巴基斯坦', 'BD' => '孟加拉', 'MM' => '缅甸', 'KH' => '柬埔寨', 'LA' => '老挝',
        'MN' => '蒙古', 'KZ' => '哈萨克斯坦', 'UA' => '乌克兰', 'PL' => '波兰', 'IE' => '爱尔兰',
        'BE' => '比利时', 'AT' => '奥地利', 'DK' => '丹麦', 'NO' => '挪威', 'FI' => '芬兰',
        'PT' => '葡萄牙', 'GR' => '希腊', 'IL' => '以色列', 'IR' => '伊朗', 'IQ' => '伊拉克',
    ];

    /**
     * 地区优先按 IP 归属地解析；只保留国家/省份，不记录或展示城市等精确位置。
     * 解析结果按 IP 缓存，避免每个 PV 都请求外部接口。
     */
    public static function geo(string $ip, array $headers = []): array
    {
        if ($ip === '' || self::isPrivateIp($ip)) {
            return ['country' => '本地', 'province' => '本地', 'city' => ''];
        }

        $cached = null;
        try {
            $cached = Db::name('stat_ip_geo')->where('ip', $ip)->find();
        } catch (\Throwable $e) {
            $cached = null;
        }

        // 已知归属地长期使用；解析失败的“未知”只在 1 小时后重试
        if ($cached && ($cached['province'] !== '未知' || strtotime((string) $cached['updated_at']) > time() - 3600)) {
            return [
                'country'  => (string) $cached['country'],
                'province' => (string) $cached['province'],
                'city'     => '',
            ];
        }

        $api = self::ipApi($ip);
        if ($api !== null) {
            $geo = self::normalizeIpApi($api);
            self::saveIpGeo($ip, $geo['country'], $geo['province']);
            return ['country' => $geo['country'], 'province' => $geo['province'], 'city' => ''];
        }

        $info = self::ipInfo($ip);
        if ($info !== null) {
            $geo = self::normalizeIpInfo($info);
            self::saveIpGeo($ip, $geo['country'], $geo['province']);
            return ['country' => $geo['country'], 'province' => $geo['province'], 'city' => ''];
        }

        // 外部 IP 库不可用时，退回 CDN 国家/地区头；仍不解析城市
        $get = static function (string $k) use ($headers) {
            return trim((string) ($headers[$k] ?? ''));
        };
        $cc = strtoupper($get('cf-ipcountry') ?: $get('x-country-code'));
        $region = $get('cf-region') ?: $get('x-region');
        $country = $cc !== '' ? (self::COUNTRY[$cc] ?? $cc) : '';
        $province = $region !== '' && !preg_match('/^[A-Z0-9\-]{1,8}$/', $region) ? $region : $country;
        $geo = [
            'country'  => $country !== '' ? $country : '未知',
            'province' => $province !== '' ? $province : '未知',
        ];
        self::saveIpGeo($ip, $geo['country'], $geo['province']);

        return ['country' => $geo['country'], 'province' => $geo['province'], 'city' => ''];
    }

    /** 调用 ip-api 解析单个 IP；失败返回 null，不影响访问统计 */
    private static function ipApi(string $ip): ?array
    {
        $url = 'http://ip-api.com/json/' . rawurlencode($ip) .
            '?lang=zh-CN&fields=status,message,country,countryCode,regionName';
        $ctx = stream_context_create([
            'http' => [
                'method'  => 'GET',
                'timeout' => 0.8,
                'header'  => "Connection: close\r\n",
            ],
        ]);
        $raw = @file_get_contents($url, false, $ctx);
        if ($raw === false || $raw === '') {
            return null;
        }
        $data = json_decode($raw, true);
        if (!is_array($data) || ($data['status'] ?? '') !== 'success') {
            return null;
        }
        return $data;
    }

    private static function normalizeIpApi(array $data): array
    {
        $cc = strtoupper(trim((string) ($data['countryCode'] ?? '')));
        $country = trim((string) ($data['country'] ?? ''));
        if ($country === '') {
            $country = $cc !== '' ? (self::COUNTRY[$cc] ?? $cc) : '未知';
        }

        // 国内只到省级；海外只显示国家，避免展示城市等更细位置
        $region = trim((string) ($data['regionName'] ?? ''));
        if ($cc === 'CN') {
            $province = $region !== '' ? $region : $country;
        } else {
            $province = $country;
        }
        if ($province === '') {
            $province = '未知';
        }

        return ['country' => $country, 'province' => $province];
    }

    /** ip-api 失败时的备用 IP 库；只取国家和省份 */
    private static function ipInfo(string $ip): ?array
    {
        $url = 'https://ipinfo.io/' . rawurlencode($ip) . '/json';
        $ctx = stream_context_create([
            'http' => [
                'method'  => 'GET',
                'timeout' => 1.2,
                'header'  => "Connection: close\r\n",
            ],
        ]);
        $raw = @file_get_contents($url, false, $ctx);
        if ($raw === false || $raw === '') {
            return null;
        }
        $data = json_decode($raw, true);
        return is_array($data) ? $data : null;
    }

    private static function normalizeIpInfo(array $data): array
    {
        $cc = strtoupper(trim((string) ($data['country'] ?? '')));
        $country = (string) ($data['country_name'] ?? '');
        if ($country === '') {
            $country = $cc !== '' ? (self::COUNTRY[$cc] ?? $cc) : '未知';
        }

        $region = trim((string) ($data['region'] ?? ''));
        if ($cc === 'CN' || $cc === 'HK' || $cc === 'MO' || $cc === 'TW') {
            $map = [
                'Anhui' => '安徽', 'Fujian' => '福建', 'Gansu' => '甘肃', 'Guangdong' => '广东',
                'Guangxi' => '广西', 'Guizhou' => '贵州', 'Hainan' => '海南', 'Hebei' => '河北',
                'Heilongjiang' => '黑龙江', 'Henan' => '河南', 'Hubei' => '湖北', 'Hunan' => '湖南',
                'Jiangsu' => '江苏', 'Jiangxi' => '江西', 'Jilin' => '吉林', 'Liaoning' => '辽宁',
                'Inner Mongolia' => '内蒙古', 'Ningxia' => '宁夏', 'Qinghai' => '青海', 'Shaanxi' => '陕西',
                'Shandong' => '山东', 'Shanxi' => '山西', 'Sichuan' => '四川', 'Tibet' => '西藏',
                'Xinjiang' => '新疆', 'Yunnan' => '云南', 'Zhejiang' => '浙江',
                'Beijing' => '北京市', 'Tianjin' => '天津市', 'Shanghai' => '上海市', 'Chongqing' => '重庆市',
                'Hong Kong' => '香港', 'Macau' => '澳门', 'Taiwan' => '台湾',
            ];
            $province = $map[$region] ?? ($region !== '' ? $region : $country);
        } else {
            $province = $country;
        }

        return ['country' => $country !== '' ? $country : '未知', 'province' => $province !== '' ? $province : '未知'];
    }

    private static function saveIpGeo(string $ip, string $country, string $province): void
    {
        try {
            $now = date('Y-m-d H:i:s');
            $exists = Db::name('stat_ip_geo')->where('ip', $ip)->find();
            if ($exists) {
                Db::name('stat_ip_geo')->where('ip', $ip)->update([
                    'country'    => mb_substr($country, 0, 60),
                    'province'   => mb_substr($province, 0, 60),
                    'updated_at' => $now,
                ]);
            } else {
                Db::name('stat_ip_geo')->insert([
                    'ip'         => $ip,
                    'country'    => mb_substr($country, 0, 60),
                    'province'   => mb_substr($province, 0, 60),
                    'updated_at' => $now,
                ]);
            }
        } catch (\Throwable $e) {
        }
    }

    /** 批量回填历史 IP 归属地，并清空已采集的城市级信息 */
    public static function backfillIpGeo(int $limit = 500): array
    {
        self::ensureTables();
        $limit = max(1, min(1000, $limit));
        $rows = Db::query(
            'SELECT DISTINCT `v`.`ip` AS ip
             FROM `stat_visits` `v`
             LEFT JOIN `stat_ip_geo` `g` ON `g`.`ip` = `v`.`ip`
             WHERE `v`.`ip` <> ""
               AND `v`.`ip` NOT REGEXP "^(10[.]|127[.]|192[.]168[.]|172[.](1[6-9]|2[0-9]|3[0-1])[.])"
               AND (`g`.`ip` IS NULL OR `g`.`province` = "未知")
             ORDER BY `v`.`ip` LIMIT ' . $limit
        );
        $ips = array_values(array_filter(array_map(static function ($r) {
            return (string) ($r['ip'] ?? '');
        }, $rows)));

        $done = 0;
        $dates = [];
        foreach (array_chunk($ips, 100) as $chunk) {
            $payload = [];
            foreach ($chunk as $ip) {
                $payload[] = ['query' => $ip];
            }
            $ctx = stream_context_create([
                'http' => [
                    'method'  => 'POST',
                    'timeout' => 10,
                    'header'  => "Content-Type: application/json\r\nConnection: close\r\n",
                    'content' => json_encode($payload, JSON_UNESCAPED_UNICODE),
                ],
            ]);
            $raw = @file_get_contents(
                'http://ip-api.com/batch?lang=zh-CN&fields=status,message,country,countryCode,regionName,query',
                false,
                $ctx
            );
            $list = json_decode((string) $raw, true);
            if (!is_array($list)) {
                continue;
            }

            foreach ($list as $item) {
                $ip = (string) ($item['query'] ?? '');
                if ($ip === '') {
                    continue;
                }
                if (($item['status'] ?? '') === 'success') {
                    $geo = self::normalizeIpApi($item);
                } else {
                    $geo = ['country' => '未知', 'province' => '未知'];
                }
                self::saveIpGeo($ip, $geo['country'], $geo['province']);
                Db::execute(
                    'UPDATE `stat_visits` SET `country`=?, `province`=?, `city`="" WHERE `ip`=?',
                    [$geo['country'], $geo['province'], $ip]
                );
                Db::execute(
                    'UPDATE `stat_sessions` SET `province`=?, `city`="" WHERE `ip`=?',
                    [$geo['province'], $ip]
                );
                $done++;
            }
        }

        // 批量接口整包失败时，对仍无有效归属的 IP 走单条解析和备用接口
        foreach ($ips as $ip) {
            $cached = null;
            try {
                $cached = Db::name('stat_ip_geo')->where('ip', $ip)->find();
            } catch (\Throwable $e) {
            }
            if ($cached && ($cached['province'] ?? '') !== '未知') {
                continue;
            }

            $geo = self::geo($ip);
            Db::execute(
                'UPDATE `stat_visits` SET `country`=?, `province`=?, `city`="" WHERE `ip`=?',
                [$geo['country'], $geo['province'], $ip]
            );
            Db::execute(
                'UPDATE `stat_sessions` SET `province`=?, `city`="" WHERE `ip`=?',
                [$geo['province'], $ip]
            );
            $done++;
        }

        try {
            $dateRows = Db::query('SELECT DISTINCT `stat_date` AS d FROM `stat_visits`');
            foreach ($dateRows as $r) {
                $dates[] = (string) $r['d'];
            }
        } catch (\Throwable $e) {
        }

        return ['ips' => count($ips), 'updated' => $done, 'dates' => $dates];
    }

    private static function isPrivateIp(string $ip): bool
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            return true;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return true;
        }
        return false;
    }

    /** 只留路径，去掉域名/协议，压掉超长 query */
    public static function cleanPath(string $url): string
    {
        $url = trim($url);
        if ($url === '') {
            return '/';
        }
        if (preg_match('#^https?://#i', $url)) {
            $p = (string) parse_url($url, PHP_URL_PATH);
            $q = (string) parse_url($url, PHP_URL_QUERY);
            $url = ($p === '' ? '/' : $p) . ($q === '' ? '' : '?' . $q);
        }
        $url = '/' . ltrim($url, '/');
        return mb_substr($url, 0, 250);
    }

    /* ---------------- 采集 ---------------- */

    /** 是否超出上报频率（Redis 不可用时不限流） */
    public static function rateLimited(string $ip): bool
    {
        $r = self::redis();
        if (!$r || $ip === '') {
            return false;
        }
        try {
            $key = 'stat:rl:' . md5($ip) . ':' . date('YmdHi');
            $n = (int) $r->incr($key);
            if ($n === 1) {
                $r->expire($key, 90);
            }
            return $n > 240;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** 记录一次页面浏览 */
    public static function visit(array $d, string $ip, string $uaRaw, array $headers = []): array
    {
        self::ensureTables();
        $now  = time();
        $dt   = date('Y-m-d H:i:s', $now);
        $date = date('Y-m-d', $now);

        $vid = self::token((string) ($d['vid'] ?? ''));
        $sid = self::token((string) ($d['sid'] ?? ''));
        $url = self::cleanPath((string) ($d['url'] ?? '/'));
        $title = mb_substr(trim((string) ($d['title'] ?? '')), 0, 200);
        $referer = mb_substr(trim((string) ($d['referer'] ?? '')), 0, 250);
        $selfHost = strtolower((string) parse_url((string) ($d['host'] ?? ''), PHP_URL_HOST));
        if ($selfHost === '') {
            $selfHost = strtolower((string) parse_url(site_base(), PHP_URL_HOST));
        }
        $utm = (string) ($d['utm'] ?? '');
        $screen = mb_substr((string) ($d['screen'] ?? ''), 0, 15);
        $uid = (int) session('user_id');

        $ua = self::ua($uaRaw);
        $src = self::source($referer, $selfHost === '' ? '' : preg_replace('/^www\./', '', $selfHost), $utm);
        $geo = self::geo($ip, $headers);

        // 新访客判定：首次写入 stat_visitors 即为新访客
        $isNew = 0;
        try {
            $affected = Db::execute(
                'INSERT IGNORE INTO `stat_visitors` (`visitor_id`,`user_id`,`visits`,`first_at`,`last_at`,`first_date`,`ip`) VALUES (?,?,?,?,?,?,?)',
                [$vid, $uid, 1, $dt, $dt, $date, $ip]
            );
            $isNew = $affected > 0 ? 1 : 0;
            if (!$isNew) {
                Db::execute('UPDATE `stat_visitors` SET `visits`=`visits`+1, `last_at`=?, `user_id`=IF(? > 0, ?, `user_id`) WHERE `visitor_id`=?', [$dt, $uid, $uid, $vid]);
            }
        } catch (\Throwable $e) {
            Log::record('[stat] visitor: ' . $e->getMessage(), 'warning');
        }

        // PV 明细
        try {
            Db::name('stat_visits')->insert([
                'visitor_id'  => $vid,
                'session_id'  => $sid,
                'user_id'     => $uid,
                'url'         => $url,
                'title'       => $title,
                'referer'     => $referer,
                'source'      => $src['source'],
                'source_host' => mb_substr($src['host'], 0, 100),
                'ip'          => $ip,
                'country'     => $geo['country'],
                'province'    => $geo['province'],
                'city'        => $geo['city'],
                'device'      => $ua['device'],
                'os'          => $ua['os'],
                'browser'     => $ua['browser'],
                'screen'      => $screen,
                'is_new'      => $isNew,
                'stay'        => max(0, min(7200, (int) ($d['stay'] ?? 0))),
                'stat_date'   => $date,
                'created_at'  => $dt,
            ]);
        } catch (\Throwable $e) {
            Log::record('[stat] visit: ' . $e->getMessage(), 'warning');
        }

        // 会话（一次 upsert，不依赖 Redis 过期事件）
        try {
            Db::execute(
                'INSERT INTO `stat_sessions`
                (`session_id`,`visitor_id`,`user_id`,`entry_url`,`exit_url`,`pageviews`,`events`,`duration`,`bounced`,
                 `source`,`source_host`,`device`,`os`,`browser`,`ip`,`province`,`city`,`started_at`,`ended_at`,`stat_date`)
                VALUES (?,?,?,?,?,1,0,0,1,?,?,?,?,?,?,?,?,?,?,?)
                ON DUPLICATE KEY UPDATE
                 `bounced` = IF(`pageviews` <= 1 AND `events` = 0, 1, 0),
                 `exit_url` = VALUES(`exit_url`),
                 `pageviews` = `pageviews` + 1,
                 `ended_at` = VALUES(`ended_at`),
                 `duration` = TIMESTAMPDIFF(SECOND, `started_at`, VALUES(`ended_at`)),
                 `user_id` = IF(VALUES(`user_id`) > 0, VALUES(`user_id`), `user_id`)',
                [$sid, $vid, $uid, $url, $url, $src['source'], mb_substr($src['host'], 0, 100),
                 $ua['device'], $ua['os'], $ua['browser'], $ip, $geo['province'], $geo['city'], $dt, $dt, $date]
            );
        } catch (\Throwable $e) {
            Log::record('[stat] session: ' . $e->getMessage(), 'warning');
        }

        self::realtime($date, 'pv', 1, $vid, $sid);

        return ['vid' => $vid, 'sid' => $sid, 'new' => $isNew];
    }

    /** 离开页面时回传停留时长 */
    public static function stay(array $d): void
    {
        $sid = self::token((string) ($d['sid'] ?? ''));
        $sec = max(0, min(7200, (int) ($d['duration'] ?? 0)));
        if ($sid === '') {
            return;
        }
        try {
            Db::execute('UPDATE `stat_visits` SET `stay` = ? WHERE `session_id` = ? ORDER BY `id` DESC LIMIT 1', [$sec, $sid]);
            Db::execute(
                'UPDATE `stat_sessions` SET `duration` = GREATEST(`duration`, ?), `bounced` = IF(`pageviews` <= 1 AND `events` = 0, 1, 0) WHERE `session_id` = ?',
                [$sec, $sid]
            );
        } catch (\Throwable $e) {
            Log::record('[stat] stay: ' . $e->getMessage(), 'warning');
        }
    }

    /** 自定义事件 */
    public static function event(array $d, string $ip = ''): void
    {
        self::ensureTables();
        $date = date('Y-m-d');
        $dt = date('Y-m-d H:i:s');
        $name = mb_substr(trim((string) ($d['name'] ?? '')), 0, 60);
        if ($name === '') {
            return;
        }
        $vid = self::token((string) ($d['vid'] ?? ''));
        $sid = self::token((string) ($d['sid'] ?? ''));
        $params = $d['params'] ?? '';
        if (is_array($params)) {
            $params = json_encode($params, JSON_UNESCAPED_UNICODE);
        }
        $params = mb_substr((string) $params, 0, 480);

        try {
            Db::name('stat_events')->insert([
                'visitor_id' => $vid,
                'session_id' => $sid,
                'name'       => $name,
                'params'     => $params,
                'url'        => self::cleanPath((string) ($d['url'] ?? '')),
                'stat_date'  => $date,
                'created_at' => $dt,
            ]);
            if ($sid !== '') {
                Db::execute('UPDATE `stat_sessions` SET `events` = `events` + 1, `bounced` = 0, `ended_at` = ? WHERE `session_id` = ?', [$dt, $sid]);
            }
        } catch (\Throwable $e) {
            Log::record('[stat] event: ' . $e->getMessage(), 'warning');
        }

        self::realtime($date, 'events', 1, $vid, $sid, $name);
    }

    /** Redis 实时计数（不可用时静默跳过） */
    private static function realtime(string $date, string $field, int $inc, string $vid, string $sid, string $eventName = ''): void
    {
        $r = self::redis();
        if (!$r) {
            return;
        }
        try {
            $key = 'stat:rt:' . $date;
            $r->hIncrBy($key, $field, $inc);
            $r->expire($key, 86400 * 4);
            $r->pfAdd('stat:uv:' . $date, [$vid]);
            $r->expire('stat:uv:' . $date, 86400 * 4);
            if ($eventName !== '') {
                $ek = 'stat:ev:' . $date;
                $r->hIncrBy($ek, $eventName, 1);
                $r->expire($ek, 86400 * 4);
            }
            if ($sid !== '') {
                $sk = 'stat:sess:' . $sid;
                $r->hSet($sk, 'last_at', (string) time());
                $r->expire($sk, self::SESSION_TTL);
                if ($inc > 0 && $field === 'pv') {
                    $r->hIncrBy($sk, 'pv', 1);
                }
            }
        } catch (\Throwable $e) {
        }
    }

    /** 今日实时 PV / UV / VV / 事件（Redis 有就用 Redis，VV 走 MySQL） */
    public static function realtimeToday(): array
    {
        $date = date('Y-m-d');
        $r = self::redis();
        $pv = $uv = $ev = 0;
        if ($r) {
            try {
                $pv = (int) $r->hGet('stat:rt:' . $date, 'pv');
                $uv = (int) $r->pfCount('stat:uv:' . $date);
                $ev = (int) $r->hGet('stat:rt:' . $date, 'events');
            } catch (\Throwable $e) {
            }
        }
        $vv = 0;
        try {
            $vv = (int) Db::name('stat_sessions')->where('stat_date', $date)->count();
        } catch (\Throwable $e) {
        }
        return ['pv' => $pv, 'uv' => $uv, 'vv' => $vv, 'events' => $ev];
    }

    /** 按当前已过去时段，预估今天全天 PV / UV / VV */
    public static function predictToday(array $real): array
    {
        $elapsed = (int) date('H') * 60 + (int) date('i');
        $frac = max($elapsed, 1) / 1440;
        $scale = 1 / $frac;
        return [
            'pv' => (int) round((int) ($real['pv'] ?? 0) * $scale),
            'uv' => (int) round((int) ($real['uv'] ?? 0) * $scale),
            'vv' => (int) round((int) ($real['vv'] ?? 0) * $scale),
        ];
    }

    /* ---------------- 聚合 ---------------- */

    /** 聚合某一天（可重复执行，结果幂等） */
    public static function aggregate(string $date): array
    {
        self::ensureTables();
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            throw new \InvalidArgumentException('日期格式应为 YYYY-MM-DD');
        }
        $out = ['date' => $date, 'pv' => 0, 'uv' => 0, 'vv' => 0, 'events' => 0];

        try {
            $v = Db::query(
                'SELECT COUNT(*) AS pv, COUNT(DISTINCT `visitor_id`) AS uv, COALESCE(SUM(`is_new`),0) AS newv
                 FROM `stat_visits` WHERE `stat_date` = ?',
                [$date]
            )[0] ?? [];
            $s = Db::query(
                'SELECT COUNT(*) AS vv, COALESCE(SUM(`bounced`),0) AS bounced, COALESCE(SUM(`duration`),0) AS dur
                 FROM `stat_sessions` WHERE `stat_date` = ?',
                [$date]
            )[0] ?? [];
            $e = Db::query('SELECT COUNT(*) AS c FROM `stat_events` WHERE `stat_date` = ?', [$date])[0] ?? [];

            $out['pv'] = (int) ($v['pv'] ?? 0);
            $out['uv'] = (int) ($v['uv'] ?? 0);
            $out['vv'] = (int) ($s['vv'] ?? 0);
            $out['events'] = (int) ($e['c'] ?? 0);

            Db::execute(
                'REPLACE INTO `stat_daily` (`stat_date`,`pv`,`uv`,`vv`,`new_visitors`,`bounced`,`duration_sum`,`events`,`updated_at`)
                 VALUES (?,?,?,?,?,?,?,?,?)',
                [$date, $out['pv'], $out['uv'], $out['vv'], (int) ($v['newv'] ?? 0),
                 (int) ($s['bounced'] ?? 0), (int) ($s['dur'] ?? 0), $out['events'], date('Y-m-d H:i:s')]
            );

            foreach (['stat_daily_source' => 'source', 'stat_daily_device' => 'device'] as $table => $col) {
                Db::execute("DELETE FROM `{$table}` WHERE `stat_date` = ?", [$date]);
                Db::execute(
                    "INSERT INTO `{$table}` (`stat_date`,`{$col}`,`pv`,`uv`)
                     SELECT `stat_date`, `{$col}`, COUNT(*), COUNT(DISTINCT `visitor_id`)
                     FROM `stat_visits` WHERE `stat_date` = ? GROUP BY `{$col}`",
                    [$date]
                );
            }
            // 来源还要会话数
            Db::execute(
                'UPDATE `stat_daily_source` s SET `sessions` = (
                    SELECT COUNT(*) FROM `stat_sessions` ss WHERE ss.`stat_date` = s.`stat_date` AND ss.`source` = s.`source`
                ) WHERE s.`stat_date` = ?',
                [$date]
            );

            Db::execute('DELETE FROM `stat_daily_page` WHERE `stat_date` = ?', [$date]);
            Db::execute(
                'INSERT INTO `stat_daily_page` (`stat_date`,`url`,`title`,`pv`,`uv`,`duration_sum`)
                 SELECT `stat_date`, `url`, MAX(`title`), COUNT(*), COUNT(DISTINCT `visitor_id`), SUM(`stay`)
                 FROM `stat_visits` WHERE `stat_date` = ? GROUP BY `url`',
                [$date]
            );

            Db::execute('DELETE FROM `stat_daily_region` WHERE `stat_date` = ?', [$date]);
            Db::execute(
                'INSERT INTO `stat_daily_region` (`stat_date`,`region`,`pv`,`uv`)
                 SELECT `stat_date`, `province`, COUNT(*), COUNT(DISTINCT `visitor_id`)
                 FROM `stat_visits` WHERE `stat_date` = ? GROUP BY `province`',
                [$date]
            );

            Db::execute('DELETE FROM `stat_daily_event` WHERE `stat_date` = ?', [$date]);
            Db::execute(
                'INSERT INTO `stat_daily_event` (`stat_date`,`name`,`total`,`uv`)
                 SELECT `stat_date`, `name`, COUNT(*), COUNT(DISTINCT `visitor_id`)
                 FROM `stat_events` WHERE `stat_date` = ? GROUP BY `name`',
                [$date]
            );
        } catch (\Throwable $e) {
            Log::record('[stat] aggregate ' . $date . ': ' . $e->getMessage(), 'warning');
        }

        return $out;
    }

    /** 补算最近 N 天（含今天） */
    public static function aggregateRecent(int $days = 2): array
    {
        $days = max(1, min(90, $days));
        $done = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $done[] = self::aggregate(date('Y-m-d', strtotime("-{$i} day")));
        }
        return $done;
    }

    /**
     * 打开报表时补算缺失/未完成的日期：
     * - 往日：聚合时间早于「次日 01:00」（给跨零点会话留一点收尾时间）就重算；
     * - 当天：聚合结果超过 30 秒则刷新，避免实时数据与日汇总长时间不一致。
     */
    public static function ensureRangeAggregate(string $from, string $to): array
    {
        self::ensureTables();

        $today = date('Y-m-d');
        $map = [];
        try {
            foreach (Db::name('stat_daily')->whereBetween('stat_date', [$from, $to])->select()->toArray() as $row) {
                $map[(string) $row['stat_date']] = $row;
            }
        } catch (\Throwable $e) {
            $map = [];
        }

        $need = [];
        $cursor = strtotime($from);
        $end = strtotime($to);
        while ($cursor !== false && $end !== false && $cursor <= $end) {
            $date = date('Y-m-d', $cursor);
            if ($date > $today) {
                break;
            }

            $row = $map[$date] ?? null;
            if ($date === $today) {
                $staleAfter = time() - 30;
            } else {
                $staleAfter = strtotime($date . ' +1 day +1 hour');
            }

            $updatedAt = $row ? strtotime((string) ($row['updated_at'] ?? '')) : false;
            if (!$row || $updatedAt === false || $updatedAt < $staleAfter) {
                $need[] = $date;
            }
            $cursor = strtotime('+1 day', $cursor);
        }

        $done = [];
        foreach ($need as $date) {
            try {
                $done[] = self::aggregate($date);
            } catch (\Throwable $e) {
            }
        }
        return $done;
    }

    /** 清理过期明细（保留 KEEP_DAYS 天） */
    public static function prune(int $keepDays = self::KEEP_DAYS): int
    {
        $limit = date('Y-m-d', strtotime('-' . max(30, $keepDays) . ' day'));
        $n = 0;
        foreach (['stat_visits', 'stat_events', 'stat_sessions'] as $t) {
            try {
                $n += (int) Db::execute("DELETE FROM `{$t}` WHERE `stat_date` < ?", [$limit]);
            } catch (\Throwable $e) {
            }
        }
        return $n;
    }

    /* ---------------- 查询（后台） ---------------- */

    public static function dateRange(string $from, string $to): array
    {
        $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) ? $from : date('Y-m-d');
        $to   = preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) ? $to : date('Y-m-d');
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }
        // 最多查 366 天
        if (strtotime($from) < strtotime($to . ' -366 day')) {
            $from = date('Y-m-d', strtotime($to . ' -366 day'));
        }
        return [$from, $to];
    }

    /** 区间汇总 + 各维度排行 */
    public static function report(string $from, string $to, array $pageReq = []): array
    {
        self::ensureTables();
        [$from, $to] = self::dateRange($from, $to);

        // 自动补算缺失或仍在变化的日聚合，避免区间汇总用旧快照、单日明细用实时数据
        self::ensureRangeAggregate($from, $to);

        // 每块明细列表的分页大小与页码
        $size = 10;
        $pgOf = static function (string $k) use ($pageReq): int {
            return max(1, (int) ($pageReq[$k] ?? 1));
        };
        $offset = static function (int $page) use ($size): int {
            return ($page - 1) * $size;
        };
        $meta = static function (int $total, int $page) use ($size): array {
            return [
                'total' => $total,
                'page'  => $page,
                'size'  => $size,
                'last'  => max(1, (int) ceil($total / $size)),
            ];
        };

        $daily = [];
        try {
            $rows = Db::name('stat_daily')->whereBetween('stat_date', [$from, $to])->order('stat_date asc')->select()->toArray();
            foreach ($rows as $r) {
                $daily[(string) $r['stat_date']] = $r;
            }
        } catch (\Throwable $e) {
        }

        // 补齐没有数据的日期，折线图不断档
        $series = [];
        $loginByDate = [];
        try {
            foreach (Db::query(
                'SELECT `stat_date`, COUNT(DISTINCT `user_id`) AS c FROM `stat_visits`
                 WHERE `stat_date` BETWEEN ? AND ? AND `user_id` > 0 GROUP BY `stat_date`',
                [$from, $to]
            ) as $r) {
                $loginByDate[(string) $r['stat_date']] = (int) $r['c'];
            }
        } catch (\Throwable $e) {
        }
        $cursor = strtotime($from);
        $end = strtotime($to);
        while ($cursor <= $end) {
            $d = date('Y-m-d', $cursor);
            $row = $daily[$d] ?? null;
            $vv = (int) ($row['vv'] ?? 0);
            $bounced = (int) ($row['bounced'] ?? 0);
            $series[] = [
                'date'       => $d,
                'label'      => substr($d, 5),
                'pv'         => (int) ($row['pv'] ?? 0),
                'uv'         => (int) ($row['uv'] ?? 0),
                'vv'         => $vv,
                'new'        => (int) ($row['new_visitors'] ?? 0),
                'bounce'     => $vv > 0 ? round($bounced / $vv * 100, 2) : 0,
                'avg_time'   => $vv > 0 ? (int) round(((int) ($row['duration_sum'] ?? 0)) / $vv) : 0,
                'events'     => (int) ($row['events'] ?? 0),
                'login'      => $loginByDate[$d] ?? 0,
            ];
            $cursor = strtotime('+1 day', $cursor);
        }

        // 单日（今天/昨天）：折线图按时段（小时）展示，多日才按天展示
        if ($from === $to) {
            $series = self::intradaySeries($from);
        }

        $sum = ['pv' => 0, 'uv' => 0, 'vv' => 0, 'new' => 0, 'bounced' => 0, 'duration' => 0, 'events' => 0];
        foreach ($series as $r) {
            $sum['pv'] += $r['pv'];
            $sum['vv'] += $r['vv'];
            $sum['new'] += $r['new'];
            $sum['duration'] += $r['avg_time'] * $r['vv'];
            $sum['events'] += $r['events'];
        }
        // UV 区间不能简单相加，单独算去重
        $uv = 0;
        $loginUsers = 0;
        try {
            $uv = (int) Db::name('stat_visits')->whereBetween('stat_date', [$from, $to])->count('DISTINCT visitor_id');
            $bounced = (int) Db::name('stat_sessions')->whereBetween('stat_date', [$from, $to])->where('bounced', 1)->count();
            $sum['bounced'] = $bounced;
            // 已登录用户数：同一账号在区间内只算一次
            $lu = Db::query(
                'SELECT COUNT(DISTINCT `user_id`) AS c FROM `stat_visits`
                 WHERE `stat_date` BETWEEN ? AND ? AND `user_id` > 0',
                [$from, $to]
            )[0] ?? [];
            $loginUsers = (int) ($lu['c'] ?? 0);
        } catch (\Throwable $e) {
        }
        $totals = [
            'pv'       => $sum['pv'],
            'uv'       => $uv,
            'vv'       => $sum['vv'],
            'new'      => $sum['new'],
            'bounce'   => $sum['vv'] > 0 ? round($sum['bounced'] / $sum['vv'] * 100, 2) : 0,
            'avg_time' => $sum['vv'] > 0 ? (int) round($sum['duration'] / $sum['vv']) : 0,
            'events'   => $sum['events'],
            'depth'    => $sum['vv'] > 0 ? round($sum['pv'] / $sum['vv'], 2) : 0,
            'login_users' => $loginUsers,
        ];

        // 访问深度分布：一次访问看了几个页面
        $depth = [];
        $depthTotal = 0;
        try {
            $rows = Db::query(
                'SELECT CASE
                     WHEN `pageviews` <= 1 THEN "1"
                     WHEN `pageviews` = 2 THEN "2"
                     WHEN `pageviews` = 3 THEN "3"
                     WHEN `pageviews` <= 5 THEN "4-5"
                     WHEN `pageviews` <= 10 THEN "6-10"
                     WHEN `pageviews` <= 20 THEN "11-20"
                     ELSE "20+"
                   END AS `bucket`,
                   COUNT(*) AS vv,
                   COUNT(DISTINCT `visitor_id`) AS uv,
                   SUM(`pageviews`) AS pv,
                   SUM(`bounced`) AS bounced
                 FROM `stat_sessions` WHERE `stat_date` BETWEEN ? AND ?
                 GROUP BY `bucket`',
                [$from, $to]
            );
            $order = ['1' => 1, '2' => 2, '3' => 3, '4-5' => 4, '6-10' => 5, '11-20' => 6, '20+' => 7];
            foreach ($rows as $r) {
                $depth[(string) $r['bucket']] = [
                    'bucket'  => (string) $r['bucket'],
                    'vv'      => (int) $r['vv'],
                    'uv'      => (int) $r['uv'],
                    'pv'      => (int) $r['pv'],
                    'bounced' => (int) $r['bounced'],
                ];
                $depthTotal += (int) $r['vv'];
            }
            foreach ($depth as &$d) {
                $d['share'] = $depthTotal > 0 ? round($d['vv'] / $depthTotal * 100, 2) : 0;
                $d['skip']  = $depthTotal > 0 ? round($d['pv'] / $depthTotal, 2) : 0;
            }
            unset($d);
            uksort($depth, static function ($a, $b) use ($order) {
                return ($order[$a] ?? 99) <=> ($order[$b] ?? 99);
            });
            $depth = array_values($depth);
        } catch (\Throwable $e) {
        }

        $source = [];
        $srcPage = $pgOf('source');
        $srcTotal = 0;
        try {
            $cnt = Db::query(
                'SELECT COUNT(DISTINCT `source`) AS c FROM `stat_daily_source` WHERE `stat_date` BETWEEN ? AND ?',
                [$from, $to]
            );
            $srcTotal = (int) ($cnt[0]['c'] ?? 0);
            $rows = Db::query(
                'SELECT `source`, SUM(`pv`) AS pv, SUM(`sessions`) AS sessions FROM `stat_daily_source`
                 WHERE `stat_date` BETWEEN ? AND ? GROUP BY `source` ORDER BY pv DESC
                 LIMIT ' . $size . ' OFFSET ' . $offset($srcPage),
                [$from, $to]
            );
            $uvMap = [];
            if ($rows) {
                $keys = array_map(static function ($r) {
                    return (string) $r['source'];
                }, $rows);
                $in = implode(',', array_fill(0, count($keys), '?'));
                $uvRows = Db::query(
                    'SELECT `source`, COUNT(DISTINCT `visitor_id`) AS uv FROM `stat_visits`
                     WHERE `stat_date` BETWEEN ? AND ? AND `source` IN (' . $in . ') GROUP BY `source`',
                    array_merge([$from, $to], $keys)
                );
                foreach ($uvRows as $u) {
                    $uvMap[(string) $u['source']] = (int) $u['uv'];
                }
            }
            foreach ($rows as $r) {
                $source[] = [
                    'source' => (string) $r['source'],
                    'label'  => self::sourceLabel((string) $r['source']),
                    'pv'     => (int) $r['pv'],
                    'uv'     => $uvMap[(string) $r['source']] ?? 0,
                    'vv'     => (int) $r['sessions'],
                ];
            }
        } catch (\Throwable $e) {
        }

        // 受访页面（按浏览量）
        $pages = [];
        $pgPage = $pgOf('pages');
        $pgTotal = 0;
        try {
            $cnt = Db::query(
                'SELECT COUNT(DISTINCT `url`) AS c FROM `stat_daily_page` WHERE `stat_date` BETWEEN ? AND ?',
                [$from, $to]
            );
            $pgTotal = (int) ($cnt[0]['c'] ?? 0);
            $pages = Db::query(
                'SELECT `url`, MAX(`title`) AS title, SUM(`pv`) AS pv, SUM(`duration_sum`) AS dur
                 FROM `stat_daily_page` WHERE `stat_date` BETWEEN ? AND ?
                 GROUP BY `url` ORDER BY pv DESC LIMIT ' . $size . ' OFFSET ' . $offset($pgPage),
                [$from, $to]
            );
            foreach ($pages as &$p) {
                $p['pv'] = (int) $p['pv'];
                $p['avg_time'] = $p['pv'] > 0 ? (int) round((int) $p['dur'] / $p['pv']) : 0;
                $p['title'] = (string) ($p['title'] ?: $p['url']);
            }
            unset($p);
        } catch (\Throwable $e) {
        }

        // 入口页面（会话落地页）
        $entries = [];
        $enPage = $pgOf('entries');
        $enTotal = 0;
        try {
            $cnt = Db::query(
                'SELECT COUNT(DISTINCT `entry_url`) AS c FROM `stat_sessions` WHERE `stat_date` BETWEEN ? AND ?',
                [$from, $to]
            );
            $enTotal = (int) ($cnt[0]['c'] ?? 0);
            $rows = Db::query(
                'SELECT `entry_url` AS url, COUNT(*) AS vv,
                        COUNT(DISTINCT `visitor_id`) AS uv,
                        SUM(`bounced`) AS bounced,
                        SUM(`pageviews`) AS pv, SUM(`duration`) AS dur
                 FROM `stat_sessions` WHERE `stat_date` BETWEEN ? AND ?
                 GROUP BY `entry_url` ORDER BY vv DESC LIMIT ' . $size . ' OFFSET ' . $offset($enPage),
                [$from, $to]
            );
            $titles = [];
            if ($rows) {
                $urls = array_map(static function ($r) {
                    return (string) $r['url'];
                }, $rows);
                $in = implode(',', array_fill(0, count($urls), '?'));
                $tRows = Db::query(
                    'SELECT `url`, MAX(`title`) AS title FROM `stat_daily_page`
                     WHERE `stat_date` BETWEEN ? AND ? AND `url` IN (' . $in . ') GROUP BY `url`',
                    array_merge([$from, $to], $urls)
                );
                foreach ($tRows as $t) {
                    $titles[(string) $t['url']] = (string) $t['title'];
                }
            }
            foreach ($rows as $r) {
                $vv = (int) $r['vv'];
                $entries[] = [
                    'url'      => (string) $r['url'],
                    'title'    => $titles[(string) $r['url']] ?? (string) $r['url'],
                    'vv'       => $vv,
                    'uv'       => (int) $r['uv'],
                    'pv'       => (int) $r['pv'],
                    'bounce'   => $vv > 0 ? round((int) $r['bounced'] / $vv * 100, 2) : 0,
                    'avg_time' => $vv > 0 ? (int) round((int) $r['dur'] / $vv) : 0,
                ];
            }
        } catch (\Throwable $e) {
        }

        $devices = [];
        try {
            $rows = Db::query(
                'SELECT `device`, SUM(`pv`) AS pv FROM `stat_daily_device` WHERE `stat_date` BETWEEN ? AND ? GROUP BY `device` ORDER BY pv DESC',
                [$from, $to]
            );
            foreach ($rows as $r) {
                $devices[] = ['device' => (string) $r['device'], 'label' => self::deviceLabel((string) $r['device']), 'pv' => (int) $r['pv']];
            }
        } catch (\Throwable $e) {
        }

        $regions = [];
        $rgPage = $pgOf('regions');
        $rgTotal = 0;
        try {
            $cnt = Db::query(
                'SELECT COUNT(DISTINCT `region`) AS c FROM `stat_daily_region` WHERE `stat_date` BETWEEN ? AND ?',
                [$from, $to]
            );
            $rgTotal = (int) ($cnt[0]['c'] ?? 0);
            $rows = Db::query(
                'SELECT `region`, SUM(`pv`) AS pv FROM `stat_daily_region` WHERE `stat_date` BETWEEN ? AND ?
                 GROUP BY `region` ORDER BY pv DESC LIMIT ' . $size . ' OFFSET ' . $offset($rgPage),
                [$from, $to]
            );
            $regionUv = [];
            if ($rows) {
                $regionNames = array_values(array_unique(array_map(static function ($r) {
                    return (string) $r['region'];
                }, $rows)));
                $in = implode(',', array_fill(0, count($regionNames), '?'));
                $uvRows = Db::query(
                    'SELECT `province` AS region, COUNT(DISTINCT `visitor_id`) AS uv
                     FROM `stat_visits`
                     WHERE `stat_date` BETWEEN ? AND ? AND `province` IN (' . $in . ')
                     GROUP BY `province`',
                    array_merge([$from, $to], $regionNames)
                );
                foreach ($uvRows as $uv) {
                    $regionUv[(string) $uv['region']] = (int) $uv['uv'];
                }
            }
            foreach ($rows as $r) {
                $region = (string) $r['region'];
                $regions[] = [
                    'region' => $region,
                    'pv'     => (int) $r['pv'],
                    'uv'     => $regionUv[$region] ?? 0,
                ];
            }
        } catch (\Throwable $e) {
        }

        $events = [];
        $evPage = $pgOf('events');
        $evTotal = 0;
        try {
            $cnt = Db::query(
                'SELECT COUNT(DISTINCT `name`) AS c FROM `stat_daily_event` WHERE `stat_date` BETWEEN ? AND ?',
                [$from, $to]
            );
            $evTotal = (int) ($cnt[0]['c'] ?? 0);
            $rows = Db::query(
                'SELECT `name`, SUM(`total`) AS total FROM `stat_daily_event` WHERE `stat_date` BETWEEN ? AND ?
                 GROUP BY `name` ORDER BY total DESC LIMIT ' . $size . ' OFFSET ' . $offset($evPage),
                [$from, $to]
            );
            foreach ($rows as $r) {
                $events[] = ['name' => (string) $r['name'], 'total' => (int) $r['total']];
            }
        } catch (\Throwable $e) {
        }

        $real = self::realtimeToday();
        return [
            'from'    => $from,
            'to'      => $to,
            'series'  => $series,
            'totals'  => $totals,
            'source'  => $source,
            'pages'   => $pages,
            'entries' => $entries,
            'depth'   => $depth,
            'devices' => $devices,
            'regions' => $regions,
            'events'  => $events,
            'meta'    => [
                'source'  => $meta($srcTotal, $srcPage),
                'pages'   => $meta($pgTotal, $pgPage),
                'entries' => $meta($enTotal, $enPage),
                'regions' => $meta($rgTotal, $rgPage),
                'events'  => $meta($evTotal, $evPage),
            ],
            'real'    => $real,
            'pred'    => self::predictToday($real),
            'redis'   => self::redis() !== null,
        ];
    }

    /** 单日按时段（0–23 点）聚合折线数据 */
    public static function intradaySeries(string $date): array
    {
        $hours = [];
        for ($h = 0; $h < 24; $h++) {
            $label = sprintf('%02d:00', $h);
            $hours[$h] = [
                'date' => $label,
                'label' => $label,
                'pv' => 0, 'uv' => 0, 'vv' => 0, 'new' => 0,
                'bounce' => 0, 'avg_time' => 0, 'events' => 0, 'login' => 0,
                '_bounced' => 0, '_dur' => 0,
            ];
        }

        try {
            foreach (Db::query(
                'SELECT HOUR(`created_at`) AS h, COUNT(*) AS pv, COUNT(DISTINCT `visitor_id`) AS uv,
                        COALESCE(SUM(`is_new`),0) AS newv
                 FROM `stat_visits` WHERE `stat_date` = ? GROUP BY HOUR(`created_at`)',
                [$date]
            ) as $r) {
                $h = (int) $r['h'];
                $hours[$h]['pv'] = (int) $r['pv'];
                $hours[$h]['uv'] = (int) $r['uv'];
                $hours[$h]['new'] = (int) $r['newv'];
            }
            foreach (Db::query(
                'SELECT HOUR(`started_at`) AS h, COUNT(*) AS vv, COALESCE(SUM(`bounced`),0) AS bounced,
                        COALESCE(SUM(`duration`),0) AS dur
                 FROM `stat_sessions` WHERE `stat_date` = ? GROUP BY HOUR(`started_at`)',
                [$date]
            ) as $r) {
                $h = (int) $r['h'];
                $hours[$h]['vv'] = (int) $r['vv'];
                $hours[$h]['_bounced'] = (int) $r['bounced'];
                $hours[$h]['_dur'] = (int) $r['dur'];
            }
            foreach (Db::query(
                'SELECT HOUR(`created_at`) AS h, COUNT(*) AS c FROM `stat_events`
                 WHERE `stat_date` = ? GROUP BY HOUR(`created_at`)',
                [$date]
            ) as $r) {
                $hours[(int) $r['h']]['events'] = (int) $r['c'];
            }
            foreach (Db::query(
                'SELECT HOUR(`created_at`) AS h, COUNT(DISTINCT `user_id`) AS c FROM `stat_visits`
                 WHERE `stat_date` = ? AND `user_id` > 0 GROUP BY HOUR(`created_at`)',
                [$date]
            ) as $r) {
                $hours[(int) $r['h']]['login'] = (int) $r['c'];
            }
        } catch (\Throwable $e) {
        }

        foreach ($hours as &$h) {
            if ($h['vv'] > 0) {
                $h['bounce'] = round($h['_bounced'] / $h['vv'] * 100, 2);
                $h['avg_time'] = (int) round($h['_dur'] / $h['vv']);
            }
            unset($h['_bounced'], $h['_dur']);
        }
        unset($h);

        return array_values($hours);
    }

    /** 最近一条访客明细（后台「实时访客」用） */
    public static function latestVisits(int $limit = 30): array
    {
        self::ensureTables();
        try {
            return Db::name('stat_visits')->order('id desc')->limit($limit)->select()->toArray();
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * 实时访客：最近 N 分钟内仍有动作的会话（每个访客一行，显示他最近停留的页面）
     * stat_sessions.ended_at 每次 PV / 事件都会更新，所以它就是"最后一次活动时间"。
     */
    public static function realtimeVisitors(int $minutes = 5, int $limit = 30): array
    {
        self::ensureTables();
        $minutes = max(1, min(60, $minutes));
        $since = date('Y-m-d H:i:s', time() - $minutes * 60);
        $online = 0;
        $rows = [];
        try {
            $online = (int) Db::name('stat_sessions')->where('ended_at', '>=', $since)->count();
            $rows = Db::name('stat_sessions')
                ->where('ended_at', '>=', $since)
                ->order('ended_at desc')
                ->limit($limit)
                ->select()->toArray();
        } catch (\Throwable $e) {
            return ['online' => 0, 'minutes' => $minutes, 'rows' => []];
        }

        // 当前页面标题：从最近明细里取
        if ($rows) {
            $urls = array_values(array_unique(array_map(static function ($r) {
                return (string) $r['exit_url'];
            }, $rows)));
            $titles = [];
            try {
                $id = implode(',', array_fill(0, count($urls), '?'));
                $t = Db::query(
                    'SELECT `url`, `title` FROM `stat_visits` WHERE `url` IN (' . $id . ')
                     ORDER BY `id` DESC LIMIT 200',
                    $urls
                );
                foreach ($t as $x) {
                    if (!isset($titles[(string) $x['url']]) && (string) $x['title'] !== '') {
                        $titles[(string) $x['url']] = (string) $x['title'];
                    }
                }
            } catch (\Throwable $e) {
            }
            $now = time();
            foreach ($rows as &$r) {
                $r['title'] = $titles[(string) $r['exit_url']] ?? '';
                $r['source_label'] = self::sourceLabel((string) $r['source']);
                $r['device_label'] = self::deviceLabel((string) $r['device']);
                $r['region_label'] = (string) ($r['province'] !== '' && $r['province'] !== '未知' ? $r['province'] : '未知');
                $r['ago'] = max(0, $now - strtotime((string) $r['ended_at']));
                $r['live_seconds'] = max((int) $r['duration'], $r['ago']);
            }
            unset($r);
        }

        return ['online' => $online, 'minutes' => $minutes, 'rows' => $rows];
    }

    private static function token(string $v): string
    {
        $v = strtolower(trim($v));
        return preg_match('/^[a-z0-9]{16,32}$/', $v) ? $v : bin2hex(random_bytes(16));
    }
}