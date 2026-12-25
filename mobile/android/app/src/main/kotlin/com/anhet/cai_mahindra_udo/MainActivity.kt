package com.anhet.cai_mahindra_udo

import android.Manifest
import android.app.Activity
import android.content.Intent
import android.content.pm.PackageManager
import android.location.Location
import android.location.LocationListener
import android.location.LocationManager
import android.net.Uri
import android.os.Build
import android.os.Bundle
import android.os.CancellationSignal
import android.os.Handler
import android.os.Looper
import android.provider.OpenableColumns
import android.provider.Settings
import io.flutter.embedding.android.FlutterActivity
import io.flutter.embedding.engine.FlutterEngine
import io.flutter.plugin.common.MethodChannel

class MainActivity : FlutterActivity() {
    private val handler = Handler(Looper.getMainLooper())
    private val locationManager by lazy { getSystemService(LocationManager::class.java) }
    private var pending: MethodChannel.Result? = null
    private var pendingRequirePrecise: Boolean = false
    private var bestFallbackLocation: Location? = null
    private var pendingProof: MethodChannel.Result? = null
    private var listener: LocationListener? = null
    private val cancellationSignals = mutableListOf<CancellationSignal>()
    private val timeout = Runnable {
        val fallback = bestFallbackLocation
        if (fallback != null) {
            finishLocationSuccess(fallback)
        } else {
            finishLocationError("timeout", "Could not get a location fix in time.")
        }
    }

    override fun configureFlutterEngine(flutterEngine: FlutterEngine) {
        super.configureFlutterEngine(flutterEngine)
        MethodChannel(flutterEngine.dartExecutor.binaryMessenger, "udo/visit_location")
            .setMethodCallHandler { call, result ->
                when (call.method) {
                    "currentLocation" -> {
                        if (pending != null) {
                            result.error("busy", "Location is already being requested.", null)
                        } else {
                            val requirePrecise = call.argument<Boolean>("requirePrecise") == true
                            pending = result
                            pendingRequirePrecise = requirePrecise
                            if (hasRequiredLocationPermission(requirePrecise)) {
                                locate(requirePrecise)
                            } else {
                                requestPermissions(
                                    arrayOf(
                                        Manifest.permission.ACCESS_FINE_LOCATION,
                                        Manifest.permission.ACCESS_COARSE_LOCATION
                                    ),
                                    41
                                )
                            }
                        }
                    }
                    "openLocationSettings" -> {
                        result.success(launchSettings(Intent(Settings.ACTION_LOCATION_SOURCE_SETTINGS)))
                    }
                    "openAppSettings" -> {
                        val intent = Intent(
                            Settings.ACTION_APPLICATION_DETAILS_SETTINGS,
                            Uri.fromParts("package", packageName, null)
                        )
                        result.success(launchSettings(intent))
                    }
                    else -> result.notImplemented()
                }
            }
        MethodChannel(flutterEngine.dartExecutor.binaryMessenger, "udo/proof_file")
            .setMethodCallHandler { call, result ->
                if (call.method == "pick") pickProof(call.argument<Boolean>("allowPdf") == true, result)
                else result.notImplemented()
            }
    }

    private fun launchSettings(intent: Intent): Boolean {
        return try {
            intent.addFlags(Intent.FLAG_ACTIVITY_NEW_TASK)
            startActivity(intent)
            true
        } catch (_: android.content.ActivityNotFoundException) {
            false
        } catch (_: SecurityException) {
            false
        }
    }

    private fun pickProof(allowPdf: Boolean, result: MethodChannel.Result) {
        if (pendingProof != null) {
            result.error("busy", "A file is already being chosen.", null)
            return
        }
        pendingProof = result
        val types = if (allowPdf) arrayOf("image/jpeg", "image/png", "image/webp", "application/pdf")
            else arrayOf("image/jpeg", "image/png", "image/webp")
        val intent = Intent(Intent.ACTION_GET_CONTENT)
            .addCategory(Intent.CATEGORY_OPENABLE)
            .setType(if (allowPdf) "*/*" else "image/*")
            .putExtra(Intent.EXTRA_MIME_TYPES, types)
        try {
            startActivityForResult(intent, 42)
        } catch (_: android.content.ActivityNotFoundException) {
            pendingProof = null
            result.error("unavailable", "No app on this phone can choose a file.", null)
        }
    }

