<?php

use think\facade\Db;

if (!function_exists('e')) {
    /** 模板输出转义 */
    function e($value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('remember_login_name')) {
    /** 免登录 cookie 名 */
    function remember_login_name(): string
    {
        return 'syr_remember';
    }
}

if (!function_exists('remember_login_sign')) {
    /** 用密码哈希做签名：改密码后旧 cookie 自动失效 */
    function remember_login_sign(int $uid, int $expires, string $hash): string
    {
        return hash_hmac('sha256', $uid . '|' . $expires, (string) $hash);
    }
}

if (!function_exists('remember_login_set')) {
    /** 记住登录：days 天有效（勾选「保持登录」时给 3650 天） */
    function remember_login_set(int $uid, string $hash, int $days = 7): void
    {
        $expires = time() + max(1, $days) * 86400;
        $value   = $uid . '|' . $expires . '|' . remember_login_sign($uid, $expires, $hash);
        \think\facade\Cookie::set(remember_login_name(), $value, [
            'expire'   => max(1, $days) * 86400,
            'path'     => '/',
            'httponly' => true,
            'samesite' => 'lax',
        ]);
    }
}

if (!function_exists('remember_login_clear')) {
    function remember_login_clear(): void
    {
        \think\facade\Cookie::delete(remember_login_name(), '/');
    }
}

if (!function_exists('remember_login_try')) {
    /** 用 cookie 免登录：成功返回用户 id */
    function remember_login_try(): int
    {
        $raw = (string) request()->cookie(remember_login_name(), '');
        if ($raw === '') {
            return 0;
        }
        $parts = explode('|', $raw);
        if (count($parts) !== 3) {
            return 0;
        }
        [$uid, $expires, $sign] = $parts;
        $uid     = (int) $uid;
        $expires = (int) $expires;
        if ($uid <= 0 || $expires < time()) {
            remember_login_clear();
            return 0;
        }
        try {
            $user = Db::name('users')->where('id', $uid)->where('status', 1)->find();
        } catch (\Throwable $e) {
            return 0;
        }
        if (!$user) {
            remember_login_clear();
            return 0;
        }
        if (!hash_equals(remember_login_sign($uid, $expires, (string) $user['password']), (string) $sign)) {
            remember_login_clear();
            return 0;
        }
        // 长期登录：剩余不足 30 天时自动续期，活跃用户不会掉线
        if ($expires - time() < 30 * 86400) {
            remember_login_set($uid, (string) $user['password'], 3650);
        }
        return $uid;
    }
}

if (!function_exists('current_user')) {
    /** 当前登录用户（含缓存） */
    function current_user(): ?array
    {
        static $cache = null;
        static $loaded = false;

        if ($loaded) {
            return $cache;
        }
        $loaded = true;

        $id = session('user_id');
        if (!$id) {
            $id = remember_login_try();
            if ($id) {
                session('user_id', $id);
            }
        }
        if (!$id) {
            return $cache = null;
        }
        try {
            $user = Db::name('users')->where('id', $id)->where('status', 1)->find();
        } catch (\Throwable $e) {
            return $cache = null;
        }
        return $cache = $user ?: null;
    }
}

if (!function_exists('is_admin')) {
    function is_admin(?array $user = null): bool
    {
        $user = $user ?? current_user();
        if (!$user) {
            return false;
        }
        if (($user['role'] ?? '') === 'admin') {
            return true;
        }
        return (int) ($user['role_id'] ?? 0) === 1;
    }
}

if (!function_exists('reply_time_text')) {
    /**
     * 回帖时间的显示文本，详细程度由后台「回帖时间显示」决定
     * date     → 2026-12-18
     * datetime → 2026-12-18 09:30
     */
    function reply_time_text($datetime): string
    {
        $t = trim((string) $datetime);
        if ($t === '') {
            return '';
        }
        $mode = (string) setting('reply_time_format', 'datetime');
        return $mode === 'date' ? mb_substr($t, 0, 10) : mb_substr($t, 0, 16);
    }
}

if (!function_exists('can_see_hidden')) {
    /**
     * 是否能看到被举报处理过的内容（软删除）
     * 只有拥有「进入管理后台」权限的人可见，普通用户一律看不到
     */
    function can_see_hidden(?array $user = null): bool
    {
        $user = $user ?? current_user();
        if (!$user) {
            return false;
        }
        return is_admin($user) || can('admin.access', $user);
    }
}

if (!function_exists('role_of')) {
    /** 读取角色（含权限数组） */
    function role_of(?array $user = null): ?array
    {
        static $cache = [];
        $user = $user ?? current_user();
        if (!$user) {
            return null;
        }
        $rid = (int) ($user['role_id'] ?? 0);
        if ($rid <= 0) {
            $rid = ($user['role'] ?? '') === 'admin' ? 1 : 3;
        }
        if (isset($cache[$rid])) {
            return $cache[$rid];
        }
        try {
            $role = Db::name('roles')->where('id', $rid)->find();
        } catch (\Throwable $e) {
            $role = null;
        }
        if ($role) {
            $role['perms'] = json_decode((string) $role['perms'], true) ?: [];
        }
        return $cache[$rid] = $role;
    }
}

if (!function_exists('can')) {
    /** 是否有某个权限 */
    function can(string $perm, ?array $user = null): bool
    {
        $user = $user ?? current_user();
        if (!$user) {
            return false;
        }
        $role = role_of($user);
        if (!$role) {
            return ($user['role'] ?? '') === 'admin';
        }
        if (!empty($role['is_admin']) && (int) $role['id'] === 1) {
            return true;
        }
        return in_array($perm, $role['perms'] ?? [], true);
    }
}

if (!function_exists('avatar_url')) {
    function avatar_url(?array $user): string
    {
        if ($user && !empty($user['avatar'])) {
            return $user['avatar'];
        }
        return '/assets/img/avatar.svg';
    }
}

if (!function_exists('avatar_char')) {
    /** 无头像时取昵称首字，昵称为空则取用户名首字母（大写） */
    function avatar_char(?string $name, ?string $username = ''): string
    {
        $name = trim((string) $name);
        if ($name !== '') {
            return mb_strtoupper(mb_substr($name, 0, 1));
        }
        $username = trim((string) $username);
        if ($username !== '') {
            return mb_strtoupper(mb_substr($username, 0, 1));
        }
        return 'U';
    }
}

if (!function_exists('avatar_html')) {
    /** 统一头像输出：有头像出 img，无头像出头字圆形块 */
    function avatar_html($avatar = '', ?string $name = '', ?string $username = '', string $class = 'avatar', string $alt = '', string $attrs = ''): string
    {
        $avatar = trim((string) $avatar);
        $class  = htmlspecialchars(trim($class) ?: 'avatar', ENT_QUOTES, 'UTF-8');
        $name   = (string) $name;
        $alt    = htmlspecialchars($alt !== '' ? $alt : ($name !== '' ? $name : (string) $username), ENT_QUOTES, 'UTF-8');
        $attrs  = trim($attrs) !== '' ? ' ' . $attrs : '';

        if ($avatar !== '') {
            return '<img class="' . $class . '" src="' . htmlspecialchars($avatar, ENT_QUOTES, 'UTF-8') . '" alt="' . $alt . '"' . $attrs . ' loading="lazy">';
        }

        $palette = [
            ['#5b8def', '#3d6fe0'],
            ['#f0a24b', '#e0812f'],
            ['#54b98c', '#2f9b6c'],
            ['#a480e0', '#8a5fd0'],
            ['#e2778f', '#cf566f'],
            ['#4bb6c4', '#319aa8'],
            ['#7d8f9e', '#5f7180'],
        ];
        $seed = crc32($name !== '' ? $name : (string) $username);
        $pair = $palette[$seed % count($palette)];
        $char = avatar_char($name, (string) $username);
        $style = 'background:linear-gradient(135deg,' . $pair[0] . ',' . $pair[1] . ')';

        return '<span class="' . $class . ' avatar-ch" style="' . $style . '" aria-label="' . $alt . '"' . $attrs . '>' . htmlspecialchars($char, ENT_QUOTES, 'UTF-8') . '</span>';
    }
}

if (!function_exists('identity_conflict')) {
    /**
     * 用户名 / 昵称 / 邮箱 三者全局互斥（含他人待审昵称）
     *
     * @param string $field    username | nickname | email
     * @param string $value    待检查的值
     * @param int    $exceptId 排除的用户 id（自己改资料时传自己的 id）
     * @return string 冲突说明；返回空字符串表示可用
     */
    function identity_conflict(string $field, string $value, int $exceptId = 0): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }

        $labels = ['username' => '用户名', 'nickname' => '昵称', 'email' => '邮箱'];
        $label  = $labels[$field] ?? '资料';

        try {
            $q = Db::name('users')->where(function ($w) use ($value) {
                $w->where('username', $value)
                    ->whereOr('nickname', $value)
                    ->whereOr('pending_nickname', $value)
                    ->whereOr('email', $value);
            });
            if ($exceptId > 0) {
                $q->where('id', '<>', $exceptId);
            }
            $hit = $q->field('id,username,nickname,pending_nickname,email')->find();
        } catch (\Throwable $e) {
            return '';
        }

        if (!$hit) {
            return '';
        }

        $names = [
            'username'         => '用户名',
            'nickname'         => '昵称',
            'pending_nickname' => '昵称（他人待审）',
            'email'            => '邮箱',
        ];
        foreach ($names as $k => $name) {
            $cur = (string) ($hit[$k] ?? '');
            if ($cur === '' || mb_strtolower($cur) !== mb_strtolower($value)) {
                continue;
            }
            if ($k === $field) {
                return $label . '「' . $value . '」已被占用';
            }
            return $label . '「' . $value . '」与已有' . $name . '重复';
        }

        return $label . '「' . $value . '」已被占用';
    }
}

if (!function_exists('fmt_num')) {
    /** 3288 -> 3,288 */
    function fmt_num($n): string
    {
        return number_format((int) $n);
    }
}

if (!function_exists('time_ago')) {
    function time_ago(?string $datetime): string
    {
        if (!$datetime) {
            return '';
        }
        $ts   = strtotime($datetime);
        $diff = time() - $ts;

        if ($diff < 60) {
            return '刚刚';
        }
        if ($diff < 3600) {
            return floor($diff / 60) . ' 分钟前';
        }
        if ($diff < 86400) {
            return floor($diff / 3600) . ' 小时前';
        }
        if ($diff < 86400 * 7) {
            return floor($diff / 86400) . ' 天前';
        }
        return date('n月j日', $ts);
    }
}

if (!function_exists('setting')) {
    function setting(string $name, string $default = ''): string
    {
        static $cache = null;
        if ($cache === null) {
            $cache = [];
            try {
                foreach (Db::name('settings')->select()->toArray() as $row) {
                    $cache[$row['name']] = $row['value'];
                }
            } catch (\Throwable $e) {
                $cache = [];
            }
        }
        return isset($cache[$name]) && $cache[$name] !== '' ? $cache[$name] : $default;
    }
}

if (!function_exists('view_rule')) {
    /** 阅读数统计规则：every 每次都记 / day 每天一次 / hour 每小时一次 / h12 每12小时一次 */
    function view_rule(): string
    {
        $r = setting('view_rule', 'day');
        return in_array($r, ['every', 'day', 'hour', 'h12'], true) ? $r : 'day';
    }
}

if (!function_exists('view_rule_seconds')) {
    /** 规则对应的去重时间窗（秒），every 返回 0 */
    function view_rule_seconds(string $rule): int
    {
        switch ($rule) {
            case 'hour': return 3600;
            case 'h12':  return 43200;
            case 'day':  return 86400;
            default:     return 0;
        }
    }
}

if (!function_exists('view_visitor_key')) {
    /** 阅读去重用的访客标识：登录用户按账号，游客按 cookie 访客号，兜底 IP+UA */
    function view_visitor_key(): string
    {
        if ($me = current_user()) {
            return 'u' . (int) $me['id'];
        }
        $vid = (string) ($_COOKIE['syr_vid'] ?? '');
        if (!preg_match('/^[a-f0-9]{16,64}$/', $vid)) {
            $vid = bin2hex(random_bytes(8));
            if (!headers_sent()) {
                setcookie('syr_vid', $vid, [
                    'expires'  => time() + 86400 * 365,
                    'path'     => '/',
                    'httponly' => true,
                    'samesite' => 'Lax',
                ]);
            }
            $_COOKIE['syr_vid'] = $vid;
        }
        return 'v' . $vid;
    }
}

if (!function_exists('view_hits_ensure')) {
    function view_hits_ensure(): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        try {
            Db::execute("CREATE TABLE IF NOT EXISTS `view_hits` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `kind` VARCHAR(16) NOT NULL DEFAULT '',
                `target_id` INT UNSIGNED NOT NULL DEFAULT 0,
                `visitor` VARCHAR(64) NOT NULL DEFAULT '',
                `last_at` INT UNSIGNED NOT NULL DEFAULT 0,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uk_hit` (`kind`, `target_id`, `visitor`),
                KEY `idx_last` (`last_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        } catch (\Throwable $e) {
            // 建表失败不阻断浏览
        }
    }
}

if (!function_exists('view_should_count')) {
    /**
     * 按后台规则判断这次浏览是否计入阅读数
     * @param string $kind  articles / topics
     */
    function view_should_count(string $kind, int $targetId): bool
    {
        if ($targetId <= 0) {
            return false;
        }
        $rule = view_rule();
        if ($rule === 'every') {
            return true;
        }

        $window  = view_rule_seconds($rule);
        $visitor = view_visitor_key();
        $now     = time();
        view_hits_ensure();

        try {
            $row = Db::name('view_hits')
                ->where('kind', $kind)->where('target_id', $targetId)->where('visitor', $visitor)
                ->find();

            if ($row) {
                if ($now - (int) $row['last_at'] < $window) {
                    return false;
                }
                Db::name('view_hits')->where('id', $row['id'])->update(['last_at' => $now]);
            } else {
                Db::name('view_hits')->insert([
                    'kind' => $kind, 'target_id' => $targetId, 'visitor' => $visitor, 'last_at' => $now,
                ]);
            }

            // 偶尔清理 180 天前的记录，避免表无限增长
            if (random_int(1, 500) === 1) {
                Db::name('view_hits')->where('last_at', '<', $now - 86400 * 180)->delete();
            }
        } catch (\Throwable $e) {
            // 表异常时按"计入"处理，宁可多记也不漏记
            return true;
        }

        return true;
    }
}

if (!function_exists('watermark_config')) {
    /** 水印配置 */
    function watermark_config(): array
    {
        return [
            'enable'  => (int) setting('watermark_enable', '0') === 1,
            'type'    => setting('watermark_type', 'text') === 'image' ? 'image' : 'text',
            'text'    => setting('watermark_text', setting('site_name', '探索者笔记')),
            'pos'     => setting('watermark_pos', 'br'),
            'size'    => max(10, min(96, (int) setting('watermark_size', 24))),
            'opacity' => max(10, min(100, (int) setting('watermark_opacity', 60))),
            'image'   => setting('watermark_image', ''),
            'font'    => setting('watermark_font', ''),
        ];
    }
}

if (!function_exists('watermark_font_file')) {
    /** 找一个能显示中文的字体 */
    function watermark_font_file(): string
    {
        static $found = null;
        if ($found !== null) {
            return $found;
        }
        $custom = (string) setting('watermark_font', '');
        $root   = app()->getRootPath();
        $cands  = [];
        if ($custom !== '') {
            $cands[] = $custom;
            $cands[] = $root . 'public/' . ltrim($custom, '/');
        }
        foreach (['watermark.ttf', 'watermark.ttc', 'wqy-microhei.ttc', 'NotoSansSC.ttf'] as $f) {
            $cands[] = $root . 'public/assets/fonts/' . $f;
        }
        foreach ([
            '/usr/share/fonts/truetype/wqy/wqy-microhei.ttc',
            '/usr/share/fonts/wqy-microhei/wqy-microhei.ttc',
            '/usr/share/fonts/wqy-zenhei/wqy-zenhei.ttc',
            '/usr/share/fonts/truetype/droid/DroidSansFallbackFull.ttf',
            '/usr/share/fonts/opentype/noto/NotoSansCJK-Regular.ttc',
            '/usr/share/fonts/truetype/noto/NotoSansCJK-Regular.ttc',
            'C:/Windows/Fonts/msyh.ttc',
            'C:/Windows/Fonts/simhei.ttf',
        ] as $f) {
            $cands[] = $f;
        }
        foreach ($cands as $f) {
            if ($f && @is_file($f)) {
                return $found = $f;
            }
        }
        return $found = '';
    }
}

if (!function_exists('image_watermark')) {
    /**
     * 给已保存的图片加水印（原地覆盖），失败静默返回 false，不影响上传
     */
    function image_watermark(string $absFile, string $ext): bool
    {
        $cfg = watermark_config();
        if (!$cfg['enable'] || !extension_loaded('gd') || !@is_file($absFile)) {
            return false;
        }
        $ext = strtolower($ext);
        if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) {
            return false; // gif 等不动
        }

        $info = @getimagesize($absFile);
        if (!$info) {
            return false;
        }
        [$w, $h] = $info;
        if ($w < 160 || $h < 160) {
            return false; // 小图不加水印，避免糊
        }

        try {
            switch ($ext) {
                case 'jpg':
                case 'jpeg':
                    $im = @imagecreatefromjpeg($absFile);
                    break;
                case 'png':
                    $im = @imagecreatefrompng($absFile);
                    break;
                default:
                    $im = @imagecreatefromwebp($absFile);
            }
        } catch (\Throwable $e) {
            return false;
        }
        if (!$im) {
            return false;
        }
        imagealphablending($im, true);
        imagesavealpha($im, true);

        $pad = max(10, (int) round(min($w, $h) * 0.03));
        $alpha = (int) round(127 - 127 * $cfg['opacity'] / 100); // 0 不透明，127 全透明
        $ok = false;

        if ($cfg['type'] === 'image') {
            $wmFile = (string) $cfg['image'];
            if ($wmFile !== '') {
                $path = $wmFile;
                if (!preg_match('#^(https?:)?//#', $path)) {
                    $path = app()->getRootPath() . 'public/' . ltrim(parse_url($path, PHP_URL_PATH) ?: $path, '/');
                }
                if (@is_file($path)) {
                    $wm = @imagecreatefromstring((string) file_get_contents($path));
                    if ($wm) {
                        $wmW = imagesx($wm);
                        $wmH = imagesy($wm);
                        $maxW = (int) min($w * 0.35, 320);
                        $scale = $maxW / max(1, $wmW);
                        $nw = max(1, (int) round($wmW * $scale));
                        $nh = max(1, (int) round($wmH * $scale));
                        [$dx, $dy] = watermark_position($cfg['pos'], $w, $h, $nw, $nh, $pad);
                        // 先缩放到临时画布
                        $tmp = imagecreatetruecolor($nw, $nh);
                        imagealphablending($tmp, false);
                        imagesavealpha($tmp, true);
                        imagefill($tmp, 0, 0, imagecolorallocatealpha($tmp, 0, 0, 0, 127));
                        imagecopyresampled($tmp, $wm, 0, 0, 0, 0, $nw, $nh, $wmW, $wmH);
                        imagecopymerge($im, $tmp, $dx, $dy, 0, 0, $nw, $nh, $cfg['opacity']);
                        imagedestroy($tmp);
                        imagedestroy($wm);
                        $ok = true;
                    }
                }
            }
        } else {
            $text = (string) $cfg['text'];
            $font = watermark_font_file();
            if ($text !== '' && $font !== '') {
                // 字号随图片大小自适应，避免大图字太小、小图糊成一片
                $scale = max($w, $h) / 900;
                $size  = (int) max(13, min(120, round($cfg['size'] * max(0.8, min(2.6, $scale)))));
                $box  = @imagettfbbox($size, 0, $font, $text);
                if ($box) {
                    $tw = abs($box[2] - $box[0]);
                    $th = abs($box[7] - $box[1]);
                    [$dx, $dy] = watermark_position($cfg['pos'], $w, $h, $tw, $th, $pad);
                    $dy += $th; // 基线偏移
                    // 阴影 + 主文字，保证深浅背景都能看清
                    $shadow = imagecolorallocatealpha($im, 0, 0, 0, $alpha);
                    $main   = imagecolorallocatealpha($im, 255, 255, 255, $alpha);
                    @imagettftext($im, $size, 0, $dx + 1, $dy + 1, $shadow, $font, $text);
                    @imagettftext($im, $size, 0, $dx, $dy, $main, $font, $text);
                    $ok = true;
                }
            }
        }

        if ($ok) {
            switch ($ext) {
                case 'jpg':
                case 'jpeg':
                    imagejpeg($im, $absFile, 90);
                    break;
                case 'png':
                    imagepng($im, $absFile, 6);
                    break;
                default:
                    imagewebp($im, $absFile, 90);
            }
        }
        imagedestroy($im);

        return $ok;
    }
}

