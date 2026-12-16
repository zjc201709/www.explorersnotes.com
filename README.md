# 探索者笔记 · 博客 + 论坛

基于 **ThinkPHP 8.1 + PHP 8.2 + MySQL** 的内容站，含两套前台栏目：

- **博客**：文章流、分类、作者页、文章详情、评论（两级）、站内搜索、分页
- **论坛**：版块、主题、楼层回复、标签、用户主页、发帖/回帖、图片上传
- **后台** `/admin`：仪表盘、文章、分类、帖子、版块、评论、用户、**小工具**、站点设置；界面按 WordPress 控制台风格重做（深色侧栏 `#1d2327`、激活项 `#2271b1`、内容区 `#f0f0f1`、统计卡片、表格式列表），窄屏（≤820px）侧栏自动转为横排导航
- **小工具（WordPress 风格拖拽布局）**：后台「小工具」页左侧是可用模块，拖到右侧「侧栏 / 页脚」区域即可添加，区域之间可互拖，拖动手柄调整顺序（也可用 ↑↓ 按钮），顺序即前台显示顺序；支持搜索框、热门文章、最新文章、最新评论、文章分类、标签云、论坛新帖、自定义文本、自定义链接，可改标题、条数、启停、移除，前台即时生效
- **布局**：全屏流式布局（随窗口自适应，无固定内容宽度）+ 移动端断点（1180 / 960 / 760）

前台结构参考 WordPress 风格的博客 permalink（`/archives/{id}`、`/archives/category/{slug}`）与 Flarum 风格的论坛短链（`/bbs`、`/bbs/d/{id}`、`/bbs/t/{slug}`、`/bbs/u/{id}`）。

---

## 一、环境要求

| 项目 | 要求 |
| --- | --- |
| PHP | 8.1 / 8.2（需 `pdo_mysql`、`mbstring`、`gd`、`fileinfo`、`openssl`） |
| 数据库 | MySQL 5.7+ / 8.0（utf8mb4） |
| Web 服务器 | Nginx 或 Apache，需支持 URL 重写 |
| 依赖 | Composer 2.x |

## 二、安装

1. 安装依赖

```bash
composer install
```

2. 配置环境变量，复制 `.example.env` 为 `.env` 并修改：

```ini
APP_DEBUG = false
DEFAULT_TIMEZONE = Asia/Shanghai

DB_DRIVER = mysql
DB_TYPE = mysql
DB_HOST = 127.0.0.1
DB_NAME = syr
DB_USER = syr
DB_PASS = 你的数据库密码
DB_PORT = 3306
DB_CHARSET = utf8mb4
```

> 也可以把 `DB_DRIVER` 设为 `sqlite`，数据文件在 `database/site.db`，零配置即可本地预览（不依赖 MySQL）。

3. 建库并初始化表结构与演示数据

```bash
# 先创建空数据库，例如：CREATE DATABASE syr DEFAULT CHARACTER SET utf8mb4;
php database/install.php          # 首次安装
php database/install.php --reset  # 清空重建（会删除所有数据）
```

4. 本地预览

```bash
php think run -H 127.0.0.1 -p 8899
# 或
php -S 127.0.0.1:8899 -t public public/router.php
```

打开 <http://127.0.0.1:8899>

默认账号：

- 管理员：`admin` / `admin888`
- 演示用户：`editor`、`anran`、`lumo` / `123456`

**上线前务必修改管理员密码。**

## 三、Nginx 部署（宝塔面板同理）

站点根目录指向 `public/`，伪静态：

```nginx
location / {
    try_files $uri $uri/ /index.php$is_args$args;
}

location ~ \.php$ {
    fastcgi_pass unix:/tmp/php-cgi-82.sock;
    fastcgi_index index.php;
    include fastcgi.conf;
    fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
}
```

目录权限（Linux）：

```bash
chown -R www:www /www/wwwroot/站点目录
chmod -R 755 runtime public/uploads
```