    @Deprecated("Deprecated in Java")
    @Suppress("DEPRECATION")
    override fun onActivityResult(requestCode: Int, resultCode: Int, data: Intent?) {
        super.onActivityResult(requestCode, resultCode, data)
        if (requestCode != 42) return
        val result = pendingProof ?: return
        pendingProof = null
        val uri = data?.data
        if (resultCode != Activity.RESULT_OK || uri == null) {
            result.success(null)
            return
        }
        Thread {
            val file = try {
                val name = contentResolver.query(uri, arrayOf(OpenableColumns.DISPLAY_NAME), null, null, null)
                    ?.use { if (it.moveToFirst()) it.getString(0) else null } ?: "proof"
                val limit = 10 * 1024 * 1024
                val bytes = contentResolver.openInputStream(uri)?.use { input ->
                    val output = java.io.ByteArrayOutputStream()
                    val buffer = ByteArray(64 * 1024)
                    var read = input.read(buffer)
                    while (read != -1 && output.size() <= limit) {
                        output.write(buffer, 0, read)
                        read = input.read(buffer)
                    }
                    output.toByteArray()
                }
                if (bytes == null || bytes.size > limit) null
                    else mapOf("name" to name, "mimeType" to (contentResolver.getType(uri) ?: "application/octet-stream"), "bytes" to bytes)
            } catch (_: java.io.IOException) {
                null
            } catch (_: SecurityException) {
                null
            }
            handler.post {
                if (file == null) result.error("unreadable", "Choose a file smaller than 10 MB.", null)
                else result.success(file)
            }
        }.start()
    }

    override fun onRequestPermissionsResult(requestCode: Int, permissions: Array<out String>, grantResults: IntArray) {
        super.onRequestPermissionsResult(requestCode, permissions, grantResults)
        if (requestCode != 41 || pending == null) return

        val requirePrecise = pendingRequirePrecise
        if (hasRequiredLocationPermission(requirePrecise)) {
            locate(requirePrecise)
            return
        }

        if (requirePrecise && hasAnyLocationPermission()) {
            finishLocationError("precise_required", "Precise location permission is required for showroom attendance.")
            return
        }

        val permanentlyDenied = !shouldShowRequestPermissionRationale(Manifest.permission.ACCESS_FINE_LOCATION) &&
            !shouldShowRequestPermissionRationale(Manifest.permission.ACCESS_COARSE_LOCATION)
        if (permanentlyDenied) {
            finishLocationError("permission_denied_forever", "Location permission is disabled in app settings.")
        } else {
            finishLocationError("permission_denied", "Location permission was denied.")
        }
    }

    private fun hasFineLocationPermission(): Boolean =
        checkSelfPermission(Manifest.permission.ACCESS_FINE_LOCATION) == PackageManager.PERMISSION_GRANTED

    private fun hasAnyLocationPermission(): Boolean =
        hasFineLocationPermission() ||
            checkSelfPermission(Manifest.permission.ACCESS_COARSE_LOCATION) == PackageManager.PERMISSION_GRANTED

    private fun hasRequiredLocationPermission(requirePrecise: Boolean): Boolean =
        if (requirePrecise) hasFineLocationPermission() else hasAnyLocationPermission()

