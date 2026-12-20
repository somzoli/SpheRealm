package app.spherealm.agent

import org.json.JSONObject
import java.util.Base64
import java.util.UUID

/** A token for one request, valid for a minute. The panel checks it with the same secret. */
object Jwt {
    fun create(agent: String, now: Long, id: String = UUID.randomUUID().toString(), sign: (ByteArray) -> ByteArray): String {
        val head = encode(JSONObject(mapOf("alg" to "HS256", "typ" to "JWT", "kid" to agent)).toString().toByteArray())
        val body = encode(JSONObject(mapOf("aud" to "spherealm", "iat" to now, "exp" to now + 60, "jti" to id)).toString().toByteArray())
        return "$head.$body.${encode(sign("$head.$body".toByteArray()))}"
    }

    private fun encode(data: ByteArray): String = Base64.getUrlEncoder().withoutPadding().encodeToString(data)
}
