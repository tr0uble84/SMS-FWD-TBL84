package com.cfbtel.smsfwd

import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import android.provider.Telephony
import android.util.Log
import java.text.SimpleDateFormat
import java.util.Date
import java.util.Locale
import java.util.TimeZone

/** Receives incoming SMS and forwards each to the backend's ingest endpoint. */
class SmsReceiver : BroadcastReceiver() {

    override fun onReceive(context: Context, intent: Intent) {
        if (intent.action != Telephony.Sms.Intents.SMS_RECEIVED_ACTION) return

        val token = Prefs.token(context) ?: return // not signed in

        // Concatenate multipart SMS from the same sender.
        val messages = Telephony.Sms.Intents.getMessagesFromIntent(intent) ?: return
        if (messages.isEmpty()) return

        val from = messages[0].displayOriginatingAddress
        val body = StringBuilder()
        for (m in messages) body.append(m.displayMessageBody ?: "")

        val iso = isoNow()
        val text = body.toString()

        // Network off the main thread. SMS broadcasts allow brief work.
        val pending = goAsync()
        Thread {
            try {
                ApiClient.ingest(token, from, text, iso)
            } catch (e: Exception) {
                Log.w("SmsReceiver", "ingest failed: ${e.message}")
            } finally {
                pending.finish()
            }
        }.start()
    }

    private fun isoNow(): String {
        val fmt = SimpleDateFormat("yyyy-MM-dd'T'HH:mm:ss'Z'", Locale.US)
        fmt.timeZone = TimeZone.getTimeZone("UTC")
        return fmt.format(Date())
    }
}
