package app.spherealm.agent

import okhttp3.MediaType.Companion.toMediaType
import okhttp3.OkHttpClient
import okhttp3.Request
import okhttp3.RequestBody.Companion.toRequestBody
import org.json.JSONException
import org.json.JSONObject
import java.io.IOException
import java.util.concurrent.TimeUnit
import kotlin.math.abs

class ApiException(message: String, val status: Int = 0) : IOException(message)

/** Requests to the panel. They wait for the network, so never call them on the main thread. */
object Api {
    val http: OkHttpClient = OkHttpClient.Builder()
        .followRedirects(false).followSslRedirects(false)
        .connectTimeout(15, TimeUnit.SECONDS).readTimeout(30, TimeUnit.SECONDS)
        // Notices a dead connection. The clock of it stops while the device sleeps.
        .pingInterval(60, TimeUnit.SECONDS)
        .build()

    @Volatile private var skew = 0L // seconds the clock of the device is behind the panel

    fun enroll(link: EnrollLink, name: String): JSONObject =
        post(link.server, "enroll", JSONObject(mapOf("token" to link.token, "hostname" to name, "os" to Device.system(), "target" to "android")), null)

    fun checkIn(identity: Identity, name: String): JSONObject =
        post(identity.server!!, "check-in", JSONObject(mapOf("hostname" to name, "os" to Device.system(), "agent" to BuildConfig.VERSION_NAME)), identity)

    /** The panel keeps it and shows it while the device is not connected. */
    fun tell(identity: Identity, name: String, data: Any): JSONObject =
        post(identity.server!!, "data", JSONObject().put("name", name).put("data", data), identity)

    private fun post(server: String, path: String, data: JSONObject, identity: Identity?, again: Boolean = true): JSONObject {
        if (!isEncrypted(server)) throw ApiException("The address has to be encrypted (https): $server")
        val request = Request.Builder().url("$server/api/agent/$path")
            .header("Accept", "application/json").header("User-Agent", "SpheRealm-Agent")
            .post(data.toString().toRequestBody("application/json".toMediaType()))
        if (identity != null) {
            request.header("Authorization", "Bearer " + Jwt.create(identity.agent!!, seconds() + skew, sign = identity::sign))
        }
        http.newCall(request.build()).execute().use { response ->
            val body = response.body!!.string()
            val json = try { JSONObject(body) } catch (_: JSONException) { null }
            if (response.isSuccessful) return json ?: throw ApiException("$server answers, but it is not the panel.")

            val date = response.headers.getDate("Date")?.time?.div(1000)
            if (identity != null && again && response.code == 401 && date != null && abs(date - seconds() - skew) > 20) {
                skew = date - seconds() // the clock of the device is wrong
                return post(server, path, data, identity, again = false)
            }
            throw ApiException(json?.optString("message")?.ifEmpty { null } ?: "HTTP ${response.code}", response.code)
        }
    }

    private fun seconds() = System.currentTimeMillis() / 1000
}
