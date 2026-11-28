package com.cfbtel.smsfwd

import android.content.Context

/** Minimal persisted state: the device API token, device id and account email. */
object Prefs {
    private const val FILE = "smsfwd"
    private const val KEY_TOKEN = "token"
    private const val KEY_EMAIL = "email"
    private const val KEY_DEVICE = "device_id"

    private fun sp(ctx: Context) =
        ctx.getSharedPreferences(FILE, Context.MODE_PRIVATE)

    fun saveSession(ctx: Context, token: String, email: String, deviceId: Long) {
        sp(ctx).edit()
            .putString(KEY_TOKEN, token)
            .putString(KEY_EMAIL, email)
            .putLong(KEY_DEVICE, deviceId)
            .apply()
    }

    fun token(ctx: Context): String? = sp(ctx).getString(KEY_TOKEN, null)

    fun email(ctx: Context): String? = sp(ctx).getString(KEY_EMAIL, null)

    fun isLoggedIn(ctx: Context): Boolean = !token(ctx).isNullOrEmpty()

    fun clear(ctx: Context) {
        sp(ctx).edit().clear().apply()
    }
}
