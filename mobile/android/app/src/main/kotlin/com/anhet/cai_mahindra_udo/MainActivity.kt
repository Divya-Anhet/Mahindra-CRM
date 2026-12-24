package com.anhet.cai_mahindra_udo

import android.Manifest
import android.app.Activity
import android.content.Intent
import android.content.pm.PackageManager
import android.location.Location
import android.location.LocationListener
import android.location.LocationManager
import android.os.Bundle
import android.os.Handler
import android.os.Looper
import android.provider.OpenableColumns
import io.flutter.embedding.android.FlutterActivity
import io.flutter.embedding.engine.FlutterEngine
import io.flutter.plugin.common.MethodChannel

class MainActivity : FlutterActivity() {
    private val handler = Handler(Looper.getMainLooper())
    private val locationManager by lazy { getSystemService(LocationManager::class.java) }
    private var pending: MethodChannel.Result? = null
    private var pendingProof: MethodChannel.Result? = null
    private var listener: LocationListener? = null
    private val timeout = Runnable { finishLocation(null) }

    override fun configureFlutterEngine(flutterEngine: FlutterEngine) {
        super.configureFlutterEngine(flutterEngine)
        MethodChannel(flutterEngine.dartExecutor.binaryMessenger, "udo/visit_location")
            .setMethodCallHandler { call, result ->
                if (call.method != "currentLocation") {
                    result.notImplemented()
                } else if (pending != null) {
                    result.error("busy", "Location is already being requested.", null)
                } else {
                    pending = result
                    if (hasLocationPermission()) {
                        locate()
                    } else {
                        requestPermissions(arrayOf(
                            Manifest.permission.ACCESS_FINE_LOCATION,
                            Manifest.permission.ACCESS_COARSE_LOCATION
                        ), 41)
                    }
                }
            }
        MethodChannel(flutterEngine.dartExecutor.binaryMessenger, "udo/proof_file")
            .setMethodCallHandler { call, result ->
                if (call.method == "pick") pickProof(call.argument<Boolean>("allowPdf") == true, result)
                else result.notImplemented()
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
        if (requestCode == 41 && pending != null) {
            if (hasLocationPermission()) locate() else finishLocation(null)
        }
    }

    private fun hasLocationPermission(): Boolean =
        checkSelfPermission(Manifest.permission.ACCESS_COARSE_LOCATION) == PackageManager.PERMISSION_GRANTED ||
            checkSelfPermission(Manifest.permission.ACCESS_FINE_LOCATION) == PackageManager.PERMISSION_GRANTED

    @Suppress("DEPRECATION")
    private fun locate() {
        val manager = locationManager ?: run { finishLocation(null); return }
        val precise = checkSelfPermission(Manifest.permission.ACCESS_FINE_LOCATION) == PackageManager.PERMISSION_GRANTED
        val providers = if (precise) listOf(LocationManager.GPS_PROVIDER, LocationManager.NETWORK_PROVIDER)
            else listOf(LocationManager.NETWORK_PROVIDER)
        // GPS is often too weak inside a showroom, so the first fix from either provider is used.
        val enabled = providers.filter { manager.isProviderEnabled(it) }
        if (enabled.isEmpty()) {
            finishLocation(null)
            return
        }
        val fixListener = object : LocationListener {
            override fun onLocationChanged(location: Location) = finishLocation(location)
            override fun onProviderDisabled(provider: String) {}
            override fun onProviderEnabled(provider: String) {}
            override fun onStatusChanged(provider: String?, status: Int, extras: Bundle?) {}
        }
        try {
            listener = fixListener
            enabled.forEach { manager.requestSingleUpdate(it, fixListener, Looper.getMainLooper()) }
            handler.postDelayed(timeout, 20_000)
        } catch (_: SecurityException) {
            finishLocation(null)
        } catch (_: IllegalArgumentException) {
            finishLocation(null)
        }
    }

    private fun finishLocation(location: Location?) {
        handler.removeCallbacks(timeout)
        listener?.let { locationManager?.removeUpdates(it) }
        listener = null
        val result = pending
        pending = null
        result?.success(location?.let { mapOf("lat" to it.latitude, "lng" to it.longitude) })
    }

    override fun onDestroy() {
        finishLocation(null)
        super.onDestroy()
    }
}
