# wg-easy 设备持有密钥模式：版本核查与 Hsvp 接入决策

## 最新核查（2026-12-05）

官方 master 已实现设备持有私钥模式，但 GitHub Releases 最新正式版仍是 v15.5.0。不能把 master 的 API 当作当前服务器 v15.5.0 已有功能。

- 最新正式发布列表：https://api.github.com/repos/wg-easy/wg-easy/releases?per_page=10
- v15.5.0：https://github.com/wg-easy/wg-easy/releases/tag/v15.5.0
- 官方设备密钥指南：https://wg-easy.github.io/wg-easy/development/guides/clients/

## v15.5.0 源码现状

- `src/server/database/repositories/client/schema.ts`：`privateKey`、`preSharedKey` 为 NOT NULL。
- `src/server/database/repositories/client/types.ts`：创建 Schema 只接受 `name`、`expiresAt`。
- `src/server/api/client/index.post.ts`：公开创建 API 不接收设备公钥。
- `src/server/database/repositories/client/service.ts`：普通创建由服务器生成密钥；`createFromExisting()` 可写入指定公钥、私钥、PSK 和 IP。
- `src/server/utils/wgHelper.ts`：服务端 Peer 生成只依赖客户端公钥、PSK 和分配 IP；客户端配置生成会输出 privateKey。
- `src/server/utils/WireGuard.ts`：`saveConfig()` 会从数据库生成服务端配置文件并调用 `syncconf`。
- `src/server/api/client/[clientId]/configuration.get.ts`、`qrcode.svg.get.ts` 都经过 WireGuard 客户端配置生成。
- `generateOneTimeLink.post.ts` 和 `routes/cnf/[oneTimeLink].ts` 提供一次性配置下载；下载最终也调用 WireGuard 客户端配置生成。

## 官方 master 已实现的能力

- `src/shared/contracts/client.ts`：创建 Schema 接受可选 `publicKey`，并有 `ClientKeyModeSchema`。
- `src/server/features/vpn/clients.ts`：使用 `privateKey: null` 表示设备持有私钥；校验公钥不与服务器或其他客户端冲突；实现换钥与密钥模式切换。
- `src/server/api/client/[clientId]/keyMode.put.ts`、`publicKey.put.ts`：密钥模式切换与公钥替换。
- 数据库允许 privateKey、preSharedKey 为 NULL。
- 客户端界面区分完整配置与不含私钥的设备模板。

master 与 v15.5.0 的客户端服务层、数据库访问、配置生成架构已有较大变化，不能直接复制几个 API 文件当作回移植完成。

## v15.5.0 最小回移植的新发现

v15.5.0 数据库字段是 NOT NULL，但 SQLite 的 NOT NULL 允许空字符串。可评估用 **空字符串作为设备私钥缺失标记**，暂时避免为了首版功能重建整张客户端表：

1. 新增仅管理员可调用的设备注册 API，验证 WireGuard 公钥格式、非零值，并检查与服务器公钥及现有客户端公钥不重复。
2. 在服务端事务/受控服务方法中分配 IPv4/IPv6，生成 PSK，调用现有 `Database.clients.createFromExisting()`，写入 `privateKey: ''` 和手机公钥。
3. 调用 `WireGuard.saveConfig()`，让 Peer 按现有配置文件和 syncconf 流程持久化。
4. 在 `WireGuard.getClientConfiguration()` 读取客户端后，若 `privateKey` 为空，立即拒绝生成完整客户端配置。这样普通配置下载、二维码和一次性链接下载共用同一道服务器端保护。
5. 同时禁止为设备密钥客户端生成一次性链接，并在管理 UI 隐藏完整配置/二维码/一次性链接入口。
6. 新增只返回设备连接所需字段的受保护 API：客户端分配地址、服务器公钥、Endpoint、DNS、AllowedIPs、Keepalive 和 PSK；绝不返回占位私钥。
7. 设备停用、启用、删除继续调用原有 wg-easy 服务和 `WireGuard.saveConfig()`。

**注意：这是一个待验证的 v15.5.0 兼容实现方案，不是已完成补丁。** 必须检查所有读取 privateKey 的路径，防止空字符串被误当成有效密钥；还要验证 SQLite 数据库、前端按钮、一次性链接和重启恢复。后续若希望数据语义更规范，可再迁移到上游的 nullable privateKey 模式。

## Hsvp 安全边界

- wg-easy 管理员凭据只保存在 Hsvp 服务端，不得进入 Android APK。
- Android 本机生成并保存 WireGuard 私钥；只向 Hsvp 后台提交公钥。
- Hsvp 审批必须在服务端实际创建 Peer 成功后才返回“已授权可连接”。
- Hsvp 客户端获得的配置必须由后台安全 API 按设备 token 绑定返回，不能允许用户猜测其他设备 ID 下载参数。

## 当前状态

- 用户 VPS 仍运行 wg-easy v15.5.0；没有修改 VPS、Docker、WireGuard 或现有配置。
- Hsvp 后台审批尚未真正创建 wg-easy Peer。
- 尚未完成定制源码补丁、镜像、测试部署或真实连接验证。
- Hsvp CI 成功只代表当前 PHP/Kotlin 编译检查成功，不代表 APK 可交付。
