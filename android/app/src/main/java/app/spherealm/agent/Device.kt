package app.spherealm.agent

import android.annotation.SuppressLint
import android.app.ActivityManager
import android.app.KeyguardManager
import android.app.admin.DevicePolicyManager
import android.content.Context
import android.content.Intent
import android.content.IntentFilter
import android.content.pm.ApplicationInfo
import android.content.pm.PackageInfo
import android.content.pm.PackageManager
import android.content.res.Configuration
import android.hardware.camera2.CameraManager
import android.hardware.display.DisplayManager
import android.net.ConnectivityManager
import android.net.NetworkCapabilities
import android.net.wifi.WifiInfo
import android.os.BatteryManager
import android.os.Build
import android.os.Environment
import android.os.PowerManager
import android.os.StatFs
import android.os.SystemClock
import android.provider.Settings
import android.telephony.TelephonyManager
import android.util.Log
import android.view.Display
import org.json.JSONArray
import org.json.JSONObject
import java.io.File
import java.util.Locale
import java.util.TimeZone
import java.util.concurrent.Callable
import java.util.concurrent.ConcurrentHashMap
import java.util.concurrent.Executors

/** What the panel gets to know about the device. The app says so on its screen (what_it_does): change both. */
class Device(private val context: Context) {
    val name: String
        @SuppressLint("HardwareIds") // the id is different for every app, and stays after installing it again
        get() = deviceName(
            Settings.Global.getString(context.contentResolver, Settings.Global.DEVICE_NAME) ?: Build.MODEL,
            Settings.Secure.getString(context.contentResolver, Settings.Secure.ANDROID_ID) ?: "0",
        )

    fun info(): JSONObject {
        val memory = ActivityManager.MemoryInfo().also { context.getSystemService(ActivityManager::class.java).getMemoryInfo(it) }
        return JSONObject()
            .put("hostname", name).put("manufacturer", Build.MANUFACTURER).put("model", Build.MODEL)
            .put("os", system()).put("security_patch", Build.VERSION.SECURITY_PATCH).put("arch", Build.SUPPORTED_ABIS.first())
            .put("cpus", Runtime.getRuntime().availableProcessors())
            .put("memory_total", memory.totalMem).put("memory_used", memory.totalMem - memory.availMem).put("memory_low", memory.lowMemory)
            .put("disks", disks())
            .put("uptime", SystemClock.elapsedRealtime() / 1000)
            .put("battery", battery()).put("network", network()).put("addresses", JSONArray(addresses()))
            .put("secure_lock", context.getSystemService(KeyguardManager::class.java).isDeviceSecure)
            .put("agent", BuildConfig.VERSION_NAME)
            // Makers change Android, so a part that fails is left out and the others stay.
            .part("hardware", ::hardware).part("software", ::software).part("display", ::display)
            .part("connection", ::connection).part("sim", ::sim).part("security", ::security)
    }

    private fun JSONObject.part(name: String, read: () -> JSONObject?): JSONObject {
        try {
            read()?.let { put(name, it) }
        } catch (error: Exception) {
            Log.w("SpheRealm", "$name: ${error.message}")
        }
        return this
    }

    // -------------------------------------------------------------------- Hardware

    private fun hardware() = JSONObject()
        .put("brand", Build.BRAND).put("device", Build.DEVICE).put("board", Build.BOARD)
        .put("chip", if (Build.VERSION.SDK_INT >= 31) listOf(Build.SOC_MANUFACTURER, Build.SOC_MODEL).filter { it != Build.UNKNOWN }.joinToString(" ") else Build.HARDWARE)
        .put("abis", JSONArray(Build.SUPPORTED_ABIS))
        .put("cameras", context.getSystemService(CameraManager::class.java)?.cameraIdList?.size ?: 0)
        .put("features", JSONArray(FEATURES.filter { (feature, _) -> context.packageManager.hasSystemFeature(feature) }.map { it.second }))

    private fun display(): JSONObject? {
        val screen = context.getSystemService(DisplayManager::class.java).getDisplay(Display.DEFAULT_DISPLAY) ?: return null
        val mode = screen.mode
        return JSONObject()
            .put("width", mode.physicalWidth).put("height", mode.physicalHeight).put("rate", Math.round(mode.refreshRate))
            .put("density", context.resources.configuration.densityDpi)
            .put("dark", context.resources.configuration.uiMode and Configuration.UI_MODE_NIGHT_MASK == Configuration.UI_MODE_NIGHT_YES)
    }

