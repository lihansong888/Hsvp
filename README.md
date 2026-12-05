# HS飞速（Hsvp）

HS飞速是用于本人及明确授权人员安全访问自有网络和服务器的多平台客户端项目。

## 产品设计原则

- 普通用户只需打开客户端并点击“连接/断开”，不接触服务器地址、端口和密钥等专业参数。
- 首页只显示连接状态、连接按钮、设备编号、配置状态、当前节点和连接时长。
- 设备登记、授权、停用、撤销和配置签发由管理员后台处理。
- 第一阶段使用一台 WireGuard 服务器；数据模型从一开始支持以后增加节点。
- 管理员和用户的权限分离；每台设备使用独立密钥与配置。
- 仅用于访问所有者自有网络及明确授权的私人网络资源。

## 当前开发状态

- [x] Android 极简连接/断开首页与隧道生命周期管理
- [x] Android 本地生成 WireGuard 密钥，私钥使用 Android Keystore AES-GCM 加密
- [x] 设备授权凭证加密保存
- [x] 自动登记设备、等待审批、获取专属隧道参数
- [x] 前台授权状态复核；设备停用、撤销或授权失效时停止隧道
- [x] PHP 后台设备登记、审批、停用与撤销
- [x] PHP 后台通过专用机器令牌调用定制 wg-easy provisioning API
- [x] Android 编译、PHP API 测试、Android Keystore/WireGuard 配置模拟器测试通过
- [x] 独立 Docker 环境完成 wg-easy peer 创建、同步、真实 WireGuard 握手及停用/恢复集成验证
- [ ] 将定制 wg-easy v15.5.0 安全部署到正式服务器
- [ ] 将 PHP 管理后台部署到正式 HTTPS 域名并配置环境变量
- [ ] 使用正式后台地址构建并实机验证一键连接 APK
- [ ] Windows 客户端
- [ ] 多节点管理（首期仅启用一个自有网络节点）

## Android 构建

Android 工程使用 JDK 17、Android SDK 35。普通 CI 运行编译检查和 Android 模拟器安全测试；可分发 APK 仅在提供真实 HTTPS 管理 API 地址后构建。

APK 构建参数为 Gradle 属性 `hsvpApiBaseUrl`，地址必须以 `https://` 开头并以 `/api/v1` 结尾。**不要把 wg-easy 管理页面地址当作 Hsvp API 地址。**

## 后台部署前提

后台部署说明见 [backend/README.md](backend/README.md)。PHP 后台需要 PHP 8.1+、PDO SQLite、独立数据库目录及 HTTPS。它还必须连接到应用了本仓库定制补丁的 wg-easy v15.5.0；普通原版 wg-easy 不包含所需 provisioning API。

当前 CI 的成功只代表隔离测试环境验证通过，不代表已经部署到用户 VPS。不会在未经明确授权的情况下修改现有 VPS、Docker 容器或 WireGuard 服务。

## 安全说明

- 每台设备使用独立密钥；不要把同一份配置分发给多台设备。
- 私钥在设备本地生成，并使用 Android Keystore 加密保存；私钥不显示、不上传。
- 导入的配置保存在 Android 应用私有目录。
- 不要把私钥提交到 Git 仓库、工单或聊天记录。
- 开发客户端期间不擅自修改现有 VPS 或 WireGuard 服务配置。
