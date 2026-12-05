package com.hansong.hsvp

import android.security.keystore.KeyGenParameterSpec
import android.security.keystore.KeyProperties
import android.util.Base64
import com.wireguard.crypto.KeyPair
import java.security.KeyStore
import javax.crypto.Cipher
import javax.crypto.KeyGenerator
import javax.crypto.SecretKey
import javax.crypto.spec.GCMParameterSpec

/**
 * One WireGuard identity per app installation. The private key is encrypted
 * with an Android Keystore AES-GCM key and is never uploaded to the backend.
 */
class DeviceKeyStore(private val context: android.content.Context) {
    private val prefs = context.getSharedPreferences("device_identity", android.content.Context.MODE_PRIVATE)
    private val alias = "hsvp-device-identity-v1"

    data class Identity(val publicKey: String, val fingerprint: String)

    // Locked across instances: concurrent first launches must not create two identities.
    fun getOrCreate(): Identity = synchronized(DeviceKeyStore::class.java) { loadOrCreateIdentity() }

    private fun loadOrCreateIdentity(): Identity {
        val existing = prefs.getString("public_key", null)
        if (existing != null) {
            if (prefs.getString("private_ciphertext", null).isNullOrBlank() ||
                prefs.getString("private_iv", null).isNullOrBlank()) {
                throw IllegalStateException("设备密钥数据不完整，请重新安装应用并重新登记设备")
            }
            return Identity(existing, fingerprint(existing))
        }

        val pair = KeyPair()
        val privateBytes = pair.privateKey.toBase64().toByteArray(Charsets.UTF_8)
        val publicKey = pair.publicKey.toBase64()
        val encrypted = encrypt(privateBytes)

        try {
            val saved = prefs.edit()
                .putString("public_key", publicKey)
                .putString("private_ciphertext", Base64.encodeToString(encrypted.first, Base64.NO_WRAP))
                .putString("private_iv", Base64.encodeToString(encrypted.second, Base64.NO_WRAP))
                .commit()
            if (!saved) throw IllegalStateException("设备密钥保存失败")
        } finally {
            privateBytes.fill(0)
            encrypted.first.fill(0)
            encrypted.second.fill(0)
        }
        return Identity(publicKey, fingerprint(publicKey))
    }

    /**
     * Returns the local private key only for constructing this device's
     * WireGuard tunnel configuration. Callers must not persist or transmit it.
     */
    internal fun readPrivateKeyForTunnel(): String {
        val ciphertext = prefs.getString("private_ciphertext", null)
            ?: throw IllegalStateException("设备密钥尚未生成")
        val iv = prefs.getString("private_iv", null)
            ?: throw IllegalStateException("设备密钥数据不完整")
        val encryptedBytes = Base64.decode(ciphertext, Base64.NO_WRAP)
        val ivBytes = Base64.decode(iv, Base64.NO_WRAP)
        val cipher = Cipher.getInstance("AES/GCM/NoPadding")
        cipher.init(
            Cipher.DECRYPT_MODE,
            loadOrCreateKey(),
            GCMParameterSpec(128, ivBytes)
        )
        val plain = cipher.doFinal(encryptedBytes)
        return try {
            String(plain, Charsets.UTF_8)
        } finally {
            plain.fill(0)
            encryptedBytes.fill(0)
            ivBytes.fill(0)
        }
    }

    private fun encrypt(plain: ByteArray): Pair<ByteArray, ByteArray> {
        val cipher = Cipher.getInstance("AES/GCM/NoPadding")
        cipher.init(Cipher.ENCRYPT_MODE, loadOrCreateKey())
        return cipher.doFinal(plain) to cipher.iv
    }

    private fun loadOrCreateKey(): SecretKey {
        val keyStore = KeyStore.getInstance("AndroidKeyStore").apply { load(null) }
        return (keyStore.getKey(alias, null) as? SecretKey) ?: createKey()
    }

    private fun createKey(): SecretKey {
        val generator = KeyGenerator.getInstance(KeyProperties.KEY_ALGORITHM_AES, "AndroidKeyStore")
        generator.init(
            KeyGenParameterSpec.Builder(
                alias,
                KeyProperties.PURPOSE_ENCRYPT or KeyProperties.PURPOSE_DECRYPT
            )
                .setBlockModes(KeyProperties.BLOCK_MODE_GCM)
                .setEncryptionPaddings(KeyProperties.ENCRYPTION_PADDING_NONE)
                .setRandomizedEncryptionRequired(true)
                .build()
        )
        return generator.generateKey()
    }

    private fun fingerprint(publicKey: String): String {
        val digest = java.security.MessageDigest.getInstance("SHA-256")
            .digest(publicKey.toByteArray(Charsets.UTF_8))
        return digest.take(8).joinToString("") { "%02X".format(it) }
    }
}
