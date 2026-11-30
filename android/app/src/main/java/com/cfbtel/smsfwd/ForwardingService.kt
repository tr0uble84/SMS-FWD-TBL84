package com.cfbtel.smsfwd

import android.app.Notification
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.Service
import android.content.Context
import android.content.Intent
import android.os.Build
import android.os.IBinder
import android.telephony.SmsManager
import android.util.Log

/**
 * Foreground service. Keeps a persistent notification so the system treats the
 * app as active (reliable SMS delivery), and runs the outbound poll loop:
 * pull queued messages from the portal, send each via SmsManager, report back.
 * Inbound forwarding itself happens in SmsReceiver.
 */
class ForwardingService : Service() {

    @Volatile private var polling = false
    private var pollThread: Thread? = null

    override fun onBind(intent: Intent?): IBinder? = null

    override fun onStartCommand(intent: Intent?, flags: Int, startId: Int): Int {
        startForeground(NOTIF_ID, buildNotification())
        startPolling()
        return START_STICKY
    }

    override fun onDestroy() {
        polling = false
        pollThread?.interrupt()
        super.onDestroy()
    }

    /** Poll the outbox every ~10s and send whatever the portal has queued. */
    private fun startPolling() {
        if (polling) return
        polling = true
        pollThread = Thread {
            while (polling) {
                val token = Prefs.token(this)
                if (token.isNullOrEmpty()) { polling = false; break }
                try {
                    for (m in ApiClient.outbox(token)) sendOne(token, m)
                } catch (e: Exception) {
                    Log.w("Outbox", "poll failed: ${e.message}")
                }
                try {
                    Thread.sleep(POLL_MS)
                } catch (e: InterruptedException) {
                    break
                }
            }
        }.also { it.start() }
    }

    private fun sendOne(token: String, m: ApiClient.Outbound) {
        try {
            if (m.to.isBlank() || m.body.isEmpty()) {
                ApiClient.reportSent(token, m.id, false, "empty number or body")
                return
            }
            val sms = smsManager()
            val parts = sms.divideMessage(m.body)
            if (parts.size > 1) {
                sms.sendMultipartTextMessage(m.to, null, parts, null, null)
            } else {
                sms.sendTextMessage(m.to, null, m.body, null, null)
            }
            ApiClient.reportSent(token, m.id, true, null)
        } catch (e: Exception) {
            Log.w("Outbox", "send failed id=${m.id}: ${e.message}")
            ApiClient.reportSent(token, m.id, false, e.message ?: "send failed")
        }
    }

    @Suppress("DEPRECATION")
    private fun smsManager(): SmsManager =
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.S)
            getSystemService(SmsManager::class.java)
        else
            SmsManager.getDefault()

    private fun buildNotification(): Notification {
        val mgr = getSystemService(Context.NOTIFICATION_SERVICE) as NotificationManager
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
            val channel = NotificationChannel(
                CHANNEL_ID, "SMS forwarding", NotificationManager.IMPORTANCE_LOW
            )
            mgr.createNotificationChannel(channel)
        }
        val builder = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O)
            Notification.Builder(this, CHANNEL_ID) else Notification.Builder(this)

        return builder
            .setContentTitle("SMS forwarding active")
            .setContentText("Signed in as ${Prefs.email(this) ?: ""}")
            .setSmallIcon(android.R.drawable.stat_sys_upload_done)
            .setOngoing(true)
            .build()
    }

    companion object {
        private const val CHANNEL_ID = "smsfwd_service"
        private const val NOTIF_ID = 1001
        private const val POLL_MS = 10_000L

        fun start(ctx: Context) {
            val i = Intent(ctx, ForwardingService::class.java)
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
                ctx.startForegroundService(i)
            } else {
                ctx.startService(i)
            }
        }

        fun stop(ctx: Context) {
            ctx.stopService(Intent(ctx, ForwardingService::class.java))
        }
    }
}
