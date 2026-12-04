# wg-easy 外部设备密钥模式：v15.5.0 与开发分支差异

## 最新核查结论（2026-12-05）

此前文档将“外部设备公钥接入”描述为必须自行设计整套 key-mode 功能。继续核对 wg-easy 官方开发分支后，发现上游已经实现了完整的设备持有私钥模式，但**这些实现不在 v15.5.0 标签源码中**。

官方客户端指南明确说明：创建客户端时可以粘贴设备生成的 Public Key；设备持有私钥时，下载的是配置模板而不是包含私钥的完整配置。官方 README 也列出“register a device's WireGuard public key”和 device-held-key template 支持。

## v15.5.0 标签源码核实

以下文件来自 `wg-easy/wg-easy@v15.5.0`：

- `src/server/database/repositories/client/schema.ts`：`privateKey` 和 `preSharedKey` 均为 NOT NULL。
- `src/server/database/repositories/client/types.ts`：`ClientCreateSchema` 只有 `name` 和 `expiresAt`，没有 `publicKey` 输入字段。
- `src/server/api/client/index.post.ts`：公开创建 API 只接收 `name`、`expiresAt`。
- `src/server/database/repositories/client/service.ts`：`create()` 在服务器生成 private/public keypair；`createFromExisting()` 仍要求 privateKey。
- 因此 v15.5.0 不能通过现有公开 API 直接创建“设备私钥留在手机”的客户端。

## 官方 master 开发分支已具备的能力

核对 `wg-easy/wg-easy@master` 后，找到：

- `src/shared/contracts/client.ts`：创建客户端 Schema 接受可选 publicKey；有 `ClientKeyModeSchema`。
- `src/server/features/vpn/clients.ts`：创建时若提交 publicKey，保存 `privateKey: null`；否则由服务端生成密钥。还实现了 setKeyMode 和 replacePublicKey。
- `src/server/api/client/[clientId]/keyMode.put.ts`：切换 managed/device 密钥模式。
- `src/server/api/client/[clientId]/publicKey.put.ts`：替换设备公钥。
- `src/server/database/repositories/client/schema.ts`：privateKey 和 preSharedKey 已允许 NULL。
- `src/app/components/ClientCard/Config.vue`：根据 hasPrivateKey 区分完整配置下载和模板下载。
- 官方客户端指南说明设备私钥由设备保管，模板不含设备私钥。

开发分支数据库迁移：
- `0010_unknown_ozymandias.sql` 将 pre_shared_key 改为可空。
- `0011_yielding_talisman.sql` 将 private_key 改为可空，并把历史空字符串归一化为 NULL。

## 对 Hsvp 的实施决策

**优先路线：将上游设备密钥模式能力安全回移植到 v15.5.0 的定制分支；不自行重新发明密钥存储与客户端模板逻辑。**

必须回移植/适配的最小能力：
1. 数据库迁移：private_key、pre_shared_key 可空，历史数据安全转换。
2. 创建客户端 API 接受设备 publicKey，并校验 WireGuard 公钥格式、非零值、唯一性。
3. 设备密钥模式的替换公钥与密钥模式切换逻辑（至少实现设备公钥注册及设备换钥）。
4. 设备配置模板输出，绝不输出空私钥或服务端伪造的客户端私钥。
5. 保留原有服务端 peer 配置生成、持久化写盘、syncconf 和禁用/启用逻辑。
6. 对设备持有私钥的客户端禁用原生完整配置下载/二维码及一次性链接的任何私钥泄露路径。
7. 新增专用、最小权限的 Hsvp 服务端 API；不能把 wg-easy 管理员密码或 Basic Auth 凭据放进 Android APK。
8. 通过独立测试环境验证注册、握手、停用、重启后持久化、重复公钥、换钥、迁移及旧客户端兼容。

## 部署边界

- 目前用户 VPS 运行的是 wg-easy v15.5.0；尚未更改或升级。
- 不能直接部署未发布的 master，也不能把 master 的 API 假设成 v15.5.0 已有能力。
- 定制镜像先在独立测试环境构建；完成测试、备份与回滚方案后再考虑用户 VPS。
- Android 继续本机生成私钥；私钥不上传。
- 当前 Hsvp CI 通过不代表 peer 自动创建已打通，也不代表已生成 APK。

## 官方资料

- 客户端密钥模式与模板说明：https://wg-easy.github.io/wg-easy/development/guides/clients/
- v15.5.0 发布页：https://github.com/wg-easy/wg-easy/releases/tag/v15.5.0
- 官方仓库：https://github.com/wg-easy/wg-easy
