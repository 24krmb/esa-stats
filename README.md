# 项目介绍

使用阿里云边缘安全加速服务的一个独立的统计展示页面，用于显示ESA的防护信息，如访客数、流量趋势、访客来源国家/地区等。

## 架构总览（先看懂再动手）

```
┌─────────────┐   每5分钟    ┌──────────────────┐      ┌──────────────────┐
│ 计划任务 │ ──────────→ │ cron_fetch.php   │ ───→ │ 阿里云 API    │
│ (Shell脚本)  │             │ (根目录外,安全)   │ ←─── │ (时序数据/Top数据) │
└─────────────┘             └────────┬─────────┘      └──────────────────┘
                                     │ 写入缓存
                                     ▼
                            ┌──────────────────┐
                            │ MySQL esa_stats 库│
                            │ esa_stats_cache表 │
                            └────────┬─────────┘
                                     │ 只读缓存
                     ┌───────────────┴───────────────┐
                     ▼                               ▼
              ┌────────────┐                 ┌────────────┐
              │  api.php   │  ← fetch请求 ←  │ stats.html │
              │(只读接口)   │                 │(ECharts图表)│
              └────────────┘                 └────────────┘
```

## Tech Stack & Constraints

1. **开发语言**：PHP
2. **SKD集成**：使用阿里云官方 PHP SDK (`alibabacloud/esa-20240910`)。
3. **数据库策略**：
   - 采用“数据库隔离”策略，在MySQL中新建一个独立数据库 `esa_stats`。
   - 教用户创建一张缓存表 `esa_stats_cache`，字段包含 `id`, `stat_key`, `stat_data` (JSON), `updated_at`。
   - 使用 PDO 方式连接数据库，必须使用预处理语句防止SQL注入。
4. **安全要求**：
   - 数据库账号配置文件 (`esa_db.php`) 必须放在网站根目录之外（如 `/www/`）。
   - 严禁将 AccessKey 写在前端代码或公开文件中。
5. **缓存策略**：
   - 采用“后端定时任务更新缓存 + 前端读取缓存”的架构。
   - 后端脚本通过 ESA API 获取数据并存入缓存表，前端只读取缓存表，不直接请求 ESA API。
   - 设置合理的TTL（如5分钟），避免 ESA API 调用超限。
6. **ESA API 具体使用**：
   - 使用 `ListSites` 接口获取站点ID。
   - 使用 `DescribeSiteTimeSeriesData` 获取流量/请求时序数据。
   - 使用 `DescribeSiteTopData` 获取访客来源（如国家/地区）的Top数据。
7. **前端展示**：
   - 使用原生 HTML/CSS/JS。
   - 引入 ECharts 库通过 CDN 渲染图表（折线图展示趋势，饼图展示来源）。

## Tasks 完整的代码实现：

1. **环境准备与配置**
   - 用于安装阿里云 ESA SDK 的 Composer 命令。
   - 数据库配置文件 `/www/esa_db.php` 的代码（包含占位符提示我填写真实的AK和数据库密码）。
   - 创建 `esa_stats_cache` 表的 SQL 语句。

2. **后端核心脚本 (cron_fetch.php)**
   - 一个 PHP 脚本，包含数据库连接逻辑。
   - 一个通用的 `getStats` 函数，实现“查缓存 -> 判断过期 -> 调用ESA API -> 更新缓存”的完整逻辑。
   - 集成 ESA SDK，分别封装两个函数：
     - `getTrafficTrends()`: 调用 `DescribeSiteTimeSeriesData` 获取过去24小时的流量趋势。
     - `getTopSources()`: 调用 `DescribeSiteTopData` 获取访客来源国家Top 10。
   - 代码中需包含详细的注释，特别是 ESA API 请求参数的构造方法。

3. **定时任务配置**
   - 在宝塔面板“计划任务”中添加的 Shell 命令，确保每5分钟执行一次 `cron_fetch.php`。

