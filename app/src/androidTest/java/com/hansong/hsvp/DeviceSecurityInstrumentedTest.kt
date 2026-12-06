package com.hansong.hsvp

import android.content.Context
import android.util.Base64
import androidx.test.core.app.ActivityScenario
import androidx.test.ext.junit.runners.AndroidJUnit4
import androidx.test.platform.app.InstrumentationRegistry
import com.wireguard.crypto.KeyPair
import java.security.SecureRandom
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNotEquals
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import org.junit.runner.RunWith

@RunWith(AndroidJUnit4::class)
class DeviceSecurityInstrumentedTest {
    private val context: Context
        get() = InstrumentationRegistry.getInstrumentation().targetContext

    @Test
    fun deviceIdentitySurvivesStoreRecreationAndPrivateKeyIsEncrypted() {
        context.getSharedPreferences("device_identity", Context.MODE_PRIVATE)
            .edit().clear().commit()

        val firstStore = DeviceKeyStore(context)
        val firstIdentity = firstStore.getOrCreate()
        val privateKey = firstStore.readPrivateKeyForTunnel()

        val secondStore = DeviceKeyStore(context)
        val secondIdentity = secondStore.getOrCreate()
        val prefs = context.getSharedPreferences("device_identity", Context.MODE_PRIVATE)

        assertEquals(firstIdentity.publicKey, secondIdentity.publicKey)
        assertEquals(firstIdentity.fingerprint, secondIdentity.fingerprint)
        assertEquals(privateKey, secondStore.readPrivateKeyForTunnel())
        assertNotNull(prefs.getString("private_ciphertext", null))
        assertNotNull(prefs.getString("private_iv", null))
        assertNotEquals(privateKey, prefs.getString("private_ciphertext", null))
        assertNull(prefs.getString("private_key", null))
    }

    @Test
    fun provisioningTokenIsEncryptedAndSurvivesStoreRecreation() {
        val prefs = context.getSharedPreferences("hsvp_provisioning", Context.MODE_PRIVATE)
        prefs.edit().clear().commit()

        val token = "test-device-token-instrumentation"
        val deviceId = "device-instrumentation-test"
        ProvisioningTokenStore(context).save(token, deviceId)

        val restored = ProvisioningTokenStore(context)
        assertEquals(token, restored.read())
        assertEquals(deviceId, restored.readDeviceId())
        assertNotNull(prefs.getString("token_ciphertext", null))
        assertNotEquals(token, prefs.getString("token_ciphertext", null))

        restored.clear()
        assertNull(restored.read())
        assertNull(restored.readDeviceId())
    }

    @Test
    fun deviceHeldPrivateKeyBuildsAValidWireGuardConfig() {
        val store = DeviceKeyStore(context)
        store.getOrCreate()
        val serverKeyPair = KeyPair()
        val pskBytes = ByteArray(32).also { SecureRandom().nextBytes(it) }
        val psk = Base64.encodeToString(pskBytes, Base64.NO_WRAP)

        val config = DeviceTunnelConfig(store).build(
            DeviceTunnelProvisioning(
                interfaceAddress = "10.8.0.2/32",
                dnsServers = listOf("1.1.1.1"),
                serverPublicKey = serverKeyPair.publicKey.toBase64(),
                endpoint = "127.0.0.1:51820",
                allowedIps = listOf("10.8.0.1/32"),
                persistentKeepalive = 25,
                preSharedKey = psk
            )
        )

        assertNotNull(config)
        assertTrue(config.`interface`.excludedApplications.contains(context.packageName))
        pskBytes.fill(0)
    }
    @Test
    fun mainActivityLaunchesIntoSimpleHomeOnceTheOwnerIsNamed() {
        context.getSharedPreferences(MainActivity.USER_PREFS, Context.MODE_PRIVATE)
            .edit().putString(MainActivity.KEY_OWNER_NAME, "test owner").commit()
        val scenario = ActivityScenario.launch(MainActivity::class.java)
        try {
            scenario.onActivity { activity ->
                val content = activity.findViewById<android.view.ViewGroup>(android.R.id.content)
                assertNotNull(content)
                assertEquals(1, content.childCount)
                val root = content.getChildAt(0)
                assertNotNull(root)
                assertTrue(containsText(root, "HS飞速"))
                assertTrue(containsText(root, "连接状态"))
            }
        } finally {
            scenario.close()
        }
    }

    private fun containsText(view: android.view.View, expected: String): Boolean {
        if (view is android.widget.TextView && view.text.toString().contains(expected)) return true
        if (view is android.view.ViewGroup) {
            for (index in 0 until view.childCount) {
                if (containsText(view.getChildAt(index), expected)) return true
            }
        }
        return false
    }

}
