package com.cfbtel.smsfwd

import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent

/** Restart the forwarding service after a reboot, if signed in. */
class BootReceiver : BroadcastReceiver() {
    override fun onReceive(context: Context, intent: Intent) {
        if (intent.action == Intent.ACTION_BOOT_COMPLETED && Prefs.isLoggedIn(context)) {
            ForwardingService.start(context)
        }
    }
}