4. **前端数据接口 (api.php)**
   - 一个简单的 PHP 接口，仅从 `esa_stats_cache` 表读取数据并返回 JSON 格式，供前端调用。
   - 确保该接口不包含任何敏感的 AK 信息。

5. **前端展示页面 (stats.html)**
   - 一个完整的 HTML 页面代码。
   - 页面通过 `fetch` 请求 `api.php` 获取数据。
   - 使用 ECharts 渲染两个图表：一个是“24小时访问趋势（折线图）”，一个是“访客来源国家分布（饼图）”。
   - 界面需简洁美观，适配移动端。

## 部署指南

### 第 1 步：创建 RAM 子账号 AccessKey（阿里云控制台操作）

> ⚠️ 千万不要用主账号 AK！子账号即使泄露，损失也可控。

1. 浏览器打开：https://ram.console.aliyun.com/users
2. 点击 **「创建用户」**：
   - 登录名称：`esa-stats-reader`
   - 访问模式：勾选 **「OpenAPI 调用访问」**
3. 创建成功后，页面会显示 **AccessKey ID** 和 **AccessKey Secret**
   → **立即复制保存**（Secret 只显示这一次！）
4. 回到用户列表，点击该用户 → **「权限管理」→「新增授权」**，搜索并授权：

```
AliyunESAFullAccess        （ESA 完全访问权限）
```

> 说明：ESA 的数据分析接口目前没有单独的"只读"系统策略，
> 基础版套餐直接用 FullAccess 即可；该 AK 只存在你服务器上，风险可控。

### 第 2 步：在宝塔面板创建数据库和账号

#### 方式 A：执行 SQL 脚本（推荐）

1. 打开本地项目里的 `server/init.sql`，把其中的密码 `Esa_Stats_2026`**改成一个你自己的强密码**。
2. 宝塔面板 → **数据库** → 点右上角 **phpMyAdmin** → 用 root 账号登录。
3. 进入后点击顶部 **SQL** 标签页，把整个 init.sql 内容粘贴进去，点 **「执行」**。
4. 执行成功后左侧应出现 `esa_stats` 数据库，里面有 `esa_stats_cache` 表。

#### 方式 B：SSH 命令行

```bash
mysql -uroot -p < /www/esa_stats_app/init.sql
```

> 记住这个密码，第 3 步要填到配置文件里。

### 第 3 步：上传文件到服务器

用宝塔面板的 **文件管理器** 上传。目标目录结构如下：

```
/www/
├── esa_db.php                    ← 配置文件（含AK密码，网站无法访问它）
├── esa_stats_app/                ← 新建这个目录
│   ├── composer.json
│   ├── cron_fetch.php
│   ├── init.sql                  （如果已通过方式A建库可不上传）
│   ├── vendor/                   ← 第4步 composer 自动生成
│   └── logs/                     ← 程序自动生成日志目录
└── wwwroot/demo.com/           ← 你的网站根目录（名字可能不同）
    ├── api.php                   ← 上传到这里
    └── stats.html                ← 上传到这里
```

上传步骤：

| 本地文件 | 上传到服务器 |
|---|---|
| `esa_db.php` | `/www/esa_db.php` |
| `server/cron_fetch.php` | `/www/esa_stats_app/cron_fetch.php` |
| `server/composer.json` | `/www/esa_stats_app/composer.json` |
| `web/api.php` | 网站根目录（如 `/www/wwwroot/demo.com/`） |
| `web/stats.html` | 网站根目录 |

上传后编辑 `/www/esa_db.php`，填写三样东西：

1. `'pass' => '你的MySQL专用账号密码'`（第2步设置的）
2. `'access_key_id' => '第1步的AK ID'`
3. `'access_key_secret' => '第1步的AK Secret'`

### 第 4 步：安装 Composer 和 ESA SDK（宝塔终端）

宝塔面板右上角 **「终端」** 打开 SSH，依次执行：