    private fun disks(): JSONArray {
        val places = mutableListOf("Storage" to Environment.getDataDirectory())
        context.getExternalFilesDirs(null).drop(1).filterNotNull().filter { Environment.isExternalStorageRemovable(it) }
            .forEachIndexed { index, card -> places += (if (index == 0) "SD card" else "SD card ${index + 1}") to card }
        return JSONArray(places.mapNotNull { (label, path) ->
            runCatching {
                val space = StatFs(path.path)
                JSONObject().put("path", label).put("total", space.totalBytes).put("used", space.totalBytes - space.availableBytes)
            }.getOrNull()
        })
    }

    private fun battery(): JSONObject {
        val state = context.registerReceiver(null, IntentFilter(Intent.ACTION_BATTERY_CHANGED))
        fun value(name: String) = state?.getIntExtra(name, -1)?.takeIf { it >= 0 }
        val (level, scale) = value(BatteryManager.EXTRA_LEVEL) to value(BatteryManager.EXTRA_SCALE)
        val plugged = value(BatteryManager.EXTRA_PLUGGED) ?: 0
        return JSONObject()
            .put("level", if (level != null && scale != null && scale > 0) level * 100 / scale else JSONObject.NULL)
            .put("charging", plugged != 0)
            .put("source", mapOf(BatteryManager.BATTERY_PLUGGED_AC to "Charger", BatteryManager.BATTERY_PLUGGED_USB to "USB", BatteryManager.BATTERY_PLUGGED_WIRELESS to "Wireless")[plugged])
            .put("health", when (value(BatteryManager.EXTRA_HEALTH)) {
                BatteryManager.BATTERY_HEALTH_GOOD -> "Good"
                BatteryManager.BATTERY_HEALTH_OVERHEAT -> "Too hot"
                BatteryManager.BATTERY_HEALTH_COLD -> "Too cold"
                BatteryManager.BATTERY_HEALTH_DEAD -> "Dead"
                BatteryManager.BATTERY_HEALTH_OVER_VOLTAGE, BatteryManager.BATTERY_HEALTH_UNSPECIFIED_FAILURE -> "Faulty"
                else -> null
            })
            .put("temperature", value(BatteryManager.EXTRA_TEMPERATURE)?.let { it / 10.0 })
            .put("voltage", value(BatteryManager.EXTRA_VOLTAGE)?.let { it / 1000.0 })
            .put("technology", state?.getStringExtra(BatteryManager.EXTRA_TECHNOLOGY)?.ifEmpty { null })
            .put("cycles", if (Build.VERSION.SDK_INT >= 34) value(BatteryManager.EXTRA_CYCLE_COUNT)?.takeIf { it > 0 } else null)
            .put("saver", context.getSystemService(PowerManager::class.java).isPowerSaveMode)
    }

    // -------------------------------------------------------------------- Software

    private fun software() = JSONObject()
        .put("sdk", Build.VERSION.SDK_INT).put("build", Build.DISPLAY).put("built", Build.TIME)
        .put("kernel", System.getProperty("os.version")).put("bootloader", Build.BOOTLOADER.takeIf { it != Build.UNKNOWN })
        .put("baseband", Build.getRadioVersion()?.ifEmpty { null })
        .put("language", Locale.getDefault().toLanguageTag()).put("timezone", TimeZone.getDefault().id)

    private fun security(): JSONObject {
        val policy = context.getSystemService(DevicePolicyManager::class.java)
        fun on(setting: String) = Settings.Global.getInt(context.contentResolver, setting, 0) == 1
        return JSONObject()
            .put("encrypted", when (policy.storageEncryptionStatus) {
                DevicePolicyManager.ENCRYPTION_STATUS_ACTIVE, DevicePolicyManager.ENCRYPTION_STATUS_ACTIVE_PER_USER,
                DevicePolicyManager.ENCRYPTION_STATUS_ACTIVE_DEFAULT_KEY -> true
                DevicePolicyManager.ENCRYPTION_STATUS_UNSUPPORTED -> null
                else -> false
            })
            .put("developer", on(Settings.Global.DEVELOPMENT_SETTINGS_ENABLED)).put("adb", on(Settings.Global.ADB_ENABLED))
            // Only signs: a phone that hides it is not noticed.
            .put("rooted", Build.TAGS?.contains("test-keys") == true || SU.any { File(it).exists() })
            .put("background", context.getSystemService(PowerManager::class.java).isIgnoringBatteryOptimizations(context.packageName))
    }

    private class Label(val updated: Long, val language: String, val text: String)

    /** Android opens the file of an app to read its name, which is slow, so the names are kept until the app changes. */
    private val labels = ConcurrentHashMap<String, Label>()

