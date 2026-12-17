# CAI Mahindra UDO for Android

Set `UDO_API_BASE_URL` with `--dart-define` to point the staff app at Laravel. Plain HTTP is accepted only for local Android debug connections. The app stores the bearer token in encrypted device storage and checks it with Laravel when reopened. The session stays active across app restarts and idle periods. Signing out revokes the token and clears it from the device. Laravel still rejects revoked sessions and accounts that no longer have access.

The app supports stand check-in, visit QR display, visit history, and automatic lead status refresh. The stands, visits, and leads screens can open further result pages. Filters and stand searches start at the first page.

The **Stand map** shows saved coordinates for stands on the current results page. Select a pin to see the stand’s category and last visit date, then open its existing check-in screen. Debug builds use OpenStreetMap tiles. For a release, set `UDO_MAP_TILE_URL` to an approved HTTPS raster tile template containing `{z}`, `{x}`, and `{y}`. Set `UDO_MAP_ATTRIBUTION` if the provider requires additional credits. Enable `UDO_WARM_CATEGORY_ENABLED=true` for the app only when the server enables the same filter. [OpenStreetMap tile policy](https://operations.osmfoundation.org/policies/tiles/)

The notification inbox opens from the bell. Field controls can be enabled with `UDO_VISIT_GPS_ENABLED=true` and `UDO_VISIT_OBSERVED_COUNT_ENABLED=true` in both the app's Dart defines and the server configuration. Android requests location permission only when staff tap **Add location**, and check-in works without a location fix. For production OTP sign-in, set the app build define `UDO_AUTH_MODE=otp` only after the server's approved SMS gateway is configured. WhatsApp and referral delivery run on the server.

Use the [root setup and verification instructions](../README.md) for Flutter commands and the REST contracts. Production signing and sign-in depend on the release configuration and the approved authentication method.
