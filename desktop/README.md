# HS飞速 电脑版（Windows / macOS / Linux）

一个小程序：启动后在浏览器里显示状态，设备自动登记，管理员批准后点“连接”。
连接用系统自带的官方 WireGuard，本程序只负责登记、取配置、开关隧道。

## 使用前
不需要安装 WireGuard，程序已内置。需要管理员权限：
- Windows：右键 `HSVP-Windows.exe`，“以管理员身份运行”。首次出现 SmartScreen 提示：更多信息 → 仍要运行（暂未签名）。
  程序会在自己所在文件夹释放一个 `wintun.dll`（虚拟网卡驱动），请放在可写的文件夹里。
- macOS：终端 `sudo ./HSVP-macOS-...`。首次被拦截：系统设置 → 隐私与安全性 → 仍要打开。
- Linux：`sudo ./HSVP-Linux`（需要 iproute2）。

**程序必须保持运行，关闭程序即断开 VPN。**

## 工作方式
- 设备私钥在本机生成，只上传公钥；保存在用户配置目录的 HSVP 文件夹（权限 0600）。
- 本地页面只监听 127.0.0.1，带随机口令；程序启动时会打印打开链接。
- 被管理员停用或删除时自动断开；停用后重新批准，需手动点“连接”。
- 后台地址默认 `https://vpn.lihansong.top/hsvp/api/v1`，可用环境变量 `HSVP_API` 覆盖。

## 测试
`go test ./...`；对接真实后台：`HSVP_DESKTOP_BIN=… php ../backend/tests/desktop_client_test.php`。