    private fun isLocationServiceEnabled(manager: LocationManager): Boolean {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.P) {
            return manager.isLocationEnabled
        }
        return manager.isProviderEnabled(LocationManager.GPS_PROVIDER) ||
            manager.isProviderEnabled(LocationManager.NETWORK_PROVIDER)
    }

    @Suppress("DEPRECATION")
    private fun locate(requirePrecise: Boolean) {
        val manager = locationManager ?: run {
            finishLocationError("unavailable", "Location service is unavailable on this device.")
            return
        }
        if (!isLocationServiceEnabled(manager)) {
            finishLocationError("services_disabled", "Location services are turned off on this device.")
            return
        }

        val precise = hasFineLocationPermission()
        val hasFused = Build.VERSION.SDK_INT >= Build.VERSION_CODES.S &&
            manager.allProviders.contains(LocationManager.FUSED_PROVIDER) &&
            try {
                manager.isProviderEnabled(LocationManager.FUSED_PROVIDER)
            } catch (_: IllegalArgumentException) {
                false
            }
        val providers = mutableListOf<String>()
        if (hasFused) {
            providers.add(LocationManager.FUSED_PROVIDER)
        }
        if (precise) {
            providers.add(LocationManager.GPS_PROVIDER)
        }
        // When precise geofence accuracy is required on Android 12+, avoid racing raw cell-tower
        // NETWORK_PROVIDER against FUSED_PROVIDER (which already fuses GPS + Wi-Fi + cell).
        if (!requirePrecise || !hasFused) {
            providers.add(LocationManager.NETWORK_PROVIDER)
        }

        val enabled = providers.distinct().filter {
            try {
                manager.isProviderEnabled(it)
            } catch (_: IllegalArgumentException) {
                false
            }
        }
        if (enabled.isEmpty()) {
            finishLocationError("services_disabled", "Location services are turned off on this device.")
            return
        }

        try {
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.R) {
                // Request a fresh fix (never stale cached home coordinates) across enabled providers.
                var remaining = enabled.size
                enabled.forEach { provider ->
                    val signal = CancellationSignal()
                    cancellationSignals.add(signal)
                    manager.getCurrentLocation(provider, signal, mainExecutor) { location ->
                        if (pending == null) return@getCurrentLocation
                        remaining -= 1
                        if (location != null) {
                            if (requirePrecise && isMockLocation(location)) {
                                finishLocationError(
                                    "mock_location",
                                    "Mock location detected. Disable mock location apps to mark showroom attendance."
                                )
                                return@getCurrentLocation
                            }
                            val poorAccuracy = requirePrecise && location.hasAccuracy() && location.accuracy > 150f
                            if (poorAccuracy && remaining > 0) {
                                val currentBest = bestFallbackLocation
                                if (currentBest == null || location.accuracy < currentBest.accuracy) {
                                    bestFallbackLocation = location
                                }
                                return@getCurrentLocation
                            }
                            finishLocationSuccess(location)
                        } else if (remaining <= 0) {
                            val fallback = bestFallbackLocation
                            if (fallback != null) {
                                finishLocationSuccess(fallback)
                            } else {
                                finishLocationError("timeout", "Could not get a location fix in time.")
                            }
                        }
                    }
                }
                handler.postDelayed(timeout, 20_000)
                return
            }

            val fixListener = object : LocationListener {
                override fun onLocationChanged(location: Location) = finishLocationSuccess(location)
                override fun onProviderDisabled(provider: String) {}
                override fun onProviderEnabled(provider: String) {}
                override fun onStatusChanged(provider: String?, status: Int, extras: Bundle?) {}
            }
            listener = fixListener
            enabled.forEach { manager.requestSingleUpdate(it, fixListener, Looper.getMainLooper()) }
            handler.postDelayed(timeout, 20_000)
        } catch (_: SecurityException) {
            finishLocationError("permission_denied", "Location permission was denied.")
        } catch (_: IllegalArgumentException) {
            finishLocationError("unavailable", "Location provider is unavailable.")
        }
    }

    private fun clearLocationRequests() {
        handler.removeCallbacks(timeout)
        listener?.let { locationManager?.removeUpdates(it) }
        listener = null
        bestFallbackLocation = null
        pendingRequirePrecise = false
        cancellationSignals.forEach { signal ->
            try {
                signal.cancel()
            } catch (_: Exception) {
            }
        }
        cancellationSignals.clear()
    }

    @Suppress("DEPRECATION")
    private fun isMockLocation(location: Location): Boolean {
        return if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.S) {
            location.isMock
        } else {
            location.isFromMockProvider
        }
    }

    private fun finishLocationSuccess(location: Location) {
        if (pendingRequirePrecise && isMockLocation(location)) {
            finishLocationError("mock_location", "Mock location detected. Disable mock location apps to mark showroom attendance.")
            return
        }
        clearLocationRequests()
        val result = pending
        pending = null
        result?.success(
            mapOf(
                "lat" to location.latitude,
                "lng" to location.longitude,
                "accuracy" to location.accuracy.toDouble()
            )
        )
    }

    private fun finishLocationError(code: String, message: String) {
        clearLocationRequests()
        val result = pending
        pending = null
        result?.error(code, message, null)
    }

    override fun onDestroy() {
        clearLocationRequests()
        pending = null
        super.onDestroy()
    }
}
