# HS飞速管理后台 API（第一阶段）

## 当前接口与安全规则

第一阶段只管理所有者自有、明确授权的单台 WireGuard 私人网络服务器。Android 在设备本机生成密钥对，私钥仅保存在设备本机；后台只接收公钥。

- 所有设备和管理员接口必须使用 HTTPS。
- 设备令牌只允许访问该设备自己的状态和配置。
- 管理员接口使用独立的 `HSVP_ADMIN_TOKEN`。
- PHP 后台通过单独的 `HSVP_WG_EASY_API_TOKEN` 调用定制版 wg-easy；该令牌绝不下发 Android。
- wg-easy 必须是本仓库针对上游 v15.5.0 的定制版本。原版 v15.5.0 不含 provisioning API。
- 审批必须先成功创建真实 wg-easy Peer 并同步 WireGuard，之后 PHP 才能把设备标记为 approved。
- 停用或撤销必须先成功禁用真实 Peer；失败时不能谎报停用成功。

## 设备端接口

### 登记设备

`POST /api/v1/device-enrollments`

请求字段：
- `public_key`：设备本机生成的 WireGuard 公钥
- `display_name`：设备名称
- `platform`：当前仅支持 `android`

响应包含 `device_id`、`status=pending` 和仅返回一次的 `device_token`。后台自行计算公钥指纹，不信任客户端提交的指纹字段。重复公钥登记会被拒绝。

### 查询授权状态

`GET /api/v1/device-enrollments/{device_id}`

使用该设备的 Bearer token。仅返回设备自身状态：`pending`、`approved`、`suspended` 或 `revoked`。

### 获取设备配置

`GET /api/v1/devices/me/config`

仅已批准且配置存在的设备可以读取。配置只包含服务器公钥、PSK、Endpoint、设备地址、DNS、AllowedIPs 和 Keepalive；绝不包含设备私钥。

## 管理端接口

请求头：`Authorization: Bearer <HSVP_ADMIN_TOKEN>`

- `GET /api/v1/admin/devices?status=pending`
- `POST /api/v1/admin/devices/{id}/approve`
- `POST /api/v1/admin/devices/{id}/suspend`
- `POST /api/v1/admin/devices/{id}/revoke`

批准流程：
1. PHP 将设备状态原子预留为 `provisioning`，避免并发审批。
2. PHP 使用机器令牌调用 wg-easy 的 `POST /api/provisioning/clients`，只提交设备公钥和名称。
3. wg-easy 分配地址、生成 PSK、写入数据库并同步运行中的 WireGuard。
4. PHP 校验返回参数后，才保存设备配置并标记 `approved`。
5. 任一步失败，PHP 恢复 `pending`；若已创建 Peer，则尝试禁用该 Peer。

停用/撤销流程先调用 wg-easy 的 `PATCH /api/provisioning/clients/{client_id}`，设置 `enabled=false`。只有 wg-easy 返回成功后，PHP 才清除配置并更新设备状态。

## wg-easy 机器接口

以下接口仅在本仓库定制版 wg-easy 中存在，并要求独立 Bearer token：

- `POST /api/provisioning/clients`：提交 `name` 和 `publicKey`，创建或幂等恢复设备 Peer。
- `PATCH /api/provisioning/clients/{client_id}`：提交 `{"enabled":true|false}`，启用或停用设备 Peer。

设备私钥不离开 Android。定制版对 device-key 客户端屏蔽会泄露占位私钥的原生配置下载和一次性链接路径。

## 尚未完成的验证

代码和 CI 检查不等于生产可用。仍需完成：
- 独立容器真实启动、Peer 创建、重复请求、停用/恢复及 WireGuard 运行态同步测试。
- Android 真机登记、管理员审批、配置下发、VPN 权限和实际握手测试。
- 将 PHP 后台部署到确定的 HTTPS 地址，并配置 PHP-FPM 与定制 wg-easy 的机器令牌。
- 配置正式 API 地址后，生成并实测可分发 APK。

不得将 PHP 指向未打补丁的 stock wg-easy。未经所有者明确批准，不得替换或升级生产 VPS 上运行的 wg-easy/WireGuard，也不得修改其现有配置。