```bash
# ① 确认 PHP 8.3 命令行路径（宝塔默认路径）
ls /www/server/php/83/bin/php
# 输出 /www/server/php/83/bin/php 即正常

# ② 如果服务器还没有 composer，先安装（已有则跳过）
cd /tmp
curl -sS https://getcomposer.org/installer -o composer-setup.php
/www/server/php/83/bin/php composer-setup.php
mv composer.phar /usr/local/bin/composer && chmod +x /usr/local/bin/composer

# ③ 切换阿里云 Composer 镜像源（国内速度快很多）
composer config -g repos.packagist composer https://mirrors.aliyun.com/composer/

# ④ 安装 ESA SDK
cd /www/esa_stats_app
composer install --no-dev
```

成功标志：目录下多出 `vendor/` 文件夹。

> 如果提示 `composer: command not found`，说明第②步没装好，重试即可。

### 第 5 步：手动运行一次抓取脚本（关键验证）

```bash
/www/server/php/83/bin/php /www/esa_stats_app/cron_fetch.php
```

**预期输出：**

```
traffic_trend_24h: OK，共24个点
top_sources_24h: OK，共10个国家
```

同时可以验证数据库已经写入缓存：

```bash
mysql -uesa_stats_user -p esa_stats -e "SELECT stat_key, updated_at FROM esa_stats_cache;"
```

应看到两行记录：`traffic_trend_24h` 和 `top_sources_24h`。

### ❌ 常见报错对照表

| 报错关键词 | 原因 | 解决办法 |
|---|---|---|
| `配置文件不存在` | esa_db.php 不在 /www/ | 检查路径是否为 `/www/esa_db.php` |
| `SQLSTATE[28000]... Access denied` | 数据库账号或密码错误 | 核对 esa_db.php 与第2步设置 |
| `InvalidAccessKeyId` | AK ID 填错 | 检查是否多了空格、是否主账号AK被禁用 |
| `SignatureDoesNotMatch` | AK Secret 填错 | 重新复制粘贴，注意前后空格 |
| `QuotaCheckFailed.Function` | 套餐不含该分析功能 | 基础版支持本方案所用接口，确认站点套餐正确 |
| `cURL error 28` | 服务器网络不通/超时 | `curl -I https://esa.cn-hangzhou.aliyuncs.com` 测试连通性 |
| `failed to open stream: Operation not permitted` | PHP open_basedir 限制 | 见下方「重要：关闭防跨站限制」 |

### ⚠️ 重要：处理 open_basedir（防跨站攻击）限制

宝塔默认给每个网站开启了 open_basedir，会禁止 `api.php` 读取网站目录之外的
`/www/esa_db.php`。解决方法：

**宝塔 → 网站 → 找到 demo.com → 设置 → 「防跨站攻击(open_basedir)」开关 → 关闭**

> 关闭是安全的：敏感文件本身就在网站根目录之外，浏览器永远无法通过 URL 访问到它；
> open_basedir 只是 PHP 层面的额外隔离，关掉不影响 Web 服务器的目录保护。

### 第 6 步：添加宝塔计划任务（每5分钟）

宝塔面板 → **计划任务** → **添加任务**：

| 配置项 | 填写内容 |
|---|---|
| 任务类型 | Shell 脚本 |
| 任务名称 | ESA统计-更新缓存 |
| 执行周期 | N 分钟 → 填 **5** 分钟 |
| 脚本内容 | 见下 ↓ |

```bash
/www/server/php/83/bin/php /www/esa_stats_app/cron_fetch.php >> /www/esa_stats_app/logs/bt_output.log 2>&1
```

保存后点击任务右侧的 **「执行」** 按钮，再点 **「日志」** 应能看到脚本输出。

> 脚本内部自带 TTL 判断：即使任务每5分钟触发，也只有缓存超过5分钟才会真正调用
> ESA API，不会造成接口超限。

### 第 7 步：浏览器验收

依次访问：

1. **接口测试**：`https://demo.com/api.php`
   - 返回 `{"code":0,...}` 且 data 里有时序点和国家列表 → ✅ 成功
   - 返回 `"code":2 暂无数据` → 定时任务还没跑过，去第6步手动执行一次
