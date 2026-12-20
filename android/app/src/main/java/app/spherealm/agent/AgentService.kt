package app.spherealm.agent

import android.app.Notification
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.app.Service
import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import android.content.pm.ServiceInfo
import android.net.ConnectivityManager
import android.net.Network
import android.os.Build
import android.os.Handler
import android.os.IBinder
import android.os.Looper

/** Runs as long as the device belongs to a panel. Android only allows that with a notification. */
class AgentService : Service() {
    private val main = Handler(Looper.getMainLooper())
    private var connection: Connection? = null
    private val notifications get() = getSystemService(NotificationManager::class.java)

    private val network = object : ConnectivityManager.NetworkCallback() {
        override fun onAvailable(network: Network) {
            connection?.networkChanged()
        }
    }

    override fun onCreate() {
        super.onCreate()
        notifications.createNotificationChannel(NotificationChannel(CONNECTION, getString(R.string.channel_connection), NotificationManager.IMPORTANCE_LOW))
        notifications.createNotificationChannel(NotificationChannel(SESSIONS, getString(R.string.channel_sessions), NotificationManager.IMPORTANCE_DEFAULT))
        val notice = connectionNotice(Connection.State.CONNECTING)
        if (Build.VERSION.SDK_INT >= 34) {
            startForeground(1, notice, ServiceInfo.FOREGROUND_SERVICE_TYPE_SPECIAL_USE)
        } else {
            startForeground(1, notice)
        }

        val identity = Identity(this)
        if (!identity.exists) {
            stopSelf()
            return
        }
        connection = Connection(identity, Device(this), { state -> main.post { show(state) } }, ::showSessions).also { it.start() }
        getSystemService(ConnectivityManager::class.java).registerDefaultNetworkCallback(network)
    }

    override fun onStartCommand(intent: Intent?, flags: Int, startId: Int) = START_STICKY

    override fun onBind(intent: Intent?): IBinder? = null

    override fun onDestroy() {
        connection?.let {
            getSystemService(ConnectivityManager::class.java).unregisterNetworkCallback(network)
            it.stop()
        }
        connection = null
        notifications.cancel(2)
        publish(null)
        super.onDestroy()
    }

    private fun show(state: Connection.State) {
        if (connection == null) return
        notifications.notify(1, connectionNotice(state))
        publish(state)
    }

    private fun connectionNotice(state: Connection.State) = builder(CONNECTION).setContentTitle(getString(text(state))).build()

    /** Called on the thread of the connection. */
    private fun showSessions(people: Collection<String>): String {
        if (people.isEmpty()) {
            notifications.cancel(2)
            return ""
        }
        val allowed = notifications.areNotificationsEnabled() &&
            notifications.getNotificationChannel(SESSIONS)?.importance != NotificationManager.IMPORTANCE_NONE
        notifications.notify(2, builder(SESSIONS).setContentTitle(getString(R.string.session_title, people.joinToString(", "))).setContentText(getString(R.string.session_text)).build())
        return if (allowed) "shown" else "Notifications are turned off on the device, so its user was not told."
    }

    private fun builder(channel: String) = Notification.Builder(this, channel)
        .setSmallIcon(R.drawable.notification).setOngoing(true).setOnlyAlertOnce(true)
        .setContentIntent(PendingIntent.getActivity(this, 0, Intent(this, MainActivity::class.java), PendingIntent.FLAG_IMMUTABLE))

    companion object {
        private const val CONNECTION = "connection"
        private const val SESSIONS = "sessions"

        /** For the screen of the app. Only used on the main thread. */
        var state: Connection.State? = null
            private set
        var listener: (() -> Unit)? = null

        private fun publish(new: Connection.State?) {
            state = new
            listener?.invoke()
        }

        fun text(state: Connection.State?) = when (state) {
            Connection.State.CONNECTED -> R.string.connected
            Connection.State.OFFLINE -> R.string.offline
            Connection.State.REMOVED -> R.string.removed
            else -> R.string.connecting
        }

        fun start(context: Context) {
            context.startForegroundService(Intent(context, AgentService::class.java))
        }

        fun stop(context: Context) {
            context.stopService(Intent(context, AgentService::class.java))
        }
    }
}

/** After the device was turned on, or the app was updated. */
class StartReceiver : BroadcastReceiver() {
    override fun onReceive(context: Context, intent: Intent) {
        if (intent.action in listOf(Intent.ACTION_BOOT_COMPLETED, Intent.ACTION_MY_PACKAGE_REPLACED) && Identity(context).exists) {
            AgentService.start(context)
        }
    }
}
