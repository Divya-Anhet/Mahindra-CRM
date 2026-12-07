package com.anhet.cai_mahindra_udo

import android.Manifest
import android.content.pm.PackageManager
import android.location.Location
import android.location.LocationListener
import android.location.LocationManager
import android.os.Bundle
import android.os.Handler
import android.os.Looper
import io.flutter.embedding.android.FlutterActivity
import io.flutter.embedding.engine.FlutterEngine
import io.flutter.plugin.common.MethodChannel

class MainActivity : FlutterActivity() {
    private val handler = Handler(Looper.getMainLooper())
    private val locationManager by lazy { getSystemService(LocationManager::class.java) }
    private var pending: MethodChannel.Result? = null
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
        val provider = providers.firstOrNull { manager.isProviderEnabled(it) }
        if (provider == null) {
            finishLocation(null)
            return
        }
        val fixListener = object : LocationListener {
            override fun onLocationChanged(location: Location) = finishLocation(location)
            override fun onProviderDisabled(provider: String) = finishLocation(null)
            override fun onProviderEnabled(provider: String) {}
            override fun onStatusChanged(provider: String?, status: Int, extras: Bundle?) {}
        }
        try {
            listener = fixListener
            manager.requestSingleUpdate(provider, fixListener, Looper.getMainLooper())
            handler.postDelayed(timeout, 12_000)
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