Apache 用户：`public/.htaccess` 已内置重写规则，开启 `mod_rewrite` 并将 `AllowOverride` 设为 `All` 即可。

## 四、目录结构

```
app/
├─ controller/        Index(博客)、Article、Forum、Auth、User、Upload、Admin
├─ middleware/        Csrf、TouchUser
├─ view/              layout、index、article、forum、auth、user、admin
├─ common.php         转义、分页、Markdown、时间格式化等公共函数
├─ BaseController.php 视图公共数据、登录拦截
config/               数据库、路由（完全匹配）、Session 等
database/install.php  一键建表 + 演示数据
public/assets/        前台样式、脚本、默认头像
public/uploads/       用户上传图片（按 Y/m 分目录）
route/app.php         全部路由定义
```

## 五、数据表

`users`、`categories`、`articles`、`comments`、`boards`、`topics`、`replies`、`tags`、`topic_tags`、`settings`、`widgets`。

字段说明见 `database/install.php` 中的建表语句（同时兼容 MySQL 与 SQLite）。已上线的站点新增小工具表时执行：

```bash
php database/migrate_widgets.php
```

## 五之二、小工具怎么用

后台「小工具」页面采用 WordPress 自定义器（Customizer）的形态：左侧是控制面板，右侧是站点实时预览。

- **侧栏小工具**：显示在博客首页、分类页、文章页右侧
- 面板里是一个可折叠区域「首页 - 侧栏」，点标题展开
- 拖动手柄可排序，拖到另一区域等于搬家；手机端用条目里的 ↑ ↓ 按钮兜底
- 点条目展开编辑：标题（留空则不显示标题）、条数、显示/隐藏；「自定义文本」填正文，「自定义链接」每行 `名称|链接`
- 底部「隐藏控制区」收起面板，右侧三档（桌面 / 平板 / 手机）切换预览宽度
- 排序、添加、移除后右侧预览自动刷新，不用手动回前台

小工具渲染逻辑在 `app/common.php`：`widgets($area)` 取配置、`render_widget($w)` 输出 HTML、`render_widgets($area)` 输出整块。后台页面对应的控制器动作是 `Admin::widgets()`，接口 `widget/add`（添加）、`widget/move`（排序/换区）、`widget/save`（编辑）、`widget/delete`（移除）。新增类型只需在 `widget_types()` 注册并补一个 `switch` 分支。

## 六、安全与运营说明

- 所有表单 POST 均校验 CSRF Token（`_token`，图片上传走 `X-CSRF-Token` 头）
- 密码使用 `password_hash(PASSWORD_DEFAULT)` 存储
- 登录失败次数限制可在后台「站点设置 → 登录安全」开关，**默认关闭**；开启后可设允许失败次数与锁定分钟数，超过次数会锁定并在提示里显示剩余分钟
- 用户名/邮箱唯一性、正文长度、图片类型与大小（≤5MB）均在服务端校验
- 上传文件按 `uploads/Y/m` 分目录存放，扩展名白名单 + MIME 双校验
- 后台按 `role = admin` 鉴权，管理员不能禁用当前登录账号
- 内容合规由运营方负责：建议在后台“站点设置”填写公告与备案号，并配置内容审核流程

## 七、二次开发提示

- 新增前台页面：在 `route/app.php` 加路由 → `app/controller` 写方法 → `app/view` 建模板
- 模板继承 `layout/base`（前台）与 `admin/layout`（后台），变量 `$me`、`$site`、`$navCategories`、`$navBoards` 由 `BaseController` 全局注入
- 分页统一用 `pager($page, $total, $per, $baseUrl)` 输出
- 文章/帖子正文支持轻量 Markdown：`## 标题`、`**加粗**`、`- 列表`、`> 引用`、`![](图片)`
## 部署说明

- GitHub 默认分支为 main，服务器部署钩子只跟随 main，改动需推送到 main 分支。
- vendor 目录随仓库提交，部署时不可删除，否则站点会因缺少 autoload 报 500。
- 本地数据库统一使用 .env 中配置的远程库。

