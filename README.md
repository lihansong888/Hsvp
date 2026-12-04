# HS飞速（Hsvp）

HS飞速是用于本人及明确授权人员安全访问自有网络和服务器的多平台客户端项目。

## 当前开发状态

- [x] Android 工程基础结构
- [x] WireGuard 官方 Android Tunnel Library 依赖
- [x] GitHub Actions Android Debug APK 构建流程
- [ ] Android VPN 权限申请与隧道连接
- [ ] 设备独立密钥生成与本地安全保存
- [ ] 管理员设备授权、停用与撤销
- [ ] Windows 客户端

## Android 本地构建

需要 JDK 17 和 Android SDK 35：

```bash
gradle :app:assembleDebug
```

APK 输出位置：`app/build/outputs/apk/debug/app-debug.apk`。

## 安全边界

本项目用于访问所有者自有网络及明确授权的设备。每台设备应使用独立密钥，私钥仅保存在设备本地。未经授权不得接入。服务器端现有配置在客户端基础工程阶段保持不变。
