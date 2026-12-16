<?php
// 全局中间件定义文件
return [
    // Session初始化
    \think\middleware\SessionInit::class,
    // CSRF 防护（POST 请求校验 _token）
    \app\middleware\Csrf::class,
    // 记住登录用户活跃时间
    \app\middleware\TouchUser::class,
];