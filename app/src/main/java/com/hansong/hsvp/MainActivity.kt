package com.hansong.hsvp

import android.app.Activity
import android.content.Intent
import android.graphics.Color
import android.graphics.Typeface
import android.graphics.drawable.GradientDrawable
import android.net.VpnService
import android.os.Build
import android.os.Bundle
import android.os.Handler
import android.os.Looper
import android.text.InputFilter
import android.view.Gravity
import android.view.View
import android.view.ViewGroup
import android.widget.Button
import android.widget.EditText
import android.widget.LinearLayout
import android.widget.ScrollView
import android.widget.TextView
import android.widget.Toast
import com.wireguard.android.backend.GoBackend
import com.wireguard.android.backend.Tunnel
import com.wireguard.config.Config
import java.util.Locale

/**
 * Simple, non-technical client UI for authorized access to a privately owned network.
 * Device provisioning is performed through the configured owner-operated management backend.
 */
class MainActivity : Activity() {
    private lateinit var backend: GoBackend
    private lateinit var statusText: TextView
    private lateinit var detailText: TextView
    private lateinit var connectButton: Button
    private var tunnelConfig: Config? = null
    private var configName: String = "尚未完成设备配置"
    private var connected = false
    private var connectedAtMs: Long = 0L
    private var showingSettings = false
    private var showingNameEntry = false
    private var provisioningStatus = "后台服务尚未配置"
    private var deviceFingerprint: String? = null
    @Volatile private var provisioningInFlight = false
    private var lastProvisioningCheckMs = 0L
    private var activityStarted = false

    private val handler = Handler(Looper.getMainLooper())
    private val durationUpdater = object : Runnable {
        override fun run() {
            if (connected && !showingSettings) updateConnectionDetails()
            if (BuildConfig.HSVP_API_BASE_URL.isNotBlank() &&
                System.currentTimeMillis() - lastProvisioningCheckMs >= 30_000L) {
                // Retry after startup/network failures too, not only after approval.
                // This also lets the client notice an administrator-side state change.
                refreshProvisioning(showLoading = false)
            }
            if (activityStarted) handler.postDelayed(this, 1000L)
        }
    }

