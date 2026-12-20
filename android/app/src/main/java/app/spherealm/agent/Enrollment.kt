package app.spherealm.agent

import java.net.URI
import java.net.URLDecoder

/** The link of the QR code: spherealm://enroll?server=https://panel&token=... */
data class EnrollLink(val server: String, val token: String) {
    companion object {
        fun parse(link: String?): EnrollLink? {
            val uri = runCatching { URI(link ?: "") }.getOrNull() ?: return null
            if (uri.scheme != "spherealm" || uri.host != "enroll") return null
            val query = (uri.rawQuery ?: "").split("&").mapNotNull { part ->
                val (name, value) = part.split("=", limit = 2).takeIf { it.size == 2 } ?: return@mapNotNull null
                runCatching { name to URLDecoder.decode(value, "UTF-8") }.getOrNull()
            }.toMap()
            val server = query["server"]?.trimEnd('/') ?: return null
            val token = query["token"]?.takeIf { it.matches(Regex("[A-Za-z0-9]{20,255}")) } ?: return null

            // Only a plain address: what the user sees in the question has to be where it connects.
            val address = runCatching { URI(server) }.getOrNull() ?: return null
            val plain = address.host != null && address.rawUserInfo == null && address.rawPath.isNullOrEmpty() &&
                address.rawQuery == null && address.rawFragment == null
            return if (plain && isEncrypted(server)) EnrollLink(server, token) else null
        }
    }
}

/** Everything is encrypted. Only a test on the same device may go without. */
fun isEncrypted(url: String): Boolean {
    val uri = runCatching { URI(url) }.getOrNull() ?: return false
    return uri.scheme in listOf("https", "wss") || (uri.scheme in listOf("http", "ws") && uri.host in listOf("127.0.0.1", "localhost"))
}

/** Name in the panel. Phones have no unique name, so a part of the id of the device makes it one. */
fun deviceName(name: String, id: String): String {
    val plain = java.text.Normalizer.normalize(name, java.text.Normalizer.Form.NFD)
        .replace(Regex("\\p{M}+"), "").replace(Regex("[^A-Za-z0-9]+"), "-").trim('-').take(40).trim('-')
    return "${plain.ifEmpty { "Android" }}-${id.takeLast(6)}"
}
