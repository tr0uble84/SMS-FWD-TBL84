plugins {
    id("com.android.application")
    id("org.jetbrains.kotlin.android")
}

android {
    namespace = "com.cfbtel.smsfwd"
    compileSdk = 34

    defaultConfig {
        applicationId = "com.cfbtel.smsfwd"
        minSdk = 24
        targetSdk = 34
        versionCode = 1
        versionName = "1.0"
        // Base URL of the SMS-FWD backend. Override at build time if needed.
        buildConfigField("String", "API_BASE", "\"https://sms.calljay.com\"")
    }

    buildFeatures {
        buildConfig = true
    }

    buildTypes {
        release {
            isMinifyEnabled = false
        }
    }

    compileOptions {
        sourceCompatibility = JavaVersion.VERSION_17
        targetCompatibility = JavaVersion.VERSION_17
    }
    kotlinOptions {
        jvmTarget = "17"
    }
}

dependencies {
    // Platform APIs only (HttpURLConnection + org.json) — no external deps,
    // keeps the build fast and dependency-free.
}
