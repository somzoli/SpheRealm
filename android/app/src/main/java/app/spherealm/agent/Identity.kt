package app.spherealm.agent

import android.content.Context
import android.security.keystore.KeyProperties
import android.security.keystore.KeyProtection
import java.security.KeyStore
import javax.crypto.Mac
import javax.crypto.SecretKey
import javax.crypto.spec.SecretKeySpec

/** Which panel the device belongs to. The secret is in the keystore of Android, which does not give it back. */
class Identity(context: Context) {
    private val store = context.getSharedPreferences("identity", Context.MODE_PRIVATE)
    private val keys = KeyStore.getInstance("AndroidKeyStore").apply { load(null) }

    val server: String? get() = store.getString("server", null)
    val agent: String? get() = store.getString("agent", null)
    val name: String? get() = store.getString("name", null)
    val exists: Boolean get() = server != null && agent != null && keys.containsAlias(KEY)

    fun save(server: String, agent: String, secret: String, name: String) {
        clear()
        keys.setEntry(
            KEY,
            KeyStore.SecretKeyEntry(SecretKeySpec(secret.toByteArray(), "HmacSHA256")),
            KeyProtection.Builder(KeyProperties.PURPOSE_SIGN).build(),
        )
        store.edit().putString("server", server).putString("agent", agent).putString("name", name).commit()
    }

    fun clear() {
        store.edit().clear().commit()
        keys.deleteEntry(KEY)
    }

    fun sign(data: ByteArray): ByteArray = Mac.getInstance("HmacSHA256").run {
        init(keys.getKey(KEY, null) as SecretKey)
        doFinal(data)
    }

    private companion object {
        const val KEY = "agent"
    }
}
