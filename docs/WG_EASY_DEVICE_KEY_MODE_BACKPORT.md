# wg-easy 设备持有密钥模式：版本核查与 Hsvp 接入决策

## 最新核查（2026-12-05）

继续对比官方 v15.5.0 标签与 master 开发分支后，确认：设备持有私钥模式已经在上游开发分支实现，但截至本次核查，GitHub Releases 最新正式版仍为 v15.5.0。不能把 master 上的接口当作当前服务器 v15.5.0 已有功能。

- 最新正式发布列表：https://api.github.com/repos/wg-easy/wg-easy/releases?per_page=10
- v15.5.0 标签：https://github.com/wg-easy/wg-easy/releases/tag/v15.5.0
- 官方设备密钥指南：https://wg-easy.github.io/wg-easy/development/guides/clients/

## v15.5.0 标签现状

- `src/server/database/repositories/client/schema.ts`：`privateKey`、`preSharedKey` 均为 NOT NULL。
- `src/server/database/repositories/client/types.ts`：创建 Schema 只接受 `name`、`expiresAt`，没有设备公钥字段。
- `src/server/api/client/index.post.ts`：公开创建 API 只接收 `name`、`expiresAt`。
- `src/server/database/repositories/client/service.ts`：普通创建在服务端生成密钥；内部 `createFromExisting()` 仍要求提供 privateKey。
- `src/server/utils/wgHelper.ts`：`generateServerPeer()` 可根据客户端 publicKey、preSharedKey、分配 IP 生成服务端 Peer；`generateClientConfig()` 则会输出客户端 privateKey。
- `src/server/utils/WireGuard.ts`：`saveConfig()` 将数据库客户端写入 WireGuard 配置文件并调用 `syncconf`；禁用/启用沿用该持久化同步路径。

因此 v15.5.0 公开 API 不能直接创建设备本机持有私钥的 Peer。

## 官方 master 开发分支已实现的能力

已核查以下源码：

- `src/shared/contracts/client.ts`：创建 Schema 接受可选 `publicKey`；提供 `ClientKeyModeSchema`。
- `src/server/features/vpn/clients.ts`：提交设备公钥时使用 `privateKey: null`；检查公钥不能与服务器公钥或其他客户端重复；实现替换公钥和密钥模式切换。
- `src/server/api/client/index.post.ts`：创建客户端 API 调用新的 clients feature。
- `src/server/api/client/[clientId]/keyMode.put.ts`：密钥模式切换。
- `src/server/api/client/[clientId]/publicKey.put.ts`：替换设备公钥。
- `src/server/database/repositories/client/schema.ts`：privateKey 和 preSharedKey 允许 NULL。
- `src/server/utils/wgHelper.ts`：服务端配置生成已改为新的 tunnel configuration 模块。
- 客户端界面按是否拥有 privateKey 区分完整配置与设备密钥模板。

开发分支迁移包括将 pre_shared_key、private_key 改为可空，并将历史空字符串转换为 NULL。

## 重要实施判断

master 与 v15.5.0 不只是增加两个 API 文件：目录结构、客户端服务层、配置生成、数据库访问与授权体系均有变化。直接复制 master 的 feature 文件到 v15.5.0 会缺少依赖，不能视为可编译补丁。

**当前采用的安全路线：在 v15.5.0 基础上做最小、可审计的回移植，不直接升级现有 VPS，也不直接将 master 当作生产镜像。**

回移植必须完成：

1. 数据库迁移：private_key、pre_shared_key 可空；兼容现有客户端数据，迁移前备份。
2. 创建 API 接受 Android 公钥，校验 WireGuard key 格式、非零值、服务器公钥冲突及重复登记。
3. 设备私钥模式标记和公钥替换流程；设备私钥不上传。
4. 生成设备配置参数/模板：返回服务器公钥、Endpoint、分配地址、DNS、AllowedIPs、Keepalive、PSK 等，不返回占位 privateKey。
5. 服务端 Peer 写入、配置文件持久化、syncconf、禁用/启用/删除流程保持一致。
6. 设备密钥客户端不得通过原生完整配置、二维码、一次性链接等功能导出伪造或错误私钥。
7. Hsvp 后台使用服务端专用凭据调用定制 API；管理员 Basic Auth 凭据绝不能放入 APK。
8. 对注册、重复公钥、重启后持久化、握手、停用/恢复、删除、换钥、旧客户端兼容做集成测试。

## 当前状态与边界

- 用户 VPS 当前运行 wg-easy v15.5.0；本次没有对 VPS、Docker、WireGuard 或现有配置做任何修改。
- Hsvp 现有后台审批尚未真正创建 wg-easy Peer；不能把“审批通过”说成“隧道已可连接”。
- Hsvp Android 仍采用本机生成密钥的设计，私钥不上传。
- 还没有完成定制 wg-easy 源码补丁、镜像、测试部署或真实连接验证。
- 现有 Hsvp CI 通过只代表当前 PHP/Kotlin 编译检查成功，不代表 APK 可交付。