    companion object {
        private const val REQUEST_VPN_PERMISSION = 4102
        internal const val USER_PREFS = "hsvp_user"
        internal const val KEY_OWNER_NAME = "owner_name"
        private const val MAX_NAME_LENGTH = 20
        private const val COLOR_PRIMARY = 0xFF176B45.toInt()
        private const val COLOR_TEXT = 0xFF17211B.toInt()
        private const val COLOR_MUTED = 0xFF68756D.toInt()
        private const val COLOR_SURFACE = 0xFFF3F6F4.toInt()
    }

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        backend = TunnelSession.backend(this)
        connected = backend.getState(TunnelSession.tunnel) == Tunnel.State.UP
        renderHome()
        loadDeviceFingerprint()
        refreshProvisioning()
    }

    override fun onStart() {
        super.onStart()
        activityStarted = true
        TunnelSession.setStateListener { state ->
            runOnUiThread { handleTunnelState(state) }
        }
        connected = backend.getState(TunnelSession.tunnel) == Tunnel.State.UP
        refreshUiIfVisible()
        // Re-check immediately whenever the app returns to the foreground.
        refreshProvisioning(showLoading = false)
        handler.removeCallbacks(durationUpdater)
        handler.post(durationUpdater)
    }

    override fun onStop() {
        activityStarted = false
        handler.removeCallbacks(durationUpdater)
        TunnelSession.setStateListener(null)
        super.onStop()
    }

    override fun onDestroy() {
        handler.removeCallbacks(durationUpdater)
        super.onDestroy()
    }

    private fun refreshUiIfVisible() {
        if (::statusText.isInitialized && !showingSettings) refreshUi()
    }

    private fun handleTunnelState(newState: Tunnel.State) {
        connected = newState == Tunnel.State.UP
        if (connected && connectedAtMs == 0L) connectedAtMs = System.currentTimeMillis()
        if (!connected) connectedAtMs = 0L
        refreshUiIfVisible()
    }

    private fun dp(value: Int): Int = (value * resources.displayMetrics.density).toInt()

    private fun roundedBackground(color: Int, radiusDp: Int = 18): GradientDrawable =
        GradientDrawable().apply {
            setColor(color)
            cornerRadius = dp(radiusDp).toFloat()
        }

    private fun text(
        value: String,
        size: Float,
        color: Int = COLOR_TEXT,
        bold: Boolean = false
    ): TextView = TextView(this).apply {
        text = value
        textSize = size
        setTextColor(color)
        if (bold) setTypeface(typeface, Typeface.BOLD)
    }

    private fun addGap(parent: LinearLayout, heightDp: Int) {
        parent.addView(View(this), LinearLayout.LayoutParams(1, dp(heightDp)))
    }

    private fun makeButton(label: String, primary: Boolean, action: () -> Unit): Button =
        Button(this).apply {
            text = label
            isAllCaps = false
            textSize = 16f
            setTextColor(if (primary) Color.WHITE else COLOR_PRIMARY)
            background = roundedBackground(
                if (primary) COLOR_PRIMARY else 0xFFE7F0EA.toInt(),
                14
            )
            setPadding(dp(18), dp(12), dp(18), dp(12))
            setOnClickListener { action() }
        }

    private fun basePage(): LinearLayout = LinearLayout(this).apply {
        orientation = LinearLayout.VERTICAL
        setPadding(dp(22), dp(28), dp(22), dp(28))
        setBackgroundColor(Color.WHITE)
    }

    private fun setPage(page: LinearLayout) {
        setContentView(ScrollView(this).apply {
            isFillViewport = true
            addView(page, ViewGroup.LayoutParams(
                ViewGroup.LayoutParams.MATCH_PARENT,
                ViewGroup.LayoutParams.WRAP_CONTENT
            ))
        })
    }

    private fun renderHome() {
        showingSettings = false
        val page = basePage()

        val header = LinearLayout(this).apply {
            orientation = LinearLayout.HORIZONTAL
            gravity = Gravity.CENTER_VERTICAL
        }
        val brand = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL }
        brand.addView(text("HS飞速", 27f, COLOR_TEXT, true))
        brand.addView(text("私人网络安全连接", 13f, COLOR_MUTED))
        header.addView(brand, LinearLayout.LayoutParams(0, -2, 1f))
        header.addView(makeButton("设置", false) { renderSettings() })
        page.addView(header)

        addGap(page, 30)
        val statusCard = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL
            gravity = Gravity.CENTER
            background = roundedBackground(COLOR_SURFACE, 24)
            setPadding(dp(20), dp(26), dp(20), dp(24))
        }
        statusCard.addView(text("连接状态", 14f, COLOR_MUTED))
        addGap(statusCard, 10)
        statusText = text(if (connected) "已连接" else "尚未连接", 28f,
            if (connected) COLOR_PRIMARY else COLOR_TEXT, true).apply {
            gravity = Gravity.CENTER
        }
        statusCard.addView(statusText)
        addGap(statusCard, 22)
        connectButton = makeButton(
            if (connected) "断开连接" else "连接",
            true
        ) { toggleConnection() }.apply {
            textSize = 18f
            minHeight = dp(58)
            isEnabled = tunnelConfig != null || connected
            alpha = if (isEnabled) 1f else 0.55f
        }
        statusCard.addView(connectButton, LinearLayout.LayoutParams(
            ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.WRAP_CONTENT
        ))
        addGap(statusCard, 12)
        statusCard.addView(text(
            if (tunnelConfig == null) provisioningStatus
            else "点击按钮即可连接或断开",
            12f, COLOR_MUTED
        ).apply { gravity = Gravity.CENTER })
        page.addView(statusCard)

        addGap(page, 22)
        page.addView(text("设备信息", 17f, COLOR_TEXT, true))
        addGap(page, 10)
        val infoCard = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL
            background = roundedBackground(0xFFF8FAF8.toInt(), 18)
            setPadding(dp(16), dp(15), dp(16), dp(15))
        }
        detailText = text("", 14f, COLOR_TEXT)
        infoCard.addView(detailText)
        page.addView(infoCard)

        addGap(page, 24)
        page.addView(text(
            "本客户端用于连接本人拥有或明确获准访问的私人网络。",
            12f, COLOR_MUTED
        ).apply { gravity = Gravity.CENTER })
        setPage(page)
        refreshUi()
    }

    private fun renderSettings() {
        showingSettings = true
        val page = basePage()
        page.addView(text("设置", 27f, COLOR_TEXT, true))
        addGap(page, 8)
        page.addView(text("设备授权状态", 17f, COLOR_TEXT, true))
        addGap(page, 8)
        page.addView(text(provisioningStatus, 13f, COLOR_MUTED))
        addGap(page, 12)
        page.addView(
            makeButton("重新检查授权状态", false) { refreshProvisioning() },
            LinearLayout.LayoutParams(
                ViewGroup.LayoutParams.MATCH_PARENT,
                ViewGroup.LayoutParams.WRAP_CONTENT
            )
        )

        addGap(page, 28)
        page.addView(text("关于 HS飞速", 17f, COLOR_TEXT, true))
        addGap(page, 8)
        page.addView(
            text(
                "版本 0.1.0\n用于安全访问本人拥有或明确获准访问的私人网络。",
                13f,
                COLOR_MUTED
            )
        )
        addGap(page, 24)
        page.addView(
            makeButton("返回首页", true) { renderHome() },
            LinearLayout.LayoutParams(
                ViewGroup.LayoutParams.MATCH_PARENT,
                ViewGroup.LayoutParams.WRAP_CONTENT
            )
        )
        setPage(page)
    }

    private fun ownerName(): String =
        getSharedPreferences(USER_PREFS, MODE_PRIVATE).getString(KEY_OWNER_NAME, "").orEmpty()

    /** A new installation must say who it belongs to before it registers. */
    private fun needsOwnerName(): Boolean =
        BuildConfig.HSVP_API_BASE_URL.isNotBlank() &&
            ProvisioningTokenStore(this).readDeviceId().isNullOrBlank() &&
            ownerName().isBlank()

    private fun renderNameEntry() {
        showingNameEntry = true
        val page = basePage()
        page.addView(text("HS飞速", 27f, COLOR_TEXT, true))
        addGap(page, 24)
        page.addView(text("请填写使用者名字", 17f, COLOR_TEXT, true))
        addGap(page, 8)
        page.addView(text("管理员靠它识别您的设备，例如：张三的手机", 13f, COLOR_MUTED))
        addGap(page, 12)
        val input = EditText(this).apply {
            hint = "您的名字"
            setSingleLine(true)
            filters = arrayOf(InputFilter.LengthFilter(MAX_NAME_LENGTH))
        }
        page.addView(input, LinearLayout.LayoutParams(
            ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.WRAP_CONTENT
        ))
        addGap(page, 18)
        page.addView(makeButton("提交登记", true) {
            val name = input.text.toString().trim()
            if (name.isEmpty()) {
                input.error = "名字不能为空"
            } else {
                getSharedPreferences(USER_PREFS, MODE_PRIVATE)
                    .edit().putString(KEY_OWNER_NAME, name).apply()
                showingNameEntry = false
                renderHome()
                refreshProvisioning()
            }
        }, LinearLayout.LayoutParams(
            ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.WRAP_CONTENT
        ))
        setPage(page)
    }

    /** Shows the same fingerprint as the admin console so requests can be matched. */
    private fun loadDeviceFingerprint() {
        // No identity is created before a management backend is configured.
        if (BuildConfig.HSVP_API_BASE_URL.isBlank()) return
        Thread {
            val value = try {
                DeviceKeyStore(this).getOrCreate().fingerprint
            } catch (_: Exception) {
                return@Thread // refreshProvisioning reports key store errors.
            }
            runOnUiThread {
                deviceFingerprint = value
                if (!showingSettings) updateConnectionDetails()
            }
        }.start()
    }

    /** Manufacturer and model, limited to what the backend accepts as a name. */
    private fun deviceDisplayName(): String =
        "${Build.MANUFACTURER} ${Build.MODEL}"
            .filter { it in ' '..'~' }
            .toString()
            .trim()
            .take(60)
            .ifBlank { "Android device" }

    /**
     * Registers this installation automatically and fetches its approved
     * private-network parameters. Runs only when the build has an HTTPS API URL.
     */
    private fun refreshProvisioning(showLoading: Boolean = true) {
        val baseUrl = BuildConfig.HSVP_API_BASE_URL
        if (baseUrl.isBlank()) {
            provisioningStatus = "后台服务尚未配置"
            if (!showingSettings) renderHome() else renderSettings()
            return
        }
        if (needsOwnerName()) {
            // Redrawing on every periodic check would erase what is being typed.
            if (!showingNameEntry) renderNameEntry()
            return
        }
        if (provisioningInFlight) return
        provisioningInFlight = true
        lastProvisioningCheckMs = System.currentTimeMillis()
        // Keep the last valid config while checking status; a transient network
        // failure must not make an already-authorized user's UI appear unconfigured.
        if (showLoading) {
            provisioningStatus = "正在向管理后台登记设备…"
            if (!showingSettings) renderHome() else renderSettings()
        }
        Thread {
            try {
                val identity = DeviceKeyStore(this).getOrCreate()
                val tokenStore = ProvisioningTokenStore(this)
                val api = ProvisioningApiClient(baseUrl)
                val savedToken = tokenStore.read()
                val savedDeviceId = tokenStore.readDeviceId()
                val enrollment = if (savedToken.isNullOrBlank() || savedDeviceId.isNullOrBlank()) {
                    api.enroll(identity.publicKey, identity.fingerprint, deviceDisplayName(), ownerName())
                } else null
                val token: String = enrollment?.deviceToken ?: savedToken!!
                val deviceId: String = enrollment?.deviceId ?: savedDeviceId!!
                if (enrollment != null) tokenStore.save(token, deviceId)
                val state = api.getStatus(deviceId, token).status
                when (state) {
                    "approved" -> {
                        val provisioning = api.getProvisioning(token)
                        val config = DeviceTunnelConfig(DeviceKeyStore(this)).build(provisioning)
                        runOnUiThread {
                            tunnelConfig = config
                            configName = "后台自动签发的设备专属配置"
                            provisioningStatus = "设备已授权，配置已自动获取"
                            if (showingSettings) renderSettings() else renderHome()
                        }
                    }
                    "pending" -> {
                        // A device that is no longer approved must not keep a live tunnel.
                        try { backend.setState(TunnelSession.tunnel, Tunnel.State.DOWN, null) } catch (_: Exception) {}
                        runOnUiThread {
                            connected = false
                            connectedAtMs = 0L
                            tunnelConfig = null
                            provisioningStatus = "设备已登记，等待管理员批准"
                            if (showingSettings) renderSettings() else renderHome()
                        }
                    }
                    "provisioning" -> {
                        try { backend.setState(TunnelSession.tunnel, Tunnel.State.DOWN, null) } catch (_: Exception) {}
                        runOnUiThread {
                            connected = false
                            connectedAtMs = 0L
                            tunnelConfig = null
                            provisioningStatus = "管理员正在处理授权，请稍候"
                            if (showingSettings) renderSettings() else renderHome()
                        }
                    }
                    "suspended", "revoked", "disabled" -> {
                        try { backend.setState(TunnelSession.tunnel, Tunnel.State.DOWN, null) } catch (_: Exception) {}
                        runOnUiThread {
                            connected = false
                            connectedAtMs = 0L
                            tunnelConfig = null
                            provisioningStatus = "设备授权已停用，请联系管理员"
                            if (showingSettings) renderSettings() else renderHome()
                        }
                    }
                    else -> {
                        // Fail closed for any unrecognized authorization state.
                        try { backend.setState(TunnelSession.tunnel, Tunnel.State.DOWN, null) } catch (_: Exception) {}
                        runOnUiThread {
                            connected = false
                            connectedAtMs = 0L
                            tunnelConfig = null
                            provisioningStatus = "后台返回未知设备状态，已停止连接：$state"
                            if (showingSettings) renderSettings() else renderHome()
                        }
                    }
                }
            } catch (e: Exception) {
                val authRejected = e.message.orEmpty().contains("invalid_device_token") ||
                    e.message.orEmpty().contains("device_token_required")
                if (authRejected) {
                    try { backend.setState(TunnelSession.tunnel, Tunnel.State.DOWN, null) } catch (_: Exception) {}
                }
                runOnUiThread {
                    if (authRejected) {
                        connected = false
                        connectedAtMs = 0L
                        tunnelConfig = null
                        provisioningStatus = "设备授权凭证无效，已停止连接，请重新登记"
                    } else {
                        provisioningStatus = if (connected || tunnelConfig != null) {
                            "授权状态暂时无法核验，现有连接保持；恢复网络后将自动重试"
                        } else {
                            "自动获取配置失败：${e.message ?: "请检查网络和后台服务"}"
                        }
                    }
                    if (showingSettings) renderSettings() else renderHome()
                }
            } finally {
                provisioningInFlight = false
            }
        }.start()
    }

    @Deprecated("Use Activity Result APIs in a future UI update")
    override fun onActivityResult(requestCode: Int, resultCode: Int, data: Intent?) {
        super.onActivityResult(requestCode, resultCode, data)
        if (requestCode == REQUEST_VPN_PERMISSION && resultCode == RESULT_OK) {
            startTunnel()
        }
    }

    private fun toggleConnection() {
        if (connected) {
            disconnect()
            return
        }
        if (tunnelConfig == null) {
            Toast.makeText(this, "设备尚未获得连接授权", Toast.LENGTH_SHORT).show()
            renderSettings()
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
            Toast.makeText(this, "无法申请连接权限：${e.message ?: "未知错误"}", Toast.LENGTH_LONG).show()
        }
    }

    private fun startTunnel() {
        val config = tunnelConfig ?: return
        Thread {
            try {
                backend.setState(TunnelSession.tunnel, Tunnel.State.UP, config)
                runOnUiThread {
                    connected = true
                    if (connectedAtMs == 0L) connectedAtMs = System.currentTimeMillis()
                    renderHome()
                }
            } catch (e: Exception) {
                runOnUiThread {
                    connected = false
                    Toast.makeText(this, "连接失败：${e.message ?: "请检查设备配置"}", Toast.LENGTH_LONG).show()
                    renderHome()
                }
            }
        }.start()
    }

    private fun disconnect() {
        Thread {
            try {
                backend.setState(TunnelSession.tunnel, Tunnel.State.DOWN, null)
            } catch (_: Exception) {
                // The tunnel may already be down.
            }
            runOnUiThread {
                connected = false
                connectedAtMs = 0L
                renderHome()
            }
        }.start()
    }

    private fun refreshUi() {
        if (!::statusText.isInitialized) return
        statusText.text = if (connected) "已连接" else "尚未连接"
        statusText.setTextColor(if (connected) COLOR_PRIMARY else COLOR_TEXT)
        connectButton.text = if (connected) "断开连接" else "连接"
        connectButton.isEnabled = tunnelConfig != null || connected
        connectButton.alpha = if (connectButton.isEnabled) 1f else 0.55f
        updateConnectionDetails()
    }

    private fun updateConnectionDetails() {
        if (!::detailText.isInitialized) return
        val duration = if (connected && connectedAtMs > 0L) {
            val seconds = ((System.currentTimeMillis() - connectedAtMs) / 1000L).coerceAtLeast(0L)
            String.format(Locale.getDefault(), "%02d:%02d:%02d", seconds / 3600, (seconds % 3600) / 60, seconds % 60)
        } else "—"
        val authorization = when {
            tunnelConfig != null -> "已授权"
            provisioningStatus.contains("等待管理员批准") -> "待审批"
            provisioningStatus.contains("停用") -> "已停用"
            else -> "未就绪"
        }
        detailText.text = "设备指纹：${deviceFingerprint ?: "—"}\n连接节点：私人网络节点\n设备授权：$authorization\n连接时长：$duration"
    }

}
