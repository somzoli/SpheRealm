package app.spherealm.agent

import android.accessibilityservice.AccessibilityService
import android.accessibilityservice.GestureDescription
import android.content.Context
import android.content.Intent
import android.graphics.Path
import android.hardware.display.DisplayManager
import android.os.Build
import android.os.Bundle
import android.os.SystemClock
import android.provider.Settings
import android.util.DisplayMetrics
import android.view.Display
import android.view.accessibility.AccessibilityEvent
import android.view.accessibility.AccessibilityNodeInfo
import org.json.JSONArray
import org.json.JSONObject

/**
 * Touches the screen, presses Back and Home, and types. Android only allows that to a service the
 * user turns on in the settings of accessibility, and it only acts while the user shows the screen
 * to an administrator who was allowed to control it (see ScreenShare). It reads nothing by itself.
 */
class ControlService : AccessibilityService() {
    private var last: Written? = null // the last text that was written into a field

    override fun onServiceConnected() {
        running = this
    }

    override fun onUnbind(intent: Intent?): Boolean {
        running = null
        return super.onUnbind(intent)
    }

    override fun onDestroy() {
        running = null
        super.onDestroy()
    }

    override fun onAccessibilityEvent(event: AccessibilityEvent?) = Unit

    override fun onInterrupt() = Unit

    /** An event of the browser, with places from 0 to 1. */
    fun handle(event: JSONObject) {
        when (event.optString("t")) {
            "swipe" -> event.optJSONArray("points")?.let(::swipe)
            "wheel" -> scroll(event.optDouble("x", 0.5), event.optDouble("y", 0.5), event.optInt("dy").coerceIn(-10, 10))
            "action" -> ACTIONS[event.optString("name")]?.let(::performGlobalAction)
            "type" -> event.optString("text").take(1000).let { typed -> edit { text, start, end -> insert(text, start, end, typed) } }
            "key" -> key(event.optString("key"))
        }
    }

    // ------------------------------------------------------------------- Touch

    private fun size(): Pair<Int, Int> {
        val metrics = DisplayMetrics()
        @Suppress("DEPRECATION") // the new way needs a window, which a service does not have
        getSystemService(DisplayManager::class.java).getDisplay(Display.DEFAULT_DISPLAY).getRealMetrics(metrics)
        return metrics.widthPixels to metrics.heightPixels
    }

    /** [[x, y, milliseconds since the start], ...] from the touch of the finger to its end. */
    private fun swipe(points: JSONArray) {
        if (points.length() == 0) return
        val (width, height) = size()
        val path = Path()
        var duration = 1L
        for (index in 0 until minOf(points.length(), 500)) {
            val point = points.getJSONArray(index)
            val x = (point.getDouble(0).coerceIn(0.0, 1.0) * (width - 1)).toFloat()
            val y = (point.getDouble(1).coerceIn(0.0, 1.0) * (height - 1)).toFloat()
            if (index == 0) path.moveTo(x, y) else path.lineTo(x, y)
            duration = maxOf(duration, point.optLong(2))
        }
        stroke(path, duration.coerceAtMost(GestureDescription.getMaxGestureDuration()))
    }

    /** A wheel moves the content like a finger would: down means the finger goes up. */
    private fun scroll(x: Double, y: Double, steps: Int) {
        if (steps == 0) return
        val (width, height) = size()
        val from = (y.coerceIn(0.1, 0.9) * height).toFloat()
        val to = (from - steps * height * 0.08f).coerceIn(height * 0.05f, height * 0.95f)
        stroke(Path().apply { moveTo((x.coerceIn(0.0, 1.0) * width).toFloat(), from); lineTo((x.coerceIn(0.0, 1.0) * width).toFloat(), to) }, 250)
    }

    private fun stroke(path: Path, duration: Long) {
        dispatchGesture(GestureDescription.Builder().addStroke(GestureDescription.StrokeDescription(path, 0, maxOf(1, duration))).build(), null, null)
    }

    // ---------------------------------------------------------------- Keyboard

    private fun key(name: String) {
        when (name) {
            "Backspace" -> edit(::deleteBack)
            "Enter" -> if (Build.VERSION.SDK_INT >= 30) focused()?.performAction(AccessibilityNodeInfo.AccessibilityAction.ACTION_IME_ENTER.id)
            "Escape" -> performGlobalAction(GLOBAL_ACTION_BACK)
        }
    }

