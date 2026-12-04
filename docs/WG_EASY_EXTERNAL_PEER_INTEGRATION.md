# wg-easy v15.5.0 外部设备公钥接入调查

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

## 推荐实现（尚未实现）

在独立的 wg-easy v15.5.0 定制分支中增加明确的 external-device 模式：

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

## 状态

调查已完成到源码路径级别；上述定制接口、数据库迁移、UI 隐藏、Android 对接和真实连接测试均未实现。当前 Hsvp CI 成功只代表既有 PHP/Kotlin 编译检查通过，不代表已生成可分发 APK或已打通真实 peer 自动创建。
