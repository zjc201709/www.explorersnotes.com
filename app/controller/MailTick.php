<?php
declare(strict_types=1);

namespace app\controller;

use think\facade\Db;
use think\response\Json;

/**
 * 邮件任务的内部执行端点：不校验登录，用任务 secret 校验。
 * 用于「发起后就是后台任务」——浏览器关了也继续跑，链式推进直到发完/暂停。
 */
class MailTick
{
    protected $request;

    public function __construct(\think\Request $request)
    {
        $this->request = $request;
    }

    public function tick(): Json
    {
        $id   = (int) $this->request->param('id', 0);
        $key  = (string) $this->request->param('key', '');
        $task = $id > 0 ? Db::name('mail_tasks')->where('id', $id)->find() : null;
        if (!$task) {
            return json(['code' => 1, 'msg' => '任务不存在']);
        }
        if ($key === '' || !hash_equals((string) ($task['secret'] ?? ''), $key)) {
            return json(['code' => 403, 'msg' => '无效的任务密钥']);
        }

        ignore_user_abort(true);
        @set_time_limit(300);

        if (function_exists('fastcgi_finish_request')) {
            $out = json_encode(['code' => 0, 'id' => $id, 'msg' => '执行中']);
            header('Content-Type: application/json; charset=utf-8');
            header('Content-Length: ' . strlen($out));
            echo $out;
            fastcgi_finish_request();
        }

        [$done, $note] = \app\service\MailTask::run($id, 50);

        $fresh = Db::name('mail_tasks')->where('id', $id)->find();
        if ($fresh && (int) $fresh['status'] === 0) {
            // 还有没发完的，继续链式推进
            $url  = rtrim(site_base(), '/') . '/mailtask/tick';
            $body = http_build_query(['id' => $id, 'key' => (string) $fresh['secret']]);
            try {
                if (function_exists('curl_init')) {
                    $ch = curl_init($url);
                    curl_setopt_array($ch, [
                        CURLOPT_POST              => true,
                        CURLOPT_POSTFIELDS        => $body,
                        CURLOPT_RETURNTRANSFER    => true,
                        CURLOPT_TIMEOUT_MS        => 800,
                        CURLOPT_CONNECTTIMEOUT_MS => 800,
                        CURLOPT_SSL_VERIFYPEER    => false,
                        CURLOPT_SSL_VERIFYHOST    => false,
                    ]);
                    @curl_exec($ch);
                    @curl_close($ch);
                }
            } catch (\Throwable $e) {
            }
        }

        if (function_exists('fastcgi_finish_request')) {
            exit;
        }
        return json(['code' => 0, 'done' => $done, 'note' => $note]);
    }

    /**
     * 兜底自动推进（给服务器计划任务用，不依赖浏览器、不依赖链式）。
     * 加一条每分钟执行一次的计划任务：
     *   curl -s "https://站点域名/mailtask/auto?key=XXXX"
     * key 由域名派生，可在后台「邮件发送」页复制。
     */
    public function auto(): Json
    {
        $host = strtolower((string) $this->request->host());
        $base = strtolower((string) (parse_url((string) site_base(), PHP_URL_HOST) ?: ''));
        $allow = [self::autoKey($host)];
        if ($base !== '') {
            $allow[] = self::autoKey($base);
        }
        $key = (string) $this->request->param('key', '');
        $hit = false;
        foreach ($allow as $k) {
            if ($key !== '' && hash_equals($k, $key)) {
                $hit = true;
                break;
            }
        }
        if (!$hit) {
            return json(['code' => 403, 'msg' => '无效密钥']);
        }

        \app\service\MailTask::ensureTables();
        $ids = Db::name('mail_tasks')->whereIn('status', [0, 1])->order('id asc')->limit(3)->column('id');
        if (!$ids) {
            return json(['code' => 0, 'msg' => '没有待发送任务', 'count' => 0]);
        }

        ignore_user_abort(true);
        @set_time_limit(600);
        if (function_exists('fastcgi_finish_request')) {
            $out = json_encode(['code' => 0, 'msg' => '执行中', 'count' => count($ids)], JSON_UNESCAPED_UNICODE);
            header('Content-Type: application/json; charset=utf-8');
            header('Content-Length: ' . strlen($out));
            echo $out;
            fastcgi_finish_request();
        }

        $report = [];
        foreach ($ids as $id) {
            [$done, $note] = \app\service\MailTask::run((int) $id, 20);
            $report[] = ['id' => (int) $id, 'done' => $done, 'note' => $note];
        }

        if (function_exists('fastcgi_finish_request')) {
            exit;
        }
        return json(['code' => 0, 'report' => $report]);
    }

    /** 由域派生计划任务密钥 */
    public static function autoKey(string $host): string
    {
        return substr(hash('sha256', 'explorersnotes-mailtask|' . strtolower($host)), 0, 16);
    }
}