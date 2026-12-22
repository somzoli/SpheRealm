package app.spherealm.agent

import android.util.Log
import okhttp3.Request
import okhttp3.Response
import okhttp3.WebSocket
import okhttp3.WebSocketListener
import okio.ByteString.Companion.toByteString
import org.json.JSONException
import org.json.JSONObject
import java.io.IOException
import java.nio.ByteBuffer
import java.util.concurrent.Executors
import java.util.concurrent.RejectedExecutionException
import java.util.concurrent.ScheduledFuture
import java.util.concurrent.TimeUnit
import kotlin.random.Random

/**
 * Keeps a connection to the gateway of the panel and answers what comes through it. The messages
 * are described in gateway/agents.js. Everything runs on one thread, so nothing needs a lock; only
 * what takes long is read on another one, and its answer comes back to the first.
 */
class Connection(
    private val identity: Identity,
    private val device: Device,
    private val screen: ScreenShare,
    private val onState: (State) -> Unit,
    /** Tells the user who is connected. Returns what the administrator should know about it. */
    private val onSessions: (Collection<String>) -> String,
) {
    /** An administrator. Binary messages for the browser start with the number. */
    private class Session(val user: String, val number: Int)

    enum class State { CONNECTING, CONNECTED, OFFLINE, REMOVED }

    private val thread = Executors.newSingleThreadScheduledExecutor()
    private val slow = Executors.newSingleThreadExecutor()
    private val sessions = LinkedHashMap<String, Session>()
    private var socket: WebSocket? = null
    private var retry: ScheduledFuture<*>? = null
    private var wait = 1L
    private var connectedAt = 0L
    private var state: State? = null

    fun start() {
        onThread { connect() }
        thread.scheduleWithFixedDelay({ if (socket != null) checkIn() }, 1, 1, TimeUnit.HOURS)
        thread.scheduleWithFixedDelay({ if (socket != null) tell() }, 1, 1, TimeUnit.HOURS)
    }

    fun stop() {
        onThread {
            retry?.cancel(false)
            socket?.close(1000, null)
            socket = null
            endSessions()
        }
        thread.shutdown()
        slow.shutdownNow()
    }

    /** There is a network again: do not wait for the next try. */
    fun networkChanged() = onThread {
        if (socket == null && retry != null) {
            wait = 1
            connect()
        }
    }

    private fun onThread(work: () -> Unit) {
        try {
            thread.execute {
                try {
                    work()
                } catch (error: Exception) { // the connection has to survive whatever it is
                    Log.e(TAG, "Connection", error)
                }
            }
        } catch (_: RejectedExecutionException) {
            // stopped meanwhile
        }
    }

    private fun checkIn(): JSONObject? = try {
        Api.checkIn(identity, device.name)
    } catch (error: Exception) {
        Log.w(TAG, "Check in: ${error.message}")
        null
    }

    /** What the panel shows while the device is not connected. */
    private fun tell() {
        try {
            slow.execute {
                try {
                    Api.tell(identity, "system.info", device.info())
                    Api.tell(identity, "app.list", device.apps())
                } catch (error: Exception) { // the connection goes on without it
                    Log.w(TAG, "Tell: ${error.message}")
                }
            }
        } catch (_: RejectedExecutionException) {
            // stopped meanwhile
        }
    }

    private fun connect() {
        retry?.cancel(false)
        retry = null
        // While it is offline the user is not told about every try.
        if (state != State.OFFLINE && state != State.REMOVED) show(State.CONNECTING)
        try {
            val gateway = Api.checkIn(identity, device.name).getString("gateway")
            if (!isEncrypted(gateway)) throw IOException("The address of the gateway is not encrypted.")
            socket = Api.http.newWebSocket(Request.Builder().url(gateway).build(), Listener())
        } catch (error: Exception) {
            Log.w(TAG, "Connect: ${error.message}")
            // Removed in the panel; it may also be restored from a backup.
            val removed = (error as? ApiException)?.status == 401
            if (removed) wait = 300
            later(if (removed) State.REMOVED else State.OFFLINE)
        }
    }

    private fun show(new: State) {
        state = new
        onState(new)
    }

    private fun later(state: State) {
        show(state)
        retry?.cancel(false)
        retry = thread.schedule({ onThread { connect() } }, wait * 1000 + Random.nextLong(wait * 1000), TimeUnit.MILLISECONDS)
        wait = minOf(wait * 2, 60)
    }

    private fun lost(from: WebSocket, why: String) {
        if (from !== socket) return // an old one
        Log.i(TAG, "Disconnected: $why")
        socket = null
        endSessions()
        // Two copies of one device push each other out. That must not become a race.
        if (connectedAt != 0L && System.nanoTime() - connectedAt > 60_000_000_000) wait = 1
        if (why == REMOVED) wait = 1 // the panel says it at the next try
        connectedAt = 0
        later(State.OFFLINE)
    }

    private fun endSessions() {
        if (sessions.isNotEmpty()) {
            sessions.keys.forEach(screen::left)
            sessions.clear()
            onSessions(emptyList())
        }
    }

    private fun receive(from: WebSocket, message: JSONObject) {
        val session = message.optString("s")
        when (message.optString("t")) {
            "open" -> {
                sessions[session] = Session(message.optString("user"), message.optInt("n"))
                from.send(JSONObject().put("t", "opened").put("s", session).put("notice", onSessions(people())).toString())
            }
            "close" -> if (sessions.remove(session) != null) {
                screen.left(session)
                onSessions(people())
            }
            "req" -> if (message.optString("op") == "app.list" && session in sessions) {
                slow.execute {
                    val answer = answer(message, session) { it.put("data", device.apps()) }.toString()
                    onThread { if (from === socket && session in sessions) from.send(answer) }
                }
            } else {
                from.send(answer(message, session) { perform(from, message, session, it) }.toString())
            }
            "input" -> message.optJSONArray("e")?.let { events ->
                // Only "ack": the device can only be looked at.
                for (index in 0 until events.length()) if (events.optJSONObject(index)?.optString("t") == "ack") screen.shown(session)
            }
            "check" -> checkIn()
            "tunnel" -> from.send(
                JSONObject().put("t", "tunnel-open").put("n", message.getInt("n")).put("ok", false).put("error", "A phone has no service to connect to.").toString(),
            )
        }
    }

    private fun people() = sessions.values.map { it.user }.distinct()

    private fun showScreen(to: WebSocket, id: String, session: Session, quality: String) {
        val number = ByteBuffer.allocate(4).putInt(session.number).array()
        screen.start(ScreenShare.Viewer(id, session.user, quality) { to.send((number + it).toByteString()) })
    }

    private fun answer(message: JSONObject, session: String, work: (JSONObject) -> Unit): JSONObject {
        val answer = JSONObject().put("t", "res").put("s", session).put("id", message.opt("id"))
        return try {
            work(answer)
            answer.put("ok", true)
        } catch (error: Exception) {
            answer.put("ok", false).put("error", error.message ?: "It did not work.")
        }
    }

    private fun perform(from: WebSocket, message: JSONObject, session: String, answer: JSONObject) {
        val viewer = sessions[session] ?: throw IOException("The session is over.")
        when (message.optString("op")) {
            // Only asks. What the user answered comes with the pictures.
            "screen.start" -> showScreen(from, session, viewer, message.optJSONObject("args")?.optString("quality").orEmpty())
            "screen.stop" -> screen.left(session)
            "system.info" -> answer.put("data", device.info())
            else -> throw IOException("The agent of a phone cannot do this.")
        }
    }

    private inner class Listener : WebSocketListener() {
        override fun onOpen(webSocket: WebSocket, response: Response) = onThread {
            if (webSocket === socket) {
                connectedAt = System.nanoTime()
                show(State.CONNECTED)
                tell()
            }
        }

        override fun onMessage(webSocket: WebSocket, text: String) = onThread {
            if (webSocket === socket) {
                try {
                    receive(webSocket, JSONObject(text))
                } catch (error: JSONException) {
                    Log.w(TAG, "Message: ${error.message}")
                }
            }
        }

        override fun onClosing(webSocket: WebSocket, code: Int, reason: String) {
            webSocket.close(1000, null)
            onThread { lost(webSocket, reason) }
        }

        override fun onFailure(webSocket: WebSocket, t: Throwable, response: Response?) = onThread {
            lost(webSocket, t.message ?: t.javaClass.simpleName)
        }
    }

    private companion object {
        const val TAG = "SpheRealm"
        const val REMOVED = "Removed in the panel" // gateway/agents.js
    }
}
