-- ============================================================
--  ESA 统计系统 - 数据库初始化脚本
-- ============================================================
--  执行方式（二选一）：
--   A. 宝塔面板 → 数据库 → phpMyAdmin → 登录 root → SQL 标签页粘贴执行
--   B. SSH 命令行：mysql -uroot -p < init.sql
--  ⚠️ 执行前请先修改下面两处密码！
--    1) IDENTIFIED BY 'Esa_Stats_2026'   （数据库专用账号的密码）
--    2) 该密码必须与 /www/esa_db.php 中 'db' => 'pass' 保持一致
-- ============================================================

-- ---------- 第 1 步：创建独立数据库（与其他业务隔离） ----------
CREATE DATABASE IF NOT EXISTS esa_stats
  DEFAULT CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

-- ---------- 第 2 步：创建专用账号并授权（只允许操作这一个库） ----------
-- 只授权 localhost，禁止远程连接，安全性更高
CREATE USER IF NOT EXISTS 'esa_stats_user'@'localhost'
  IDENTIFIED BY 'XXXXX';

GRANT SELECT, INSERT, UPDATE, DELETE ON esa_stats.*
  TO 'esa_stats_user'@'localhost';

FLUSH PRIVILEGES;

-- ---------- 第 3 步：创建缓存表 ----------
USE esa_stats;

CREATE TABLE IF NOT EXISTS esa_stats_cache (
  id         INT UNSIGNED     NOT NULL AUTO_INCREMENT COMMENT '自增ID',
  stat_key   VARCHAR(64)      NOT NULL COMMENT '缓存键，如 traffic_trend_24h / top_sources_24h',
  stat_data  JSON             NOT NULL COMMENT 'ESA接口返回的数据（JSON格式）',
  updated_at DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP
                              ON UPDATE CURRENT_TIMESTAMP COMMENT '最后更新时间',
  PRIMARY KEY (id),
  UNIQUE KEY uk_stat_key (stat_key)
) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci
  COMMENT='ESA统计数据缓存表';
