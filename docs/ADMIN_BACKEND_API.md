# HS飞速管理后台 API（第一阶段单服务器）

本文定义 Android 客户端与管理员后台之间的最小接口契约。第一阶段只接入一台由所有者管理的 WireGuard 私人网络服务器；数据结构保留 `node_id`，以便以后增加第二台自有节点。

## 安全边界

- API 仅服务于所有者自有网络及明确授权的设备。
- 所有接口必须使用 HTTPS。
- 客户端生成 WireGuard 密钥对。私钥仅留在设备本地，绝不上传。
- 服务端只保存设备公钥、设备状态、设备元数据和管理员签发的配置参数。
- 管理员 API 必须单独鉴权；普通设备令牌不能调用管理接口。
- 设备停用或撤销后，服务端必须撤销该设备对应的 WireGuard peer，并拒绝继续下发配置。
- 不允许客户端自行指定任意 endpoint、目标网段或服务器地址；节点参数由管理员预先配置。
- 不将管理 API 暴露在未经认证的公网管理界面中；建议管理端使用强认证和访问限制。

## 数据模型

### Device

| 字段 | 类型 | 说明 |
|---|---|---|
| id | UUID | 服务端设备 ID |
| device_fingerprint | string | 客户端公钥指纹，用于人工核对 |
| public_key | string | WireGuard 公钥 |
| display_name | string | 设备显示名称 |
| platform | enum | android / windows |
| status | enum | pending / approved / suspended / revoked |
| node_id | UUID | 分配的私人网络节点 |
| config_version | integer | 当前配置版本 |
| created_at / updated_at | timestamp | 时间戳 |
| last_seen_at | timestamp? | 最近请求时间 |

### Node

| 字段 | 类型 | 说明 |
|---|---|---|
| id | UUID | 节点 ID |
| name | string | 管理员设置的名称 |
| endpoint | string | 管理员预设的 WireGuard endpoint |
| server_public_key | string | 服务器公钥 |
| allowed_ips | string[] | 仅限该私人网络获准访问的网段 |
| status | enum | active / disabled |

## 设备端接口

所有设备接口使用服务端签发的短期/可撤销设备访问令牌。首次登记使用一次性 enrollment code 或管理员生成的邀请码；不得仅凭任意公钥自动获得访问权。

### 1. 提交设备登记

`POST /api/v1/device-enrollments`

请求：
```json
{
  "public_key": "<WireGuard public key>",
  "device_fingerprint": "<SHA-256 fingerprint>",
  "display_name": "Android phone",
  "platform": "android",
  "enrollment_code": "<one-time code>"
}
```

响应：
```json
{
  "device_id": "<uuid>",
  "status": "pending",
  "message": "等待管理员批准"
}
```

### 2. 查询审批状态

`GET /api/v1/device-enrollments/{device_id}`

仅返回该设备自己的状态。待批准时返回 `pending`；批准后返回 `approved`；停用/撤销返回对应状态，不返回配置。

### 3. 获取设备专属配置

`GET /api/v1/devices/me/config`

仅允许已批准且未停用/撤销的设备调用。响应示例：
```json
{
  "device_id": "<uuid>",
  "node_id": "<uuid>",
  "config_version": 1,
  "interface": {
    "address": "由管理员分配的设备隧道地址",
    "dns": ["由管理员设置的私人 DNS（可选）"]
  },
  "peer": {
    "public_key": "<server public key>",
    "preshared_key": "<optional 32-byte Base64 PSK>",
    "endpoint": "<admin-configured endpoint>",
    "allowed_ips": ["仅限授权的私人网段"],
    "persistent_keepalive": 25
  }
}
```

`preshared_key` 可选；若配置，必须是 32 字节 WireGuard PSK 的标准 Base64 编码。Android 客户端将其写入 Peer 配置。设备私钥仍由 Android 本机生成并保管，绝不由后台下发。

客户端使用本地私钥与这些参数构建 WireGuard 配置。服务端不得返回设备私钥。

### 4. 心跳与配置版本

`POST /api/v1/devices/me/heartbeat`

响应包含设备状态、当前配置版本和服务器时间。若设备已被停用或撤销，客户端立即断开隧道并清除本地可用的访问令牌。

## 管理员接口

管理员接口必须使用独立管理身份验证，并记录审计日志。

- `GET /api/v1/admin/devices?status=pending`：查看待审批设备。
- `POST /api/v1/admin/devices/{id}/approve`：批准设备、分配节点和隧道地址、登记 WireGuard peer。
- `POST /api/v1/admin/devices/{id}/suspend`：临时停用设备并移除/禁用 peer。
- `POST /api/v1/admin/devices/{id}/revoke`：永久撤销设备并移除 peer。
- `POST /api/v1/admin/devices/{id}/restore`：恢复符合策略的设备并重新生成配置。
- `GET /api/v1/admin/nodes`：查看节点。
- `POST /api/v1/admin/nodes`：添加管理员控制的私人网络节点。
- `GET /api/v1/admin/audit-logs`：查看授权变更审计记录。

所有状态变更都必须校验管理员权限、记录操作者和时间，并确保 WireGuard peer 变更成功后才把设备状态标记为已生效。

## 第一阶段实施顺序

1. 实现数据库迁移与管理员登录/会话。
2. 实现一次性邀请登记、待审批列表和批准/停用/撤销。
3. 将已批准设备公钥登记到唯一的现有私人网络节点。
4. 生成仅包含服务器端 Peer 参数的配置响应；设备私钥只保留在客户端。
5. Android 客户端以本地私钥构建 WireGuard 配置。
6. 增加心跳、配置版本和撤销后的断开处理。

## 尚未实现的部分

本文是接口契约，不代表 API 或后台已经部署。当前后台尚未自动创建 wg-easy Peer；现有 VPS/WireGuard 配置在单独审查并得到所有者明确批准前保持不变。
