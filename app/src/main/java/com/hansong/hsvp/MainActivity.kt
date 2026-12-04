package com.hansong.hsvp

import android.app.Activity
import android.content.Intent
import android.net.VpnService
import android.os.Bundle
import android.view.Gravity
import android.view.ViewGroup
import android.widget.Button
import android.widget.LinearLayout
import android.widget.ScrollView
import android.widget.TextView
import com.wireguard.android.backend.GoBackend
import com.wireguard.android.backend.Tunnel
import com.wireguard.config.Config
import java.io.ByteArrayInputStream

class MainActivity : Activity(), Tunnel {
    private lateinit var backend: GoBackend
    private lateinit var statusText: TextView
    private lateinit var configText: TextView
    private lateinit var connectButton: Button
    private var tunnelConfig: Config? = null
    private var configName: String = "未导入配置"
    private var connected = false

    companion object {
        private const val REQUEST_IMPORT_CONFIG = 4101
        private const val REQUEST_VPN_PERMISSION = 4102
        private const val CONFIG_FILE = "private-network.conf"
    }

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        backend = GoBackend(this)
        loadSavedConfig()
        render()
    }

    private fun render() {
        val content = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL
            gravity = Gravity.CENTER_HORIZONTAL
            setPadding(32, 40, 32, 36)
        }

        val title = TextView(this).apply {
            text = "HS飞速"
            textSize = 30f
            gravity = Gravity.CENTER
        }
        val subtitle = TextView(this).apply {
            text = "安全连接到已授权的私人网络"
            textSize = 14f
            gravity = Gravity.CENTER
            setPadding(0, 10, 0, 22)
        }
        statusText = TextView(this).apply {
            textSize = 17f
            gravity = Gravity.CENTER
            setPadding(0, 12, 0, 12)
        }
        configText = TextView(this).apply {
            textSize = 14f
            gravity = Gravity.CENTER
            setPadding(0, 8, 0, 16)
        }

        val identity = DeviceKeyStore(this).getOrCreate()
        val deviceText = TextView(this).apply {
            text = "本机设备编号：${identity.fingerprint}\n\n设备公钥（提交给管理员登记）：\n${identity.publicKey}"
            textSize = 12f
            gravity = Gravity.CENTER
            setPadding(4, 8, 4, 18)
        }
        val importButton = Button(this).apply {
            text = "导入管理员签发的配置"
            setOnClickListener { chooseConfig() }
        }
        connectButton = Button(this).apply {
            setOnClickListener { toggleConnection() }
        }
        val note = TextView(this).apply {
            text = "设备私钥由本机生成，并使用 Android Keystore 加密保存；不会显示或上传。每台设备请使用独立配置。"
            textSize = 12f
            gravity = Gravity.CENTER
            setPadding(0, 20, 0, 0)
        }

        content.addView(title)
        content.addView(subtitle)
        content.addView(statusText)
        content.addView(configText)
        content.addView(deviceText)
        content.addView(importButton)
        content.addView(connectButton)
        content.addView(note)

        setContentView(ScrollView(this).apply {
            isFillViewport = true
            addView(content, ViewGroup.LayoutParams(
                ViewGroup.LayoutParams.MATCH_PARENT,
                ViewGroup.LayoutParams.WRAP_CONTENT
            ))
        })
        refreshUi()
    }

    private fun chooseConfig() {
        val intent = Intent(Intent.ACTION_OPEN_DOCUMENT).apply {
            addCategory(Intent.CATEGORY_OPENABLE)
            type = "*/*"
        }
        startActivityForResult(intent, REQUEST_IMPORT_CONFIG)
    }

    @Deprecated("Use Activity Result APIs in a future UI update")
    override fun onActivityResult(requestCode: Int, resultCode: Int, data: Intent?) {
        super.onActivityResult(requestCode, resultCode, data)
        if (requestCode == REQUEST_IMPORT_CONFIG && resultCode == RESULT_OK) {
            val uri = data?.data ?: return
            try {
                val bytes = contentResolver.openInputStream(uri)?.use { it.readBytes() }
                    ?: throw IllegalStateException("无法读取所选文件")
                val parsed = Config.parse(ByteArrayInputStream(bytes))
                if (connected) disconnect()
                openFileOutput(CONFIG_FILE, MODE_PRIVATE).use { it.write(bytes) }
                tunnelConfig = parsed
                configName = uri.lastPathSegment?.substringAfterLast('/') ?: "已导入配置"
                refreshUi()
            } catch (e: Exception) {
                statusText.text = "配置导入失败：${e.message ?: "文件格式不正确"}"
            }
        } else if (requestCode == REQUEST_VPN_PERMISSION && resultCode == RESULT_OK) {
            startTunnel()
        }
    }

    private fun loadSavedConfig() {
        try {
            val bytes = openFileInput(CONFIG_FILE).use { it.readBytes() }
            tunnelConfig = Config.parse(ByteArrayInputStream(bytes))
            configName = "已保存的私人网络配置"
        } catch (_: Exception) {
            tunnelConfig = null
        }
    }

    private fun toggleConnection() {
        if (connected) {
            disconnect()
            return
        }
        if (tunnelConfig == null) {
            statusText.text = "请先导入管理员为本设备签发的配置"
            return
        }
        try {
            val permissionIntent = VpnService.prepare(this)
            if (permissionIntent != null) {
                startActivityForResult(permissionIntent, REQUEST_VPN_PERMISSION)
            } else {
                startTunnel()
            }
        } catch (e: Exception) {
            statusText.text = "无法申请 VPN 权限：${e.message ?: "未知错误"}"
        }
    }

    private fun startTunnel() {
        val config = tunnelConfig ?: return
        Thread {
            try {
                backend.setState(this, Tunnel.State.UP, config)
                runOnUiThread {
                    connected = true
                    refreshUi()
                }
            } catch (e: Exception) {
                runOnUiThread {
                    statusText.text = "连接失败：${e.message ?: "请检查配置"}"
                    connected = false
                    refreshUi()
                }
            }
        }.start()
    }

    private fun disconnect() {
        Thread {
            try {
                backend.setState(this, Tunnel.State.DOWN, null)
            } catch (_: Exception) {
                // The tunnel may already be down.
            }
            runOnUiThread {
                connected = false
                refreshUi()
            }
        }.start()
    }

    private fun refreshUi() {
        if (!::statusText.isInitialized) return
        statusText.text = if (connected) "已连接" else "尚未连接"
        configText.text = "配置：$configName"
        connectButton.text = if (connected) "断开连接" else "连接私人网络"
        connectButton.isEnabled = tunnelConfig != null || connected
    }

    override fun getName(): String = "hsvp-private-network"

    override fun onStateChange(newState: Tunnel.State) {
        runOnUiThread {
            connected = newState == Tunnel.State.UP
            refreshUi()
        }
    }
}
