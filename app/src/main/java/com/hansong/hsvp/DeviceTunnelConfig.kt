package com.hansong.hsvp

import com.wireguard.config.Config
import java.io.ByteArrayInputStream

/**
 * Public provisioning parameters returned by the owner's management backend.
 * The backend must never include a device private key in this payload.
 */
data class DeviceTunnelProvisioning(
    val interfaceAddress: String,
    val dnsServers: List<String> = emptyList(),
    val serverPublicKey: String,
    val endpoint: String,
    val allowedIps: List<String>,
    val persistentKeepalive: Int = 25,
    val preSharedKey: String? = null
)

/**
 * Builds a WireGuard config using this installation's locally-held private key.
 * Only administrator-approved endpoint and private-network routes are accepted.
 */
internal class DeviceTunnelConfig(private val keyStore: DeviceKeyStore) {
    fun build(provisioning: DeviceTunnelProvisioning): Config {
        require(isSingleLine(provisioning.interfaceAddress)) { "无效的设备隧道地址" }
        require(isSingleLine(provisioning.serverPublicKey)) { "无效的服务器公钥" }
        require(isSingleLine(provisioning.endpoint) && provisioning.endpoint.contains(":")) {
            "无效的服务器连接地址"
        }
        require(provisioning.allowedIps.isNotEmpty()) { "缺少管理员分配的访问网段" }
        require(provisioning.allowedIps.all(::isSingleLine)) { "访问网段格式无效" }
        require(provisioning.dnsServers.all(::isSingleLine)) { "DNS 地址格式无效" }
        require(provisioning.persistentKeepalive in 0..65535) { "Keepalive 参数无效" }
        provisioning.preSharedKey?.let {
            require(isSingleLine(it) && it.matches(Regex("^[A-Za-z0-9+/]{43}=$"))) {
                "无效的预共享密钥"
            }
        }

        val privateKey = keyStore.readPrivateKeyForTunnel()
        val configText = buildString {
            appendLine("[Interface]")
            appendLine("PrivateKey = $privateKey")
            appendLine("Address = ${provisioning.interfaceAddress}")
            // Authorization checks must reach the backend even after the server
            // has disabled this peer, so this app stays outside its own tunnel.
            appendLine("ExcludedApplications = ${BuildConfig.APPLICATION_ID}")
            if (provisioning.dnsServers.isNotEmpty()) {
                appendLine("DNS = ${provisioning.dnsServers.joinToString(", ")}")
            }
            appendLine()
            appendLine("[Peer]")
            appendLine("PublicKey = ${provisioning.serverPublicKey}")
            provisioning.preSharedKey?.let { appendLine("PresharedKey = $it") }
            appendLine("Endpoint = ${provisioning.endpoint}")
            appendLine("AllowedIPs = ${provisioning.allowedIps.joinToString(", ")}")
            if (provisioning.persistentKeepalive > 0) {
                appendLine("PersistentKeepalive = ${provisioning.persistentKeepalive}")
            }
        }
        return Config.parse(ByteArrayInputStream(configText.toByteArray(Charsets.UTF_8)))
    }

    private fun isSingleLine(value: String): Boolean =
        value.isNotBlank() && !value.contains('\n') && !value.contains('\r')
}
