package com.hansong.hsvp

import android.content.Context
import android.security.keystore.KeyGenParameterSpec
import android.security.keystore.KeyProperties
import android.util.Base64
import java.security.KeyStore
import javax.crypto.Cipher
import javax.crypto.KeyGenerator
import javax.crypto.SecretKey
import javax.crypto.spec.GCMParameterSpec

/** Stores the revocable backend device token encrypted by Android Keystore. */
internal class ProvisioningTokenStore(context: Context) {
    private val prefs = context.getSharedPreferences("hsvp_provisioning", Context.MODE_PRIVATE)
    private val alias = "hsvp-provisioning-token-v1"

    fun save(token: String, deviceId: String) {
        require(token.isNotBlank())
        val cipher = Cipher.getInstance("AES/GCM/NoPadding")
        cipher.init(Cipher.ENCRYPT_MODE, key())
        val plaintext = token.toByteArray(Charsets.UTF_8)
        val encrypted = cipher.doFinal(plaintext)
        try {
            val saved = prefs.edit()
                .putString("token_ciphertext", Base64.encodeToString(encrypted, Base64.NO_WRAP))
                .putString("token_iv", Base64.encodeToString(cipher.iv, Base64.NO_WRAP))
                .putString("device_id", deviceId)
                .commit()
            if (!saved) throw IllegalStateException("设备授权凭证保存失败")
        } finally {
            plaintext.fill(0)
            encrypted.fill(0)
        }
    }

    fun read(): String? {
        val ciphertext = prefs.getString("token_ciphertext", null) ?: return null
        val iv = prefs.getString("token_iv", null) ?: return null
        val encrypted = Base64.decode(ciphertext, Base64.NO_WRAP)
        val ivBytes = Base64.decode(iv, Base64.NO_WRAP)
        val cipher = Cipher.getInstance("AES/GCM/NoPadding")
        cipher.init(Cipher.DECRYPT_MODE, key(), GCMParameterSpec(128, ivBytes))
        val plain = cipher.doFinal(encrypted)
        return try {
            String(plain, Charsets.UTF_8)
        } finally {
            plain.fill(0)
            encrypted.fill(0)
            ivBytes.fill(0)
        }
    }

    fun readDeviceId(): String? = prefs.getString("device_id", null)

    fun clear() {
        prefs.edit().clear().apply()
    }

    private fun key(): SecretKey {
        val store = KeyStore.getInstance("AndroidKeyStore").apply { load(null) }
        (store.getKey(alias, null) as? SecretKey)?.let { return it }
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
}
