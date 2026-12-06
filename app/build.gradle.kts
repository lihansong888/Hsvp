plugins {
    id("com.android.application")
    id("org.jetbrains.kotlin.android")
}

val hsvpApiBaseUrl = providers.gradleProperty("hsvpApiBaseUrl").orElse("").get()
// Release signing material is supplied by the build environment, never committed.
val hsvpKeystoreFile = providers.environmentVariable("HSVP_KEYSTORE_FILE").orNull
val hsvpKeystorePassword = providers.environmentVariable("HSVP_KEYSTORE_PASSWORD").orNull

android {
    namespace = "com.hansong.hsvp"
    compileSdk = 35

    defaultConfig {
        applicationId = "com.hansong.hsvp"
        minSdk = 26
        targetSdk = 35
        versionCode = 1
        versionName = "0.1.0"
        testInstrumentationRunner = "androidx.test.runner.AndroidJUnitRunner"
        buildConfigField("String", "HSVP_API_BASE_URL", "\"${hsvpApiBaseUrl}\"")
    }

    signingConfigs {
        if (hsvpKeystoreFile != null && hsvpKeystorePassword != null) {
            create("release") {
                storeFile = file(hsvpKeystoreFile)
                storeType = "pkcs12"
                storePassword = hsvpKeystorePassword
                keyAlias = "hsvp"
                keyPassword = hsvpKeystorePassword
            }
        }
    }

    buildTypes {
        release {
            isMinifyEnabled = false
            signingConfig = signingConfigs.findByName("release")
        }
    }

    buildFeatures {
        buildConfig = true
    }

    compileOptions {
        sourceCompatibility = JavaVersion.VERSION_17
        targetCompatibility = JavaVersion.VERSION_17
        isCoreLibraryDesugaringEnabled = true
    }
    kotlinOptions {
        jvmTarget = "17"
    }
}

dependencies {
    implementation("com.wireguard.android:tunnel:1.0.20260102")
    coreLibraryDesugaring("com.android.tools:desugar_jdk_libs:2.1.5")
    androidTestImplementation("androidx.test:runner:1.6.2")
    androidTestImplementation("androidx.test:core:1.6.1")
    androidTestImplementation("androidx.test.ext:junit:1.2.1")
}