if (!function_exists('watermark_position')) {
    /** 九宫格坐标：tl tc tr ml mc mr bl bc br */
    function watermark_position(string $pos, int $w, int $h, int $tw, int $th, int $pad): array
    {
        $left   = $pad;
        $center = (int) round(($w - $tw) / 2);
        $right  = $w - $tw - $pad;
        $top    = $pad;
        $middle = (int) round(($h - $th) / 2);
        $bottom = $h - $th - $pad;

        switch ($pos) {
            case 'tl': return [$left, $top];
            case 'tc': return [$center, $top];
            case 'tr': return [$right, $top];
            case 'ml': return [$left, $middle];
            case 'mc': return [$center, $middle];
            case 'mr': return [$right, $middle];
            case 'bl': return [$left, $bottom];
            case 'bc': return [$center, $bottom];
            default:   return [$right, $bottom];
        }
    }
}

if (!function_exists('pwd_params')) {
    /** 密码哈希参数：Argon2id（内存困难型），PHP 不支持时退回 bcrypt cost=12 */
    function pwd_params(): array
    {
        if (defined('PASSWORD_ARGON2ID')) {
            // threads 固定为 1：部分服务器的 libargon2 实现不允许多线程，会抛 ValueError
            return ['memory_cost' => 65536, 'time_cost' => 4, 'threads' => 1];
        }
        return ['cost' => 12];
    }

    function pwd_algo(): string|int
    {
        return defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;
    }

    /**
     * 全局密钥（pepper）：随机生成后存 settings 表，与数据库同生命周期，
     * 多机共用同一套 .env/DB 时自动一致；库泄露但源码/库分离时无法离线爆破。
     */
    function pwd_pepper(): string
    {
        static $p = null;
        if ($p !== null) {
            return $p;
        }
        $p = setting('pwd_pepper');
        if ($p !== '') {
            return $p;
        }
        $p = bin2hex(random_bytes(32));
        try {
            Db::name('settings')->insert(['name' => 'pwd_pepper', 'value' => $p]);
        } catch (\Throwable $e) {
            try {
                $row = Db::name('settings')->where('name', 'pwd_pepper')->find();
                if ($row && !empty($row['value'])) {
                    $p = (string) $row['value'];
                }
            } catch (\Throwable $e2) {
            }
        }
        return $p;
    }

    /** 生成带盐（password_hash 内置随机盐）+ 全局 pepper 的密码哈希，P2: 前缀标记 pepper 版本 */
    function pwd_hash(string $plain): string
    {
        $hash = password_hash(pwd_pepper() . $plain, pwd_algo(), pwd_params());
        return 'P2:' . $hash;
    }

    /** 校验密码，兼容历史无 pepper 的 bcrypt / md5 数据；底层不支持旧参数时兜底为 false */
    function pwd_verify(string $plain, string $hash): bool
    {
        $hash = (string) $hash;
        if ($hash === '' || $plain === '') {
            return false;
        }
        if (strncmp($hash, 'P2:', 3) === 0) {
            try {
                return password_verify(pwd_pepper() . $plain, substr($hash, 3));
            } catch (\Throwable $e) {
                return false;
            }
        }
        try {
            if (password_verify($plain, $hash)) {
                return true;
            }
        } catch (\Throwable $e) {
            return false;
        }
        return strlen($hash) === 32 && hash_equals($hash, md5($plain));
    }

    /** 是否需要重新哈希（算法/参数/pepper 版本升级）；旧参数不被支持时按需升级处理 */
    function pwd_needs_rehash(string $hash): bool
    {
        $hash = (string) $hash;
        if (strncmp($hash, 'P2:', 3) !== 0) {
            return true;
        }
        try {
            return password_needs_rehash(substr($hash, 3), pwd_algo(), pwd_params());
        } catch (\Throwable $e) {
            return true;
        }
    }

    /** 密码强度：至少 8 位，且同时含字母与数字（或符号） */
    function pwd_strength_error(string $plain): string
    {
        if (strlen($plain) < 8) {
            return '密码至少 8 位';
        }
        if (strlen($plain) > 72) {
            return '密码最长 72 位';
        }
        if (!preg_match('/[A-Za-z]/', $plain) || !preg_match('/[0-9]/', $plain)) {
            return '密码需同时包含字母和数字';
        }
        return '';
    }
}

if (!function_exists('list_mode')) {
    /** 列表翻页方式：pager（页码） / more（加载更多），后台可切换 */
    function list_mode(string $scope = 'blog'): string
    {
        $v = setting('list_mode_' . $scope, 'pager');
        return $v === 'more' ? 'more' : 'pager';
    }
}

if (!function_exists('md_to_html')) {
    /** 极简 Markdown 渲染：标题、加粗、斜体、行内代码、图片、链接、引用、列表、段落 */
    function md_to_html(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", trim($text));
        if ($text === '') {
            return '';
        }

        // 已经是 HTML（迁移内容 / 富文本）时直接输出
        if (preg_match('#<(p|div|img|br|ul|ol|li|blockquote|h[1-6]|strong|em|a|span|pre|code)\b#i', $text)) {
            return $text;
        }
        $lines   = explode("\n", $text);
        $html    = [];
        $inList  = false;
        $inQuote = false;

        $inline = function (string $s): string {
            $s = htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
            $s = preg_replace('/!\[([^\]]*)\]\(([^)\s]+)\)/u', '<img src="$2" alt="$1" loading="lazy">', $s);
            $s = preg_replace('/\[([^\]]+)\]\(([^)\s]+)\)/u', '<a href="$2" target="_blank" rel="nofollow noopener">$1</a>', $s);
            $s = preg_replace('/\*\*([^*]+)\*\*/u', '<strong>$1</strong>', $s);
            $s = preg_replace('/(?<!\*)\*([^*]+)\*(?!\*)/u', '<em>$1</em>', $s);
            $s = preg_replace('/`([^`]+)`/u', '<code>$1</code>', $s);
            return $s;
        };

        foreach ($lines as $line) {
            $line = rtrim($line);
            if ($line === '') {
                if ($inList) { $html[] = '</ul>'; $inList = false; }
                if ($inQuote) { $html[] = '</blockquote>'; $inQuote = false; }
                continue;
            }
            if (preg_match('/^(#{1,4})\s+(.*)$/u', $line, $m)) {
                if ($inList) { $html[] = '</ul>'; $inList = false; }
                $level  = min(4, strlen($m[1]) + 1);
                $html[] = "<h{$level}>" . $inline($m[2]) . "</h{$level}>";
                continue;
            }
            if (preg_match('/^>\s?(.*)$/u', $line, $m)) {
                if ($inList) { $html[] = '</ul>'; $inList = false; }
                if (!$inQuote) { $html[] = '<blockquote>'; $inQuote = true; }
                $html[] = '<p>' . $inline($m[1]) . '</p>';
                continue;
            }
            if (preg_match('/^[-*]\s+(.*)$/u', $line, $m)) {
                if ($inQuote) { $html[] = '</blockquote>'; $inQuote = false; }
                if (!$inList) { $html[] = '<ul>'; $inList = true; }
                $html[] = '<li>' . $inline($m[1]) . '</li>';
                continue;
            }
            if (preg_match('/^\d+\.\s+(.*)$/u', $line, $m)) {
                if ($inQuote) { $html[] = '</blockquote>'; $inQuote = false; }
                if (!$inList) { $html[] = '<ul>'; $inList = true; }
                $html[] = '<li>' . $inline($m[1]) . '</li>';
                continue;
            }
            if ($inList) { $html[] = '</ul>'; $inList = false; }
            if ($inQuote) { $html[] = '</blockquote>'; $inQuote = false; }
            $html[] = '<p>' . $inline($line) . '</p>';
        }
        if ($inList) { $html[] = '</ul>'; }
        if ($inQuote) { $html[] = '</blockquote>'; }
        return implode("\n", $html);
    }
}

if (!function_exists('flarum_to_html')) {
    /**
     * 把 Flarum（s9e TextFormatter）XML 内容转成标准 HTML。
     * 支持：r / t / e / i / s / b / u / del / CODE / QUOTE / LIST / LIST-ITEM / IMG / URL / H1-6 / HR / SPOILER
     */
    function flarum_to_html(string $text): string
    {
        if (stripos($text, '<r>') === false && stripos($text, '</r>') === false
            && !preg_match('#</?(IMG|URL|QUOTE|LIST|CODE|SPOILER|H[1-6])\b#', $text)) {
            return $text;
        }

        // 外层包裹
        $text = preg_replace('#^\s*<r>#i', '', $text);
        $text = preg_replace('#</r>\s*$#i', '', $text);

        // 自闭合 / 带属性标签
        $text = preg_replace_callback('#<IMG\b([^>]*)>#i', function ($m) {
            $attr = $m[1];
            $src  = preg_match('#src="([^"]*)"#i', $attr, $s) ? $s[1] : '';
            $alt  = preg_match('#alt="([^"]*)"#i', $attr, $a) ? $a[1] : '';
            $title = preg_match('#title="([^"]*)"#i', $attr, $t) ? $t[1] : '';
            if ($src === '') {
                return '';
            }
            return '<img src="' . $src . '" alt="' . $alt . '"' . ($title ? ' title="' . $title . '"' : '') . '" loading="lazy">';
        }, $text);
        $text = preg_replace('#<EMOJI\b[^>]*>#i', '', $text);
        $text = preg_replace('#</EMOJI>#i', '', $text);
        $text = preg_replace('#<HR\b[^>]*>#i', '<hr>', $text);

        // URL 标签
        $text = preg_replace_callback('#<URL\b([^>]*)>(.*?)</URL>#is', function ($m) {
            $url = preg_match('#url="([^"]*)"#i', $m[1], $u) ? $u[1] : '';
            if ($url === '') {
                return $m[2];
            }
            return '<a href="' . $url . '" target="_blank" rel="nofollow noopener">' . $m[2] . '</a>';
        }, $text);
        $text = preg_replace_callback('#<URL\b([^>]*)/>#i', function ($m) {
            $url = preg_match('#url="([^"]*)"#i', $m[1], $u) ? $u[1] : '';
            return $url ? '<a href="' . $url . '" target="_blank" rel="nofollow noopener">' . $url . '</a>' : '';
        }, $text);

        // 块级标签映射
        $map = [
            'QUOTE'     => 'blockquote',
            'CODE'      => 'pre',
            'LIST'      => 'ul',
            'LIST-ITEM' => 'li',
            'SPOILER'   => 'details',
            'H1'        => 'h2',
            'H2'        => 'h3',
            'H3'        => 'h4',
        ];
        foreach ($map as $from => $to) {
            $text = preg_replace('#<' . $from . '\b[^>]*>#i', '<' . $to . '>', $text);
            $text = preg_replace('#</' . $from . '>#i', '</' . $to . '>', $text);
        }

        // 行内标签
        $text = preg_replace('#<e\b[^>]*>#i', '<span class="fn-emoji">', $text);
        $text = preg_replace('#</e>#i', '</span>', $text);
        $text = preg_replace('#<t\b[^>]*>#i', '', $text);
        $text = preg_replace('#</t>#i', '', $text);
        $text = preg_replace('#<s\b[^>]*>#i', '<del>', $text);
        $text = preg_replace('#</s>#i', '</del>', $text);
        $text = preg_replace('#<i\b[^>]*>#i', '<em>', $text);
        $text = preg_replace('#</i>#i', '</em>', $text);
        $text = preg_replace('#<b\b[^>]*>#i', '<strong>', $text);
        $text = preg_replace('#</b>#i', '</strong>', $text);

        // 收藏/隐藏等插件标签直接去掉
        $text = preg_replace('#</?(TOPIC|THANKS|LIKE|BEST-ANSWER|COMMENT|MENTION)\b[^>]*>#i', '', $text);

        return $text;
    }
}

if (!function_exists('flarum_mentions')) {
    /**
     * Flarum 的 @ 提及语法转成标准 HTML：
     *   @"昵称"#p123 / @"昵称"#u12 / @昵称#p123
     * 能对上本地用户时输出用户主页链接。
     */
    function flarum_mentions(string $text): string
    {
        if (strpos($text, '@') === false) {
            return $text;
        }
        static $map = [];
        return preg_replace_callback('/@"?([^"\n<>]{1,30})"?#(?:p|u)(\d+)/u', function ($m) use (&$map) {
            $name = trim($m[1]);
            if ($name === '') {
                return '';
            }
            if (!array_key_exists($name, $map)) {
                $uid  = 0;
                $nick = $name;
                try {
                    $u = Db::name('users')->where('nickname', $name)->field('id,nickname')->find();
                    if (!$u) {
                        // 老数据可能写的是账号，统一显示成昵称
                        $u = Db::name('users')->where('username', $name)->field('id,nickname')->find();
                    }
                    if ($u) {
                        $uid  = (int) $u['id'];
                        $nick = (string) ($u['nickname'] ?: $name);
                    }
                } catch (\Throwable $e) {
                    $uid = 0;
                }
                $map[$name] = [$uid, $nick];
            }
            [$uid, $nick] = $map[$name];
            $inner = '@' . $nick;
            return $uid > 0
                ? '<a class="mention" href="/d/u/' . $uid . '">' . $inner . '</a>'
                : '<span class="mention">' . $inner . '</span>';
        }, $text);
    }
}

if (!function_exists('flarum_cleanup')) {
    /**
     * 清理迁移残留：<e>**</e> 这类被转义的 Markdown 加粗标记、零散 ** 与空标签
     */
    function flarum_cleanup(string $text): string
    {
        // 被包在 <e>/mention 里、只剩 ** 的空壳
        $text = preg_replace('#<e\b[^>]*>\s*\*\*\s*</e>#i', '', $text);
        $text = preg_replace('#<span class="mention">\s*\*\*\s*</span>#i', '', $text);
        $text = preg_replace('#<e\b[^>]*>\s*</e>#i', '', $text);

        // 剩下的成对 ** 当加粗，落单的直接去掉
        $text = preg_replace('/\*\*(?!\s)([^*<>\n]{1,200}?)\*\*/u', '<strong>$1</strong>', $text);
        $text = str_replace('**', '', $text);

        // 空的行内标签
        $text = preg_replace('#<(span|strong|em|del|u)[^>]*>\s*</\1>#i', '', $text);
        // 没有 <r> 包裹时残留的 Flarum 行内标签
        $text = preg_replace('#</?e\b[^>]*>#i', '', $text);
        $text = preg_replace('#</?t\b[^>]*>#i', '', $text);
        $text = preg_replace('#<s\b[^>]*>#i', '<del>', $text);
        $text = preg_replace('#</s>#i', '</del>', $text);
        $text = preg_replace('#<i\b[^>]*>#i', '<em>', $text);
        $text = preg_replace('#</i>#i', '</em>', $text);
        $text = preg_replace('#<b\b[^>]*>#i', '<strong>', $text);
        $text = preg_replace('#</b>#i', '</strong>', $text);
        // Flarum 的 <BR> / 自作聪明的大小写
        $text = preg_replace('#<BR\s*/?>#i', '<br>', $text);
        return $text;
    }
}

if (!function_exists('emoji_map')) {
    /** 常见表情短代码 → emoji（兼容 Flarum 迁移内容） */
    function emoji_map(): array
    {
        return [
            'smile' => '😄', 'smiley' => '😃', 'grin' => '😁', 'grinning' => '😀', 'laughing' => '😆',
            'joy' => '😂', 'rofl' => '🤣', 'sweat_smile' => '😅', 'wink' => '😉', 'blush' => '😊',
            'innocent' => '😇', 'heart_eyes' => '😍', 'kissing_heart' => '😘', 'yum' => '😋',
            'stuck_out_tongue' => '😛', 'stuck_out_tongue_winking_eye' => '😜', 'sunglasses' => '😎',
            'smirk' => '😏', 'unamused' => '😒', 'disappointed' => '😞', 'cry' => '😢', 'sob' => '😭',
            'angry' => '😠', 'rage' => '😡', 'scream' => '😱', 'fearful' => '😨', 'thinking' => '🤔',
            'flushed' => '😳', 'sleeping' => '😴', 'mask' => '😷', 'sunglass' => '😎',
            'thumbsup' => '👍', '+1' => '👍', 'thumbsdown' => '👎', '-1' => '👎', 'ok_hand' => '👌',
            'clap' => '👏', 'pray' => '🙏', 'muscle' => '💪', 'wave' => '👋', 'point_right' => '👉',
            'point_left' => '👈', 'point_up' => '☝️', 'point_down' => '👇', 'v' => '✌️', 'metal' => '🤘',
            'heart' => '❤️', 'broken_heart' => '💔', 'two_hearts' => '💕', 'sparkling_heart' => '💖',
            'kiss' => '💋', 'fire' => '🔥', 'star' => '⭐', 'star2' => '🌟', 'sparkles' => '✨',
            'zap' => '⚡', 'boom' => '💥', 'tada' => '🎉', 'gift' => '🎁', 'trophy' => '🏆',
            '100' => '💯', 'rocket' => '🚀', 'eyes' => '👀', 'ok' => '🆗', 'x' => '❌',
            'warning' => '⚠️', 'question' => '❓', 'exclamation' => '❗', 'bulb' => '💡',
            'camera' => '📷', 'beer' => '🍺', 'coffee' => '☕', 'rose' => '🌹', 'sunny' => '☀️',
            'moon' => '🌙', 'cat' => '🐱', 'dog' => '🐶',
        ];
    }
}

if (!function_exists('emoji_render')) {
    /**
     * 表情处理：
     * 1) Flarum 的 <e>:smile:</e>、裸 :smile: 短代码 → emoji
     * 2) 破损的代理对实体（&#55357;&#56832;）→ 正确的码点
     * 3) 已经是 emoji 字符或 &#128xxx; 实体的内容原样保留
     */
    function emoji_render(string $text): string
    {
        $map = emoji_map();

        // <e>:smile:</e> / <e>smile</e>
        $text = preg_replace_callback('#<e\b[^>]*>\s*:?([a-zA-Z0-9_+\-]{1,40}):?\s*</e>#u', function ($m) use ($map) {
            $key = strtolower($m[1]);

            return $map[$key] ?? $m[0];
        }, $text);

        // 裸短代码 :smile:（避免误伤 10:30 这类时间）
        $text = preg_replace_callback('/:([a-zA-Z][a-zA-Z0-9_+\-]{1,30}):/u', function ($m) use ($map) {
            $key = strtolower($m[1]);

            return $map[$key] ?? $m[0];
        }, $text);

        // 代理对实体合并成正常码点
        $text = preg_replace_callback('/&#(\d{5});&#(\d{5});/u', function ($m) {
            $hi = (int) $m[1];
            $lo = (int) $m[2];
            if ($hi >= 55296 && $hi <= 56319 && $lo >= 56320 && $lo <= 57343) {
                $cp = (($hi - 55296) << 10) + ($lo - 56320) + 0x10000;

                return mb_chr($cp, 'UTF-8');
            }

            return $m[0];
        }, $text);

        return $text;
    }
}

if (!function_exists('json_body')) {
    /**
     * Flarum 迁移遗留：正文被存成了 JSON（字符串数组 / 元数据对象）。
     * 返回段落数组；非 JSON 返回 null；JSON 里没有任何文字时返回空数组。
     */
    function json_body(string $raw): ?array
    {
        $s = trim($raw);
        if ($s === '' || ($s[0] !== '[' && $s[0] !== '{')) {
            return null;
        }
        $data = json_decode($s, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($data)) {
            return null;
        }
        $parts = [];
        $walk = function ($v) use (&$walk, &$parts) {
            if (is_string($v)) {
                $t = trim($v);
                if ($t !== '') {
                    $parts[] = $t;
                }
            } elseif (is_array($v)) {
                foreach ($v as $x) {
                    $walk($x);
                }
            }
        };
        $walk($data);

        return $parts;
    }
}

if (!function_exists('render_content')) {
    /**
     * 统一正文渲染：兼容 Flarum XML、WordPress 区块标签与普通 HTML / Markdown。
     */
    function render_content(string $content, string $alt = ''): string
    {
        $c = str_replace(["\r\n", "\r"], "\n", trim($content));
        if ($c === '') {
            return '';
        }

        // Flarum 遗留 JSON 正文（["...\u963f..."] 这类）先还原成文本
        $json = json_body($c);
        if ($json !== null) {
            if (!$json) {
                // 只剩 {"sticky":true} / [[4],[5]] 这类系统标记，没有正文
                return '<p class="r-text-empty">（这条内容在旧站里只有系统标记，没有正文）</p>';
            }
            $c = implode("\n\n", $json);
        }

        // Flarum 遗留标签
        $c = flarum_to_html($c);
        // 表情短代码 / 破损实体
        $c = emoji_render($c);
        // @ 提及（有些内容没有 <r> 包裹，所以放在这里统一处理）
        $c = flarum_mentions($c);
        // 迁移残留清理
        $c = flarum_cleanup($c);

        // 旧站（bbs.explorersnotes.com/assets/files）图片未迁移过来，直接放破图很难看，改成可读提示
        $c = preg_replace(
            '/<img\b[^>]*src=("|\')https?:\/\/d\.explorersnotes\.com\/assets\/files\/[^"\']*\1[^>]*>/i',
            '<span class="img-missing">（原图在旧站已失效）</span>',
            $c
        );
        // 旧站 Markdown 图片语法残留（[alt=…](`…url=…`)），能取到地址就转成图片，取不到就丢掉
        $c = preg_replace_callback(
            '/\[alt=[^\]]*\]\]?\([^)]*?url=(https?:\/\/[^\s"\'<>()]+?\.(?:jpg|jpeg|png|gif|webp))[^)]*\)/is',
            function ($m) {
                if (preg_match('~bbs\.explorersnotes\.com/assets/files~i', $m[1])) {
                    return '<span class="img-missing">（原图在旧站已失效）</span>';
                }
                return '<img src="' . htmlspecialchars($m[1], ENT_QUOTES) . '" alt="" loading="lazy">';
            },
            $c
        );

        // WordPress 区块注释与类名
        $c = preg_replace('/<!--\s*\/?wp:.*?-->/s', '', $c);
        $c = preg_replace('/<!--more-->/i', '', $c);
        $c = str_replace(['has-drop-cap', 'is-style-default'], '', $c);

        // 已知标签白名单外的标签一律剥离（保留 img/a/iframe/video 等）
        $allowed = 'p|div|span|br|hr|img|a|strong|b|em|i|u|s|del|ins|mark|sub|sup|blockquote|'
            . 'ul|ol|li|h[1-6]|pre|code|figure|figcaption|table|thead|tbody|tr|td|th|caption|'
            . 'iframe|video|audio|source|details|summary|small|big|center|img';
        $c = preg_replace('#<(?!/?(' . $allowed . ')\b)(/?)([a-zA-Z][a-zA-Z0-9-]*)([^>]*)>#', '', $c);

        // 单页只能有一个 h1（标题在模板里），正文里的 h1 一律降为 h2，避免「页面包含多个标题」
        $c = preg_replace('#<(/?)h1\b#i', '<$1h2', $c);

        // 兜底：如果没有块级标签，就按 Markdown / 纯文本处理
        if (!preg_match('#<(p|div|br|img|ul|ol|li|blockquote|h[1-6]|figure|table|iframe|pre)\b#i', $c)) {
            return content_seo_imgs(md_to_html($c), $alt);
        }

        return content_seo_imgs($c, $alt);
    }
}

