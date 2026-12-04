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


## 2026-12-05 第二轮源码审查：空私钥方案的额外阻断点

进一步逐行检查 v15.5.0 的实际配置生成器后，不能把“数据库允许空字符串”误认为已经可以安全接入：

- `wg.generateServerPeer()` 会无条件输出 `PresharedKey = ${client.preSharedKey}`。因此不能把 PSK 也留空；创建设备 Peer 时必须由 wg-easy 服务端生成有效 PSK，或采用经过验证的 NULL/可选 PSK 迁移。
- `wg.generateClientConfig()` 会无条件输出 `PrivateKey = ${client.privateKey}`，且 `WireGuard.getClientConfiguration()` 直接调用它。空私钥会导致生成无效的客户端配置文本；更重要的是，必须在配置生成的公共入口加拒绝逻辑，而不是只隐藏 UI 按钮。
- 配置下载和二维码 API 都调用 `WireGuard.getClientConfiguration()`；一次性链接入口另需检查并拒绝 device-held 客户端，不能依赖前端隐藏。
- `WireGuard.saveConfig()` 会从数据库重建服务端配置、写入 `/etc/wireguard/<interface>.conf`、再执行 `wg syncconf`。创建 Peer 必须走该持久化路径，不能只执行一次临时 `wg set`。
- `createFromExisting()` 接受调用方传入的 `privateKey`、`publicKey`、`preSharedKey`、IPv4/IPv6 地址，但自身不会分配 IP，也不会自动调用 `WireGuard.saveConfig()`。调用方必须在事务/服务层安全分配地址，写库后同步；同步失败时需要回滚数据库记录或安全删除记录并再次同步。

### 结论更新

首版可以继续评估“空字符串私钥 + 服务端生成有效 PSK”的兼容方案，但必须把它实现为 wg-easy v15.5.0 的**源码级定制补丁**。仅靠当前 Hsvp PHP 后台无法安全创建 Peer；v15.5.0 自带 HTTP 创建 API 不接收设备公钥。不得把 wg-easy 管理员凭据交给 PHP，也不得开放 Docker socket 给 PHP。

需要先拥有并构建一个可控的 wg-easy 定制镜像（基于 v15.5.0 固定 tag/commit），在独立测试环境完成迁移、设备公钥登记、Peer 持久化、模板配置、配置/二维码/一次性链接拦截、停用撤销和容器重启测试，再考虑替换用户现有服务。**当前没有执行任何服务器部署或替换。**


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


## 2026-12-05 第三轮：与官方 master 的行为对照

本轮直接读取了官方 master 的实现，确认设备模式不是简单地“把私钥留空”：

- `src/server/features/vpn/clients.ts`：创建客户端时，如果提交了 `publicKey`，服务器保存 `privateKey: null`；若未提交则由服务器生成密钥对。创建时还按配置决定是否生成 PSK，并通过事务分配 IPv4/IPv6。
- 同文件的 `setKeyMode()`：切换到 device 模式时，要求客户端提交当前公钥和新公钥，检查旧公钥是否过期、检查服务器/其他客户端公钥冲突，再把 `privateKey` 置为 NULL，并删除旧的一次性链接。
- `src/server/features/vpn/configuration.ts`：服务端 Peer 对 NULL PSK 使用 WireGuard 全零 PSK 清除语义；客户端配置生成器在没有私钥时输出明确的模板占位内容，而不是伪造完整可导入配置。
- `src/server/features/vpn/provisioning.ts`：下载时判断 `!client.privateKey`，返回模板文件；模板 QR 被拒绝；一次性链接下载走同一个 provisioning 逻辑。
- `src/shared/contracts/client.ts`：公钥字段有 WireGuard 格式和非零公钥校验；key mode 是明确的 discriminated union，不是客户端任意提交字段。
- master 数据库迁移 `0010_unknown_ozymandias.sql` 和 `0011_yielding_talisman.sql` 分别把 PSK、私钥改成可空，并将历史空字符串规范化为 NULL。

