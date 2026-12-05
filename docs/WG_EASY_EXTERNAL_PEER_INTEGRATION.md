# wg-easy v15.5.0 外部设备公钥接入实现

## 目标

让 Hsvp Android 客户端在本机生成并保存 WireGuard 私钥。后台审批设备时，将 Android 提交的公钥注册为 wg-easy peer；私钥不得上传到 Hsvp 后台或 wg-easy。

## 已核实的上游实现（wg-easy v15.5.0）

- `src/server/database/repositories/client/service.ts` 中存在 `ClientService.createFromExisting()`。
- `ClientCreateFromExistingType` 接收 `name`、`ipv4Address`、`ipv6Address`、`privateKey`、`preSharedKey`、`publicKey`、`enabled`。
- `src/server/utils/WireGuard.ts` 的 `saveConfig()` 会读取客户端数据库，并调用 `wg.generateServerPeer()`，再执行 `wg syncconf` 同步运行中的接口。
- `src/server/utils/wgHelper.ts` 的 `generateServerPeer()` 对服务端 Peer 配置只使用客户端的 `publicKey`、`preSharedKey`、分配地址及服务端允许的 IP；不使用客户端私钥。
- 同一文件的 `generateClientConfig()` 会把数据库中的 `client.privateKey` 写入客户端配置。因此不能让外部设备走原生配置下载/二维码导出流程。
- 数据库 schema 的 `privateKey`、`publicKey`、`preSharedKey` 均为非空字段；当前 `createFromExisting()` 仍要求传入 privateKey。
- 原生客户端禁用/启用 API 会更新数据库状态并调用 `WireGuard.saveConfig()`，可以复用其持久化同步流程。

## 结论

不能直接调用公开的 `POST /api/client` 来保留 Android 本机密钥：该接口会在服务端生成密钥对。内部 `createFromExisting()` 虽能接收公钥，但目前没有公开、安全且适合外部设备的 API；并且原生配置导出会使用数据库 privateKey。

## 已实现的定制方案

在独立的 wg-easy v15.5.0 补丁中增加 `keyMode=device` 模式和仅供机器调用的 provisioning API：

1. 新增外部设备标记字段和数据库迁移；迁移必须兼容现有客户端数据。
2. 新增受认证保护的专用接口，接收设备 ID、设备公钥和设备名称；服务端验证公钥格式、授权状态和请求重放，并在事务中分配 IPv4/IPv6 地址。
3. 为外部设备生成预共享密钥并通过受保护的配对流程交给 Android；设备私钥始终不离开 Android。
4. 将外部设备写入 wg-easy 原有客户端数据库，再调用 `WireGuard.saveConfig()`。这样配置文件持久化、运行态同步、禁用和过期处理沿用上游机制。
5. 为外部设备提供专用配置参数响应：服务器公钥、Endpoint、分配地址、DNS、AllowedIPs、Keepalive、PSK 等；绝不返回数据库占位 privateKey。
6. 对外部设备隐藏原生 `.conf` 下载、二维码和任何会把占位 privateKey 导出的 UI/API 路径。
7. 对删除、停用、重启、配置重载、升级迁移和重复登记做集成测试。

## 安全与部署边界

- 不直接修改现有 VPS 上运行的 wg-easy 容器或 WireGuard 配置。
- 不给 Hsvp PHP 后台 Docker socket 或 root 权限。
- 不用临时 `wg set` 作为持久化注册方式。
- 不改变 Android 本机生成私钥的安全模型。
- 定制镜像需先在独立测试环境构建并验证，再制定可回滚部署步骤。
- wg-easy 上游采用 AGPL-3.0；分发修改版时必须遵守其许可证要求。

## 当前验证状态

- 已实现 `keyMode=device` 字段及 SQLite 迁移；原有客户端默认保持 `server` 模式。
- 已实现 Bearer token 保护的 `POST /api/provisioning/clients` 和 `PATCH /api/provisioning/clients/:clientId`，仅接受设备公钥，不接受设备私钥。
- 创建接口通过 wg-easy 原有数据库服务分配地址、生成 PSK，并调用 `WireGuard.saveConfig()`；失败时执行回滚。
- PHP 桥接层已对接上述接口，校验返回字段后才向 Android 返回隧道参数；停用/恢复操作也要求 wg-easy 同步成功。
- Android 已实现本机密钥生成、加密保存及用本机私钥组装隧道配置；Android 编译检查已通过。
- 补丁应用、数据库迁移兼容性 smoke test、TypeScript 检查、lint、格式检查、生产构建和上游测试对照已通过。
- 独立 Docker、PHP 后台和 WireGuard 握手联合测试已通过 CI run `47457843084`：定制容器启动；provisioning API 创建真实 Peer；相同公钥重试复用原 client ID；停用后 Peer 从 `wg show` 消失；重新启用后恢复。
- 同一轮测试实际启动 PHP 后台并连接临时 wg-easy 容器，完整通过设备登记、管理员审批、配置下发、设备停用、停用后拒绝配置、管理员撤销及撤销后拒绝配置；停用/撤销后 WireGuard 运行态 Peer 已移除。
- 测试另外创建了宿主机 Linux WireGuard 客户端，直接使用 PHP 下发的设备地址、服务端公钥、PSK 和 Endpoint；客户端与服务端均报告握手成功。这证明了设备密钥参数和 UDP 隧道握手链路。
- GitHub runner 缺少 NAT/转发所需的 iptables 内核模块，因此测试容器将防火墙命令替换为空操作；握手已验证，但互联网流量转发尚未验证。该客户端是 Linux 测试接口，不是 Android 真机。
- 定制 Docker 镜像 artifact `15905117091` 已归档，仅用于后续测试，不代表生产部署包。
- Android CI run `47457842873` 已通过 PHP 语法、审批状态测试、设备 API 端到端测试和 Android 编译检查；APK 构建仍因正式 HTTPS Hsvp API 地址尚未配置而跳过。

**仍未完成：** 独立容器真实运行及 peer sync/disable/enable 测试、Android 真机端到端连接与握手、正式 API 部署和可分发 APK。不得将 CI 镜像构建或 Android 编译通过描述为生产可用。不得未经用户授权改动生产 VPS。