if (!function_exists('content_seo_imgs')) {
    /**
     * 正文图片 SEO 兜底：补齐 alt（缺失或为空都补）、懒加载、异步解码。
     * Bing / 百度都会把 alt 为空算作 SEO 问题，正文里的图片大多来自旧站迁移，没有 alt。
     *
     * @param string $html 正文 HTML
     * @param string $alt  标题，作为 alt 兜底文案
     */
    function content_seo_imgs(string $html, string $alt = ''): string
    {
        if ($html === '' || stripos($html, '<img') === false) {
            return $html;
        }

        $base = trim(strip_tags($alt));
        $base = $base !== '' ? mb_substr($base, 0, 60) : '图片';

        $n = 0;
        $out = preg_replace_callback('#<img\b[^>]*>#i', function (array $m) use ($base, &$n) {
            $tag = $m[0];
            $n++;
            $text = $n === 1 ? $base : $base . '（图' . $n . '）';
            $text = htmlspecialchars($text, ENT_QUOTES, 'UTF-8');

            if (preg_match('#\balt\s*=\s*(["\'])(.*?)\1#is', $tag, $am)) {
                if (trim($am[2]) === '') {
                    $tag = str_replace($am[0], 'alt="' . $text . '"', $tag);
                }
            } else {
                $tag = preg_replace('#^<img#i', '<img alt="' . $text . '"', $tag, 1);
            }

            if (!preg_match('#\bloading\s*=#i', $tag)) {
                $tag = preg_replace('#^<img#i', '<img loading="lazy"', $tag, 1);
            }
            if (!preg_match('#\bdecoding\s*=#i', $tag)) {
                $tag = preg_replace('#^<img#i', '<img decoding="async"', $tag, 1);
            }

            return $tag;
        }, $html);

        return $out ?? $html;
    }
}

if (!function_exists('report_pending')) {
    /** 待处理举报数量（后台菜单角标用） */
    function report_pending(): int
    {
        static $n = null;
        if ($n !== null) {
            return $n;
        }
        try {
            $n = (int) Db::name('reports')->where('status', 0)->count();
        } catch (\Throwable $e) {
            $n = 0;
        }
        return $n;
    }
}

if (!function_exists('csrf_token')) {
    function csrf_token(): string
    {
        $token = session('_csrf');
        if (!$token) {
            $token = bin2hex(random_bytes(16));
            session('_csrf', $token);
        }
        return $token;
    }
}

/* ---------------- 邮件模板（后台可改） ---------------- */

if (!function_exists('mail_scenes')) {
    /** 邮件模板场景（批量发送 / 自动通知共用） */
    function mail_scenes(): array
    {
        return [
            'reset'    => '找回密码 / 安全重置',
            'activate' => '注册邮箱激活',
            'reply'    => '被回复提醒',
            'mention'  => '被 @ 提醒',
            'deleted'  => '内容被删除提醒',
            'report'   => '举报处理结果',
            'security' => '账号安全提醒',
            'login'    => '异地登录提醒',
            'recommend' => '内容推荐 / 精选推送',
            'notice'   => '自定义通知',
        ];
    }
}

if (!function_exists('mail_default_tpl')) {
    /**
     * 各场景的默认模板
     * @return array ['subject','body','format','btn_text']
     */
    function mail_default_tpl(string $scene): array
    {
        $info = function (string $label, string $value) {
            return '<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="margin:0 0 22px;border-collapse:separate;">'
                . '<tr><td style="padding:14px 18px;background:#f5f8ff;border:1px solid #e2ebfb;border-radius:10px;font-size:14px;line-height:1.7;color:#334155;">'
                . '<span style="display:block;font-size:12px;letter-spacing:.4px;color:#7b8ca6;margin-bottom:4px;">' . $label . '</span>'
                . '<b style="color:#0f172a;font-size:15px;">' . $value . '</b>'
                . '</td></tr></table>';
        };
        $quote = function (string $text) {
            return '<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="margin:0 0 22px;">'
                . '<tr><td style="padding:16px 20px;background:#fafbfd;border-left:3px solid #2563eb;border-radius:0 10px 10px 0;font-size:14px;line-height:1.9;color:#475569;">'
                . $text . '</td></tr></table>';
        };
        $p = function (string $text, string $style = '') {
            return '<p style="margin:0 0 18px;' . $style . '">' . $text . '</p>';
        };
        $hint = function (string $text) {
            return '<p style="margin:22px 0 0;padding-top:18px;border-top:1px solid #eef2f7;font-size:12.5px;line-height:1.85;color:#94a3b8;">' . $text . '</p>';
        };

        $map = [
            'reset' => [
                'subject'  => '【{site}】请重置你的登录密码',
                'btn_text' => '设置新密码',
                'body' => $p('{nickname}，你好：')
                    . $p('我们收到了你的密码重置请求。为保障账号安全，请点击下方按钮设置一个新的登录密码。')
                    . $info('链接有效期', '{expires} 前有效')
                    . $p('该链接仅可使用一次。如果你已经完成重置，可以忽略这封邮件。', 'color:#475569;')
                    . $hint('这不是你本人操作？那说明有人误填了你的邮箱，原密码不会被修改，你可以直接忽略本邮件。如反复收到，请联系站点管理员。'),
            ],
            'activate' => [
                'subject'  => '【{site}】请激活你的邮箱',
                'btn_text' => '激活邮箱',
                'body' => $p('{nickname}，你好：')
                    . $p('欢迎加入 <b>{site}</b>。你的账号还差最后一步 —— 验证邮箱，验证后即可正常发帖、回复和接收提醒。')
                    . $info('当前账号', '{email}')
                    . $p('点击下方按钮即可完成验证，链接长期有效。', 'color:#475569;')
                    . $hint('如果这不是你本人的注册行为，忽略本邮件即可，账号不会被激活。'),
            ],
            'reply' => [
                'subject'  => '【{site}】{actor} 回复了你',
                'btn_text' => '查看回复',
                'body' => $p('{nickname}，你好：')
                    . $p('<b>{actor}</b> 回复了你关注的内容：')
                    . $quote('{excerpt}')
                    . $p('回复会实时更新，点击下方按钮查看完整对话。', 'color:#475569;')
                    . $hint('你可以在「个人中心 → 通知设置」里关闭这类邮件提醒。'),
            ],
            'mention' => [
                'subject'  => '【{site}】{actor} 在内容中提到了你',
                'btn_text' => '查看内容',
                'body' => $p('{nickname}，你好：')
                    . $p('<b>{actor}</b> 在帖子里 @ 了你：')
                    . $quote('{excerpt}')
                    . $p('别让对方等太久，去看看并回一句吧。', 'color:#475569;')
                    . $hint('你可以在「个人中心 → 通知设置」里关闭这类邮件提醒。'),
            ],
            'deleted' => [
                'subject'  => '【{site}】你的内容已被处理',
                'btn_text' => '查看社区规范',
                'body' => $p('{nickname}，你好：')
                    . $p('你发布的内容因违反社区规范，已被删除或隐藏：')
                    . $quote('{excerpt}')
                    . $p('如果你认为这是误判，可以回复管理员说明情况。', 'color:#475569;')
                    . $hint('多次违规可能导致账号被限制发言，请遵守社区规范。'),
            ],
            'report' => [
                'subject'  => '【{site}】你的举报已有处理结果',
                'btn_text' => '返回社区',
                'body' => $p('{nickname}，你好：')
                    . $p('感谢你为社区环境出一份力，你提交的举报已完成处理：')
                    . $quote('{excerpt}')
                    . $p('我们会持续跟进违规内容，也欢迎继续举报。', 'color:#475569;')
                    . $hint('这条消息同时会出现在站内消息中心。'),
            ],
            'security' => [
                'subject'  => '【{site}】账号安全提醒',
                'btn_text' => '查看账号',
                'body' => $p('{nickname}，你好：')
                    . $p('你的账号刚刚发生了安全相关的变动：')
                    . $quote('{excerpt}')
                    . $info('发生时间', '{date}')
                    . $p('如果不是你本人操作，请立即重置密码并联系站点管理员。', 'color:#b42318;')
                    . $hint('为保护账号，安全提醒无法在通知设置中关闭。'),
            ],
            'notice' => [
                'subject'  => '【{site}】站点通知',
                'btn_text' => '前往站点',
                'body' => $p('{nickname}，你好：')
                    . $p('这里写通知内容 —— 支持加粗、颜色、列表、引用和链接，编辑器里的排版会原样出现在邮件里。')
                    . $quote('这是一段引用块，适合放公告要点或重要说明。')
                    . $p('—— {site} 团队', 'color:#475569;margin-bottom:0;'),
            ],
            'login' => [
                'subject'  => '【{site}】新设备登录提醒',
                'btn_text' => '立即修改密码',
                'body' => $p('{nickname}，你好：')
                    . $p('你的账号刚刚在一台新设备或新的网络环境下登录了：')
                    . $info('登录时间', '{date}')
                    . $info('IP 地址', '{ip}')
                    . $info('登录设备', '{device}')
                    . $p('如果这是你本人操作，可以忽略这封邮件。', 'color:#475569;')
                    . $p('如果不是你本人操作，请立即修改密码，并检查账号的绑定邮箱是否被更换。', 'color:#b42318;')
                    . $hint('为保护账号安全，异地登录提醒无法关闭。修改密码后系统还会再发一条站内消息确认。'),
            ],
            'recommend' => [
                'subject'  => '【{site}】为你精选：{rec_title}',
                'btn_text' => '阅读全文',
                'body' => $p('{nickname}，你好：')
                    . $p('这期我们在站里挑了一篇值得一读的内容，觉得你可能喜欢：')
                    . '{rec_card}'
                    . $p('点上面的标题或下方按钮都能直接打开原文。', 'color:#475569;')
                    . $p('—— {site} 编辑部', 'color:#475569;margin-bottom:0;')
                    . $hint('不想再收到这类推荐？可以在「个人中心 → 通知设置」里关闭推荐邮件。'),
            ],
        ];
        $t = $map[$scene] ?? ['subject' => '', 'btn_text' => '', 'body' => ''];
        return [
            'subject'  => $t['subject'],
            'body'     => $t['body'],
            'format'   => 'html',
            'btn_text' => $t['btn_text'],
        ];
    }
}

if (!function_exists('mail_scene_tpl')) {
    /** 读取某场景已保存的模板（没存过就用默认） */
    function mail_scene_tpl(string $scene): array
    {
        $def = mail_default_tpl($scene);
        $subject = (string) setting('mail_tpl_' . $scene . '_subject', '');
        $body = (string) setting('mail_tpl_' . $scene . '_body', '');
        return [
            'subject' => $subject !== '' ? $subject : $def['subject'],
            'body'    => $body !== '' ? $body : $def['body'],
        ];
    }
}

/* ---------------- 邮件模板库（mail_templates 表） ---------------- */

