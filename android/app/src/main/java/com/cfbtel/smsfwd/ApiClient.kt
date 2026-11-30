package com.cfbtel.smsfwd

import org.json.JSONObject
import java.io.BufferedReader
import java.net.HttpURLConnection
import java.net.URL

/** Tiny HTTP client for the SMS-FWD device API (no external deps). */
object ApiClient {

    private val BASE = BuildConfig.API_BASE.trimEnd('/')

    data class LoginResult(val token: String, val deviceId: Long)

    /** POST /api/auth/login — returns a device token on success. */
    fun login(email: String, password: String, deviceName: String): LoginResult {
        val body = JSONObject()
            .put("email", email)
            .put("password", password)
            .put("device_name", deviceName)
        val (code, text) = postJson("$BASE/api/auth/login", body.toString(), null)
        if (code !in 200..299) {
            throw ApiException(parseError(text) ?: "Sign in failed ($code)")
        }
        val json = JSONObject(text)
        return LoginResult(json.getString("token"), json.optLong("device_id"))
    }

    /** POST /api/device/ingest — report one received SMS. */
    fun ingest(token: String, from: String?, bodyText: String?, receivedAtIso: String?): Boolean {
        val payload = JSONObject()
            .put("from", from ?: "")
            .put("body", bodyText ?: "")
        if (receivedAtIso != null) payload.put("received_at", receivedAtIso)
        val (code, _) = postJson("$BASE/api/device/ingest", payload.toString(), token)
        return code in 200..299
    }

    /** One outbound message the portal queued for this device to send. */
    data class Outbound(val id: Long, val to: String, val body: String)

    /** GET /api/device/outbox — messages queued by the portal for this device. */
    fun outbox(token: String): List<Outbound> {
        val (code, text) = getJson("$BASE/api/device/outbox", token)
        if (code !in 200..299) return emptyList()
        val arr = JSONObject(text).optJSONArray("messages") ?: return emptyList()
        val out = ArrayList<Outbound>(arr.length())
        for (i in 0 until arr.length()) {
            val o = arr.getJSONObject(i)
            out.add(Outbound(o.getLong("id"), o.optString("to"), o.optString("body")))
        }
        return out
    }

    /** POST /api/device/sent — report the result of sending one outbound message. */
    fun reportSent(token: String, id: Long, ok: Boolean, error: String?): Boolean {
        val payload = JSONObject().put("id", id).put("ok", ok)
        if (error != null) payload.put("error", error)
        val (code, _) = postJson("$BASE/api/device/sent", payload.toString(), token)
        return code in 200..299
    }

    private fun getJson(urlStr: String, token: String?): Pair<Int, String> {
        val conn = (URL(urlStr).openConnection() as HttpURLConnection).apply {
            requestMethod = "GET"
            connectTimeout = 15000
            readTimeout = 20000
            setRequestProperty("Accept", "application/json")
            if (token != null) setRequestProperty("Authorization", "Bearer $token")
        }
        return try {
            val code = conn.responseCode
            val stream = if (code in 200..299) conn.inputStream else conn.errorStream
            val text = stream?.bufferedReader()?.use(BufferedReader::readText) ?: ""
            code to text
        } finally {
            conn.disconnect()
        }
    }

    private fun postJson(urlStr: String, json: String, token: String?): Pair<Int, String> {
        val conn = (URL(urlStr).openConnection() as HttpURLConnection).apply {
            requestMethod = "POST"
            connectTimeout = 15000
            readTimeout = 20000
            doOutput = true
            setRequestProperty("Content-Type", "application/json")
            setRequestProperty("Accept", "application/json")
            if (token != null) setRequestProperty("Authorization", "Bearer $token")
        }
        return try {
            conn.outputStream.use { it.write(json.toByteArray(Charsets.UTF_8)) }
            val code = conn.responseCode
            val stream = if (code in 200..299) conn.inputStream else conn.errorStream
            val text = stream?.bufferedReader()?.use(BufferedReader::readText) ?: ""
            code to text
        } finally {
            conn.disconnect()
        }
    }

    private fun parseError(text: String): String? = try {
        val o = JSONObject(text)
        when {
            o.has("errors") -> {
                val errs = o.getJSONObject("errors")
                val first = errs.keys().asSequence().firstOrNull()
                first?.let { errs.getJSONArray(it).optString(0) } ?: o.optString("message")
            }
            o.has("message") -> o.getString("message")
            else -> null
        }
    } catch (e: Exception) {
        null
    }

    class ApiException(message: String) : Exception(message)
}
