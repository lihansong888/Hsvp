package com.hansong.hsvp

import android.content.Context
import com.wireguard.android.backend.GoBackend
import com.wireguard.android.backend.Tunnel
import java.util.concurrent.CopyOnWriteArraySet

/**
 * Keeps one GoBackend and one stable Tunnel identity for the lifetime of the app process.
 * Activity instances only observe state; they never own the WireGuard backend.
 */
internal object TunnelSession {
    private val lock = Any()
    @Volatile private var backendInstance: GoBackend? = null
    @Volatile private var stateListener: ((Tunnel.State) -> Unit)? = null

    val tunnel: Tunnel = object : Tunnel {
        override fun getName(): String = "hsvp-private-network"

        override fun onStateChange(newState: Tunnel.State) {
            stateListener?.invoke(newState)
        }
    }

    fun backend(context: Context): GoBackend {
        backendInstance?.let { return it }
        return synchronized(lock) {
            backendInstance ?: GoBackend(context.applicationContext).also {
                backendInstance = it
            }
        }
    }

    fun setStateListener(listener: ((Tunnel.State) -> Unit)?) {
        stateListener = listener
    }
}