    private fun focused(): AccessibilityNodeInfo? = rootInActiveWindow?.findFocus(AccessibilityNodeInfo.FOCUS_INPUT)?.takeIf { it.isEditable }

    /**
     * There is no keyboard to press, so the text of the field is changed. The field tells its new text
     * a little later, so what was written last is remembered and keys that come quickly build on it.
     * Android only gives dots of a password, so there it is remembered as long as the field keeps the focus.
     */
    private fun edit(change: (String, Int, Int) -> Edit?) {
        val field = focused() ?: return
        val now = SystemClock.uptimeMillis()
        val key = "${field.windowId} ${field.hashCode()}" // the same view gives the same, wherever it moves
        val shown = if (field.isShowingHintText) "" else field.text?.toString().orEmpty()
        val known = last?.takeIf { it.key == key && (if (field.isPassword) it.text.length == shown.length else now - it.at < RECENT || it.text == shown) }
        val (text, start, end) = when {
            known != null -> Triple(known.text, known.cursor, known.cursor)
            // Another password field, or typed on the device meanwhile: what is in it cannot be known, so it is replaced.
            field.isPassword -> Triple("", 0, 0)
            else -> {
                val start = field.textSelectionStart.takeIf { it in 0..shown.length } ?: shown.length
                Triple(shown, start, field.textSelectionEnd.takeIf { it in start..shown.length } ?: start)
            }
        }
        val result = change(text, start, end) ?: return
        last = Written(key, result.text, result.cursor, now)
        field.performAction(AccessibilityNodeInfo.ACTION_SET_TEXT, Bundle().apply { putCharSequence(AccessibilityNodeInfo.ACTION_ARGUMENT_SET_TEXT_CHARSEQUENCE, result.text) })
        field.performAction(AccessibilityNodeInfo.ACTION_SET_SELECTION, Bundle().apply {
            putInt(AccessibilityNodeInfo.ACTION_ARGUMENT_SELECTION_START_INT, result.cursor)
            putInt(AccessibilityNodeInfo.ACTION_ARGUMENT_SELECTION_END_INT, result.cursor)
        })
        // The next key has to see this one. Runs on the thread of the screen, which can wait a little.
        val until = now + SETTLE
        while (SystemClock.uptimeMillis() < until && !field.isPassword && field.refresh() && field.text?.toString() != result.text) SystemClock.sleep(15)
    }

    private class Written(val key: String, val text: String, val cursor: Int, val at: Long)

    data class Edit(val text: String, val cursor: Int)

    companion object {
        private const val RECENT = 1500L // milliseconds
        private const val SETTLE = 300L

        fun insert(text: String, start: Int, end: Int, typed: String) = Edit(text.substring(0, start) + typed + text.substring(end), start + typed.length)

        fun deleteBack(text: String, start: Int, end: Int): Edit? = when {
            start != end -> Edit(text.substring(0, start) + text.substring(end), start)
            start > 0 -> text.offsetByCodePoints(start, -1).let { from -> Edit(text.substring(0, from) + text.substring(start), from) }
            else -> null
        }

        @Volatile var running: ControlService? = null
            private set

        private val ACTIONS = mapOf(
            "back" to GLOBAL_ACTION_BACK, "home" to GLOBAL_ACTION_HOME, "recents" to GLOBAL_ACTION_RECENTS,
            "notifications" to GLOBAL_ACTION_NOTIFICATIONS, "settings" to GLOBAL_ACTION_QUICK_SETTINGS, "power" to GLOBAL_ACTION_POWER_DIALOG,
        ) + if (Build.VERSION.SDK_INT >= 28) mapOf("lock" to GLOBAL_ACTION_LOCK_SCREEN) else emptyMap()

        /** Turned on by the user, also while the app does not run. */
        fun isOn(context: Context): Boolean {
            val enabled = Settings.Secure.getString(context.contentResolver, Settings.Secure.ENABLED_ACCESSIBILITY_SERVICES).orEmpty()
            return enabled.split(':').any { it.equals("${context.packageName}/${ControlService::class.java.name}", true) || it.equals("${context.packageName}/.ControlService", true) }
        }
    }
}
