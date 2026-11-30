package com.cfbtel.smsfwd

import android.Manifest
import android.content.pm.PackageManager
import android.os.Build
import android.os.Bundle
import android.text.InputType
import android.view.Gravity
import android.view.View
import android.widget.Button
import android.widget.EditText
import android.widget.LinearLayout
import android.widget.TextView
import android.widget.Toast
import android.app.Activity

class MainActivity : Activity() {

    private lateinit var root: LinearLayout

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        root = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL
            setPadding(48, 64, 48, 48)
        }
        setContentView(root)
        render()
    }

    private fun render() {
        root.removeAllViews()

        val title = TextView(this).apply {
            text = "SMS-FWD"
            textSize = 26f
            gravity = Gravity.CENTER
        }
        root.addView(title)

        if (Prefs.isLoggedIn(this)) {
            renderSignedIn()
        } else {
            renderLogin()
        }
    }

    private fun renderLogin() {
        val subtitle = TextView(this).apply {
            text = "Sign in to forward this phone's SMS"
            gravity = Gravity.CENTER
            setPadding(0, 8, 0, 40)
        }
        val email = EditText(this).apply {
            hint = "Email"
            inputType = InputType.TYPE_CLASS_TEXT or InputType.TYPE_TEXT_VARIATION_EMAIL_ADDRESS
        }
        val password = EditText(this).apply {
            hint = "Password"
            inputType = InputType.TYPE_CLASS_TEXT or InputType.TYPE_TEXT_VARIATION_PASSWORD
        }
        val status = TextView(this).apply { setPadding(0, 24, 0, 0) }
        val button = Button(this).apply { text = "Sign in" }

        button.setOnClickListener {
            val e = email.text.toString().trim()
            val p = password.text.toString()
            if (e.isEmpty() || p.isEmpty()) {
                status.text = "Enter your email and password."
                return@setOnClickListener
            }
            button.isEnabled = false
            status.text = "Signing in…"
            Thread {
                try {
                    val res = ApiClient.login(e, p, Build.MODEL ?: "Android")
                    Prefs.saveSession(this, res.token, e, res.deviceId)
                    runOnUiThread {
                        ensurePermissions()
                        ForwardingService.start(this)
                        render()
                    }
                } catch (ex: Exception) {
                    runOnUiThread {
                        button.isEnabled = true
                        status.text = ex.message ?: "Sign in failed."
                    }
                }
            }.start()
        }

        root.addView(subtitle)
        root.addView(email)
        root.addView(password)
        root.addView(button)
        root.addView(status)
    }

    private fun renderSignedIn() {
        val info = TextView(this).apply {
            text = "Forwarding is active.\nSigned in as ${Prefs.email(this@MainActivity)}"
            gravity = Gravity.CENTER
            setPadding(0, 16, 0, 24)
        }
        val note = TextView(this).apply {
            text = "Keep this app installed. Incoming SMS on this phone are forwarded " +
                "to the channels you set in your account."
            setPadding(0, 0, 0, 32)
        }
        val logout = Button(this).apply { text = "Log out" }
        logout.setOnClickListener {
            Prefs.clear(this)
            ForwardingService.stop(this)
            render()
        }

        root.addView(info)
        root.addView(note)
        root.addView(logout)

        ensurePermissions()
    }

    private fun ensurePermissions() {
        val needed = mutableListOf<String>()
        if (checkSelfPermission(Manifest.permission.RECEIVE_SMS) != PackageManager.PERMISSION_GRANTED) {
            needed.add(Manifest.permission.RECEIVE_SMS)
        }
        if (checkSelfPermission(Manifest.permission.SEND_SMS) != PackageManager.PERMISSION_GRANTED) {
            needed.add(Manifest.permission.SEND_SMS)
        }
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU &&
            checkSelfPermission(Manifest.permission.POST_NOTIFICATIONS) != PackageManager.PERMISSION_GRANTED
        ) {
            needed.add(Manifest.permission.POST_NOTIFICATIONS)
        }
        if (needed.isNotEmpty()) {
            requestPermissions(needed.toTypedArray(), 1)
        }
    }

    override fun onRequestPermissionsResult(
        requestCode: Int,
        permissions: Array<out String>,
        grantResults: IntArray
    ) {
        super.onRequestPermissionsResult(requestCode, permissions, grantResults)
        val smsIdx = permissions.indexOf(Manifest.permission.RECEIVE_SMS)
        if (smsIdx >= 0 && grantResults.getOrNull(smsIdx) != PackageManager.PERMISSION_GRANTED) {
            Toast.makeText(
                this,
                "SMS permission is required to forward messages.",
                Toast.LENGTH_LONG
            ).show()
        }
    }
}
