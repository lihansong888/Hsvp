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
 * Creates one WireGuard identity per installation and encrypts the private key
 * with an Android Keystore AES-GCM key. Private key material is never exported.
 */
class DeviceKeyStore(private val context: android.content.Context) {
    private val prefs = context.getSharedPreferences("device_identity", android.content.Context.MODE_PRIVATE)
    private val alias = "hsvp-device-identity-v1"

    data class Identity(val publicKey: String, val fingerprint: String)

    fun getOrCreate(): Identity {
        val existing = prefs.getString("public_key", null)
        if (existing != null) return Identity(existing, fingerprint(existing))

        val pair = KeyPair()
        val privateBytes = pair.privateKey.toBase64().toByteArray(Charsets.UTF_8)
        val publicKey = pair.publicKey.toBase64()
        val encrypted = encrypt(privateBytes)

        prefs.edit()
            .putString("public_key", publicKey)
            .putString("private_ciphertext", Base64.encodeToString(encrypted.first, Base64.NO_WRAP))
            .putString("private_iv", Base64.encodeToString(encrypted.second, Base64.NO_WRAP))
            .apply()

        privateBytes.fill(0)
        return Identity(publicKey, fingerprint(publicKey))
    }

    private fun encrypt(plain: ByteArray): Pair<ByteArray, ByteArray> {
        val keyStore = KeyStore.getInstance("AndroidKeyStore").apply { load(null) }
        val key = (keyStore.getKey(alias, null) as? SecretKey) ?: createKey()
        val cipher = Cipher.getInstance("AES/GCM/NoPadding")
        cipher.init(Cipher.ENCRYPT_MODE, key)
        val encrypted = cipher.doFinal(plain)
        return encrypted to cipher.iv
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
