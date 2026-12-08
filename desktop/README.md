# HS飞速 电脑版（Windows / macOS / Linux）

一个小程序：启动后在浏览器里显示状态，设备自动登记，管理员批准后点“连接”。
连接用系统自带的官方 WireGuard，本程序只负责登记、取配置、开关隧道。

## 使用前
- Windows：先安装 WireGuard（wireguard.com），右键本程序“以管理员身份运行”。
- macOS：`brew install wireguard-tools`，终端运行 `sudo ./HSVP-macOS-...`。
  首次打开若被拦截：系统设置 → 隐私与安全性 → 仍要打开。
- Linux：安装 wireguard-tools，`sudo ./HSVP-Linux`。
- Windows 首次运行若出现 SmartScreen 提示：更多信息 → 仍要运行（程序暂未签名）。

## 工作方式
- 设备私钥在本机生成，只上传公钥；保存在用户配置目录的 HSVP 文件夹（权限 0600）。
- 本地页面只监听 127.0.0.1，带随机口令；程序启动时会打印打开链接。
- 被管理员停用或删除时自动断开；停用后重新批准，需手动点“连接”。
- 后台地址默认 `https://vpn.lihansong.top/hsvp/api/v1`，可用环境变量 `HSVP_API` 覆盖。

## 测试
`go test ./...`；对接真实后台：`HSVP_DESKTOP_BIN=… php ../backend/tests/desktop_client_test.php`。
