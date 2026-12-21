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
class AgentService : Service(), ScreenShare.User {
    private val main = Handler(Looper.getMainLooper())
    private var connection: Connection? = null
    @Volatile private var screen: ScreenShare? = null
    @Volatile private var state = Connection.State.CONNECTING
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
        notifications.createNotificationChannel(NotificationChannel(SCREEN, getString(R.string.channel_screen), NotificationManager.IMPORTANCE_HIGH))
        stayForeground(false)

        val identity = Identity(this)
        if (!identity.exists) {
            stopSelf()
            return
        }
        val screen = ScreenShare(this, this).also { this.screen = it }
        connection = Connection(identity, Device(this), screen, { state -> main.post { show(state) } }, ::showSessions).also { it.start() }
        getSystemService(ConnectivityManager::class.java).registerDefaultNetworkCallback(network)
    }

    override fun onStartCommand(intent: Intent?, flags: Int, startId: Int): Int {
        val session = intent?.getStringExtra(SESSION)
        if (session != null) when (intent.action) {
            ALLOW -> grant(intent)?.let { screen?.allowed(session, intent.getIntExtra(CODE, 0), it) }
            REFUSE -> screen?.stop(session, "The user did not allow it.")
            STOP -> screen?.stop(session, "The user stopped it.")
        }
        return START_STICKY
    }

    @Suppress("DEPRECATION")
    private fun grant(intent: Intent) = if (Build.VERSION.SDK_INT >= 33) intent.getParcelableExtra(GRANT, Intent::class.java) else intent.getParcelableExtra(GRANT)

    /** Since Android 14 the screen may only be recorded while the service says so, and it may only say so then. */
    private fun stayForeground(recording: Boolean) {
        val always = if (Build.VERSION.SDK_INT >= 34) ServiceInfo.FOREGROUND_SERVICE_TYPE_SPECIAL_USE else 0
        when {
            Build.VERSION.SDK_INT < 29 -> startForeground(1, connectionNotice(state))
            recording -> startForeground(1, connectionNotice(state), always or ServiceInfo.FOREGROUND_SERVICE_TYPE_MEDIA_PROJECTION)
            else -> startForeground(1, connectionNotice(state), always)
        }
    }

    override fun onBind(intent: Intent?): IBinder? = null

    override fun onDestroy() {
        connection?.let {
            getSystemService(ConnectivityManager::class.java).unregisterNetworkCallback(network)
            it.stop()
        }
        connection = null
        screen.also { screen = null }?.close() // in this order: see ended()
        notifications.cancel(2)
        notifications.cancel(3)
        publish(null as Connection.State?)
        super.onDestroy()
    }

    private fun show(state: Connection.State) {
        if (connection == null) return
        this.state = state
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

    // ---------------------------------------------------------------------- Screen

    /** Android does not let an app in the background open anything, so the user has to touch the notification. */
    override fun ask(viewer: ScreenShare.Viewer, control: Boolean): Boolean {
        if (!notifications.areNotificationsEnabled() || notifications.getNotificationChannel(SCREEN)?.importance == NotificationManager.IMPORTANCE_NONE) return false
        val allow = PendingIntent.getActivity(this, 1, ScreenActivity.intent(this, viewer.session), PendingIntent.FLAG_IMMUTABLE or PendingIntent.FLAG_UPDATE_CURRENT)
        val text = getString(if (control) R.string.control_question else R.string.screen_question)
        notifications.notify(3, builder(SCREEN).setContentTitle(getString(if (control) R.string.control_title else R.string.screen_title, viewer.name)).setContentText(text)
            .setStyle(Notification.BigTextStyle().bigText(text)).setContentIntent(allow)
            .addAction(action(R.string.screen_refuse, orderLater(REFUSE, viewer))).addAction(action(R.string.screen_allow, allow)).build())
        return true
    }

    override fun shown(viewer: ScreenShare.Viewer, control: Boolean) {
        main.post { publish(viewer) }
        stayForeground(true)
        notifications.notify(3, builder(SCREEN).setContentTitle(getString(if (control) R.string.control_shown else R.string.screen_shown, viewer.name)).setContentText(getString(if (control) R.string.control_shown_text else R.string.screen_shown_text))
            .addAction(action(R.string.screen_stop, orderLater(STOP, viewer))).build())
    }

    override fun ended() {
        main.post { publish(null as ScreenShare.Viewer?) }
        notifications.cancel(3)
        if (screen != null) stayForeground(false)
    }

    private fun orderLater(what: String, viewer: ScreenShare.Viewer) =
        PendingIntent.getService(this, 0, order(this, what, viewer.session), PendingIntent.FLAG_IMMUTABLE or PendingIntent.FLAG_UPDATE_CURRENT)

    private fun action(label: Int, intent: PendingIntent) = Notification.Action.Builder(null, getString(label), intent).build()

    /** Public: Android 15 hides the others while the screen is shown, and with them the button that stops it. */
    private fun builder(channel: String) = Notification.Builder(this, channel).setVisibility(Notification.VISIBILITY_PUBLIC)
        .setGroup(channel) // each its own, otherwise Android folds them together and hides the buttons
        .setSmallIcon(R.drawable.notification).setOngoing(true).setOnlyAlertOnce(true)
        .setContentIntent(PendingIntent.getActivity(this, 0, Intent(this, MainActivity::class.java), PendingIntent.FLAG_IMMUTABLE))

    companion object {
        private const val CONNECTION = "connection"
        private const val SESSIONS = "sessions"
        private const val SCREEN = "screen"

        const val SESSION = "session"
        const val CODE = "code"
        const val GRANT = "grant"
        const val ALLOW = "allow"
        const val REFUSE = "refuse"
        const val STOP = "stop"

        fun order(context: Context, what: String, session: String): Intent = Intent(context, AgentService::class.java).setAction(what).putExtra(SESSION, session)

        /** For the screen of the app. Only used on the main thread. */
        var state: Connection.State? = null
            private set
        /** Who sees the screen now. */
        var viewer: ScreenShare.Viewer? = null
            private set
        var listener: (() -> Unit)? = null

        private fun publish(new: ScreenShare.Viewer?) {
            viewer = new
            listener?.invoke()
        }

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
