<?php
declare(strict_types=1);

namespace app\service;

use think\facade\Cookie;
use think\facade\Db;

/**
 * 新年专题：后台配置、祝福接收记录。
 * 配置整体保存在 settings.newyear_config，接收记录保存在 newyear_receipts。
 */
class NewYear
{
    public const SETTING_KEY = 'newyear_config';

    public static function defaults(): array
    {
        return [
            'enabled'        => 1,
            'banner_enabled' => 1,
            'banner_text'    => '{year} 新年倒计时 {time}',
            'after_text'     => '新年快乐，点击接收新年祝福',
            'replay_text'    => '复看祝福',
            'target'         => '2027-01-01 00:00:00',
            'banner_bg'      => '#8c1f2e',
            'banner_color'   => '#fff3d1',

            'popup_enabled'  => 1,
            'pending_title'  => '您有一条新年祝福待接收',
            'pending_desc'   => '',
            'receive_text'   => '点击接收',
            'auto_open'      => 1,
            'mobile_block'   => 0,

            'year_from'        => '2026',
            'year_to'          => '2027',
            'grand_chars'      => '新年大吉',
            'seal_chars'       => '瑞羊迎春',
            'sub_banner'       => '祝 愿 大 家   此 刻   未 来 都 幸 福',
            'badge_words'      => 'HAPPY / NEW / YEAR / 2027',
            'cloud_top'        => '新年快乐',
            'hero_line1'       => '好运',
            'hero_line2'       => '常在',
            'cloud_bottom'     => '瑞羊迎春好运前程',
            'cloud_list'       => [
                '平安喜乐', '愿你我 2027 都能暴富', '奉旨发财', '新的一年 一起发财',
                '万事胜意', '日富一日', '年富一年', '岁岁常欢愉', '暴富暴美', '好运连连',
                '愿一切', '美好都', '如期而至', '所求皆如愿', '所行化坦途', '多喜乐 长安宁',
                '自由 热爱', '风和日暖', '未来可期', '万事顺遂',
            ],
            'finale_caption' => '锦鲤护体 · 岁岁安澜',
            'photos'           => [],
        ];
    }

    public static function config(): array
    {
        $raw = (string) setting(self::SETTING_KEY, '');
        $saved = [];
        if ($raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $saved = $decoded;
            }
        }

        $cfg = array_merge(self::defaults(), $saved);
        $cfg['enabled'] = (int) !empty($cfg['enabled']);
        $cfg['banner_enabled'] = (int) !empty($cfg['banner_enabled']);
        $cfg['popup_enabled'] = (int) !empty($cfg['popup_enabled']);
        $cfg['auto_open'] = (int) !empty($cfg['auto_open']);
        $cfg['mobile_block'] = (int) !empty($cfg['mobile_block']);
        $cfg['cloud_list'] = self::stringList($cfg['cloud_list'] ?? []);
        $cfg['photos'] = self::imageList($cfg['photos'] ?? []);
        $cfg['target'] = self::normalizeTarget((string) ($cfg['target'] ?? ''));
        $cfg['target_input'] = str_replace(' ', 'T', $cfg['target']);

