package app.spherealm.agent

import org.json.JSONObject
import org.junit.Assert.assertArrayEquals
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import java.util.Base64
import javax.crypto.Mac
import javax.crypto.spec.SecretKeySpec

class AgentTest {
    private val token = "a1B2".repeat(12)

    private fun parse(server: String, token: String = this.token) =
        EnrollLink.parse("spherealm://enroll?server=${java.net.URLEncoder.encode(server, "UTF-8")}&token=$token")

    @Test fun linkOfThePanelIsRead() {
        assertEquals(EnrollLink("https://panel.lab.test:8443", token), parse("https://panel.lab.test:8443/"))
        assertEquals(EnrollLink("http://127.0.0.1:8000", token), parse("http://127.0.0.1:8000"))
    }

    @Test fun otherLinksAreRefused() {
        listOf("http://panel.lab.test", "https://panel@evil.test", "https://panel.test/path", "https://panel.test?a=b", "javascript:1", "").forEach {
            assertNull(it, parse(it))
        }
        assertNull(parse("https://panel.test", "short"))
        assertNull(EnrollLink.parse(null))
        assertNull(EnrollLink.parse("https://enroll?server=https%3A%2F%2Fa.test&token=$token"))
    }

    @Test fun onlyEncryptedAddressesAreUsed() {
        assertTrue(isEncrypted("wss://panel.lab.test/remote-gateway/agent?token=a%2Bb"))
        assertFalse(isEncrypted("ws://panel.lab.test/remote-gateway"))
        assertFalse(isEncrypted("http://127.0.0.1.evil.test"))
    }

    @Test fun nameFitsThePanel() {
        assertEquals("Zoli-telefonja-cdef12", deviceName("Zoli telefonja", "0123456789cdef12"))
        assertEquals("Arvizturo-cdef12", deviceName("Árvíztűrő", "cdef12"))
        assertEquals("Android-cdef12", deviceName("电话", "cdef12"))
    }

    @Test fun tokenIsSigned() {
        val sign = { data: ByteArray -> Mac.getInstance("HmacSHA256").run { init(SecretKeySpec("secret".toByteArray(), "HmacSHA256")); doFinal(data) } }
        val parts = Jwt.create("id", 1000, "once", sign).split(".")
        val claims = JSONObject(String(Base64.getUrlDecoder().decode(parts[1])))
        assertEquals("id", JSONObject(String(Base64.getUrlDecoder().decode(parts[0]))).getString("kid"))
        assertEquals(1060, claims.getLong("exp"))
        assertEquals("once", claims.getString("jti"))
        assertArrayEquals(sign("${parts[0]}.${parts[1]}".toByteArray()), Base64.getUrlDecoder().decode(parts[2]))
    }

    @Test fun screenKeepsItsShape() {
        assertEquals(630 to 1400, ScreenShare.fit(1080, 2400, 1400))
        assertEquals(1400 to 630, ScreenShare.fit(2400, 1080, 1400))
        assertEquals(1080 to 2400, ScreenShare.fit(1080, 2400, 2400))
        assertEquals(720 to 1280, ScreenShare.fit(720, 1280, 2400))
    }

    @Test fun typingChangesTheText() {
        assertEquals(ControlService.Edit("abXc", 3), ControlService.insert("abc", 2, 2, "X"))
        assertEquals(ControlService.Edit("aXd", 2), ControlService.insert("abcd", 1, 3, "X"))
        assertEquals(ControlService.Edit("ac", 1), ControlService.deleteBack("abc", 2, 2))
        assertEquals(ControlService.Edit("a", 1), ControlService.deleteBack("a\uD83D\uDE00", 3, 3)) // one emoji, two chars
        assertEquals(ControlService.Edit("ad", 1), ControlService.deleteBack("abcd", 1, 3))
        assertNull(ControlService.deleteBack("abc", 0, 0))
    }
}