if (!function_exists('mail_template_seed')) {
    /** 建表 + 首次写入三条内置模板 */
    function mail_template_seed(): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        try {
            Db::execute("CREATE TABLE IF NOT EXISTS `mail_templates` (
                `id` INT NOT NULL AUTO_INCREMENT,
                `name` VARCHAR(100) NOT NULL DEFAULT '',
                `scene` VARCHAR(20) NOT NULL DEFAULT 'notice',
                `subject` VARCHAR(255) NOT NULL DEFAULT '',
                `body` LONGTEXT NULL,
                `format` VARCHAR(10) NOT NULL DEFAULT 'html',
                `btn_text` VARCHAR(50) NOT NULL DEFAULT '',
                `ttl` INT NOT NULL DEFAULT 30,
                `created_at` VARCHAR(25) NOT NULL DEFAULT '',
                `updated_at` VARCHAR(25) NOT NULL DEFAULT '',
                PRIMARY KEY (`id`),
                KEY `scene` (`scene`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

            // 老表补列
            $cols = [];
            foreach (Db::query('SHOW COLUMNS FROM `mail_templates`') as $c) {
                $cols[strtolower((string) $c['Field'])] = (string) $c['Type'];
            }
            if (!isset($cols['format'])) {
                Db::execute("ALTER TABLE `mail_templates` ADD COLUMN `format` VARCHAR(10) NOT NULL DEFAULT 'html'");
            }
            if (!isset($cols['btn_text'])) {
                Db::execute("ALTER TABLE `mail_templates` ADD COLUMN `btn_text` VARCHAR(50) NOT NULL DEFAULT ''");
            }

            $now = date('Y-m-d H:i:s');
            $exists = [];
            foreach (Db::name('mail_templates')->field('id,scene,format,btn_text,body,created_at,updated_at')->select()->toArray() as $row) {
                $exists[(string) $row['scene']] = $row;
            }

            foreach (mail_scenes() as $scene => $label) {
                $def = mail_default_tpl($scene);
                if (!isset($exists[$scene])) {
                    // 缺失场景：直接补一条内置模板
                    Db::name('mail_templates')->insert([
                        'name'       => $label,
                        'scene'      => $scene,
                        'subject'    => $def['subject'],
                        'body'       => $def['body'],
                        'format'     => $def['format'],
                        'btn_text'   => $def['btn_text'],
                        'ttl'        => 30,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                    continue;
                }
                // 未编辑过的内置模板升级为最新的 HTML 设计（老的纯文本行 / 缺按钮文案的行）
                $row = $exists[$scene];
                $unedited = (string) $row['created_at'] === (string) $row['updated_at'];
                $legacy   = stripos((string) $row['body'], 'role="presentation"') === false;
                $noBtn    = trim((string) ($row['btn_text'] ?? '')) === '';
                // 三个条件同时成立才认作「老内置纯文本模板」，避免误伤用户自己新建的模板
                if ($unedited && $legacy && $noBtn && mb_strlen((string) $row['body']) < 400) {
                    Db::name('mail_templates')->where('id', $row['id'])->update([
                        'name'     => $label,
                        'subject'  => $def['subject'],
                        'body'     => $def['body'],
                        'format'   => $def['format'],
                        'btn_text' => $def['btn_text'],
                    ]);
                }
            }
        } catch (\Throwable $e) {
            // 表建不起来时保持静默，页面仍可用默认模板
        }
    }
}

if (!function_exists('mail_templates')) {
    /** 全部模板（失败时退回内置默认，保证下拉不空） */
    function mail_templates(): array
    {
        mail_template_seed();
        try {
            $rows = Db::name('mail_templates')->order('id asc')->select()->toArray();
            if ($rows) {
                return $rows;
            }
        } catch (\Throwable $e) {
        }

        $out = [];
        $i = 1;
        foreach (mail_scenes() as $scene => $label) {
            $def = mail_default_tpl($scene);
            $out[] = [
                'id' => $i++, 'name' => $label, 'scene' => $scene,
                'subject' => $def['subject'], 'body' => $def['body'],
                'format' => 'html', 'btn_text' => $def['btn_text'], 'ttl' => 30,
            ];
        }
        return $out;
    }
}

if (!function_exists('mail_template')) {
    function mail_template(int $id): ?array
    {
        foreach (mail_templates() as $t) {
            if ((int) $t['id'] === $id) {
                return $t;
            }
        }
        return null;
    }
}

if (!function_exists('mail_template_for_scene')) {
    /** 按场景取第一条模板（自动通知用） */
    function mail_template_for_scene(string $scene): ?array
    {
        foreach (mail_templates() as $t) {
            if ((string) $t['scene'] === $scene) {
                return $t;
            }
        }
        return null;
    }
}

/* ---------------- 密码重置链接 ---------------- */

if (!function_exists('issue_reset_token')) {
    /**
     * 给用户签发一枚重置密码令牌
     * @param int $ttl 有效期（分钟）
     * @return array [token, 过期时间字符串]
     */
    function issue_reset_token(int $uid, int $ttl = 30): array
    {
        $token = bin2hex(random_bytes(24));
        $expires = date('Y-m-d H:i:s', time() + max(5, $ttl) * 60);
        Db::name('users')->where('id', $uid)->update([
            'reset_token'   => $token,
            'reset_expires' => $expires,
        ]);
        return [$token, $expires];
    }
}

if (!function_exists('reset_link')) {
    function reset_link(string $token): string
    {
        return site_base() . '/reset/' . $token;
    }
}

if (!function_exists('reset_token_ok')) {
    /** 校验令牌是否有效，返回用户行或 null */
    function reset_token_ok(string $token): ?array
    {
        $token = trim($token);
        if ($token === '' || !preg_match('/^[a-f0-9]{20,64}$/', $token)) {
            return null;
        }
        $u = Db::name('users')->where('reset_token', $token)->find();
        if (!$u) {
            return null;
        }
        $exp = (string) ($u['reset_expires'] ?? '');
        if ($exp === '' || strtotime($exp) < time()) {
            return null;
        }
        return $u;
    }
}

if (!function_exists('mail_body_to_html')) {
    /**
     * 邮件正文纯文本 → HTML：支持 [文字](链接)、**加粗**、换行分段
     */
    function mail_body_to_html(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $blocks = preg_split('/\n{2,}/', trim($text)) ?: [];
        $out = '';
        foreach ($blocks as $b) {
            $b = trim($b);
            if ($b === '') {
                continue;
            }
            $b = e($b);
            $b = preg_replace('/\[([^\]]+)\]\((https?:\/\/[^\s\)]+)\)/u', '<a href="$2" style="color:#1c60f3;text-decoration:underline;">$1</a>', $b);
            $b = preg_replace('/\*\*([^\*]+)\*\*/u', '<b>$1</b>', $b);
            $b = nl2br($b);
            $out .= '<p style="margin:0 0 12px;">' . $b . '</p>';
        }
        return $out;
    }
}

if (!function_exists('human_seconds')) {
    /** 秒数转「x 分 y 秒」 */
    function human_seconds(int $sec): string
    {
        $sec = max(0, $sec);
        if ($sec < 60) {
            return $sec . ' 秒';
        }
        if ($sec < 3600) {
            return intdiv($sec, 60) . ' 分 ' . ($sec % 60) . ' 秒';
        }
        return intdiv($sec, 3600) . ' 时 ' . intdiv($sec % 3600, 60) . ' 分';
    }
}

if (!function_exists('seo_desc')) {
    /**
     * 生成 80~155 字的 meta description：基准句开头，用标题/摘要补足长度
     */
    function seo_desc(string $base, $parts = [], int $min = 90, int $max = 155): string
    {
        $base = trim(preg_replace('/\s+/u', ' ', (string) $base));
        $out  = $base;

        $push = static function (string $t) use (&$out): void {
            $t = trim(preg_replace('/\s+/u', ' ', $t));
            if ($t === '' || mb_strpos($out, $t) !== false) {
                return;
            }
            $out = rtrim($out, '，,。 ') . '，' . $t;
        };

        if (is_string($parts)) {
            $parts = [$parts];
        }
        foreach ((array) $parts as $p) {
            if (mb_strlen($out) >= $min) {
                break;
            }
            if (is_array($p)) {
                $p = (string) ($p['title'] ?? $p['name'] ?? '');
            }
            if ((string) $p === '') {
                continue;
            }
            $push((string) $p);
        }

        if (mb_strlen($out) > $max) {
            $out = mb_substr($out, 0, $max - 1) . '…';
        }
        return $out;
    }
}

if (!function_exists('human_minutes')) {
    /**
     * 分钟数 → 自然时长文本，避免出现「3000 分钟」这种长数字
     * 45 → 45 分钟；60 → 1 小时；90 → 1 小时 30 分钟；1440 → 1 天；1500 → 1 天 1 小时
     */
    function human_minutes(int $minutes): string
    {
        $minutes = max(0, $minutes);
        if ($minutes < 60) {
            return $minutes . ' 分钟';
        }
        $days = intdiv($minutes, 1440);
        $hours = intdiv($minutes % 1440, 60);
        $mins = $minutes % 60;

        $out = [];
        if ($days > 0) {
            $out[] = $days . ' 天';
        }
        if ($hours > 0) {
            $out[] = $hours . ' 小时';
        }
        // 上了天就不再补分钟，避免「1 天 2 小时 37 分钟」太长
        if ($mins > 0 && $days === 0) {
            $out[] = $mins . ' 分钟';
        }

        return implode(' ', $out);
    }
}

if (!function_exists('mail_render')) {
    /** 替换邮件模板里的变量：{site} {nickname} {username} {email} {link} {expires} {date} */
    function mail_render(string $tpl, array $vars): string
    {
        $map = ['{date}' => date('Y-m-d H:i:s')];
        foreach ($vars as $k => $v) {
            if (!is_scalar($v) && $v !== null) {
                continue;
            }
            $map['{' . $k . '}'] = (string) $v;
        }
        return strtr($tpl, $map);
    }
}

/* ---------------- 邮件服务 ---------------- */

if (!function_exists('mail_config')) {
    /** SMTP 配置 */
    function mail_config(): array
    {
        return [
            'enable'    => (string) setting('mail_enable', '0') === '1',
            'host'      => (string) setting('mail_host', ''),
            'port'      => (int) setting('mail_port', '465'),
            'secure'    => (string) setting('mail_secure', 'ssl') ?: 'ssl',
            'user'      => (string) setting('mail_user', ''),
            'pass'      => (string) setting('mail_pass', ''),
            'from'      => (string) setting('mail_from', ''),
            'from_name' => (string) setting('mail_from_name', ''),
        ];
    }
}

if (!function_exists('mail_enabled')) {
    /** 邮件功能是否可用 */
    function mail_enabled(): bool
    {
        $c = mail_config();
        return $c['enable'] && $c['host'] !== '' && $c['from'] !== '';
    }
}

if (!function_exists('mail_html')) {
    /** 统一的邮件母版：高端卡片式排版（表格布局，兼容主流邮箱） */
    function mail_html(string $title, string $bodyHtml, string $btnText = '', string $btnUrl = ''): string
    {
        $site = e((string) setting('site_name', '探索者笔记'));
        $host = e(preg_replace('#^https?://#', '', site_base()));
        $font = "-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,'Helvetica Neue',Arial,'PingFang SC','Microsoft YaHei',sans-serif";

        $btn = '';
        if ($btnText !== '' && $btnUrl !== '') {
            $btn = '<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:26px 0 0;">'
                . '<tr><td align="center" bgcolor="#2563eb" style="border-radius:10px;background:#2563eb;box-shadow:0 6px 16px rgba(37,99,235,.24);">'
                . '<a href="' . e($btnUrl) . '" target="_blank" style="display:inline-block;padding:14px 36px;font-family:' . $font . ';font-size:15px;font-weight:600;color:#ffffff;text-decoration:none;border-radius:10px;letter-spacing:.4px;">' . e($btnText) . '</a>'
                . '</td></tr></table>'
                . '<p style="margin:18px 0 0;font-size:12px;line-height:1.8;color:#98a4b6;">按钮点不动时，把下面的链接复制到浏览器打开：<br>'
                . '<a href="' . e($btnUrl) . '" target="_blank" style="color:#2563eb;text-decoration:none;word-break:break-all;">' . e($btnUrl) . '</a></p>';
        }

        return '<div style="margin:0;padding:0;background:#eef2f8;">'
            . '<div style="display:none;max-height:0;overflow:hidden;opacity:0;color:transparent;">' . e($title) . ' · ' . $site . '</div>'
            . '<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="background:#eef2f8;padding:36px 14px;">'
            . '<tr><td align="center">'
            . '<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="600" style="width:100%;max-width:600px;background:#ffffff;border-radius:16px;overflow:hidden;border:1px solid #e2e8f2;">'
            . '<tr><td height="5" style="height:5px;background:#2563eb;background-image:linear-gradient(90deg,#2563eb 0%,#5b7cf7 55%,#8b5cf6 100%);font-size:0;line-height:0;">&nbsp;</td></tr>'
            . '<tr><td style="padding:24px 34px 0;">'
            . '<table role="presentation" cellpadding="0" cellspacing="0" border="0"><tr>'
            . '<td width="34" style="width:34px;height:34px;border-radius:9px;background:#eef4ff;color:#2563eb;font-size:16px;font-weight:700;text-align:center;line-height:34px;">' . mb_substr($site, 0, 1) . '</td>'
            . '<td style="padding-left:10px;font-family:' . $font . ';font-size:14px;font-weight:600;letter-spacing:.4px;color:#0f172a;">' . $site . '</td>'
            . '</tr></table>'
            . '</td></tr>'
            . '<tr><td style="padding:24px 34px 0;">'
            . '<h1 style="margin:0;font-family:' . $font . ';font-size:22px;line-height:1.45;font-weight:700;color:#0f172a;">' . e($title) . '</h1>'
            . '<div style="width:44px;height:3px;margin:16px 0 24px;background:#2563eb;border-radius:2px;font-size:0;line-height:0;">&nbsp;</div>'
            . '</td></tr>'
            . '<tr><td style="padding:0 34px 34px;font-family:' . $font . ';font-size:15px;line-height:1.95;color:#334155;">'
            . $bodyHtml . $btn
            . '</td></tr>'
            . '<tr><td style="padding:20px 34px 22px;background:#f8fafc;border-top:1px solid #e8edf6;font-family:' . $font . ';font-size:12px;line-height:1.85;color:#94a3b8;">'
            . '本邮件由系统自动发送，请勿直接回复。<br>'
            . $site . ' · ' . $host . '<br>发送时间：' . date('Y-m-d H:i')
            . '</td></tr>'
            . '</table>'
            . '<div style="max-width:600px;margin:16px auto 0;font-family:' . $font . ';font-size:11.5px;line-height:1.8;color:#a6b1c2;text-align:center;">'
            . '收到这封邮件是因为你在 ' . $site . ' 注册或订阅了提醒；如非本人操作，直接忽略即可。'
            . '</div>'
            . '</td></tr></table></div>';
    }
}

if (!function_exists('mail_scene_vars')) {
    /**
     * 每个场景能用的模板变量（变量名 => 说明）
     * 不同场景可用变量不同：只有对应场景会把这些值填进去
     */
    function mail_scene_vars(string $scene = ''): array
    {
        $common = [
            'site'     => '站点名称',
            'nickname' => '收件人昵称',
            'username' => '用户名',
            'email'    => '收件邮箱',
            'date'     => '发送时间',
            'link'     => '按钮链接',
        ];
        $map = [
            'reset'    => ['expires' => '失效时间点', 'expires_in' => '有效时长（如 30 分钟 / 2 小时）', 'excerpt' => '重置说明'],
            'activate' => ['expires' => '失效时间点', 'expires_in' => '有效时长'],
            'reply'    => ['actor' => '回复人', 'excerpt' => '回复摘要', 'title' => '主题标题'],
            'mention'  => ['actor' => '提及你的人', 'excerpt' => '内容摘要', 'title' => '主题标题'],
            'deleted'  => ['actor' => '操作人', 'excerpt' => '被处理内容摘要', 'title' => '主题标题'],
            'report'   => ['actor' => '处理人', 'excerpt' => '举报结果说明'],
            'security' => ['excerpt' => '变动说明'],
            'login'    => ['ip' => '登录 IP', 'device' => '登录设备', 'location' => '登录地点', 'excerpt' => '登录摘要'],
            'recommend' => [
                'rec_card'    => '推荐卡片（自动生成，不用手写）',
                'rec_title'   => '内容标题',
                'rec_excerpt' => '内容摘要',
                'rec_url'     => '内容链接',
                'rec_type'    => '内容类型（文章 / 帖子）',
                'rec_author'  => '作者',
                'rec_meta'    => '作者 · 时间 · 数据',
            ],
            'notice'   => ['actor' => '发送人', 'excerpt' => '内容摘要'],
        ];
        if ($scene === '') {
            $all = [];
            foreach ($map as $vars) {
                $all += $vars;
            }
            return array_merge($common, $all);
        }
        return array_merge($common, $map[$scene] ?? []);
    }
}

if (!function_exists('mail_render_html')) {
    /**
     * HTML 正文里的变量替换（变量值做转义，避免注入）
     * @param array $raw 需要原样输出的 HTML 片段 key => html
     */
    function mail_render_html(string $html, array $vars, array $raw = []): string
    {
        foreach ($raw as $k => $v) {
            $html = str_replace('{' . $k . '}', (string) $v, $html);
        }
        $safe = [];
        foreach ($vars as $k => $v) {
            if (isset($raw[$k])) {
                continue;
            }
            $safe['{' . $k . '}'] = e((string) $v);
        }
        $html = str_replace(array_keys($safe), array_values($safe), $html);
        // 没有对应值的占位符直接清掉，别把 {ip} 这种原样发出去
        return (string) preg_replace('/\{[a-z][a-z0-9_]{0,19}\}/i', '', $html);
    }
}

if (!function_exists('mail_pick_content')) {
    /**
     * 取一篇可推荐的文章 / 帖子
     * @param string $type article|topic
     */
    function mail_pick_content(string $type, int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        try {
            if ($type === 'topic') {
                $r = Db::name('topics')->alias('t')
                    ->leftJoin('users u', 'u.id = t.user_id')
                    ->field('t.id,t.title,t.content,t.views,t.replies,t.created_at,u.nickname,u.username')
                    ->where('t.id', $id)->find();
                if (!$r) {
                    return null;
                }
                $author = (string) (($r['nickname'] ?? '') ?: ($r['username'] ?? '匿名'));
                $plain = trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) $r['content'])));
                return [
                    'type'       => 'topic',
                    'type_label' => '帖子',
                    'id'         => (int) $r['id'],
                    'title'      => (string) $r['title'],
                    'excerpt'    => excerpt_of($plain, 64),
                    'cover'      => '',
                    'author'     => $author,
                    'meta'       => $author . ' · ' . mb_substr((string) $r['created_at'], 0, 10)
                        . ' · ' . (int) $r['views'] . ' 阅读 · ' . (int) $r['replies'] . ' 回复',
                    'url'        => site_base() . '/d/' . (int) $r['id'],
                ];
            }

            $r = Db::name('articles')->alias('a')
                ->leftJoin('users u', 'u.id = a.user_id')
                ->field('a.id,a.title,a.excerpt,a.content,a.cover,a.views,a.comments,a.created_at,u.nickname,u.username')
                ->where('a.id', $id)->find();
            if (!$r) {
                return null;
            }
            $author = (string) (($r['nickname'] ?? '') ?: ($r['username'] ?? '匿名'));
            $excerpt = trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) $r['excerpt'])));
            if ($excerpt === '') {
                $excerpt = excerpt_of((string) preg_replace('/\s+/u', ' ', strip_tags((string) $r['content'])), 64);
            } elseif (mb_strlen($excerpt) > 64) {
                $excerpt = mb_substr($excerpt, 0, 64) . '…';
            }
            $cover = trim((string) $r['cover']);
            if ($cover !== '' && !preg_match('#^https?://#i', $cover) && strpos($cover, '//') !== 0) {
                $cover = site_base() . '/' . ltrim($cover, '/');
            }
            return [
                'type'       => 'article',
                'type_label' => '文章',
                'id'         => (int) $r['id'],
                'title'      => (string) $r['title'],
                'excerpt'    => $excerpt,
                'cover'      => $cover,
                'author'     => $author,
                'meta'       => $author . ' · ' . mb_substr((string) $r['created_at'], 0, 10)
                    . ' · ' . (int) $r['views'] . ' 阅读 · ' . (int) $r['comments'] . ' 评论',
                'url'        => site_base() . '/archives/' . (int) $r['id'],
            ];
        } catch (\Throwable $e) {
            return null;
        }
    }
}

if (!function_exists('mail_pick_card')) {
    /** 推荐内容卡片（纯文字，不带图片；表格布局兼容各邮件客户端） */
    function mail_pick_card(array $item): string
    {
        $title   = e((string) ($item['title'] ?? ''));
        $excerpt = e((string) ($item['excerpt'] ?? ''));
        $url     = e((string) ($item['url'] ?? ''));
        $badge   = e((string) ($item['type_label'] ?? '内容'));
        $meta    = e((string) ($item['meta'] ?? ''));

        return '<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" '
            . 'style="margin:0 0 22px;border:1px solid #e3ebf7;border-radius:14px;overflow:hidden;background:#ffffff;">'
            . '<tr><td style="padding:20px 22px 22px;">'
            . '<span style="display:inline-block;padding:3px 10px;border-radius:999px;background:#eef4ff;color:#2563eb;font-size:11.5px;font-weight:600;letter-spacing:.5px;">' . $badge . '</span>'
            . '<a href="' . $url . '" target="_blank" style="display:block;margin:10px 0;font-size:18px;font-weight:700;line-height:1.5;color:#0f172a;text-decoration:none;">' . $title . '</a>'
            . ($excerpt !== '' ? '<p style="margin:0 0 16px;font-size:14px;line-height:1.9;color:#5a6679;">' . $excerpt . '</p>' : '')
            . '<p style="margin:0;font-size:12.5px;line-height:1.7;color:#93a1b5;">' . $meta . '</p>'
            . '</td></tr></table>';
    }
}

if (!function_exists('mail_compose')) {
    /**
     * 用一条模板 + 变量组装出一封完整邮件
     * @param array $tpl mail_templates 行
     * @param array $vars 模板变量
     * @param array $opt ['link' => 按钮链接, 'btn' => 覆盖按钮文案]
     * @return array ['subject','html']
     */
    function mail_compose(array $tpl, array $vars, array $opt = []): array
    {
        $vars['date'] = $vars['date'] ?? date('Y-m-d H:i:s');
        $vars['site'] = $vars['site'] ?? (string) setting('site_name', '探索者笔记');

        $body = (string) ($tpl['body'] ?? '');
        $format = (string) ($tpl['format'] ?? 'html');

        // 推荐内容：卡片整块原样输出，其余字段按变量替换（必须在渲染主题前赋值）
        $rawHtml = [];
        if (!empty($vars['rec_item']) && is_array($vars['rec_item'])) {
            $item = $vars['rec_item'];
            $rawHtml['rec_card'] = mail_pick_card($item);
            $vars['rec_title']   = (string) ($item['title'] ?? '');
            $vars['rec_excerpt'] = (string) ($item['excerpt'] ?? '');
            $vars['rec_url']     = (string) ($item['url'] ?? '');
            $vars['rec_type']    = (string) ($item['type_label'] ?? '');
            $vars['rec_author']  = (string) ($item['author'] ?? '');
            $vars['rec_meta']    = (string) ($item['meta'] ?? '');
        }
        unset($vars['rec_item']);

        $subject = mail_render((string) ($tpl['subject'] ?? ''), $vars);

        if ($format === 'html') {
            $bodyHtml = mail_render_html($body, $vars, $rawHtml);
        } else {
            $bodyHtml = mail_body_to_html(mail_render($body, $vars));
        }

        $btnText = trim((string) ($opt['btn'] ?? ($tpl['btn_text'] ?? '')));
        $btnUrl  = trim((string) ($opt['link'] ?? ($vars['link'] ?? '')));
        // 推荐类模板没填按钮链接时，自动指向被推荐内容
        if ($btnUrl === '' && !empty($vars['rec_url'])) {
            $btnUrl = (string) $vars['rec_url'];
        }
        // 链接为空时不显示按钮（避免出现死按钮）
        if ($btnUrl === '' || str_starts_with($btnUrl, '/')) {
            if ($btnUrl !== '') {
                $btnUrl = site_base() . $btnUrl;
            } else {
                $btnText = '';
            }
        }

        return [
            'subject' => $subject,
            'html'    => mail_html($subject, $bodyHtml, $btnText, $btnUrl),
        ];
    }
}

if (!function_exists('mail_norm_suffixes')) {
    /**
     * 规范化「屏蔽的邮箱后缀」输入：允许逗号 / 分号 / 空格 / 换行分隔，
     * 允许写成 @example.com 或 *@example.com，统一成 example.com
     */
    function mail_norm_suffixes(string $raw): string
    {
        $parts = preg_split('/[\s,;，；、]+/u', $raw) ?: [];
        $out = [];
        foreach ($parts as $p) {
            $p = strtolower(trim((string) $p));
            $p = ltrim($p, '*');
            $p = ltrim($p, '@');
            $p = trim($p, '.');
            if ($p === '' || !preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/', $p)) {
                continue;
            }
            $out[$p] = true;
        }
        return implode(',', array_keys($out));
    }
}

if (!function_exists('mail_block_suffixes')) {
    /** 当前生效的屏蔽后缀列表 */
    function mail_block_suffixes(): array
    {
        static $cache = null;
        if ($cache !== null) {
            return $cache;
        }
        $raw = (string) setting('mail_block_suffix', '');
        $cache = $raw === '' ? [] : array_values(array_filter(array_map('trim', explode(',', $raw))));
        return $cache;
    }
}

if (!function_exists('mail_blocked')) {
    /** 收件邮箱是否命中屏蔽后缀（example.com 同时屏蔽 a.example.com） */
    function mail_blocked(string $email): bool
    {
        $suffixes = mail_block_suffixes();
        if (!$suffixes) {
            return false;
        }
        $email = strtolower(trim($email));
        $at = strrpos($email, '@');
        if ($at === false) {
            return false;
        }
        $domain = substr($email, $at + 1);
        foreach ($suffixes as $s) {
            if ($domain === $s || str_ends_with($domain, '.' . $s)) {
                return true;
            }
        }
        return false;
    }
}

if (!function_exists('is_embed_request')) {
    /**
     * 当前请求是否是后台标签页 iframe 里的内嵌页面。
     * 内嵌时只渲染内容片段（不输出顶栏、侧栏与后台外壳脚本），
     * 后台框架本身只在最外层页面渲染一次。
     */
    function is_embed_request(): bool
    {
        static $cache = null;
        if ($cache !== null) {
            return $cache;
        }
        $request = request();
        if (!$request) {
            return $cache = false;
        }
        if ($request->get('__embed')) {
            return $cache = true;
        }
        // 标签页里的 iframe 会带这个头，表单提交后的跳转也带
        $dest = strtolower((string) $request->header('sec-fetch-dest'));
        return $cache = ($dest === 'iframe');
    }
}

if (!function_exists('send_mail')) {
    /** 发送 HTML 邮件（未开启或发送失败返回 false，不抛异常） */
    function send_mail(string $to, string $subject, string $html, string $text = ''): bool
    {
        if (!mail_enabled()) {
            return false;
        }
        if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return false;
        }
        try {
            $m = new \app\service\Mailer(mail_config());
            $ok = $m->send($to, $subject, $html, $text);
            if (!$ok) {
                \think\facade\Log::record('[mail] ' . $m->error . ' -> ' . $to, 'warning');
            }
            return $ok;
        } catch (\Throwable $e) {
            \think\facade\Log::record('[mail] ' . $e->getMessage(), 'warning');
            return false;
        }
    }
}

if (!function_exists('send_mail_detail')) {
    /** 发信并返回失败原因，群发排错用：返回 [bool, 原因] */
    function send_mail_detail(string $to, string $subject, string $html, string $text = ''): array
    {
        if (!mail_enabled()) {
            return [false, '邮件功能未开启或 SMTP 配置不完整'];
        }
        if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return [false, '收件地址格式不正确'];
        }
        try {
            $m = new \app\service\Mailer(mail_config());
            $ok = $m->send($to, $subject, $html, $text);
            return [$ok, $ok ? '' : (string) $m->error];
        } catch (\Throwable $e) {
            return [false, $e->getMessage()];
        }
    }
}

