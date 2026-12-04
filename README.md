# HS飞速（Hsvp）

HS飞速是用于本人及明确授权人员安全访问自有网络和服务器的多平台客户端项目。

## 当前开发状态

- [x] Android 工程基础结构
- [x] WireGuard 官方 Android Tunnel Library
- [x] GitHub Actions Android Debug APK 构建流程
- [x] Android 导入 WireGuard 配置文件
- [x] Android 本地保存配置并连接/断开私人网络
- [ ] 设备独立密钥生成与 Android Keystore 加固
- [ ] 管理员设备授权、停用与撤销流程
- [ ] Windows 客户端

## Android 测试

需要 JDK 17 和 Android SDK 35：

```bash
gradle :app:assembleDebug
```

APK 输出位置：`app/build/outputs/apk/debug/app-debug.apk`。

在应用中选择由网络管理员为本设备签发的 WireGuard 配置文件（通常为 `.conf`），确认 Android VPN 权限后即可连接。断开连接可再次点击按钮。

## 安全说明

- 仅用于访问所有者自有网络及明确授权的设备。
- 每台设备应使用独立密钥；不要把同一份配置分发给多台设备。
- 导入的配置保存在 Android 应用私有目录，不会上传到本项目或第三方服务。
- 私钥不应提交到 Git 仓库、工单或聊天记录。
- 服务器端现有配置在客户端开发阶段保持不变。