### 对 v15.5.0 回移植的实现选择

v15.5.0 与 master 服务层架构不同，因此按旧架构重写等价逻辑，不复制 master 的 `features/vpn` 模块。首版继续采用兼容性较好的显式设备密钥标志位（或经完整审查后采用空私钥标记）+ 服务端生成 PSK 的方案，要求：

1. 设备注册只允许受保护的专用 API，绝不能复用面向普通用户的任意客户端创建接口。
2. 事务内分配地址、校验公钥唯一性并创建记录；提交后调用 `WireGuard.saveConfig()`。同步失败必须有确定的回滚/恢复路径。
3. 用统一的 `WireGuard.getClientConfiguration()` 防护拒绝完整配置和二维码；一次性链接创建与兑换都要拒绝设备模式。
4. 为 Hsvp 增加专用设备配置 API，严格按已授权设备 token 绑定记录；只返回客户端运行 WireGuard 所需参数，不返回任何私钥。
5. 停用、删除和重启恢复复用 wg-easy 原有 DB→配置文件→syncconf 生命周期。

本轮仍未提交源码补丁；这份对照用于避免把 master 的模板下载行为误实现成可直接导入的配置，也避免错误地只修改数据库字段。


## 2026-12-05 第四阶段：已提交 v15.5.0 回移植补丁与 PHP Peer 桥接

本阶段已经把真实源码补丁和服务端调用代码提交到 Hsvp 仓库：

- `patches/wg-easy-v15.5.0/0001-device-held-key-provisioning.patch`：针对固定的上游 v15.5.0 源码，新增设备持有私钥模式、设备公钥注册、地址分配、服务端 PSK、受保护的内部接口、Peer 同步与停用。
- `patches/wg-easy-v15.5.0/extra-files/0010_snapshot.json`：对应的 Drizzle 迁移快照。
- `backend/lib/wg_easy.php`：PHP 后台到 wg-easy 内部 API 的 HTTPS/Bearer 桥接。
- `backend/public/index.php`、`backend/public/admin.php`：批准设备时先创建真实 Peer，成功后才写入 approved；停用/撤销先禁用真实 Peer，失败时不会返回假成功。
- `backend/README.md`：记录 PHP-FPM 和 wg-easy 需要配置的专用随机令牌。

### 已完成的自动检查

- 补丁已成功应用到官方 `v15.5.0` 标签源码。
- 补丁源代码合同检查通过。
- TypeScript 类型检查通过。
- ESLint 与 Prettier 检查通过（CI 会先规范新增补丁文件格式）。
- wg-easy Nuxt 生产构建与 CLI 构建通过。
- PHP 后台所有 PHP 文件通过 `php -l`。
- Android Kotlin 工程编译检查通过。

### 单元测试状态

上一次完整测试为 63 项通过、3 项失败，失败都在上游原有的 `test/unit/trustedProxy.spec.ts`，报错是 H3 的 `createEvent is not a function`。该测试文件并未被本次补丁修改。

最新 CI 增加了一个额外步骤：在干净的官方 v15.5.0 源码中单独运行该测试，确认是否本来就有相同失败；随后再与补丁版完整测试结果对照。这个基线核对尚待最新 Actions 结果。

### 尚未完成，不能视为已交付

- 尚未构建并发布定制 wg-easy Docker 镜像。
- 尚未在隔离测试服务器完成设备登记、审批、Peer 连通、停用、撤销及重启恢复的端到端测试。
- PHP 桥接和 wg-easy 内部接口还没有在真实服务环境联调。
- Android push CI 目前只做编译检查，没有生成可分发 APK；还没有提供可用的一键安装 APK。
- 用户现有 VPS、Docker 容器、WireGuard 配置均未修改。

**部署前要求**：先完成上述隔离环境验证，并确认 PHP 的 `HSVP_WG_EASY_API_TOKEN` 与定制 wg-easy 容器的 `HSVP_PROVISIONING_TOKEN` 为同一随机值。不得把该令牌放入 Android APK、前端页面或 Git 仓库。