    /** The installed apps. Android itself brings hundreds, they are marked. Takes long at first: not for the thread of the connection. */
    fun apps(): JSONArray {
        val packages = context.packageManager.getInstalledPackages(0)
        labels.keys.retainAll(packages.map { it.packageName }.toSet())
        val threads = Executors.newFixedThreadPool(Runtime.getRuntime().availableProcessors().coerceIn(2, 8))
        try {
            return JSONArray(threads.invokeAll(packages.map { Callable { app(it) } }).mapNotNull { it.get() })
        } finally {
            threads.shutdown()
        }
    }

    private fun app(item: PackageInfo): JSONObject? {
        val app = item.applicationInfo ?: return null
        return JSONObject()
            .put("name", label(item, app)).put("package", item.packageName).put("version", item.versionName)
            .put("system", app.flags and ApplicationInfo.FLAG_SYSTEM != 0).put("enabled", app.enabled)
            .put("installed", item.firstInstallTime).put("updated", item.lastUpdateTime)
            .put("size", File(app.sourceDir).length()).put("target", app.targetSdkVersion)
            .put("source", source(item.packageName))
    }

    private fun label(item: PackageInfo, app: ApplicationInfo): String {
        val language = context.resources.configuration.locales.toLanguageTags()
        labels[item.packageName]?.takeIf { it.updated == item.lastUpdateTime && it.language == language }?.let { return it.text }
        return app.loadLabel(context.packageManager).toString().also { labels[item.packageName] = Label(item.lastUpdateTime, language, it) }
    }

    private fun source(name: String): String? = try {
        @Suppress("DEPRECATION")
        if (Build.VERSION.SDK_INT >= 30) context.packageManager.getInstallSourceInfo(name).installingPackageName else context.packageManager.getInstallerPackageName(name)
    } catch (_: PackageManager.NameNotFoundException) {
        null // removed meanwhile
    }

    // --------------------------------------------------------------------- Network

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

    /** The name of the Wi-Fi is missing: Android treats it as the location of the user. */
    private fun connection(): JSONObject? {
        val about = connectivity.getNetworkCapabilities(connectivity.activeNetwork) ?: return null
        val link = connectivity.getLinkProperties(connectivity.activeNetwork)
        val wifi = if (Build.VERSION.SDK_INT >= 29) about.transportInfo as? WifiInfo else null
        return JSONObject()
            .put("metered", !about.hasCapability(NetworkCapabilities.NET_CAPABILITY_NOT_METERED))
            .put("internet", about.hasCapability(NetworkCapabilities.NET_CAPABILITY_VALIDATED))
            .put("vpn", about.hasTransport(NetworkCapabilities.TRANSPORT_VPN))
            .put("interface", link?.interfaceName)
            .put("gateway", link?.routes?.firstOrNull { it.isDefaultRoute }?.gateway?.hostAddress)
            .put("dns", JSONArray(link?.dnsServers.orEmpty().mapNotNull { it.hostAddress }))
            .put("private_dns", if (Build.VERSION.SDK_INT >= 28) link?.privateDnsServerName else null)
            .put("speed", wifi?.linkSpeed?.takeIf { it > 0 }).put("frequency", wifi?.frequency?.takeIf { it > 0 })
            .put("signal", wifi?.rssi?.takeIf { it in -126..-1 })
    }

    private fun sim(): JSONObject? {
        if (!context.packageManager.hasSystemFeature(PackageManager.FEATURE_TELEPHONY)) return null
        val phone = context.getSystemService(TelephonyManager::class.java) ?: return null
        return JSONObject()
            .put("ready", phone.simState == TelephonyManager.SIM_STATE_READY)
            .put("operator", phone.simOperatorName?.ifEmpty { null }).put("network", phone.networkOperatorName?.ifEmpty { null })
            .put("country", phone.networkCountryIso?.ifEmpty { null }?.uppercase()).put("roaming", phone.isNetworkRoaming)
    }

    companion object {
        fun system() = "Android ${Build.VERSION.RELEASE}"

        private val FEATURES = listOf(
            PackageManager.FEATURE_TELEPHONY to "Phone", PackageManager.FEATURE_NFC to "NFC", PackageManager.FEATURE_BLUETOOTH to "Bluetooth",
            PackageManager.FEATURE_FINGERPRINT to "Fingerprint", "android.hardware.biometrics.face" to "Face unlock",
            PackageManager.FEATURE_LOCATION_GPS to "GPS", "android.hardware.telephony.euicc" to "eSIM", "android.hardware.uwb" to "UWB",
        )
        private val SU = listOf("/system/bin/su", "/system/xbin/su", "/sbin/su", "/su/bin/su", "/system/app/Superuser.apk")
    }
}
