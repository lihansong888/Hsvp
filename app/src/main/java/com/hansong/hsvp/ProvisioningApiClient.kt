package com.hansong.hsvp

import org.json.JSONArray
import org.json.JSONObject
import java.net.HttpURLConnection
import java.net.Proxy
import java.net.URL

/**
 * HTTPS client for the owner-operated provisioning API.
 * All methods are blocking and must be called from a worker thread.
 */
internal class ProvisioningApiClient(baseUrl: String) {
    private val base = baseUrl.trim().trimEnd('/').also {
        require(it.startsWith("https://")) { "管理后台地址必须使用 HTTPS" }
    }

    data class Enrollment(
        val deviceId: String,
        val status: String,
        val deviceToken: String
    )

    data class DeviceStatus(val deviceId: String, val status: String)

    fun enroll(
        publicKey: String,
        fingerprint: String,
        displayName: String,
        deviceHint: String
    ): Enrollment {
        val request = JSONObject()
            .put("public_key", publicKey)
            .put("device_fingerprint", fingerprint)
            .put("display_name", displayName)
            .put("device_hint", deviceHint)
            .put("platform", "android")
        val response = request("POST", "/device-enrollments", null, request)
        return Enrollment(
            response.getString("device_id"),
            response.getString("status"),
            response.getString("device_token")
        )
    }

    fun getStatus(deviceId: String, deviceToken: String): DeviceStatus {
        val response = request(
            "GET",
            "/device-enrollments/${deviceId}",
            deviceToken,
            null
        )
        return DeviceStatus(response.getString("device_id"), response.getString("status"))
    }

    fun getProvisioning(deviceToken: String): DeviceTunnelProvisioning {
        val response = request("GET", "/devices/me/config", deviceToken, null)
        val iface = response.getJSONObject("interface")
        val peer = response.getJSONObject("peer")
        val preSharedKey = peer.opt("preshared_key").let {
            if (it == null || it === JSONObject.NULL) null else it.toString()
        }
        return DeviceTunnelProvisioning(
            interfaceAddress = iface.getString("address"),
            dnsServers = iface.optJSONArray("dns").toStringList(),
            serverPublicKey = peer.getString("public_key"),
            endpoint = peer.getString("endpoint"),
            allowedIps = peer.getJSONArray("allowed_ips").toStringList(),
            persistentKeepalive = peer.optInt("persistent_keepalive", 25),
            preSharedKey = preSharedKey
        )
    }

    private fun request(
        method: String,
        path: String,
        token: String?,
        payload: JSONObject?
    ): JSONObject {
        // Connect directly: ignore system HTTP proxies and never follow redirects,
        // so the device token only goes to the configured backend.
        val connection = (URL(base + path).openConnection(Proxy.NO_PROXY) as HttpURLConnection).apply {
            instanceFollowRedirects = false
            requestMethod = method
            connectTimeout = 12_000
            readTimeout = 12_000
            setRequestProperty("Accept", "application/json")
            if (token != null) setRequestProperty("Authorization", "Bearer $token")
            if (payload != null) {
                doOutput = true
                setRequestProperty("Content-Type", "application/json; charset=utf-8")
            }
        }
        try {
            if (payload != null) {
                connection.outputStream.use {
                    it.write(payload.toString().toByteArray(Charsets.UTF_8))
                }
            }
            val status = connection.responseCode
            val stream = if (status in 200..299) connection.inputStream else connection.errorStream
            val text = stream?.bufferedReader(Charsets.UTF_8)?.use { it.readText() }.orEmpty()
            val json = if (text.isBlank()) JSONObject() else JSONObject(text)
            if (status !in 200..299) {
                val reason = json.optString("error", "http_$status")
                throw IllegalStateException("后台请求失败：$reason")
            }
            return json
        } finally {
            connection.disconnect()
        }
    }

    private fun JSONArray?.toStringList(): List<String> {
        if (this == null) return emptyList()
        return buildList(length()) {
            for (i in 0 until length()) add(getString(i))
        }
    }
}
