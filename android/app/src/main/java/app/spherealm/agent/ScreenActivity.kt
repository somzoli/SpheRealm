package app.spherealm.agent

import android.app.Activity
import android.content.Context
import android.content.Intent
import android.media.projection.MediaProjectionConfig
import android.media.projection.MediaProjectionManager
import android.os.Build
import android.os.Bundle

/** Nothing of its own to see: lets Android ask the user whether the screen may be shown. */
class ScreenActivity : Activity() {
    override fun onCreate(state: Bundle?) {
        super.onCreate(state)
        if (state != null) return // the question is still there
        val manager = getSystemService(MediaProjectionManager::class.java)
        @Suppress("DEPRECATION") // the new way needs a library
        startActivityForResult(
            if (Build.VERSION.SDK_INT >= 34) manager.createScreenCaptureIntent(MediaProjectionConfig.createConfigForDefaultDisplay()) else manager.createScreenCaptureIntent(), 1,
        )
    }

    @Deprecated("The new way needs a library")
    override fun onActivityResult(request: Int, result: Int, data: Intent?) {
        val session = intent.getStringExtra(AgentService.SESSION).orEmpty()
        startService(
            if (result == RESULT_OK && data != null) AgentService.order(this, AgentService.ALLOW, session).putExtra(AgentService.CODE, result).putExtra(AgentService.GRANT, data)
            else AgentService.order(this, AgentService.REFUSE, session),
        )
        finish()
    }

    companion object {
        fun intent(context: Context, session: String): Intent = Intent(context, ScreenActivity::class.java).putExtra(AgentService.SESSION, session)
            .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_CLEAR_TASK)
    }
}
