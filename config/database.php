<?php

return [
    // 默认使用的数据库连接配置：本地开发用 sqlite，线上切换 mysql 只需改 .env
    'default'         => env('DB_DRIVER', 'sqlite'),

    // 自定义时间查询规则
    'time_query_rule' => [],

    // 自动写入时间戳字段（本项目手动写入，避免 sqlite/mysql 类型差异）
    'auto_timestamp'  => false,

    // 时间字段取出后的默认时间格式
    'datetime_format' => 'Y-m-d H:i:s',

    // 时间字段配置 配置格式：create_time,update_time
    'datetime_field'  => '',

    // 数据库连接配置信息
    'connections'     => [
        // 本地开发 / 单机部署：零配置 SQLite
        'sqlite' => [
            'type'        => 'sqlite',
            'database'    => env('DB_SQLITE', app()->getRootPath() . 'database/site.db'),
            'prefix'      => '',
            'debug'       => true,
            'trigger_sql' => env('APP_DEBUG', true),
        ],

        // 线上生产：MySQL 5.7+ / 8.0
        'mysql'  => [
            'type'            => 'mysql',
            'hostname'        => env('DB_HOST', '127.0.0.1'),
            'database'        => env('DB_NAME', ''),
            'username'        => env('DB_USER', 'root'),
            'password'        => env('DB_PASS', ''),
            'hostport'        => env('DB_PORT', '3306'),
            'params'          => [],
            'charset'         => env('DB_CHARSET', 'utf8mb4'),
            'prefix'          => env('DB_PREFIX', ''),
            'deploy'          => 0,
            'rw_separate'     => false,
            'master_num'      => 1,
            'slave_no'        => '',
            'fields_strict'   => true,
            'break_reconnect' => false,
            'trigger_sql'     => env('APP_DEBUG', true),
            'fields_cache'    => false,
        ],
    ],
];