2. **看板页面**：`https://demo.com/stats.html`
   - 能看到统计卡片 + 折线图 + 饼图 → 🎉 全部完成

页面每 5 分钟自动刷新一次，也可以点右上角「手动刷新」。

## 附录 A：日常运维

```bash
# 查看抓取日志（按天分文件）
cat /www/esa_stats_app/logs/esa_cron_$(date +%Y%m%d).log

# 手动强制刷新缓存（先清掉旧缓存再跑）
mysql -uesa_stats_user -p esa_stats -e "TRUNCATE TABLE esa_stats_cache;"
/www/server/php/83/bin/php /www/esa_stats_app/cron_fetch.php

# 查看 api 接口报错日志
cat /www/esa_stats_app/logs/api_$(date +%Y%m%d).log
```

## 附录 B：安全检查清单（上线前过一遍）

- [ ] `/www/esa_db.php` 确认**不在**任何网站根目录内
- [ ] 浏览器访问 `https://demo.com/esa_db.php` 应返回 404（因为文件根本不在那里）
- [ ] 使用的是 RAM 子账号 AK，而非主账号 AK
- [ ] api.php 页面源码中搜不到任何 key/secret 字样
- [ ] 数据库专用账号只授权了 `esa_stats` 单个库

## 附录 C：以后想加更多图表怎么办？

`cron_fetch.php` 中的写法可直接复用。例如想加「客户端设备类型 Top10」：

```php
// 在 getTopSources 里复制一份请求，把维度换掉即可
new TopField(['fieldName' => 'Requests', 'dimension' => ['ClientDevice']])
```

可用维度参考官方文档《数据分析字段说明》：
ClientCountryCode（国家）、ClientProvinceCode（省份）、ClientISP（运营商）、
ClientDevice（设备）、EdgeCacheStatus（缓存命中）、EdgeResponseStatusCode（状态码）等。

指标可选：`Requests`(请求数)、`Traffic`(响应流量)、`RequestTraffic`(请求流量)、`PageView`(PV)。

## 附录 D：升级到 v2 增强版看板（2026-08）

v2 按 web.md 设计稿重做了前端（侧边栏管理后台布局、暗色/亮色主题、双行指标卡、
中国省份地图、实时QPS、7天趋势、设备/系统/浏览器/状态码分布），并扩充了后端抓取范围。

**数据能力边界（基础版套餐）**：官方分析接口仅提供 Requests / Traffic / RequestTraffic /
PageView 四个指标与客户端类维度；设计稿中的「拦截次数、攻击IP、CC防护」等安全事件
数据属于高版本套餐能力，v2 已用「4xx/5xx 错误统计、缓存命中率」等真实可得指标替代。

### 升级步骤（3 分钟）

1. 上传覆盖 3 个文件：
   | 本地文件 | 上传到服务器 |
   |---|---|
   | `server/cron_fetch.php` | `/www/esa_stats_app/cron_fetch.php` |
   | `web/api.php` | 网站根目录 `/www/wwwroot/demo.com/api.php` |
   | `web/stats.html` | 网站根目录 `/www/wwwroot/demo.com/stats.html` |

2. 手动跑一次触发新缓存：
   ```bash
   /www/server/php/83/bin/php /www/esa_stats_app/cron_fetch.php
   ```
   预期输出：`dashboard updated: N sections`（N≥13 为正常）

3. 浏览器强制刷新看板页面（Ctrl+F5 / Cmd+Shift+R）。

> 说明：新数据写入同一张缓存表，stat_key 从旧的 `traffic_trend_24h` /
> `top_sources_24h` 变为单一 `esa_dashboard`。旧记录无需清理，留着无害；
> 如想删掉：`DELETE FROM esa_stats.esa_stats_cache WHERE stat_key <> 'esa_dashboard';`

### 中国地图说明

省份地图 GeoJSON 来自阿里 DataV 官方源（geo.datav.aliyun.com），由**访客浏览器**动态加载，服务器无需任何配置。若访客网络加载失败，地图区域会自动降级为提示文案，右侧排名列表不受影响。