        return $cfg;
    }

    public static function save(array $input): array
    {
        $data = self::prepare($input);
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            throw new \RuntimeException('配置保存失败');
        }

        $exists = Db::name('settings')->where('name', self::SETTING_KEY)->find();
        if ($exists) {
            Db::name('settings')->where('name', self::SETTING_KEY)->update(['value' => $json]);
        } else {
            Db::name('settings')->insert(['name' => self::SETTING_KEY, 'value' => $json]);
        }

        return $data;
    }

    public static function preview(array $input): array
    {
        try {
            return self::prepare($input);
        } catch (\InvalidArgumentException $e) {
            return self::config();
        }
    }

    public static function prepare(array $input, ?array $old = null): array
    {
        $old = $old ?? self::config();
        $stringFields = [
            'banner_text', 'after_text', 'replay_text', 'pending_title', 'pending_desc', 'receive_text',
            'year_from', 'year_to', 'grand_chars', 'seal_chars', 'sub_banner', 'badge_words',
            'cloud_top', 'hero_line1', 'hero_line2', 'cloud_bottom', 'finale_caption',
        ];
        $data = [];
        foreach ($stringFields as $key) {
            $data[$key] = trim((string) ($input[$key] ?? $old[$key]));
        }

        $data['target'] = self::normalizeTarget((string) ($input['target'] ?? $old['target']));
        if ($data['target'] === '') {
            throw new \InvalidArgumentException('请填写正确的倒计时目标时间');
        }

        $data['banner_bg'] = self::color((string) ($input['banner_bg'] ?? $old['banner_bg']), '#8c1f2e');
        $data['banner_color'] = self::color((string) ($input['banner_color'] ?? $old['banner_color']), '#fff3d1');

        $data['enabled'] = !empty($input['enabled']) ? 1 : 0;
        $data['banner_enabled'] = !empty($input['banner_enabled']) ? 1 : 0;
        $data['popup_enabled'] = !empty($input['popup_enabled']) ? 1 : 0;
        $data['auto_open'] = !empty($input['auto_open']) ? 1 : 0;
        $data['mobile_block'] = !empty($input['mobile_block']) ? 1 : 0;

        $cloudRaw = $input['cloud_list'] ?? ($old['cloud_list'] ?? []);
        if (is_string($cloudRaw)) {
            $cloudRaw = preg_split('/\r\n|\r|\n/', $cloudRaw) ?: [];
        }
        $data['cloud_list'] = self::stringList($cloudRaw, 80);

        $photos = $input['photos'] ?? ($old['photos'] ?? []);
        if (is_string($photos)) {
            $photos = preg_split('/[\r\n,;]+/', $photos) ?: [];
        }
        $data['photos'] = self::imageList($photos, 4);

        return $data;
    }

    public static function year(array $cfg = null): int
    {
        $cfg = $cfg ?? self::config();
        $ts = strtotime((string) $cfg['target']);
        return $ts ? (int) date('Y', $ts) : (int) date('Y');
    }

    public static function ensureReceiptTable(): void
    {
        static $checked = false;
        if ($checked) {
            return;
        }
        $checked = true;
        Db::execute("CREATE TABLE IF NOT EXISTS `newyear_receipts` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `year` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            `identity_key` VARCHAR(100) NOT NULL DEFAULT '',
            `user_id` INT UNSIGNED NOT NULL DEFAULT 0,
            `visitor_id` VARCHAR(64) NOT NULL DEFAULT '',
            `ip` VARCHAR(45) NOT NULL DEFAULT '',
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uk_year_identity` (`year`, `identity_key`),
            KEY `idx_user` (`user_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    public static function receiptKey(int $userId, string $visitorId): string
    {
        if ($userId > 0) {
            return 'u:' . $userId;
        }
        return 'v:' . preg_replace('/[^a-zA-Z0-9_-]/', '', $visitorId);
    }

    public static function hasReceived(int $userId, string $visitorId, int $year): bool
    {
        if ($year <= 0) {
            return false;
        }
        $key = self::receiptKey($userId, $visitorId);
        if ($key === 'v:') {
            // 游客标识缺失时，退化为浏览器 cookie 判断
            return (int) Cookie::get(self::cookieName($year), 0) === 1;
        }

        self::ensureReceiptTable();
        return (bool) Db::name('newyear_receipts')
            ->where('year', $year)
            ->where('identity_key', $key)
            ->find();
    }

    public static function markReceived(int $userId, string $visitorId, string $ip, int $year): void
    {
        if ($year <= 0) {
            return;
        }
        self::ensureReceiptTable();
        $key = self::receiptKey($userId, $visitorId);
        if ($key === 'v:') {
            Cookie::set(self::cookieName($year), '1', [
                'expire' => time() + 86400 * 3650,
                'path' => '/',
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
            return;
        }

        try {
            Db::name('newyear_receipts')->insert([
                'year' => $year,
                'identity_key' => $key,
                'user_id' => $userId,
                'visitor_id' => mb_substr($visitorId, 0, 64),
                'ip' => mb_substr($ip, 0, 45),
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            // 唯一键冲突说明已接收，忽略
        }
    }

    public static function cookieName(int $year): string
    {
        return 'ny_received_' . $year;
    }

    public static function frontendState(?array $me = null, ?string $visitorId = null): array
    {
        $cfg = self::config();
        $year = self::year($cfg);
        $targetTs = strtotime((string) $cfg['target']) ?: 0;
        $userId = (int) ($me['id'] ?? 0);
        $visitorId = $visitorId !== null ? $visitorId : (string) Cookie::get('syr_vid', '');
        $received = self::hasReceived($userId, $visitorId, $year);
        if (!$received && $userId > 0 && (int) Cookie::get(self::cookieName($year), 0) === 1) {
            self::markReceived($userId, $visitorId, '', $year);
            $received = true;
        }

        return [
            'config' => $cfg,
            'year' => $year,
            'target_ts' => $targetTs,
            'server_ts' => time(),
            'received' => $received,
            'cookie_name' => self::cookieName($year),
            'receive_url' => '/newyear/receive',
            'asset_url' => '/assets/newyear/greeting.html?v=' . substr(md5((string) @filemtime(public_path() . 'assets/newyear/greeting.html')), 0, 8),
        ];
    }

    private static function stringList($value, int $max = 60): array
    {
        if (!is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $item) {
            $item = trim(strip_tags((string) $item));
            if ($item === '') {
                continue;
            }
            $out[] = mb_substr($item, 0, 80);
            if (count($out) >= $max) {
                break;
            }
        }
        return $out;
    }

    private static function imageList($value, int $max = 4): array
    {
        if (!is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $item) {
            $item = trim((string) $item);
            if ($item === '' || !preg_match('#^(https?:/|/|data:image/)#', $item)) {
                continue;
            }
            if (strlen($item) > 2000) {
                continue;
            }
            $out[] = $item;
            if (count($out) >= $max) {
                break;
            }
        }
        return $out;
    }

    private static function color(string $value, string $default): string
    {
        $value = trim($value);
        if ($value === '') {
            return $default;
        }
        if (preg_match('/^#[0-9a-f]{3,8}$/i', $value)) {
            return $value;
        }
        if (preg_match('/^rgba?\(\s*\d{1,3}\s*,\s*\d{1,3}\s*,\s*\d{1,3}(?:\s*,\s*(?:0|1|0?\.\d+)\s*)?\)$/i', $value)) {
            return $value;
        }
        return $default;
    }

    private static function normalizeTarget(string $value): string
    {
        $value = trim(str_replace('T', ' ', $value));
        if ($value === '') {
            return '';
        }
        $ts = strtotime($value);
        if ($ts === false) {
            return '';
        }
        return date('Y-m-d H:i:s', $ts);
    }
}
