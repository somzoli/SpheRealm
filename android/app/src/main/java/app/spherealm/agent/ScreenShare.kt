package app.spherealm.agent

import android.content.Context
import android.content.Intent
import android.graphics.Bitmap
import android.graphics.PixelFormat
import android.hardware.display.DisplayManager
import android.hardware.display.VirtualDisplay
import android.media.Image
import android.media.ImageReader
import android.media.projection.MediaProjection
import android.media.projection.MediaProjectionManager
import android.os.Handler
import android.os.HandlerThread
import android.os.SystemClock
import android.util.Log
import android.view.Display
import org.json.JSONObject
import java.io.ByteArrayOutputStream

/**
 * Shows the screen to one administrator, after the user has allowed it. Android asks the user every
 * time, and so do we: the permission is never kept. Everything runs on one thread.
 *
 * A message to the browser starts with its kind: 0 is JSON ({waiting}, {control} or {error}), 3 is a whole
 * picture as JPEG. The browser answers every picture with "ack", so a slow line gets fewer of them.
 */
class ScreenShare(private val context: Context, private val user: User) {
    /** What the user of the device sees of it. */
    interface User {
        /** Returns false if the user cannot be asked. control: the administrator may also use the device. */
        fun ask(viewer: Viewer, control: Boolean): Boolean
        /** The screen is going to be shown. Android wants to know it before it starts. */
        fun shown(viewer: Viewer, control: Boolean)
        fun ended()
    }

    class Viewer(val session: String, val name: String, val quality: String, private val send: (ByteArray) -> Unit) {
        fun picture(jpeg: ByteArray) = send(byteArrayOf(3) + jpeg)
        fun tell(name: String, value: Any) = send(byteArrayOf(0) + JSONObject().put(name, value).toString().toByteArray())
    }

    private val thread = HandlerThread("screen").apply { start() }
    private val handler = Handler(thread.looper)
    private val displays = context.getSystemService(DisplayManager::class.java)

    private var viewer: Viewer? = null
    private var control = false // what the user allowed: only if it was turned on when asked
    private var projection: MediaProjection? = null
    private var mirror: VirtualDisplay? = null
    private var reader: ImageReader? = null
    private var size = 0 to 0
    private var next: Image? = null // the newest picture that was not sent yet
    private var waiting = 0 // pictures without an answer
    private var sentAt = 0L

    private val noAnswer = Runnable { end("The user did not answer.") }
    private val sendNext = Runnable { guarded { send() } }

    fun start(new: Viewer) = run {
        val old = viewer
        when {
            old == null -> {
                viewer = new
                control = ControlService.isOn(context)
                if (user.ask(new, control)) {
                    new.tell("waiting", true)
                    handler.postDelayed(noAnswer, ANSWER)
                } else {
                    end("Notifications are turned off on the device, so its user cannot be asked.")
                }
            }
            // The user allowed it to one person.
            old.session != new.session -> new.tell("error", "${old.name} is looking at this screen or has asked for it.")
            else -> {
                viewer = new
                if (projection == null) new.tell("waiting", true) else {
                    resize()
                    new.tell("control", controls())
                }
            }
        }
    }

    fun allowed(session: String, code: Int, data: Intent) = run {
        val viewer = viewer
        if (viewer?.session != session || projection != null) return@run // too late
        handler.removeCallbacks(noAnswer)
        user.shown(viewer, control)
        val projection = context.getSystemService(MediaProjectionManager::class.java).getMediaProjection(code, data) ?: throw IllegalStateException("Android gave no picture.")
        this.projection = projection
        projection.registerCallback(stopped, handler)
        displays.registerDisplayListener(turned, handler)
        resize()
        viewer.tell("control", controls())
    }

    /** Only from the person the user allowed it to, while the screen is shown. */
    fun control(session: String, event: JSONObject) = run {
        if (viewer?.session == session && projection != null && control) ControlService.running?.handle(event)
    }

    private fun controls() = control && ControlService.running != null

    /** By the user. */
    fun stop(session: String, reason: String) = run { if (viewer?.session == session) end(reason) }

    /** The administrator does not look any more. */
    fun left(session: String) = run { if (viewer?.session == session) end(null) }

    fun shown(session: String) = run {
        if (viewer?.session == session) {
            waiting = maxOf(0, waiting - 1)
            send()
        }
    }

    fun close() {
        run { end(null) }
        thread.quitSafely()
    }

    private fun run(work: () -> Unit) {
        handler.post { guarded(work) }
    }

