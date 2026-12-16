<?php
// 事件定义文件
return [
    'bind'      => [
    ],

    'listen'    => [
        'AppInit'  => [
            // 非本机访问时强制关闭调试模式：线上即使 .env 的 APP_DEBUG 还是 true，
            // 也不会把异常堆栈、页面 Trace 浮标输出给访客和搜索引擎。
            function ($app) {
                $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
                $host = (string) preg_replace('/:\d+$/', '', $host);
                if ($host !== '' && !in_array($host, ['127.0.0.1', 'localhost', '::1'], true)) {
                    $app->debug(false);
                }
            },
        ],
        'HttpRun'  => [],
        'HttpEnd'  => [],
        'LogLevel' => [],
        'LogWrite' => [],
    ],

    'subscribe' => [
    ],
];
