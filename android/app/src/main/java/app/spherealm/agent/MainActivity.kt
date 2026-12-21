package app.spherealm.agent

import android.Manifest
import android.annotation.SuppressLint
import android.app.Activity
import android.app.AlertDialog
import android.app.NotificationManager
import android.content.Intent
import android.net.Uri
import android.os.Build
import android.os.Bundle
import android.os.PowerManager
import android.provider.Settings
import android.view.View
import android.widget.Button
import android.widget.LinearLayout
import android.widget.ScrollView
import android.widget.TextView
import kotlin.concurrent.thread

class MainActivity : Activity() {
    private lateinit var content: LinearLayout
    private var enrolling = false

    override fun onCreate(state: Bundle?) {
        super.onCreate(state)
        actionBar?.hide() // the name is on the screen
        val space = (24 * resources.displayMetrics.density).toInt()
        content = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL
            setPadding(space, space, space, space)
        }
        setContentView(ScrollView(this).apply {
            fitsSystemWindows = true
            addView(content)
        })
        if (state == null) open(intent)
    }

    override fun onNewIntent(intent: Intent) {
        super.onNewIntent(intent)
        open(intent)
    }

    override fun onResume() {
        super.onResume()
        AgentService.listener = ::show
        if (Identity(this).exists && AgentService.state == null) AgentService.start(this)
        show()
    }

    override fun onPause() {
        AgentService.listener = null
        super.onPause()
    }

    // ------------------------------------------------------------------- Enrolling

    private fun open(intent: Intent) {
        // Opened from the list of recent apps, Android gives the old link again.
        if (intent.action != Intent.ACTION_VIEW || intent.flags and Intent.FLAG_ACTIVITY_LAUNCHED_FROM_HISTORY != 0) return
        val link = EnrollLink.parse(intent.dataString)
        if (link == null) {
            tell(getString(R.string.bad_link))
            return
        }
        // Any page can open such a link, so the user decides.
        val current = Identity(this).takeIf { it.exists }?.server
        val question = getString(R.string.enroll_question, link.server) + if (current == null) "" else "\n\n" + getString(R.string.enroll_replace, current)
        AlertDialog.Builder(this).setTitle(R.string.enroll_title).setMessage(question)
            .setNegativeButton(R.string.cancel, null)
            .setPositiveButton(R.string.connect) { _, _ -> enroll(link) }
            .show()
    }

    private fun enroll(link: EnrollLink) {
        if (enrolling) return
        enrolling = true
        show()
        thread {
            val problem = try {
                val answer = Api.enroll(link, Device(this).name)
                val (agent, secret, name) = listOf("agent", "secret", "name").map(answer::getString)
                AgentService.stop(this)
                Identity(this).save(link.server, agent, secret, name)
                null
            } catch (error: Exception) {
                error.message ?: error.javaClass.simpleName
            }
            runOnUiThread {
                enrolling = false
                if (problem == null) {
                    if (!isDestroyed) AgentService.start(this)
                    askForNotifications()
                } else if (!isDestroyed) {
                    tell(problem)
                }
                show()
            }
        }
    }

    private fun tell(problem: String) {
        AlertDialog.Builder(this).setTitle(R.string.failed).setMessage(problem).setPositiveButton(R.string.close, null).show()
    }

    // ---------------------------------------------------------------------- Screen

    private fun show() {
        content.removeAllViews()
        val identity = Identity(this)
        text(getString(R.string.app_name), 24f)
        when {
            enrolling -> text(getString(R.string.connecting))
            !identity.exists -> text(getString(R.string.not_enrolled))
            else -> {
                text(getString(AgentService.text(AgentService.state)), 18f)
                text("${identity.name}\n${identity.server}")
                AgentService.viewer?.let { viewer ->
                    text(getString(R.string.screen_shown, viewer.name), 18f)
                    button(R.string.screen_stop) { startService(AgentService.order(this, AgentService.STOP, viewer.session)) }
                }
                text(getString(R.string.what_it_does))
                if (ControlService.isOn(this)) {
                    text(getString(R.string.control_on))
                    button(R.string.control_settings, ::accessibility)
                } else {
                    text(getString(R.string.control_off))
                    button(R.string.control_turn_on, ::accessibility)
                    if (Build.VERSION.SDK_INT >= 33) {
                        text(getString(R.string.control_restricted))
                        button(R.string.app_info) { startActivity(Intent(Settings.ACTION_APPLICATION_DETAILS_SETTINGS, Uri.parse("package:$packageName"))) }
                    }
                }
                if (!getSystemService(NotificationManager::class.java).areNotificationsEnabled()) {
                    text(getString(R.string.notifications_why))
                    button(R.string.notifications) {
                        startActivity(Intent(Settings.ACTION_APP_NOTIFICATION_SETTINGS).putExtra(Settings.EXTRA_APP_PACKAGE, packageName))
                    }
                }
                if (!getSystemService(PowerManager::class.java).isIgnoringBatteryOptimizations(packageName)) {
                    text(getString(R.string.battery_why))
                    button(R.string.battery, ::allowBackground)
                }
                button(R.string.disconnect, ::leave)
            }
        }
        text("${BuildConfig.VERSION_NAME} · ${Device(this).name}", 12f)
    }

    private fun text(value: String, size: Float = 16f) = add(TextView(this).apply {
        text = value
        textSize = size
    })

    private fun button(label: Int, action: () -> Unit) = add(Button(this).apply {
        setText(label)
        setOnClickListener { action() }
    })

    private fun add(view: View) = content.addView(view, LinearLayout.LayoutParams(LinearLayout.LayoutParams.MATCH_PARENT, LinearLayout.LayoutParams.WRAP_CONTENT).apply {
        bottomMargin = (16 * resources.displayMetrics.density).toInt()
    })

    private fun accessibility() {
        startActivity(Intent(Settings.ACTION_ACCESSIBILITY_SETTINGS))
    }

    private fun askForNotifications() {
        if (Build.VERSION.SDK_INT >= 33) requestPermissions(arrayOf(Manifest.permission.POST_NOTIFICATIONS), 1)
    }

    @SuppressLint("BatteryLife") // staying connected is the purpose of the app
    private fun allowBackground() {
        startActivity(Intent(Settings.ACTION_REQUEST_IGNORE_BATTERY_OPTIMIZATIONS, Uri.parse("package:$packageName")))
    }

    private fun leave() {
        AlertDialog.Builder(this).setTitle(R.string.disconnect).setMessage(R.string.disconnect_question)
            .setNegativeButton(R.string.cancel, null)
            .setPositiveButton(R.string.disconnect) { _, _ ->
                AgentService.stop(this)
                Identity(this).clear()
                show()
            }.show()
    }
}