    private fun guarded(work: () -> Unit) = try {
        work()
    } catch (error: Exception) {
        Log.e("SpheRealm", "Screen", error)
        end("The screen cannot be shown: ${error.message ?: error.javaClass.simpleName}")
    }

    private fun end(problem: String?) {
        val old = viewer ?: return
        viewer = null
        handler.removeCallbacks(noAnswer)
        handler.removeCallbacks(sendNext)
        displays.unregisterDisplayListener(turned)
        next?.close()
        next = null
        mirror?.release()
        mirror = null
        reader?.close()
        reader = null
        projection?.let {
            it.unregisterCallback(stopped)
            it.stop()
        }
        projection = null
        waiting = 0
        size = 0 to 0
        control = false
        user.ended()
        if (problem != null) old.tell("error", problem)
    }

    // -------------------------------------------------------------------- Picture

    private val stopped = object : MediaProjection.Callback() {
        override fun onStop() = end("The user stopped it, or the device was locked.")
    }

    private val turned = object : DisplayManager.DisplayListener {
        override fun onDisplayAdded(id: Int) = Unit
        override fun onDisplayRemoved(id: Int) = Unit
        override fun onDisplayChanged(id: Int) {
            if (id == Display.DEFAULT_DISPLAY) guarded { if (projection != null) resize() }
        }
    }

    /** At the start, when the device was turned, and for another quality. */
    private fun resize() {
        val display = displays.getDisplay(Display.DEFAULT_DISPLAY) ?: return
        val mode = display.mode
        val sideways = display.rotation % 2 == 1
        val (width, height) = if (sideways) mode.physicalHeight to mode.physicalWidth else mode.physicalWidth to mode.physicalHeight
        val new = fit(width, height, quality().first)
        if (new == size) return
        size = new
        next?.close()
        next = null
        val old = reader
        val fresh = ImageReader.newInstance(new.first, new.second, PixelFormat.RGBA_8888, 3)
        fresh.setOnImageAvailableListener({ guarded { take(it) } }, handler)
        reader = fresh
        val density = context.resources.configuration.densityDpi
        val existing = mirror
        if (existing == null) {
            // Android 14 only allows one of these for each answer of the user, so it is kept.
            mirror = projection?.createVirtualDisplay("SpheRealm", new.first, new.second, density, DisplayManager.VIRTUAL_DISPLAY_FLAG_AUTO_MIRROR, fresh.surface, null, handler)
        } else {
            existing.resize(new.first, new.second, density)
            existing.surface = fresh.surface
        }
        old?.close()
    }

    private fun take(from: ImageReader) {
        if (from !== reader) return
        val image = from.acquireLatestImage() ?: return
        next?.close()
        next = image
        send()
    }

    /** Android only gives a picture when something has changed, so the last one always has to be sent. */
    private fun send() {
        val image = next ?: return
        if (waiting >= WAITING) return // shown() goes on
        handler.removeCallbacks(sendNext)
        val early = sentAt + PAUSE - SystemClock.elapsedRealtime()
        if (early > 0) {
            handler.postDelayed(sendNext, early)
            return
        }
        next = null
        val jpeg = image.use { encode(it) }
        sentAt = SystemClock.elapsedRealtime()
        waiting++
        viewer?.picture(jpeg)
    }

    private fun encode(image: Image): ByteArray {
        val plane = image.planes[0]
        val padded = Bitmap.createBitmap(plane.rowStride / plane.pixelStride, image.height, Bitmap.Config.ARGB_8888)
        padded.copyPixelsFromBuffer(plane.buffer)
        val picture = if (padded.width == image.width) padded else Bitmap.createBitmap(padded, 0, 0, image.width, image.height)
        val out = ByteArrayOutputStream(256 * 1024)
        picture.compress(Bitmap.CompressFormat.JPEG, quality().second, out)
        picture.recycle()
        padded.recycle()
        return out.toByteArray()
    }

    private fun quality() = QUALITIES[viewer?.quality] ?: QUALITIES.getValue("balanced")

    companion object {
        private const val ANSWER = 120_000L // for the user to decide, also about the question of Android
        private const val PAUSE = 80L // between two pictures
        private const val WAITING = 2
        private val QUALITIES = mapOf("fast" to (960 to 50), "balanced" to (1400 to 65), "sharp" to (2400 to 80)) // longest side, JPEG

        /** Keeps the shape. Even numbers, which every encoder can handle. */
        fun fit(width: Int, height: Int, longest: Int): Pair<Int, Int> {
            val scale = minOf(1.0, longest.toDouble() / maxOf(width, height))
            fun even(value: Int) = maxOf(2, Math.round(value * scale / 2).toInt() * 2)
            return even(width) to even(height)
        }
    }
}
