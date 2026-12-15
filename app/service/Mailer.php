<?php
declare (strict_types = 1);

namespace app\service;

/**
 * 轻量 SMTP 客户端（无第三方依赖）
 * 支持：SSL（465）、STARTTLS（587）、明文（25）、AUTH LOGIN / PLAIN
 */
class Mailer
{
    /** @var array 配置 */
    private array $cfg;
    /** @var resource|null */
    private $sock = null;
    /** @var string 最近一次错误 */
    public string $error = '';

    public function __construct(array $cfg)
    {
        $this->cfg = $cfg;
    }

    /**
     * 发送一封邮件
     * @param string $to      收件人
     * @param string $subject 主题（UTF-8，内部自动编码）
     * @param string $html    HTML 正文
     * @param string $text    纯文本备用正文
     */
    public function send(string $to, string $subject, string $html, string $text = ''): bool
    {
        $this->error = '';
        $host = trim((string) ($this->cfg['host'] ?? ''));
        $port = (int) ($this->cfg['port'] ?? 465);
        $user = (string) ($this->cfg['user'] ?? '');
        $pass = (string) ($this->cfg['pass'] ?? '');
        $from = trim((string) ($this->cfg['from'] ?? ''));
        $name = (string) ($this->cfg['from_name'] ?? '');
        $sec  = strtolower((string) ($this->cfg['secure'] ?? 'ssl'));

        if ($host === '' || $from === '') {
            $this->error = '邮件配置不完整';
            return false;
        }
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            $this->error = '收件人邮箱无效';
            return false;
        }
        if ($sec === 'none') {
            $sec = '';
        }

        $remote = ($sec === 'ssl' ? 'ssl://' : '') . $host . ':' . $port;
        $ctx = stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false, 'allow_self_signed' => true]]);
        $sock = @stream_socket_client($remote, $errno, $errstr, 15, STREAM_CLIENT_CONNECT, $ctx);
        if (!$sock) {
            $this->error = '连接 SMTP 失败：' . $errstr;
            return false;
        }
        $this->sock = $sock;
        stream_set_timeout($sock, 20);

        try {
            $this->expect(220);

            $hostname = parse_url((string) config('app.host', 'localhost'), PHP_URL_HOST) ?: 'localhost';
            $this->cmd('EHLO ' . $hostname, 250);

            if ($sec === 'tls') {
                $this->cmd('STARTTLS', 220);
                if (!@stream_socket_enable_crypto($sock, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                    throw new \RuntimeException('STARTTLS 加密失败');
                }
                $this->cmd('EHLO ' . $hostname, 250);
            }

            if ($user !== '') {
                $this->cmd('AUTH LOGIN', 334);
                $this->cmd(base64_encode($user), 334);
                $this->cmd(base64_encode($pass), 235);
            }

            $this->cmd('MAIL FROM:<' . $from . '>', 250);
            $this->cmd('RCPT TO:<' . $to . '>', [250, 251]);
            $this->cmd('DATA', 354);

            $boundary = 'b' . bin2hex(random_bytes(8));
            $subjectEnc = '=?UTF-8?B?' . base64_encode($subject) . '?=';
            $fromNameEnc = $name !== '' ? '=?UTF-8?B?' . base64_encode($name) . '?= ' : '';

            $headers = [
                'Date: ' . date('r'),
                'From: ' . $fromNameEnc . '<' . $from . '>',
                'To: <' . $to . '>',
                'Subject: ' . $subjectEnc,
                'MIME-Version: 1.0',
                'Message-ID: <' . bin2hex(random_bytes(10)) . '@' . $host . '>',
                'Content-Type: multipart/alternative; boundary="' . $boundary . '"',
            ];

            $plain = $text !== '' ? $text : trim(strip_tags(str_replace(['<br>', '<br/>', '</p>'], "\n", $html)));
            $body = implode("\r\n", $headers) . "\r\n\r\n"
                . '--' . $boundary . "\r\n"
                . "Content-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
                . chunk_split(base64_encode($plain), 76, "\r\n") . "\r\n"
                . '--' . $boundary . "\r\n"
                . "Content-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
                . chunk_split(base64_encode($html), 76, "\r\n") . "\r\n"
                . '--' . $boundary . "--\r\n";

            fwrite($sock, $body . "\r\n.\r\n");
            $this->expect(250);
            $this->cmd('QUIT', 221, false);
            @fclose($sock);
            $this->sock = null;
            return true;
        } catch (\Throwable $e) {
            $this->error = $e->getMessage();
            if ($this->sock) {
                @fclose($this->sock);
                $this->sock = null;
            }
            return false;
        }
    }

    /** 读取响应并校验状态码 */
    private function expect($codes): string
    {
        $line = '';
        $codes = (array) $codes;
        // 多行响应：250-... 250 ...
        while (($l = fgets($this->sock, 1024)) !== false) {
            $line .= $l;
            if (preg_match('/^(\d{3}) /', $l, $m)) {
                $code = (int) $m[1];
                if (!in_array($code, $codes, true)) {
                    throw new \RuntimeException('SMTP 返回 ' . $code . '：' . trim($l));
                }
                return $line;
            }
            // 没有可读数据
            if (feof($this->sock)) {
                break;
            }
        }
        throw new \RuntimeException('SMTP 响应超时或为空：' . trim($line));
    }

    private function cmd(string $line, $codes, bool $check = true): void
    {
        fwrite($this->sock, $line . "\r\n");
        if ($check) {
            $this->expect($codes);
        } else {
            // 不校验时也要读走响应，避免残留
            @fgets($this->sock, 1024);
        }
    }
}