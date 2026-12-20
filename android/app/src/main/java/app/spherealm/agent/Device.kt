package app.spherealm.agent

import android.annotation.SuppressLint
import android.app.ActivityManager
import android.app.KeyguardManager
import android.content.Context
import android.content.Intent
import android.content.IntentFilter
import android.net.ConnectivityManager
import android.net.NetworkCapabilities
import android.os.BatteryManager
import android.os.Build
import android.os.Environment
import android.os.StatFs
import android.os.SystemClock
import android.provider.Settings
import org.json.JSONArray
import org.json.JSONObject

/** What the panel gets to know about the device. The app says so on its screen: change both. */
class Device(private val context: Context) {
    val name: String
        @SuppressLint("HardwareIds") // the id is different for every app, and stays after installing it again
        get() = deviceName(
            Settings.Global.getString(context.contentResolver, Settings.Global.DEVICE_NAME) ?: Build.MODEL,
            Settings.Secure.getString(context.contentResolver, Settings.Secure.ANDROID_ID) ?: "0",
        )

    fun info(): JSONObject {
        val memory = ActivityManager.MemoryInfo().also { context.getSystemService(ActivityManager::class.java).getMemoryInfo(it) }
        val storage = StatFs(Environment.getDataDirectory().path)
        return JSONObject()
            .put("hostname", name).put("manufacturer", Build.MANUFACTURER).put("model", Build.MODEL)
            .put("os", system()).put("security_patch", Build.VERSION.SECURITY_PATCH).put("arch", Build.SUPPORTED_ABIS.first())
            .put("cpus", Runtime.getRuntime().availableProcessors())
            .put("memory_total", memory.totalMem).put("memory_used", memory.totalMem - memory.availMem)
            .put("disks", JSONArray().put(JSONObject().put("path", "Storage").put("total", storage.totalBytes).put("used", storage.totalBytes - storage.availableBytes)))
            .put("uptime", SystemClock.elapsedRealtime() / 1000)
            .put("battery", battery()).put("network", network()).put("addresses", JSONArray(addresses()))
            .put("secure_lock", context.getSystemService(KeyguardManager::class.java).isDeviceSecure)
            .put("agent", BuildConfig.VERSION_NAME)
    }

    private fun battery(): JSONObject {
        val state = context.registerReceiver(null, IntentFilter(Intent.ACTION_BATTERY_CHANGED))
        val level = state?.getIntExtra(BatteryManager.EXTRA_LEVEL, -1) ?: -1
        val scale = state?.getIntExtra(BatteryManager.EXTRA_SCALE, -1) ?: -1
        return JSONObject()
            .put("level", if (level >= 0 && scale > 0) level * 100 / scale else JSONObject.NULL)
            .put("charging", (state?.getIntExtra(BatteryManager.EXTRA_PLUGGED, 0) ?: 0) != 0)
    }

    private val connectivity get() = context.getSystemService(ConnectivityManager::class.java)

    private fun network(): String {
        val about = connectivity.getNetworkCapabilities(connectivity.activeNetwork) ?: return "None"
        val kind = when {
            about.hasTransport(NetworkCapabilities.TRANSPORT_WIFI) -> "Wi-Fi"
            about.hasTransport(NetworkCapabilities.TRANSPORT_CELLULAR) -> "Mobile"
            about.hasTransport(NetworkCapabilities.TRANSPORT_ETHERNET) -> "Ethernet"
            else -> "Other"
        }
        return if (about.hasTransport(NetworkCapabilities.TRANSPORT_VPN)) "$kind, VPN" else kind
    }

    private fun addresses(): List<String> = connectivity.getLinkProperties(connectivity.activeNetwork)?.linkAddresses.orEmpty()
        .map { it.address }.filterNot { it.isLinkLocalAddress || it.isLoopbackAddress }.mapNotNull { it.hostAddress }

    companion object {
        fun system() = "Android ${Build.VERSION.RELEASE}"
    }
}