if (!function_exists('mail_log_ensure')) {
    /** 发信日志表（每封一行，记录 SMTP 返回结果） */
    function mail_log_ensure(): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        try {
            \think\facade\Db::execute(
                "CREATE TABLE IF NOT EXISTS `mail_logs` (
                  `id` int unsigned NOT NULL AUTO_INCREMENT,
                  `batch_no` varchar(32) NOT NULL DEFAULT '',
                  `template_id` int unsigned NOT NULL DEFAULT 0,
                  `scene` varchar(20) NOT NULL DEFAULT '',
                  `user_id` int unsigned NOT NULL DEFAULT 0,
                  `email` varchar(190) NOT NULL DEFAULT '',
                  `subject` varchar(200) NOT NULL DEFAULT '',
                  `status` tinyint NOT NULL DEFAULT 0,
                  `error` varchar(500) NOT NULL DEFAULT '',
                  `kind` varchar(16) NOT NULL DEFAULT '',
                  `created_at` datetime DEFAULT NULL,
                  PRIMARY KEY (`id`),
                  KEY `idx_email` (`email`),
                  KEY `idx_batch` (`batch_no`),
                  KEY `idx_status` (`status`),
                  KEY `idx_created` (`created_at`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
            );
        } catch (\Throwable $e) {
        }
        // 老表补列
        try {
            \think\facade\Db::execute("ALTER TABLE `mail_logs` ADD COLUMN `kind` varchar(16) NOT NULL DEFAULT ''");
        } catch (\Throwable $e) {
        }
        // 历史失败记录回填分类（一次）
        try {
            $n = (int) \think\facade\Db::name('mail_logs')->where('status', 0)->where('kind', '')->count();
            if ($n > 0) {
                $rows = \think\facade\Db::name('mail_logs')->where('status', 0)->where('kind', '')
                    ->field('id,error')->limit(3000)->select()->toArray();
                foreach ($rows as $r) {
                    \think\facade\Db::name('mail_logs')->where('id', $r['id'])
                        ->update(['kind' => mail_log_kind((string) $r['error'])]);
                }
            }
        } catch (\Throwable $e) {
        }
    }

    /**
     * 把 SMTP 失败原因归类，决定能不能补发：
     * invalid 地址不存在/被拒收（补发无意义，不提供补发按钮）
     * quota 配额/限流  auth 认证失败  network 网络超时  spam 被判垃圾  other 其他
     */
    function mail_log_kind(string $error): string
    {
        $e = strtolower($error);
        if ($e === '') {
            return '';
        }
        // 中文原因先判（我们自己的补录与提示文案）
        foreach (['地址不存在', '邮箱不存在', '地址无效', '无效地址', '账号不存在'] as $k) {
            if (strpos($error, $k) !== false) {
                return 'invalid';
            }
        }
        foreach (['被拒收', '拒收', '垃圾邮件', '黑名单'] as $k) {
            if (strpos($error, $k) !== false) {
                return 'spam';
            }
        }
        foreach (['配额', '限流', '频率', '发信上限', '日发信'] as $k) {
            if (strpos($error, $k) !== false) {
                return 'quota';
            }
        }
        foreach (['认证失败', '密码错误', '登录失败'] as $k) {
            if (strpos($error, $k) !== false) {
                return 'auth';
            }
        }
        foreach (['超时', '网络', '连接失败'] as $k) {
            if (strpos($error, $k) !== false) {
                return 'network';
            }
        }
        // 地址本身无效 / 明确拒收
        foreach ([
            'no such user', 'user unknown', 'unknown user', 'unknown recipient',
            'recipient address rejected', 'invalid recipient', 'invalid address',
            'mailbox not found', 'mailbox unavailable', 'does not exist',
            'not exist', 'no mailbox', 'unrouteable', 'unrouteable address',
            '5.1.1', '5.1.3', '5.1.10', 'undeliverable', 'address rejected',
        ] as $k) {
            if (strpos($e, $k) !== false) {
                return 'invalid';
            }
        }
        // 配额/限流（先判：Zoho 等把限流文案里塞了 help 链接，含 policy 字样，不能先被垃圾判定吃掉）
        foreach ([
            'quota', 'limit', 'exceed', 'too many', '5.4.5', '5.4.6', '5.7.0', 'rate',
            'daily', 'throttl', 'unusual', 'sending activity', 'try after',
        ] as $k) {
            if (strpos($e, $k) !== false) {
                return 'quota';
            }
        }
        // 被反垃圾策略拒收
        foreach ([
            'spam', 'blacklist', 'blocked', 'block list', 'blocklist',
            '5.7.1', 'reputation', 'rejected due to',
        ] as $k) {
            if (strpos($e, $k) !== false) {
                return 'spam';
            }
        }
        // 认证
        foreach (['auth', '535', 'login', 'credential', 'username and password'] as $k) {
            if (strpos($e, $k) !== false) {
                return 'auth';
            }
        }
        // 网络
        foreach (['timeout', 'timed out', 'connection', 'connect failed', 'could not connect', 'socket', 'network'] as $k) {
            if (strpos($e, $k) !== false) {
                return 'network';
            }
        }
        return 'other';
    }

    /** 这类失败是否值得补发 */
    function mail_log_retryable(string $kind): bool
    {
        return !in_array($kind, ['invalid', 'spam'], true);
    }

    /* ================= 拒收名单（按具体地址，和屏蔽后缀不是一回事） =================
     * 被拒收 / 地址不存在的邮箱自动进名单，发送前直接拦掉；
     * 需要人工「放出」才会再发。屏蔽后缀是按域名整段屏蔽，这里是逐条地址。
     */
    function mail_reject_ensure(): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        try {
            \think\facade\Db::execute(
                "CREATE TABLE IF NOT EXISTS `mail_reject_list` (
                  `id` int unsigned NOT NULL AUTO_INCREMENT,
                  `email` varchar(190) NOT NULL DEFAULT '',
                  `kind` varchar(16) NOT NULL DEFAULT '',
                  `reason` varchar(480) NOT NULL DEFAULT '',
                  `hits` int unsigned NOT NULL DEFAULT 1,
                  `created_at` datetime DEFAULT NULL,
                  `updated_at` datetime DEFAULT NULL,
                  PRIMARY KEY (`id`),
                  UNIQUE KEY `uk_email` (`email`),
                  KEY `idx_kind` (`kind`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
            );
        } catch (\Throwable $e) {
        }
    }

    /** 收进拒收名单（重复命中只累加次数） */
    function mail_reject_add(string $email, string $kind, string $reason = ''): void
    {
        $email = strtolower(trim($email));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return;
        }
        mail_reject_ensure();
        try {
            $hit = \think\facade\Db::name('mail_reject_list')->where('email', $email)->find();
            if ($hit) {
                \think\facade\Db::name('mail_reject_list')->where('id', $hit['id'])->update([
                    'hits'       => (int) $hit['hits'] + 1,
                    'kind'       => $kind !== '' ? $kind : (string) $hit['kind'],
                    'reason'     => mb_substr($reason, 0, 470),
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);
                return;
            }
            \think\facade\Db::name('mail_reject_list')->insert([
                'email'      => $email,
                'kind'       => $kind,
                'reason'     => mb_substr($reason, 0, 470),
                'hits'       => 1,
                'created_at' => date('Y-m-d H:i:s'),
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
        }
    }

    /** 单条查询：是否在拒收名单 */
    function mail_reject_has(string $email): bool
    {
        $email = strtolower(trim($email));
        if ($email === '') {
            return false;
        }
        mail_reject_ensure();
        try {
            return (bool) \think\facade\Db::name('mail_reject_list')->where('email', $email)->count();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** 批量查询：返回命中的邮箱集合（小写 => true） */
    function mail_reject_hits(array $emails): array
    {
        $emails = array_values(array_unique(array_filter(array_map(function ($e) {
            return strtolower(trim((string) $e));
        }, $emails))));
        if (!$emails) {
            return [];
        }
        mail_reject_ensure();
        $out = [];
        foreach (array_chunk($emails, 500) as $chunk) {
            try {
                $rows = \think\facade\Db::name('mail_reject_list')->whereIn('email', $chunk)->column('email');
                foreach ($rows as $e) {
                    $out[strtolower((string) $e)] = true;
                }
            } catch (\Throwable $e) {
            }
        }
        return $out;
    }

    /** 放出（移出拒收名单） */
    function mail_reject_remove(array $ids = [], array $emails = []): int
    {
        mail_reject_ensure();
        $n = 0;
        try {
            if ($ids) {
                $n += (int) \think\facade\Db::name('mail_reject_list')->whereIn('id', array_map('intval', $ids))->delete();
            }
            if ($emails) {
                $emails = array_map(function ($e) {
                    return strtolower(trim((string) $e));
                }, $emails);
                $n += (int) \think\facade\Db::name('mail_reject_list')->whereIn('email', $emails)->delete();
            }
        } catch (\Throwable $e) {
        }
        return $n;
    }

    /** 拒收名单数量 */
    function mail_reject_count(): int
    {
        mail_reject_ensure();
        try {
            return (int) \think\facade\Db::name('mail_reject_list')->count();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /** 分类中文名；不传参数返回整张映射表 */
    function mail_log_kind_text(?string $kind = null)
    {
        $map = [
            'invalid' => '地址不存在',
            'spam'    => '被拒收',
            'quota'   => '配额/限流',
            'auth'    => '认证失败',
            'network' => '网络异常',
            'other'   => '其他失败',
            ''        => '—',
        ];
        if ($kind === null) {
            return $map;
        }
        return $map[$kind] ?? '其他失败';
    }
}

if (!function_exists('mail_log_add')) {
    /** 写一条发信日志 */
    function mail_log_add(array $row): void
    {
        mail_log_ensure();
        $ok = !empty($row['ok']);
        $err = mb_substr((string) ($row['error'] ?? ''), 0, 480);
        try {
            \think\facade\Db::name('mail_logs')->insert([
                'batch_no'    => (string) ($row['batch_no'] ?? ''),
                'template_id' => (int) ($row['template_id'] ?? 0),
                'scene'       => (string) ($row['scene'] ?? ''),
                'user_id'     => (int) ($row['user_id'] ?? 0),
                'email'       => (string) ($row['email'] ?? ''),
                'subject'     => mb_substr((string) ($row['subject'] ?? ''), 0, 190),
                'status'      => $ok ? 1 : 0,
                'error'       => $err,
                'kind'        => $ok ? '' : mail_log_kind($err),
                'created_at'  => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
        }
    }
}

if (!function_exists('mail_test')) {
    /** 后台「发送测试邮件」：返回 [bool, 说明] */
    function mail_test(string $to): array
    {
        if (!mail_enabled()) {
            return [false, '邮件功能未开启，或 SMTP 配置 / 发件邮箱为空'];
        }
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return [false, '收件邮箱格式不正确'];
        }
        $html = mail_html(
            '测试邮件发送成功',
            '<p>看到这封邮件，说明站点的 SMTP 配置已经可以正常发信了。</p>'
            . '<p style="color:#8b949e;font-size:13px;">发送时间：' . date('Y-m-d H:i:s') . '</p>'
        );
        $m = new \app\service\Mailer(mail_config());
        $ok = $m->send($to, '【' . setting('site_name', '探索者笔记') . '】邮件配置测试', $html);
        return [$ok, $ok ? '发送成功，请查收（也看看垃圾邮件箱）' : ('发送失败：' . $m->error)];
    }
}

/* ---------------- 通知偏好 ---------------- */

if (!function_exists('notify_events')) {
    /** 可订阅的通知事件：key => 名称 */
    function notify_events(): array
    {
        return [
            'reply'    => '帖子 / 博客被回复',
            'mention'  => '被 @ 提及',
            'deleted'  => '内容被删除或隐藏',
            'report'   => '举报处理结果',
            'security' => '账号安全提醒',
            'login'    => '异地 / 新设备登录',
            'audit'    => '资料审核结果',
        ];
    }
}

if (!function_exists('notify_prefs')) {
    /** 读取通知偏好：返回 ['site'=>[], 'mail'=>[]]，缺省视为开启（security 强制） */
    function notify_prefs(?array $user = null): array
    {
        if ($user === null) {
            $user = current_user();
        }
        $default = [];
        foreach (array_keys(notify_events()) as $k) {
            $default[$k] = true;
        }
        $out = ['site' => $default, 'mail' => $default];

        // 读用户已保存的偏好（没存过就是全开，不用提前 return，否则下面的强制项会漏掉）
        $raw = $user ? (string) ($user['notify_prefs'] ?? '') : '';
        if ($raw !== '') {
            $data = json_decode($raw, true);
            if (is_array($data)) {
                foreach (['site', 'mail'] as $ch) {
                    if (!isset($data[$ch]) || !is_array($data[$ch])) {
                        continue;
                    }
                    foreach (array_keys($default) as $k) {
                        if (array_key_exists($k, $data[$ch])) {
                            $out[$ch][$k] = (bool) $data[$ch][$k];
                        }
                    }
                }
            }
        }

        // 安全问题不可关闭（站内消息强制发）
        $out['site']['security'] = true;
        $out['site']['login'] = true;
        return $out;
    }
}

if (!function_exists('notify_allowed')) {
    /** 某个用户是否订阅了某事件（channel = site | mail） */
    function notify_allowed(int $uid, string $channel, string $event): bool
    {
        $u = Db::name('users')->field('id,notify_prefs,email,email_verified,status,role_id')->where('id', $uid)->find();
        if (!$u) {
            return false;
        }
        $prefs = notify_prefs($u);
        return !empty($prefs[$channel][$event]);
    }
}

if (!function_exists('notify_mail')) {
    /**
     * 发通知邮件：优先用「邮件模板」里对应场景的模板
     * @return bool
     */
    function notify_mail(int $uid, string $event, string $title, string $bodyHtml, string $btnText = '', string $btnUrl = '', array $extraVars = []): bool
    {
        if (!mail_enabled()) {
            return false;
        }
        $u = Db::name('users')->field('id,username,nickname,email,email_verified,status,notify_prefs')->where('id', $uid)->find();
        if (!$u || (int) $u['status'] !== 1) {
            return false;
        }
        if (empty($u['email']) || !filter_var($u['email'], FILTER_VALIDATE_EMAIL)) {
            return false;
        }
        if (!notify_prefs($u)['mail'][$event]) {
            return false;
        }

        $site = (string) setting('site_name', '探索者笔记');
        $nick = (string) ($u['nickname'] ?: $u['username']);

        $tpl = mail_template_for_scene($event);
        if ($tpl) {
            // 把调用方给的引文/摘要抽成纯文本，填进模板变量
            $excerpt = trim(strip_tags($bodyHtml));
            $actor = '';
            if (preg_match('/^(.{1,40}?)\s*(回复|在内容中|提到)/u', $excerpt, $m)) {
                $actor = $m[1];
            }
            $mail = mail_compose($tpl, array_merge([
                'site'     => $site,
                'nickname' => $nick,
                'username' => (string) $u['username'],
                'email'    => (string) $u['email'],
                'title'    => $title,
                'actor'    => $actor !== '' ? $actor : $site,
                'excerpt'  => mb_substr($excerpt, 0, 200),
                'link'     => $btnUrl !== '' ? $btnUrl : site_base(),
                'expires'  => '',
                'date'     => date('Y-m-d H:i:s'),
            ], $extraVars), ['link' => $btnUrl !== '' ? $btnUrl : site_base(), 'btn' => $tpl['btn_text'] ?? $btnText]);
            return send_mail((string) $u['email'], $mail['subject'], $mail['html']);
        }

        $subject = '【' . $site . '】' . $title;
        return send_mail((string) $u['email'], $subject, mail_html($title, $bodyHtml, $btnText, $btnUrl));
    }
}

/* ---------------- @ 提及与通知 ---------------- */

if (!function_exists('mention_uids')) {
    /** 从正文 HTML 里取出被 @ 的用户 id（mention 链接 + Flarum 的 #u 语法） */
    function mention_uids(string $html): array
    {
        $ids = [];
        if (preg_match_all('#<a[^>]+href="[^"]*?/d/u/(\d+)"#u', $html, $m)) {
            $ids = array_map('intval', $m[1]);
        }
        if (preg_match_all('~@"?[^"\n<>]{1,30}"?#u(\d+)~u', $html, $m2)) {
            $ids = array_merge($ids, array_map('intval', $m2[1]));
        }

        return array_values(array_unique(array_filter($ids)));
    }
}

if (!function_exists('notify_event_of')) {
    /** 站内通知类型 → 订阅事件 */
    function notify_event_of(string $type): string
    {
        return match ($type) {
            'reply', 'replyed', 'comment' => 'reply',
            'mention'                     => 'mention',
            'deleted'                     => 'deleted',
            'report'                      => 'report',
            default                       => $type,
        };
    }
}

if (!function_exists('notification_add')) {
    /**
     * 写一条站内通知，并按用户偏好决定是否同时发邮件
     * @param string $type reply | replyed | comment | mention | deleted | report | security
     */
    function notification_add(int $toUid, int $actorId, string $type, array $data = []): void
    {
        if ($toUid <= 0 || $toUid === $actorId) {
            return;
        }
        $event = notify_event_of($type);

        // 站点消息：按用户订阅过滤（安全提醒强制发送）
        if (!in_array($event, ['security', 'login'], true) && !notify_allowed($toUid, 'site', $event)) {
            return;
        }

        $url = (string) ($data['url'] ?? '');
        $actor = $actorId > 0 ? Db::name('users')->field('nickname,username')->where('id', $actorId)->find() : null;
        $actorName = $actor ? (string) ($actor['nickname'] ?: $actor['username']) : '系统';
        $excerpt = mb_substr((string) ($data['excerpt'] ?? ''), 0, 120);

        try {
            $exists = Db::name('notifications')->where('user_id', $toUid)->where('actor_id', $actorId)
                ->where('type', $type)->where('url', $url)
                ->where('created_at', date('Y-m-d H:i:s'))->count();
            if ($exists) {
                return;
            }
            Db::name('notifications')->insert([
                'user_id'    => $toUid,
                'actor_id'   => $actorId,
                'type'       => $type,
                'topic_id'   => (int) ($data['topic_id'] ?? 0),
                'reply_id'   => (int) ($data['reply_id'] ?? 0),
                'article_id' => (int) ($data['article_id'] ?? 0),
                'excerpt'    => $excerpt,
                'url'        => $url,
                'is_read'    => 0,
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            // 通知失败不影响主流程
            return;
        }

        // 邮件提醒：只在邮件功能开启且用户订阅时发送（notify_mail 内部已校验偏好）
        $link = $url !== '' ? site_base() . $url : site_base();
        $text = nl2br(e($excerpt !== '' ? $excerpt : ''));
        [$title, $intro] = match ($event) {
            'reply'    => ['你有一条新的回复', '<p><b>' . e($actorName) . '</b> 回复了你关注的内容：</p>'],
            'mention'  => ['有人在帖子里提到了你', '<p><b>' . e($actorName) . '</b> 在内容中 @ 了你：</p>'],
            'deleted'  => ['你的内容已被处理', '<p>你的内容被删除或隐藏：</p>'],
            'report'   => ['举报处理结果', '<p>你提交的举报已有处理结果：</p>'],
            'login'    => ['账号在新设备登录', '<p>你的账号刚刚在一台新设备 / 新网络环境下登录：</p>'],
            'audit'    => ['资料审核结果', '<p>你提交的昵称 / 头像修改已处理：</p>'],
            default    => ['你有一条新通知', '<p>' . e($actorName) . ' 给你发来一条消息：</p>'],
        };
        $body = $intro
            . ($text !== '' ? '<blockquote style="margin:12px 0;padding:10px 14px;background:#f6f8fa;border-left:3px solid #d0d7de;color:#4a5568;font-size:13.5px;line-height:1.8;">' . $text . '</blockquote>' : '')
            . '<p style="color:#8b949e;font-size:12.5px;">时间：' . date('Y-m-d H:i:s') . '</p>';
        notify_mail($toUid, $event, $title, $body, '查看详情', $link, (array) ($data['vars'] ?? []));
    }
}

if (!function_exists('login_device')) {
    /** 把 User-Agent 压成一句人话（Windows · Chrome 这种） */
    function login_device(string $ua): string
    {
        $s = strtolower($ua);
        $os = '未知设备';
        foreach ([
            'iphone' => 'iPhone', 'ipad' => 'iPad', 'android' => 'Android',
            'harmony' => 'HarmonyOS', 'windows nt' => 'Windows', 'macintosh' => 'macOS',
            'mac os x' => 'macOS', 'linux' => 'Linux',
        ] as $k => $v) {
            if (str_contains($s, $k)) { $os = $v; break; }
        }
        $br = '未知浏览器';
        foreach ([
            'micromessenger' => '微信内置浏览器', 'edg/' => 'Edge', 'chrome/' => 'Chrome',
            'firefox/' => 'Firefox', 'safari/' => 'Safari', 'curl' => '命令行',
        ] as $k => $v) {
            if (str_contains($s, $k)) { $br = $v; break; }
        }
        return $os . ' · ' . $br;
    }
}

if (!function_exists('pending_audit_count')) {
    /** 待审核的资料修改数量（后台侧栏徽标用） */
    function pending_audit_count(): int
    {
        try {
            return (int) Db::name('users')->where('pending_at', '<>', '')->count();
        } catch (\Throwable $e) {
            return 0;
        }
    }
}

if (!function_exists('notify_login_alert')) {
    /**
     * 异地 / 新设备登录提醒：站内通知 + 邮件（都走 login 场景）
     * @param string $prevIp 上一次登录的 IP，为空表示首次记录
     */
    function notify_login_alert(int $uid, string $ip, string $ua, string $prevIp = ''): void
    {
        if ($uid <= 0) {
            return;
        }
        $device = login_device($ua);
        $time = date('Y-m-d H:i:s');
        $excerpt = $time . ' 在 ' . $device . ' 登录，IP ' . $ip
            . ($prevIp !== '' && $prevIp !== $ip ? '（上次登录 IP：' . $prevIp . '）' : '');

        notification_add($uid, 0, 'login', [
            'url'     => '/user',
            'excerpt' => $excerpt,
            'vars'    => [
                'ip'       => $ip,
                'device'   => $device,
                'location' => $ip,
            ],
        ]);
    }
}

if (!function_exists('mention_blocked_user_ids')) {
    /** 不允许被 @ 的账号（主管理员 / admin 相关账号） */
    function mention_blocked_user_ids(): array
    {
        static $cache = null;
        if ($cache !== null) {
            return $cache;
        }
        try {
            // 管理类角色（roles.is_admin = 1，即管理员 / 副管理）
            $roleIds = [];
            try {
                $roleIds = array_map('intval', Db::name('roles')->where('is_admin', 1)->column('id') ?: []);
            } catch (\Throwable $e) {
                $roleIds = [1, 2];
            }
            if (!$roleIds) {
                $roleIds = [1, 2];
            }

            $cache = Db::name('users')
                ->where(function ($q) use ($roleIds) {
                    $q->whereIn('role_id', $roleIds)
                        ->whereOr('role', 'admin')
                        ->whereOr('username', 'like', '%admin%')
                        ->whereOr('nickname', 'like', '%admin%');
                })
                ->column('id');
            $cache = array_map('intval', $cache ?: []);
        } catch (\Throwable $e) {
            $cache = [];
        }

        return $cache;
    }
}

if (!function_exists('mention_blocked_user')) {
    /** 指定的用户是否禁止被 @ */
    function mention_blocked_user(int $uid): bool
    {
        return $uid > 0 && in_array($uid, mention_blocked_user_ids(), true);
    }
}

if (!function_exists('notify_mentions')) {
    /** 正文里的 @ 通知；返回被提及的用户 id（管理员不会被 @） */
    function notify_mentions(int $actorId, string $html, array $data = []): array
    {
        $uids = array_values(array_filter(mention_uids($html), function ($uid) {
            return !mention_blocked_user((int) $uid);
        }));
        foreach ($uids as $uid) {
            notification_add((int) $uid, $actorId, 'mention', $data);
        }

        return $uids;
    }
}

if (!function_exists('recent_touch')) {
    /** 记录「我和某人有过互动」，用于 @ 时的候选列表 */
    function recent_touch(int $meId, int $targetId, string $kind = 'visit'): void
    {
        if ($meId <= 0 || $targetId <= 0 || $meId === $targetId) {
            return;
        }
        try {
            $row = Db::name('user_recent')->where('user_id', $meId)->where('target_id', $targetId)->find();
            if ($row) {
                Db::name('user_recent')->where('id', $row['id'])->update([
                    'kind'       => $kind,
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);
            } else {
                Db::name('user_recent')->insert([
                    'user_id'    => $meId,
                    'target_id'  => $targetId,
                    'kind'       => $kind,
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);
            }
        } catch (\Throwable $e) {
        }
    }
}

if (!function_exists('mention_recent_users')) {
    /** @ 候选：最近互动过的人 + 我最近回复过的楼层作者 */
    function mention_recent_users(int $meId, int $limit = 8): array
    {
        if ($meId <= 0) {
            return [];
        }
        $blocked = mention_blocked_user_ids();
        $rows = [];
        try {
            $q1 = Db::name('user_recent')->alias('r')->leftJoin('users u', 'u.id = r.target_id')
                ->field('u.id,u.nickname,u.avatar,u.bio')
                ->where('r.user_id', $meId)->where('u.status', 1);
            if ($blocked) {
                $q1->whereNotIn('u.id', $blocked);
            }
            $rows = $q1->order('r.updated_at desc')->limit($limit)->select()->toArray();
        } catch (\Throwable $e) {
            $rows = [];
        }
        if (count($rows) >= $limit) {
            return $rows;
        }

        // 兜底：我回复过的楼层 / 主题的作者
        try {
            $seen = array_column($rows, 'id');
            $q2 = Db::name('replies')->alias('r')
                ->leftJoin('users u', 'u.id = r.user_id')
                ->field('u.id,u.nickname,u.avatar,u.bio')
                ->where('r.status', 1)->where('u.status', 1)
                ->whereIn('r.topic_id', function ($q) use ($meId) {
                    $q->name('replies')->where('user_id', $meId)->field('topic_id');
                })
                ->where('u.id', '<>', $meId);
            if ($blocked) {
                $q2->whereNotIn('u.id', $blocked);
            }
            $extra = $q2->group('u.id')->order('MAX(r.id) desc')->limit($limit)->select()->toArray();
            foreach ($extra as $e) {
                if (in_array($e['id'], $seen, true)) {
                    continue;
                }
                $rows[] = $e;
                if (count($rows) >= $limit) {
                    break;
                }
            }
        } catch (\Throwable $ex) {
        }

        return array_slice($rows, 0, $limit);
    }
}

if (!function_exists('unread_notifications')) {
    function unread_notifications(int $meId): int
    {
        if ($meId <= 0) {
            return 0;
        }
        try {
            return (int) Db::name('notifications')->where('user_id', $meId)->where('is_read', 0)->count();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /** 记录「这个主题我看到哪一楼」 */
    function topic_mark_read(int $uid, int $topicId): void
    {
        if ($uid <= 0 || $topicId <= 0) {
            return;
        }
        try {
            $last = (int) Db::name('replies')->where('topic_id', $topicId)->where('status', 1)->max('id');
            $now  = date('Y-m-d H:i:s');
            $row  = Db::name('topic_reads')->where('user_id', $uid)->where('topic_id', $topicId)->find();
            if ($row) {
                if ($last > (int) $row['last_reply_id']) {
                    Db::name('topic_reads')->where('id', $row['id'])->update(['last_reply_id' => $last, 'updated_at' => $now]);
                }
            } else {
                Db::name('topic_reads')->insert([
                    'user_id' => $uid, 'topic_id' => $topicId,
                    'last_reply_id' => $last, 'updated_at' => $now,
                ]);
            }
        } catch (\Throwable $e) {
            // 记录失败不影响阅读
        }
    }

    /** 一键已读：所有主题的「看到哪一楼」都推到最新 */
    function topic_read_all(int $uid): void
    {
        if ($uid <= 0) {
            return;
        }
        try {
            $rows = Db::name('replies')->where('status', 1)
                ->field('topic_id,MAX(id) as last_id')->group('topic_id')->select()->toArray();
            if (!$rows) {
                return;
            }
            $have = Db::name('topic_reads')->where('user_id', $uid)->column('id', 'topic_id');
            $now  = date('Y-m-d H:i:s');
            foreach ($rows as $r) {
                $tid  = (int) $r['topic_id'];
                $last = (int) $r['last_id'];
                if (isset($have[$tid])) {
                    Db::name('topic_reads')->where('id', $have[$tid])->update(['last_reply_id' => $last, 'updated_at' => $now]);
                } else {
                    Db::name('topic_reads')->insert([
                        'user_id' => $uid, 'topic_id' => $tid,
                        'last_reply_id' => $last, 'updated_at' => $now,
                    ]);
                }
            }
        } catch (\Throwable $e) {
        }
    }

    /** 批量取「某人在这些主题里还有多少条回帖没看」 */
    function topic_unread_map(int $uid, array $topicIds): array
    {
        $topicIds = array_values(array_unique(array_filter(array_map('intval', $topicIds))));
        if ($uid <= 0 || !$topicIds) {
            return [];
        }
        try {
            $reads = Db::name('topic_reads')->where('user_id', $uid)->whereIn('topic_id', $topicIds)
                ->column('last_reply_id', 'topic_id');
            $rows = Db::name('replies')->whereIn('topic_id', $topicIds)->where('status', 1)
                ->field('topic_id,COUNT(*) as c,MAX(id) as maxid')->group('topic_id')->select()->toArray();
            $map = [];
            foreach ($rows as $r) {
                $tid  = (int) $r['topic_id'];
                $seen = (int) ($reads[$tid] ?? 0);
                $map[$tid] = $seen > 0
                    ? (int) Db::name('replies')->where('topic_id', $tid)->where('status', 1)->where('id', '>', $seen)->count()
                    : (int) $r['c'];
            }
            return $map;
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** 邮箱是否已激活：管理员不受限制，老数据默认已激活 */
    function email_ok(?array $user = null): bool
    {
        if ($user === null) {
            $user = current_user();
        }
        if (!$user) {
            return false;
        }
        if ((string) ($user['role'] ?? '') === 'admin' || (int) ($user['role_id'] ?? 0) === 1) {
            return true;
        }
        return (int) ($user['email_verified'] ?? 0) === 1;
    }

    /** 站点图标地址：后台可配置，未配置时用内置 favicon.ico */
    function site_favicon(): string
    {
        $path = '';
        try {
            $path = trim((string) setting('site_favicon', ''));
        } catch (\Throwable $e) {
            $path = '';
        }
        if ($path === '') {
            return '/favicon.ico';
        }
        // 拼上文件修改时间，换图标后不会读到浏览器缓存
        if (strpos($path, '://') === false) {
            try {
                $file = public_path() . ltrim($path, '/');
                if (is_file($file)) {
                    return $path . '?v=' . filemtime($file);
                }
            } catch (\Throwable $e) {
            }
        }

        return $path;
    }

    /** 站点根地址（CLI 下回落到 127.0.0.1:8899） */
    function site_base(): string
    {
        try {
            $d = request()->domain();
            if ($d) {
                return rtrim($d, '/');
            }
        } catch (\Throwable $e) {
        }
        return 'http://127.0.0.1:8899';
    }

    /** 激活链接 */
    function email_verify_link(array $user): string
    {
        return site_base() . '/verify/' . (string) ($user['verify_token'] ?? '');
    }

    /**
     * 发激活邮件。没有配 SMTP 时 PHP mail() 通常发不出去，
     * 这时由页面把链接直接给用户（后台可改 SMTP 后自然生效）。
     */
    function send_verify_mail(array $user): bool
    {
        $to = (string) ($user['email'] ?? '');
        if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return false;
        }
        $link = email_verify_link($user);
        $site = (string) setting('site_name', '探索者笔记');
        $name = (string) ($user['nickname'] ?? $user['username'] ?? '');

        // 配了 SMTP 就走 SMTP，发 HTML 邮件
        if (mail_enabled()) {
            $html = mail_html(
                '请激活你的邮箱',
                '<p>' . e($name) . '，你好：</p>'
                . '<p>感谢注册 ' . e($site) . '。点击下面的按钮完成邮箱激活，激活后才能发帖、回帖和查看仅登录可见的内容。</p>'
                . '<p style="color:#8b949e;font-size:12.5px;">如果不是你本人操作，忽略这封邮件即可。</p>',
                '激活邮箱',
                $link
            );
            return send_mail($to, '【' . $site . '】请激活你的邮箱', $html);
        }

        $subject = '=?UTF-8?B?' . base64_encode('【' . $site . '】请激活你的邮箱') . '?=';
        $body = "你好 " . $name . "：\r\n\r\n"
            . "点击下面的链接完成邮箱激活，激活后才能发帖、回帖和查看仅登录可见的内容：\r\n"
            . $link . "\r\n\r\n"
            . "如果不是你本人操作，忽略这封邮件即可。\r\n";
        $headers = "MIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\n"
            . "From: no-reply@" . (parse_url(site_base(), PHP_URL_HOST) ?: 'localhost') . "\r\n";
        try {
            return @mail($to, $subject, $body, $headers);
        } catch (\Throwable $e) {
            return false;
        }
    }
}

if (!function_exists('csrf_field')) {
    function csrf_field(): string
    {
        return '<input type="hidden" name="_token" value="' . e(csrf_token()) . '">';
    }
}

if (!function_exists('pager')) {
    /** 统一分页条，$base 为不含 page 参数的 URL */
    function pager(int $page, int $total, int $per, string $base): string
    {
        $pages = max(1, (int) ceil($total / max(1, $per)));
        if ($pages <= 1) {
            return '';
        }
        $page = max(1, min($page, $pages));
        $sep  = str_contains($base, '?') ? '&' : '?';
        $link = fn(int $p): string => e($base . $sep . 'page=' . $p);

        $html = '<nav class="pager">';
        if ($page > 1) {
            $html .= '<a class="pg" href="' . $link($page - 1) . '">上一页</a>';
        }

        $start = max(1, $page - 2);
        $end   = min($pages, $page + 2);

        if ($start > 1) {
            $html .= '<a class="pg" href="' . $link(1) . '">1</a>';
            if ($start > 2) {
                $html .= '<span class="pg-dots">…</span>';
            }
        }
        for ($i = $start; $i <= $end; $i++) {
            $html .= $i === $page
                ? '<span class="pg is-active">' . $i . '</span>'
                : '<a class="pg" href="' . $link($i) . '">' . $i . '</a>';
        }
        if ($end < $pages) {
            if ($end < $pages - 1) {
                $html .= '<span class="pg-dots">…</span>';
            }
            $html .= '<a class="pg" href="' . $link($pages) . '">' . $pages . '</a>';
        }
        if ($page < $pages) {
            $html .= '<a class="pg" href="' . $link($page + 1) . '">下一页</a>';
        }

        return $html . '</nav>';
    }
}

if (!function_exists('author_url')) {
    /**
     * 用户公开主页地址：统一走 /archives/author/:id（用 ID，不暴露账号）
     * 传 array（含 id / user_id / username）或传 (username, id)；只有拿不到 ID 时才退回 /d/u/:id 或账号
     */
    function author_url($user = [], int $id = 0, string $tab = ''): string
    {
        $name = '';
        if (is_array($user)) {
            $name = trim((string) ($user['username'] ?? ''));
            $id   = (int) ($user['user_id'] ?? ($user['id'] ?? $id));
        } else {
            $name = trim((string) $user);
        }
        if ($id > 0) {
            $url = '/archives/author/' . $id;
        } else {
            $url = $name !== '' ? '/archives/author/' . rawurlencode($name) : '/d';
        }
        if ($tab !== '') {
            $url .= '?tab=' . $tab;
        }

        return $url;
    }
}

if (!function_exists('tag_icon')) {
    /**
     * 标签图标：icon 字段存 FontAwesome class（如 fa-flask、fa-solid fa-flask）时输出 <i>，
     * 存旧的内置图标名（flask/help/…）时退回到内置 SVG，保证老数据不破。
     */
    function tag_icon(string $icon): string
    {
        $icon = trim($icon);
        if ($icon === '') {
            return icon('tag');
        }
        if (preg_match('/\bfa[srlbdt]?\b/', $icon) || strpos($icon, 'fa-') !== false) {
            $cls = preg_replace('/[^a-zA-Z0-9\- ]/', '', $icon);
            $cls = trim(preg_replace('/\s+/', ' ', $cls));
            if (!preg_match('/\bfa[srlbdt]?\b/', $cls)) {
                $cls = 'fa-solid ' . $cls;
            }
            return '<i class="' . $cls . ' fa-tag-ico"></i>';
        }

        return icon($icon);
    }
}

if (!function_exists('icon')) {
    /** 内联 SVG 图标（feather 风格，stroke 使用 currentColor） */
    function icon(string $name, string $class = ''): string
    {
        static $paths = [
            'home'      => '<path d="M3 9.5 12 3l9 6.5V21H3z"/><path d="M9 21v-7h6v7"/>',
            'user'      => '<circle cx="12" cy="8" r="4"/><path d="M4 21c0-4 3.6-6 8-6s8 2 8 6"/>',
            'users'     => '<circle cx="9" cy="8" r="3.6"/><path d="M2.5 20c0-3.4 3-5.2 6.5-5.2s6.5 1.8 6.5 5.2"/><path d="M17 5.2a3.6 3.6 0 0 1 0 6.9"/><path d="M18 20c0-2.6-.7-4-2-5"/>',
            'search'    => '<circle cx="11" cy="11" r="7"/><path d="m20 20-3.6-3.6"/>',
            'chat'      => '<path d="M21 12a8 8 0 0 1-11.6 7.1L4 21l1.9-5.4A8 8 0 1 1 21 12z"/>',
            'heart'     => '<path d="M12 20s-7-4.4-7-9.3A4 4 0 0 1 12 8a4 4 0 0 1 7 2.7C19 15.6 12 20 12 20z"/>',
            'shield'    => '<path d="M12 3l7 3v5.5c0 4.3-3 7.6-7 9.5-4-1.9-7-5.2-7-9.5V6z"/>',
            'compass'   => '<circle cx="12" cy="12" r="9"/><path d="m15.5 8.5-2 5-5 2 2-5z"/>',
            'tag'       => '<path d="M20.6 12.6 12 21l-9-9 8.4-8.6H20v8.2z"/><circle cx="16.5" cy="7.5" r="1.3"/>',
            'grid'      => '<rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/>',
            'edit'      => '<path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4z"/>',
            'login'     => '<path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4"/><path d="M10 17l5-5-5-5"/><path d="M15 12H3"/>',
            'settings'  => '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.9l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-2.9 1.2 2 2 0 1 1-4 0 1.7 1.7 0 0 0-2.9-1.2l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1A1.7 1.7 0 0 0 3 15a2 2 0 1 1 0-4 1.7 1.7 0 0 0 1.5-2.9l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1A1.7 1.7 0 0 0 10 4a2 2 0 1 1 4 0 1.7 1.7 0 0 0 2.9 1.5l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1A1.7 1.7 0 0 0 21 11a2 2 0 1 1 0 4z"/>',
            'eye'       => '<path d="M2 12s3.6-6.5 10-6.5S22 12 22 12s-3.6 6.5-10 6.5S2 12 2 12z"/><circle cx="12" cy="12" r="2.6"/>',
            'clock'     => '<circle cx="12" cy="12" r="9"/><path d="M12 7.5V12l3 2"/>',
            'reply'     => '<path d="M9 17l-5-5 5-5"/><path d="M4 12h9a6 6 0 0 1 6 6v1"/>',
            'check'     => '<circle cx="12" cy="12" r="9"/><path d="m8.5 12.2 2.4 2.4 4.6-5"/>',
            'help'      => '<circle cx="12" cy="12" r="9"/><path d="M9.6 9.2A2.5 2.5 0 0 1 14.5 10c0 1.7-2.5 2-2.5 3.6"/><circle cx="12" cy="17" r=".6" fill="currentColor"/>',
            'image'     => '<rect x="3" y="4" width="18" height="16" rx="2"/><circle cx="8.5" cy="9.5" r="1.6"/><path d="m4 17 5-4 4 3 3-2 4 3"/>',
            'flask'     => '<path d="M9 3h6"/><path d="M10 3v6l-5.5 9A2 2 0 0 0 6.2 21h11.6a2 2 0 0 0 1.7-3L14 9V3"/><path d="M7.5 15h9"/>',
            'camera'    => '<path d="M4 8h3l1.5-2h7L17 8h3a1 1 0 0 1 1 1v9a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V9a1 1 0 0 1 1-1z"/><circle cx="12" cy="13" r="3.4"/>',
            'list'      => '<path d="M8 6h13M8 12h13M8 18h13"/><path d="M3.5 6h.01M3.5 12h.01M3.5 18h.01"/>',
            'file'      => '<path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><path d="M14 3v5h5"/>',
            'arrow-up'  => '<path d="M12 19V5"/><path d="m5 12 7-7 7 7"/>',
            'arrow-down'=> '<path d="M12 5v14"/><path d="m19 12-7 7-7-7"/>',
            'calendar'  => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M8 3v4M16 3v4M3 10h18"/>',
            'share'     => '<circle cx="18" cy="5" r="2.6"/><circle cx="6" cy="12" r="2.6"/><circle cx="18" cy="19" r="2.6"/><path d="m8.4 10.8 7.2-4.2M8.4 13.2l7.2 4.2"/>',
            'thumb'     => '<path d="M7 21V10l5-7 1.5 1a2 2 0 0 1 .6 2.3L13 10h5.5a2 2 0 0 1 2 2.2l-1 6A2.5 2.5 0 0 1 17 21z"/><rect x="2" y="10" width="4" height="11" rx="1"/>',
            'plus'      => '<path d="M12 5v14M5 12h14"/>',
            'bell'      => '<path d="M18 15V10a6 6 0 1 0-12 0v5l-1.6 2.6A.8.8 0 0 0 5 19h14a.8.8 0 0 0 .6-1.4z"/><path d="M10 22h4"/>',
            'minus'     => '<path d="M5 12h14"/>',
            'refresh'   => '<path d="M21 12a9 9 0 1 1-2.6-6.4"/><path d="M21 4.5V10h-5.5"/>',
            // —— 导航菜单常用补充 ——
            'male'      => '<circle cx="10" cy="14" r="4.6"/><path d="M13.4 10.6 20 4"/><path d="M15 4h5v5"/>',
            'female'    => '<circle cx="12" cy="9" r="4.6"/><path d="M12 13.6V21"/><path d="M8.5 17.6h7"/>',
            'gender'    => '<circle cx="8.5" cy="10" r="4"/><path d="m11.3 12.8 7.2 7.2"/><path d="M15 20h5v-5"/><circle cx="18" cy="6" r="3"/>',
            'medical'   => '<rect x="3" y="7" width="18" height="13" rx="2"/><path d="M9 7V5a2 2 0 0 1 2-2h2a2 2 0 0 1 2 2v2"/><path d="M12 11v5M9.5 13.5h5"/>',
            'link'      => '<path d="M10 13.5a4 4 0 0 0 5.7 0l3-3a4 4 0 0 0-5.7-5.7L11.5 6"/><path d="M14 10.5a4 4 0 0 0-5.7 0l-3 3a4 4 0 0 0 5.7 5.7L12.5 18"/>',
            'forum'     => '<path d="M21 12a8 8 0 0 1-11.6 7.1L4 21l1.9-5.4A8 8 0 1 1 21 12z"/><path d="M8.5 11h7M8.5 14.5h4"/>',
            'book'      => '<path d="M4 5a2 2 0 0 1 2-2h13v18H6a2 2 0 0 1-2-2z"/><path d="M8 3v18"/>',
            'bookmark'  => '<path d="M7 3h10a1 1 0 0 1 1 1v17l-6-4-6 4V4a1 1 0 0 1 1-1z"/>',
            'star'      => '<path d="m12 3.5 2.7 5.6 6.1.9-4.4 4.3 1 6.1-5.4-2.9-5.4 2.9 1-6.1L3.2 10l6.1-.9z"/>',
            'fire'      => '<path d="M12 3s5 4.5 5 9a5 5 0 0 1-10 0c0-1.8.8-3.2 1.6-4.2C9.4 9 12 7 12 3z"/>',
            'leaf'      => '<path d="M20 4C10 4 4 9 4 16c0 2 .5 3.5.5 3.5S8 12 20 4z"/><path d="M4.5 19.5C8 14 13 11 18 9"/>',
            'moon'      => '<path d="M20 14.5A8.5 8.5 0 0 1 9.5 4a8.5 8.5 0 1 0 10.5 10.5z"/>',
            'sun'       => '<circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M2 12h2M20 12h2M5 5l1.5 1.5M17.5 17.5 19 19M19 5l-1.5 1.5M6.5 17.5 5 19"/>',
            'music'     => '<path d="M9 18V6l10-2v12"/><circle cx="6.5" cy="18" r="2.5"/><circle cx="16.5" cy="16" r="2.5"/>',
            'video'     => '<rect x="2" y="6" width="14" height="12" rx="2"/><path d="m16 12 6-4v8z"/>',
            'mail'      => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3.5 7 8.5 6 8.5-6"/>',
            'lock'      => '<rect x="4.5" y="10" width="15" height="11" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3"/>',
            'key'       => '<circle cx="8" cy="15" r="4"/><path d="m11 12 8-8"/><path d="M16 4h4v4"/>',
            'flag'      => '<path d="M5 21V4"/><path d="M5 5h11l-1.5 3 1.5 3H5z"/>',
            'gift'      => '<rect x="3" y="9" width="18" height="12" rx="2"/><path d="M3 13h18M12 9v12"/><path d="M12 9c-2 0-4-1-4-3a2 2 0 0 1 4 0c0 2-2 3-4 3zM12 9c2 0 4-1 4-3a2 2 0 0 0-4 0c0 2 2 3 4 3z"/>',
            'pin'       => '<path d="M12 21s7-6 7-11a7 7 0 1 0-14 0c0 5 7 11 7 11z"/><circle cx="12" cy="10" r="2.6"/>',
            'chart'     => '<path d="M4 20V10M10 20V4M16 20v-7M22 20H2"/>',
            'code'      => '<path d="m8 8-5 4 5 4M16 8l5 4-5 4"/>',
            'cloud'     => '<path d="M7 18h10a4 4 0 0 0 .6-8A5.5 5.5 0 0 0 7 9.5 4.2 4.2 0 0 0 7 18z"/>',
            'download'  => '<path d="M12 3v12"/><path d="m7 11 5 5 5-5"/><path d="M4 20h16"/>',
            'upload'    => '<path d="M12 21V9"/><path d="m7 13 5-5 5 5"/><path d="M4 4h16"/>',
            'trash'     => '<path d="M4 7h16"/><path d="M9 7V5h6v2"/><path d="M6 7l1 13h10l1-13"/>',
            'filter'    => '<path d="M3 5h18l-7 8v6l-4 2v-8z"/>',
            'layers'    => '<path d="m12 3 9 5-9 5-9-5z"/><path d="m3 13 9 5 9-5"/>',
            'rocket'    => '<path d="M12 3c4 2 6 6 6 10l-3 3H9l-3-3c0-4 2-8 6-10z"/><circle cx="12" cy="10" r="1.6"/><path d="M9 17c-1 2-1 4-1 4s2 0 3-1M15 17c1 2 1 4 1 4s-2 0-3-1"/>',
            'bulb'      => '<path d="M9 18h6"/><path d="M10 21h4"/><path d="M12 3a6 6 0 0 0-3.5 10.9V16h7v-2.1A6 6 0 0 0 12 3z"/>',
            'coffee'    => '<path d="M4 8h13v5a5 5 0 0 1-5 5H9a5 5 0 0 1-5-5z"/><path d="M17 9h2a2.5 2.5 0 0 1 0 5h-2"/><path d="M4 21h13"/>',
            'seedling'  => '<path d="M12 21v-7"/><path d="M12 14c-4 0-7-2-7-6 4 0 7 2 7 6z"/><path d="M12 14c4 0 7-2 7-6-4 0-7 2-7 6z"/>',
            'dashboard' => '<rect x="3" y="3" width="8" height="8" rx="1.5"/><rect x="13" y="3" width="8" height="5" rx="1.5"/><rect x="13" y="10" width="8" height="11" rx="1.5"/><rect x="3" y="13" width="8" height="8" rx="1.5"/>',
            'logout'    => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><path d="m16 17 5-5-5-5"/><path d="M21 12H9"/>',
            'smile'     => '<circle cx="12" cy="12" r="9"/><path d="M8.5 14a4 4 0 0 0 7 0"/><circle cx="9" cy="9.5" r=".8" fill="currentColor"/><circle cx="15" cy="9.5" r=".8" fill="currentColor"/>',
            'award'     => '<circle cx="12" cy="9" r="5"/><path d="m8.5 13.5-1.5 7 5-3 5 3-1.5-7"/>',
            'globe'     => '<circle cx="12" cy="12" r="9"/><path d="M3 12h18"/><path d="M12 3a14 14 0 0 1 0 18 14 14 0 0 1 0-18z"/>',
            'zap'       => '<path d="M13 2 4 14h7l-1 8 9-12h-7z"/>',
        ];
        $d = $paths[$name] ?? '';
        return '<svg class="ico ' . $class . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $d . '</svg>';
    }
}

if (!function_exists('board_icon')) {
    /** 版块图标名映射 */
    function board_icon(string $slug): string
    {
        $map = [
            'explore-dev'       => 'flask',
            'qa-discuss'        => 'help',
            'dev-case'          => 'check',
            'gallery'           => 'image',
            'exploratorychats'  => 'chat',
        ];
        return $map[strtolower($slug)] ?? 'chat';
    }
}

if (!function_exists('widgets')) {
    /** 读取指定区域启用的小工具（带解析后的 config） */
    function widgets(string $area = 'sidebar'): array
    {
        static $cache = [];
        if (isset($cache[$area])) {
            return $cache[$area];
        }
        try {
            $rows = Db::name('widgets')->where('area', $area)->where('status', 1)
                ->order('sort asc,id asc')->select()->toArray();
        } catch (\Throwable $e) {
            return $cache[$area] = [];
        }
        foreach ($rows as &$row) {
            $row['config'] = json_decode((string) $row['config'], true) ?: [];
        }
        unset($row);
        return $cache[$area] = $rows;
    }
}

if (!function_exists('widget_types')) {
    /** 可用的小工具类型 */
    function widget_types(): array
    {
        return [
            'search'   => '搜索框',
            'hot'      => '热门文章',
            'latest'   => '最新文章',
            'comments' => '最新评论',
            'category' => '文章分类',
            'tags'     => '标签云',
            'forum'    => '论坛新帖',
            'text'     => '自定义文本',
            'links'    => '自定义链接',
        ];
    }
}

if (!function_exists('widget_cat_options')) {
    /** 小工具分类下拉选项 */
    function widget_cat_options(): array
    {
        $opts = ['0' => '全部分类'];
        foreach (Db::name('categories')->order('sort asc,id asc')->field('id,name')->select()->toArray() as $c) {
            $opts[(string) $c['id']] = $c['name'];
        }
        return $opts;
    }
}

if (!function_exists('widget_board_options')) {
    /** 小工具版块下拉选项 */
    function widget_board_options(): array
    {
        $opts = ['0' => '全部版块'];
        foreach (Db::name('boards')->order('sort asc,id asc')->field('id,name')->select()->toArray() as $b) {
            $opts[(string) $b['id']] = $b['name'];
        }
        return $opts;
    }
}

if (!function_exists('widget_fields')) {
    /**
     * 每种小工具可配置的字段（后台表单与保存校验共用一份定义）
     */
    function widget_fields(string $type): array
    {
        $limit = ['key' => 'limit', 'label' => '显示条数', 'type' => 'number', 'default' => 6, 'min' => 1, 'max' => 30];

        switch ($type) {
            case 'search':
                return [
                    ['key' => 'placeholder', 'label' => '输入框提示语', 'type' => 'text', 'default' => '搜索文章与帖子', 'max' => 40],
                    ['key' => 'target', 'label' => '搜索范围', 'type' => 'select', 'default' => 'both', 'options' => [
                        'post'  => '只搜博客文章',
                        'forum' => '只搜论坛帖子',
                        'both'  => '博客 + 论坛（混合，带标记）',
                    ]],
                ];

            case 'hot':
                return [
                    $limit,
                    ['key' => 'orderby', 'label' => '排序依据', 'type' => 'select', 'default' => 'views', 'options' => ['views' => '阅读量最多', 'comments' => '评论最多', 'id' => '发布时间最新']],
                    ['key' => 'category_id', 'label' => '限定分类', 'type' => 'select', 'default' => '0', 'options' => widget_cat_options()],
                    ['key' => 'show_cover', 'label' => '显示缩略图', 'type' => 'checkbox', 'default' => 1],
                    ['key' => 'show_views', 'label' => '显示阅读数', 'type' => 'checkbox', 'default' => 1],
                ];

            case 'latest':
                return [
                    $limit,
                    ['key' => 'category_id', 'label' => '限定分类', 'type' => 'select', 'default' => '0', 'options' => widget_cat_options()],
                    ['key' => 'show_date', 'label' => '显示发布日期', 'type' => 'checkbox', 'default' => 1],
                ];

            case 'comments':
                return [
                    $limit,
                    ['key' => 'show_article', 'label' => '显示所属文章', 'type' => 'checkbox', 'default' => 1],
                ];

            case 'category':
                return [
                    $limit,
                    ['key' => 'show_count', 'label' => '显示文章数', 'type' => 'checkbox', 'default' => 1],
                    ['key' => 'only_active', 'label' => '只显示有文章的分类', 'type' => 'checkbox', 'default' => 0],
                ];

            case 'tags':
                return [
                    $limit,
                    ['key' => 'orderby', 'label' => '排序依据', 'type' => 'select', 'default' => 'id', 'options' => ['id' => '创建顺序', 'count' => '使用最多', 'rand' => '随机']],
                    ['key' => 'show_count', 'label' => '显示使用次数', 'type' => 'checkbox', 'default' => 1],
                ];

            case 'forum':
                return [
                    $limit,
                    ['key' => 'board_id', 'label' => '限定版块', 'type' => 'select', 'default' => '0', 'options' => widget_board_options()],
                    ['key' => 'show_board', 'label' => '显示版块名', 'type' => 'checkbox', 'default' => 1],
                ];

            case 'links':
                return [
                    ['key' => 'text', 'label' => '链接列表', 'type' => 'textarea', 'default' => '', 'rows' => 4, 'hint' => '每行一条，格式：名称|链接'],
                    ['key' => 'newtab', 'label' => '在新窗口打开', 'type' => 'checkbox', 'default' => 1],
                ];

            case 'text':
            default:
                return [
                    ['key' => 'text', 'label' => '文本内容', 'type' => 'textarea', 'default' => '', 'rows' => 5, 'hint' => '支持换行，不能写 HTML'],
                ];
        }
    }
}

if (!function_exists('widget_cfg')) {
    /** 取某个字段的实际值（缺失时回落默认值） */
    function widget_cfg(array $cfg, array $field)
    {
        if (array_key_exists($field['key'], $cfg) && $cfg[$field['key']] !== '' && $cfg[$field['key']] !== null) {
            return $cfg[$field['key']];
        }
        return $field['default'] ?? '';
    }
}

if (!function_exists('render_widget')) {
    /** 渲染单个小工具为 HTML */
    function render_widget(array $w): string
    {
        $type   = $w['type'];
        $cfg    = $w['config'] ?? [];
        $limit  = max(1, (int) ($cfg['limit'] ?? 6));
        $title  = (string) $w['title'];
        $body   = '';

        $head = $title !== ''
            ? '<h3 class="card-title"><span>' . e($title) . '</span></h3>'
            : '';

        switch ($type) {
            case 'search':
                $ph  = (string) ($cfg['placeholder'] ?? '搜索文章与帖子');
                $tgt = (string) ($cfg['target'] ?? 'both');
                if (!in_array($tgt, ['post', 'forum', 'both'], true)) {
                    $tgt = 'both';
                }
                if ($tgt === 'forum') {
                    $act = '/d/search';
                    $nm  = 'kw';
                } else {
                    $act = '/search';
                    $nm  = 'q';
                }
                $val = (string) request()->param($nm, '');
                $body = '<form class="widget-search" action="' . $act . '" method="get">'
                    . ($tgt === 'post' ? '<input type="hidden" name="scope" value="post">' : '')
                    . '<input type="search" name="' . $nm . '" placeholder="' . e($ph) . '" value="' . e($val) . '">'
                    . '<button type="submit">' . icon('search') . '</button></form>';
                $head = '';
                break;

            case 'hot':
                $orderby = (string) ($cfg['orderby'] ?? 'views');
                $query   = Db::name('articles')->where('status', 1);
                if ((int) ($cfg['category_id'] ?? 0) > 0) {
                    $query->where('category_id', (int) $cfg['category_id']);
                }
                if ($orderby === 'comments') {
                    $query->order('comments desc,id desc');
                } elseif ($orderby === 'id') {
                    $query->order('id desc');
                } else {
                    $query->order('views desc,id desc');
                }
                $rows = $query->limit($limit)->select()->toArray();
                $showCover = (int) ($cfg['show_cover'] ?? 1) === 1;
                $showViews = (int) ($cfg['show_views'] ?? 1) === 1;
                $body = '<ul class="rank-list">';
                foreach ($rows as $r) {
                    $body .= '<li>';
                    if ($showCover && !empty($r['cover'])) {
                        $body .= '<img class="thumb-mini" src="' . e($r['cover']) . '" alt="' . e((string) $r['title']) . '" loading="lazy">';
                    }
                    $body .= '<div style="min-width:0;">'
                        . '<a class="t" href="/archives/' . (int) $r['id'] . '">' . e($r['title']) . '</a>';
                    if ($showViews) {
                        $body .= '<div class="views">' . fmt_num($r['views']) . '次阅读 · ' . e(substr((string) $r['created_at'], 5, 5)) . '</div>';
                    }
                    $body .= '</div></li>';
                }
                $body .= '</ul>';
                break;

            case 'latest':
                $query = Db::name('articles')->where('status', 1);
                if ((int) ($cfg['category_id'] ?? 0) > 0) {
                    $query->where('category_id', (int) $cfg['category_id']);
                }
                $rows     = $query->order('id desc')->limit($limit)->select()->toArray();
                $showDate = (int) ($cfg['show_date'] ?? 1) === 1;
                $body = '<ul class="widget-links">';
                foreach ($rows as $r) {
                    $body .= '<li><a href="/archives/' . (int) $r['id'] . '">' . e($r['title']) . '</a>';
                    if ($showDate) {
                        $body .= '<span>' . e(substr((string) $r['created_at'], 0, 10)) . '</span>';
                    }
                    $body .= '</li>';
                }
                $body .= '</ul>';
                break;

            case 'comments':
                $rows = Db::name('comments')->alias('c')
                    ->leftJoin('users u', 'u.id = c.user_id')
                    ->leftJoin('articles a', 'a.id = c.article_id')
                    ->field('c.*,u.nickname,u.avatar,a.title as article_title')
                    ->where('c.status', 1)->order('c.id desc')->limit($limit)->select()->toArray();
                $showArticle = (int) ($cfg['show_article'] ?? 1) === 1;
                $body = '';
                foreach ($rows as $r) {
                    $body .= '<div class="mini-post"><a href="/archives/' . (int) $r['article_id'] . '#comments">'
                        . '<span class="t"><b class="mini-name">' . e($r['nickname'] ?: '匿名') . '</b>：'
                        . e(excerpt_of((string) $r['content'], 26)) . '</span>';
                    if ($showArticle) {
                        $body .= '<span class="m">' . e(excerpt_of((string) $r['article_title'], 18)) . '</span>';
                    }
                    $body .= '</a></div>';
                }
                if ($rows === []) {
                    $body = '<div class="mini-post"><span class="m">暂无评论</span></div>';
                }
                break;

            case 'category':
                $rows      = Db::name('categories')->order('sort asc,id asc')->limit($limit)->select()->toArray();
                $showCount = (int) ($cfg['show_count'] ?? 1) === 1;
                $onlyActive = (int) ($cfg['only_active'] ?? 0) === 1;
                $body = '<ul class="cat-list">';
                foreach ($rows as $r) {
                    $count = Db::name('articles')->where('category_id', $r['id'])->where('status', 1)->count();
                    if ($onlyActive && $count < 1) {
                        continue;
                    }
                    $body .= '<li><a href="/archives/category/' . e($r['slug']) . '">' . e($r['name']) . '</a>';
                    if ($showCount) {
                        $body .= '<small>' . (int) $count . ' 篇</small>';
                    }
                    $body .= '</li>';
                }
                $body .= '</ul>';
                break;

            case 'tags':
                $orderby = (string) ($cfg['orderby'] ?? 'id');
                $showCount = (int) ($cfg['show_count'] ?? 1) === 1;
                if ($orderby === 'count') {
                    $rows = Db::name('tags')->alias('t')
                        ->field('t.*,COUNT(tt.id) as use_count')
                        ->leftJoin('topic_tags tt', 'tt.tag_id = t.id')
                        ->group('t.id')->order('use_count desc,t.id asc')->limit($limit)->select()->toArray();
                } elseif ($orderby === 'rand') {
                    $rows = Db::name('tags')->orderRaw('RAND()')->limit($limit)->select()->toArray();
                } else {
                    $rows = Db::name('tags')->order('id asc')->limit($limit)->select()->toArray();
                }
                $body = '<div class="widget-tags">';
                foreach ($rows as $r) {
                    $count = isset($r['use_count']) ? (int) $r['use_count'] : Db::name('topic_tags')->where('tag_id', $r['id'])->count();
                    $body .= '<a class="tag-item" href="/d/' . e($r['slug']) . '">' . e($r['name']);
                    if ($showCount) {
                        $body .= '<i>' . (int) $count . '</i>';
                    }
                    $body .= '</a>';
                }
                $body .= '</div>';
                break;

            case 'forum':
                $query = Db::name('topics')->alias('t')
                    ->leftJoin('boards b', 'b.id = t.board_id')
                    ->field('t.id,t.title,t.replies,t.created_at,b.name as board_name,b.color as board_color')
                    ->where('t.status', 1);
                if ((int) ($cfg['board_id'] ?? 0) > 0) {
                    $query->where('t.board_id', (int) $cfg['board_id']);
                }
                $rows = $query->order('t.id desc')->limit($limit)->select()->toArray();
                $showBoard = (int) ($cfg['show_board'] ?? 1) === 1;
                $body = '';
                foreach ($rows as $r) {
                    $body .= '<div class="mini-post"><a href="/d/' . (int) $r['id'] . '">'
                        . '<span class="t">' . e($r['title']) . '</span>';
                    if ($showBoard) {
                        $body .= '<span class="m"><em class="dot" style="background:' . e($r['board_color']) . '"></em>'
                            . e($r['board_name']) . ' · ' . (int) $r['replies'] . ' 回复</span>';
                    }
                    $body .= '</a></div>';
                }
                if ($rows === []) {
                    $body = '<div class="mini-post"><span class="m">论坛还没有主题</span></div>';
                }
                break;

            case 'links':
                $lines  = preg_split('/\r\n|\r|\n/', (string) ($cfg['text'] ?? ''));
                $newtab = (int) ($cfg['newtab'] ?? 1) === 1 ? ' target="_blank" rel="noopener"' : '';
                $body = '<ul class="widget-links">';
                foreach ($lines as $line) {
                    $line = trim($line);
                    if ($line === '') {
                        continue;
                    }
                    $parts = preg_split('/\s*[|｜]\s*/u', $line);
                    $name  = $parts[0];
                    $url   = $parts[1] ?? '#';
                    $body .= '<li><a href="' . e($url) . '"' . $newtab . '>' . e($name) . '</a></li>';
                }
                $body .= '</ul>';
                break;

            case 'text':
            default:
                $body = '<div class="widget-text">' . nl2br(e((string) ($cfg['text'] ?? ''))) . '</div>';
                break;
        }

        $cls = 'card widget widget-' . $type . (empty($cfg['hide_mobile']) ? '' : ' hide-mobile');

        return '<div class="' . e($cls) . '">' . $head . $body . '</div>';
    }
}

if (!function_exists('render_widgets')) {
    /** 渲染整个区域 */
    function render_widgets(string $area = 'sidebar'): string
    {
        $html = '';
        foreach (widgets($area) as $w) {
            $html .= render_widget($w);
        }
        return $html;
    }
}

if (!function_exists('ad_slot_options')) {
    /** 广告位可选位置 */
    function ad_slot_options(): array
    {
        return [
            'article' => '文章内',
            'topic'   => '帖子内',
            'comment' => '评论区',
            'reply'   => '回帖区',
        ];
    }
}

if (!function_exists('ad_matches_slot')) {
    function ad_matches_slot(string $slots, string $slot): bool
    {
        $list = array_filter(array_map('trim', explode(',', (string) $slots)));
        return in_array($slot, $list, true);
    }
}

if (!function_exists('ads_for_slot')) {
    /**
     * 取某个广告位可见广告：开放广告对所有人；定向广告只返回当前用户绑定的那一条
     * @param string $slot  article/topic/comment/reply
     * @param int|null $userId 当前用户 id，游客传 null
     */
    function ads_for_slot(string $slot, ?int $userId = null): array
    {
        try {
            $open = Db::name('ads')
                ->where('type', 0)->where('status', 1)
                ->order('sort asc,id asc')->select()->toArray();
            $list = [];
            foreach ($open as $a) {
                if (ad_matches_slot((string) $a['slots'], $slot)) {
                    $list[] = $a;
                }
            }
            if ($userId) {
                $boundAdIds = Db::name('ad_bindings')->where('user_id', $userId)->column('ad_id');
                if ($boundAdIds) {
                    $targeted = Db::name('ads')
                        ->where('type', 1)->where('status', 1)
                        ->whereIn('id', $boundAdIds)
                        ->order('sort asc,id asc')->select()->toArray();
                    foreach ($targeted as $a) {
                        if (ad_matches_slot((string) $a['slots'], $slot)) {
                            $list[] = $a;
                        }
                    }
                }
            }
            return $list;
        } catch (\Throwable $e) {
            return [];
        }
    }
}

if (!function_exists('render_ads')) {
    /** 前台输出某广告位的广告卡片，无可展示广告时返回空串 */
    function render_ads(string $slot): string
    {
        $me = current_user();
        $uid = $me ? (int) $me['id'] : null;
        $ads = ads_for_slot($slot, $uid);
        if (!$ads) {
            return '';
        }
        $cards = '';
        foreach ($ads as $a) {
            $img   = trim((string) $a['image']);
            $link  = trim((string) $a['link']);
            $rich  = trim((string) ($a['content'] ?? ''));
            $kind  = strtolower(trim((string) ($a['kind'] ?? '')));
            if ($kind !== 'image' && $kind !== 'text') {
                $kind = $rich === '' ? 'image' : 'text';
            }

            $inner = '';
            if ($kind === 'image') {
                if ($img !== '') {
                    $inner .= '<img class="ad-card-img" src="' . htmlspecialchars($img) . '" alt="" loading="lazy">';
                }
            } else {
                if ($rich !== '') {
                    $inner .= '<div class="ad-card-rich">' . $rich . '</div>';
                } elseif ($img !== '') {
                    $inner .= '<img class="ad-card-img" src="' . htmlspecialchars($img) . '" alt="" loading="lazy">';
                }
            }
            if ($inner === '') {
                continue;
            }

            $tagText = trim((string) ($a['tag'] ?? '广告'));
            $tag = $tagText !== '' ? '<span class="ad-tag">' . htmlspecialchars($tagText) . '</span>' : '';
            $bg = strtolower(trim((string) ($a['bg_color'] ?? '')));
            $bgStyle = preg_match('/^#[0-9a-f]{3,8}$/', $bg) ? ' style="background:' . $bg . '"' : '';
            if ($link !== '') {
                $cards .= '<a class="ad-card" href="' . htmlspecialchars($link) . '" target="_blank" rel="nofollow noopener"' . $bgStyle . '>' . $inner . $tag . '</a>';
            } else {
                $cards .= '<div class="ad-card"' . $bgStyle . '>' . $inner . $tag . '</div>';
            }
        }
        if ($cards === '') {
            return '';
        }
        return '<div class="ad-block ad-block-' . htmlspecialchars($slot) . '">' . $cards . '</div>';
    }
}

if (!function_exists('is_internal_email')) {
    /** 系统内部分发的仿站账号（@explorersnotes.com）：不参与定向广告分配 */
    function is_internal_email(string $email): bool
    {
        return str_ends_with(strtolower(trim($email)), '@explorersnotes.com');
    }
}

if (!function_exists('ad_assign_user')) {
    /** 新注册用户分配到当前绑定人数最少的定向广告（内部账号不绑定） */
    function ad_assign_user(int $userId): void
    {
        if ($userId <= 0) {
            return;
        }
        try {
            $user = Db::name('users')->where('id', $userId)->find();
            if (!$user || is_internal_email((string) ($user['email'] ?? ''))) {
                return;
            }
            $exists = Db::name('ad_bindings')->where('user_id', $userId)->count();
            if ($exists) {
                return;
            }
            $targeted = Db::name('ads')->where('type', 1)->where('status', 1)->column('id');
            if (!$targeted) {
                return;
            }
            $counts = Db::name('ad_bindings')->whereIn('ad_id', $targeted)->group('ad_id')->column('COUNT(*)', 'ad_id');
            $best = null;
            $min  = PHP_INT_MAX;
            foreach ($targeted as $aid) {
                $c = (int) ($counts[$aid] ?? 0);
                if ($c < $min) {
                    $min = $c;
                    $best = (int) $aid;
                }
            }
            if ($best) {
                Db::name('ad_bindings')->insert(['ad_id' => $best, 'user_id' => $userId]);
            }
        } catch (\Throwable $e) {
            // 分配失败不影响注册
        }
    }
}

if (!function_exists('ad_rebalance')) {
    /**
     * 一键分配：把全部正常用户在启用的定向广告之间平均分，水军账号（@explorersnotes.com）与停用账号不参与
     * @return array ['ads' => 定向广告数, 'users' => 参与用户数, 'counts' => [adId => 绑定人数]]
     */
    function ad_rebalance(): array
    {
        $allTargeted = array_map('intval', Db::name('ads')->where('type', 1)->column('id'));
        $targeted    = array_map('intval', Db::name('ads')->where('type', 1)->where('status', 1)
            ->order('sort asc,id asc')->column('id'));

        // 清掉非定向广告、以及已停用定向广告上的历史绑定
        if ($allTargeted) {
            Db::name('ad_bindings')->whereNotIn('ad_id', $allTargeted)->delete();
        } else {
            Db::name('ad_bindings')->where('id', '>', 0)->delete();
        }
        $staleAds = array_values(array_diff($allTargeted, $targeted));
        if ($staleAds) {
            Db::name('ad_bindings')->whereIn('ad_id', $staleAds)->delete();
        }

        // 正常用户：启用状态 + 非内部（水军）邮箱
        $userIds = Db::name('users')->where('status', 1)
            ->whereNotLike('email', '%@explorersnotes.com')
            ->order('id asc')->column('id');
        $userIds = array_map('intval', $userIds);

        if (!$targeted) {
            return ['ads' => 0, 'users' => 0, 'counts' => []];
        }

        // 清掉当前定向广告上的全部绑定，再按顺序平均分
        Db::name('ad_bindings')->whereIn('ad_id', $targeted)->delete();
        $counts = array_fill_keys($targeted, 0);
        $n = count($targeted);
        $i = 0;
        foreach ($userIds as $uid) {
            $aid = $targeted[$i % $n];
            Db::name('ad_bindings')->insert(['ad_id' => $aid, 'user_id' => $uid]);
            $counts[$aid]++;
            $i++;
        }
        return ['ads' => $n, 'users' => count($userIds), 'counts' => $counts];
    }
}

if (!function_exists('has_widgets')) {
    /** 某个位置是否配置了可见的小工具（用于决定是否渲染侧栏） */
    function has_widgets(string $area = 'sidebar'): bool
    {
        return count(widgets($area)) > 0;
    }
}

if (!function_exists('nav_active')) {
    /**
     * 判断导航项是否处于当前页面（用于高亮）
     * - 精确命中路径直接激活
     * - 首页 "/" 在文章列表、文章详情、翻页时也激活
     * - 其它项按路径前缀激活（如 /d、/user、/admin）
     */
    function nav_active(string $url): bool
    {
        $path = (string) parse_url((string) request()->url(), PHP_URL_PATH);
        $path = '/' . trim($path, '/');
        if ($path === '//') {
            $path = '/';
        }

        $target = (string) parse_url($url, PHP_URL_PATH);
        $target = '/' . trim($target, '/');
        if ($target === '//' || $target === '') {
            $target = '/';
        }
        if ($target === $path) {
            return true;
        }

        // 首页：文章详情 /archives/123、翻页 /page/2、搜索 /search、标签页
        if ($target === '/') {
            return $path === '/'
                || preg_match('#^/(archives/\d+|page/\d+|search|tag)(/|$)#', $path) === 1;
        }

        // 分类页：/archives/category/slug 精确命中，其翻页仍在同一路径
        if (strpos($target, '/archives/category/') === 0) {
            return $path === $target;
        }

        return strpos($path, rtrim($target, '/') . '/') === 0;
    }
}

if (!function_exists('excerpt_of')) {
    function excerpt_of($text, int $len = 100): string
    {
        $text = (string) $text;

        // 迁移数据可能是 JSON 串或带 \uXXXX 转义，先还原成纯文本
        if ($text !== '' && ($text[0] === '[' || $text[0] === '{')) {
            $decoded = json_decode($text, true);
            if (is_array($decoded)) {
                $parts = [];
                array_walk_recursive($decoded, function ($v) use (&$parts) {
                    if (is_string($v) && trim($v) !== '') {
                        $parts[] = $v;
                    }
                });
                if ($parts) {
                    $text = implode(' ', $parts);
                }
            }
        }
        if (strpos($text, '\\u') !== false) {
            $text = preg_replace_callback('/\\\\u([0-9a-fA-F]{4})/', function ($m) {
                return mb_convert_encoding(pack('H*', $m[1]), 'UTF-8', 'UCS-2BE');
            }, $text) ?? $text;
        }

        $text = strip_tags($text);
        $text = preg_replace('/\s+/u', ' ', trim($text));
        return mb_strlen($text) > $len ? mb_substr($text, 0, $len) . '…' : $text;
    }
}
if (!function_exists('identity_options')) {
    /** 当前登录者可切换的发布身份（马甲账号）；无权限或无绑定时为空数组 */
    function identity_options(?array $user = null): array
    {
        $user = $user ?? current_user();
        if (!$user || !can('post.as_other', $user)) {
            return [];
        }
        return \think\facade\Db::name('post_identities')
            ->alias('pi')
            ->join('users u', 'u.id = pi.user_id')
            ->where('pi.owner_id', $user['id'])
            ->field('u.id,u.nickname,u.username,u.avatar')
            ->order('pi.id asc')
            ->select()
            ->toArray();
    }
}

if (!function_exists('resolve_identity')) {
    /** 把提交的 as_user_id 校验成真正用于发帖的账号；不合法则回落到本人 */
    function resolve_identity($asUserId, ?array $user = null): array
    {
        $user = $user ?? current_user();
        $asUserId = (int) $asUserId;
        if (!$user || $asUserId <= 0 || $asUserId === (int) $user['id']) {
            return $user;
        }
        if (!can('post.as_other', $user)) {
            return $user;
        }
        $bound = \think\facade\Db::name('post_identities')
            ->where('owner_id', $user['id'])
            ->where('user_id', $asUserId)
            ->find();
        if (!$bound) {
            return $user;
        }
        $target = \think\facade\Db::name('users')->where('id', $asUserId)->find();

        return $target ?: $user;
    }
}

if (!function_exists('back_url')) {
    /**
     * 回到上一页（ThinkPHP 8 的 Redirect 没有 back() 方法）
     * 只接受同站来源，避免开放重定向
     */
    function back_url(string $fallback = '/'): string
    {
        $ref = (string) request()->server('HTTP_REFERER');
        if ($ref === '') {
            return $fallback;
        }
        $host = (string) parse_url($ref, PHP_URL_HOST);
        $own  = (string) request()->host(true);
        if ($host !== '' && $own !== '' && !str_contains($own, $host)) {
            return $fallback;
        }
        $path = (string) (parse_url($ref, PHP_URL_PATH) ?: '/');
        if (!str_starts_with($path, '/') || str_starts_with($path, '//')) {
            return $fallback;
        }
        $query = parse_url($ref, PHP_URL_QUERY);
        return $path . ($query ? '?' . $query : '');
    }
}

if (!function_exists('role_default_color')) {
    /** 内置角色的默认标签颜色 */
    function role_default_color(int $id): string
    {
        $map = [1 => '#f5222d', 2 => '#16a97a', 3 => '#1677ff', 4 => '#fa8c16'];
        return $map[$id] ?? '#8c8f94';
    }
}

if (!function_exists('role_color_normalize')) {
    /** 规范化角色颜色：#abc / #aabbcc，非法返回空串 */
    function role_color_normalize(string $c): string
    {
        $c = trim($c);
        if ($c === '') {
            return '';
        }
        if (preg_match('/^#?([0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/', $c, $m)) {
            return '#' . strtolower($m[1]);
        }
        return '';
    }
}

if (!function_exists('role_color_of')) {
    /** 取角色颜色（没设置时用默认色） */
    function role_color_of(int $roleId, string $color = ''): string
    {
        $color = role_color_normalize($color);
        return $color !== '' ? $color : role_default_color($roleId);
    }
}

if (!function_exists('role_color_rgba')) {
    /** 颜色转 rgba，用于标签浅色底 */
    function role_color_rgba(string $color, float $alpha = 0.12): string
    {
        $hex = ltrim($color, '#');
        if (strlen($hex) === 3) {
            $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
        }
        if (strlen($hex) !== 6) {
            return 'rgba(140,143,148,' . $alpha . ')';
        }
        return 'rgba(' . hexdec(substr($hex, 0, 2)) . ',' . hexdec(substr($hex, 2, 2)) . ',' . hexdec(substr($hex, 4, 2)) . ',' . $alpha . ')';
    }
}

if (!function_exists('role_chip_style')) {
    /** 角色标签的行内样式（浅底 + 同色文字） */
    function role_chip_style(int $roleId, string $color = ''): string
    {
        $c = role_color_of($roleId, $color);
        return 'background:' . role_color_rgba($c, 0.12) . ';color:' . $c . ';';
    }
}

if (!function_exists('category_palette')) {
    /** 表里有没有这个字段 */
    function db_has_column(string $table, string $column): bool
    {
        static $cache = [];
        $key = $table . '.' . $column;
        if (isset($cache[$key])) {
            return $cache[$key];
        }
        try {
            $cache[$key] = (bool) \think\facade\Db::query("SHOW COLUMNS FROM `{$table}` LIKE '{$column}'");
        } catch (\Throwable $e) {
            $cache[$key] = false;
        }
        return $cache[$key];
    }
}

if (!function_exists('category_palette')) {
    /** 分类默认色（后台没设置时按这个顺序轮换） */
    function category_palette(): array
    {
        return ['#2271b1', '#00a32a', '#d63638', '#dba617', '#7b4bd6', '#0aa2c0', '#e7623a', '#8fa03a'];
    }
}

if (!function_exists('category_color_map')) {
    /** slug => 颜色（进程内缓存，避免每张卡片都查库） */
    function category_color_map(): array
    {
        static $map = null;
        if ($map !== null) {
            return $map;
        }
        $map = [];
        try {
            $palette = category_palette();
            $rows = \think\facade\Db::name('categories')->field('slug,color,sort,id')->order('sort asc,id asc')->select()->toArray();
            foreach ($rows as $i => $r) {
                $c = role_color_normalize((string) ($r['color'] ?? ''));
                $map[strtolower((string) $r['slug'])] = $c !== '' ? $c : $palette[$i % count($palette)];
            }
        } catch (\Throwable $e) {
        }
        return $map;
    }
}

if (!function_exists('cat_color')) {
    /** 取分类颜色：优先后台设置，没设置就用默认色 */
    function cat_color(?string $slug, string $color = ''): string
    {
        $c = role_color_normalize($color);
        if ($c !== '') {
            return $c;
        }
        $map = category_color_map();
        return $map[strtolower(trim((string) $slug))] ?? category_palette()[0];
    }
}

if (!function_exists('cat_chip_style')) {
    /** 分类标签的行内样式：实心底色 + 白字 */
    function cat_chip_style(?string $slug, string $color = ''): string
    {
        return 'background:' . cat_color($slug, $color) . ';color:#fff;';
    }
}
if (!function_exists('forum_boards_list')) {
    /**
     * 论坛可见版块（供全局模板渲染手机端版块选择用，进程内缓存）
     */
    function forum_boards_list(): array
    {
        static $cache = null;
        if (is_array($cache)) {
            return $cache;
        }
        try {
            $cache = \think\facade\Db::name('boards')
                ->where('hide_home', 0)
                ->order('sort asc,id asc')
                ->field('id,name,slug')
                ->select()->toArray();
        } catch (\Throwable $e) {
            $cache = [];
        }
        return $cache;
    }
}

if (!function_exists('forum_tags_list')) {
    /**
     * 论坛主标签列表（供全局发帖浮层使用，进程内缓存）
     */
    function forum_tags_list(): array
    {
        static $cache = null;
        if (is_array($cache)) {
            return $cache;
        }
        try {
            $cache = \think\facade\Db::name('tags')
                ->where('parent_id', 0)
                ->order('sort asc,id asc')
                ->field('id,name,slug')
                ->select()->toArray();
        } catch (\Throwable $e) {
            $cache = [];
        }
        return $cache;
    }
}

if (!function_exists('forum_sub_tags_map')) {
    /**
     * 二级标签：parent_id => [['id'=>, 'name'=>], ...]（发帖时随主标签联动，进程内缓存）
     */
    function forum_sub_tags_map(): array
    {
        static $cache = null;
        if (is_array($cache)) {
            return $cache;
        }
        $cache = [];
        try {
            $rows = \think\facade\Db::name('tags')
                ->where('parent_id', '>', 0)
                ->order('sort asc,id asc')
                ->field('id,name,parent_id')
                ->select()->toArray();
            foreach ($rows as $r) {
                $pid = (int) $r['parent_id'];
                $cache[$pid][] = ['id' => (int) $r['id'], 'name' => (string) $r['name']];
            }
        } catch (\Throwable $e) {
            $cache = [];
        }
        return $cache;
    }
}

if (!function_exists('nav_top_entry')) {
    /**
     * 站点顶部 logo 后面要显示的那个入口（后台导航里勾了「顶部显示」的，只有一个）
     */
    function nav_top_entry(): ?array
    {
        static $cache = false;
        if ($cache !== false) {
            return $cache;
        }
        try {
            $row = \think\facade\Db::name('navs')
                ->where('top_show', 1)
                ->where('status', 1)
                ->order('sort asc,id asc')
                ->field('id,name,url,icon,target')
                ->find();
        } catch (\Throwable $e) {
            $row = null;
        }
        if ($row) {
            // 论坛地址已从 /bbs 换成 /d，老数据里的链接自动纠正
            $u = (string) ($row['url'] ?? '');
            if ($u === '/bbs' || $u === '/bbs/index') {
                $row['url'] = '/d';
            } elseif (strpos($u, '/bbs/') === 0) {
                $row['url'] = '/d' . substr($u, 4);
            }
        }
        return $cache = ($row ?: null);
    }
}

if (!function_exists('topic_react_ensure')) {
    /**
     * 主题互动（点赞 / 不喜欢 / 收藏）用到的两张表，第一次用到时自动建好，
     * 不依赖手动执行 SQL，换库部署也能自己补上。
     */
    function topic_react_ensure(): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        try {
            \think\facade\Db::execute("CREATE TABLE IF NOT EXISTS `forum_topic_reacts` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `topic_id` int unsigned NOT NULL,
                `user_id` int unsigned NOT NULL,
                `kind` tinyint NOT NULL DEFAULT 1 COMMENT '1 点赞 2 不喜欢',
                `created_at` datetime DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uk_topic_user` (`topic_id`,`user_id`),
                KEY `idx_topic_kind` (`topic_id`,`kind`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            \think\facade\Db::execute("CREATE TABLE IF NOT EXISTS `forum_topic_favs` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `topic_id` int unsigned NOT NULL,
                `user_id` int unsigned NOT NULL,
                `created_at` datetime DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uk_topic_user` (`topic_id`,`user_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        } catch (\Throwable $e) {
        }
    }
}

if (!function_exists('topic_react_stats')) {
    /** 某个主题的点赞 / 不喜欢 / 收藏数量，以及当前用户的表态 */
    function topic_react_stats(int $topicId, int $uid = 0): array
    {
        $out = ['like' => 0, 'dislike' => 0, 'fav' => 0, 'my' => '', 'my_fav' => 0];
        if ($topicId <= 0) {
            return $out;
        }
        topic_react_ensure();
        try {
            foreach (\think\facade\Db::name('forum_topic_reacts')
                ->where('topic_id', $topicId)->field('kind,count(*) as n')
                ->group('kind')->select()->toArray() as $r) {
                if ((int) $r['kind'] === 2) {
                    $out['dislike'] = (int) $r['n'];
                } else {
                    $out['like'] = (int) $r['n'];
                }
            }
            $out['fav'] = (int) \think\facade\Db::name('forum_topic_favs')->where('topic_id', $topicId)->count();
            if ($uid > 0) {
                $kind = (int) \think\facade\Db::name('forum_topic_reacts')
                    ->where('topic_id', $topicId)->where('user_id', $uid)->value('kind');
                $out['my'] = $kind === 1 ? 'like' : ($kind === 2 ? 'dislike' : '');
                $out['my_fav'] = (int) \think\facade\Db::name('forum_topic_favs')
                    ->where('topic_id', $topicId)->where('user_id', $uid)->count();
            }
        } catch (\Throwable $e) {
        }
        return $out;
    }
}
