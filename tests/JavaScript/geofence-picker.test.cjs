const assert = require('node:assert/strict');
const test = require('node:test');
const picker = require('../../public/js/geofence-picker.js');

test('parseCoordinates handles raw lat/lng pairs and Google Maps URLs', () => {
    assert.deepEqual(picker.parseCoordinates('11.016842, 76.955814'), {
        lat: 11.016842,
        lng: 76.955814,
    });

    assert.deepEqual(picker.parseCoordinates('11.016842 76.955814'), {
        lat: 11.016842,
        lng: 76.955814,
    });

    assert.deepEqual(
        picker.parseCoordinates('https://www.google.com/maps/@11.016842,76.955814,17z'),
        { lat: 11.016842, lng: 76.955814 }
    );

    assert.deepEqual(
        picker.parseCoordinates('https://maps.google.com/?q=11.016842,76.955814'),
        { lat: 11.016842, lng: 76.955814 }
    );

    // URL-encoded comma (%2C), loc: prefix, and parenthesized coordinates.
    assert.deepEqual(
        picker.parseCoordinates('https://www.google.com/maps/search/?api=1&query=11.016842%2C76.955814'),
        { lat: 11.016842, lng: 76.955814 }
    );
    assert.deepEqual(
        picker.parseCoordinates('https://maps.google.com/?q=loc:11.016842,+76.955814'),
        { lat: 11.016842, lng: 76.955814 }
    );
    assert.deepEqual(
        picker.parseCoordinates('(11.016842, 76.955814)'),
        { lat: 11.016842, lng: 76.955814 }
    );

    // Exact place pin (!3d...!4d...) takes precedence over viewport center (@...).
    assert.deepEqual(
        picker.parseCoordinates(
            'https://www.google.com/maps/place/CAI+Mahindra/@11.000000,76.900000,15z/data=!3m1!4b1!4m6!3m5!1s0x0:0x0!8m2!3d11.016842!4d76.955814'
        ),
        { lat: 11.016842, lng: 76.955814 }
    );
});

test('parseCoordinates rejects out-of-range and invalid inputs', () => {
    assert.equal(picker.parseCoordinates(''), null);
    assert.equal(picker.parseCoordinates('Coimbatore showroom'), null);
    assert.equal(picker.parseCoordinates('95.0, 76.9'), null);
    assert.equal(picker.parseCoordinates('11.0, 185.0'), null);
});

test('Web Mercator projection and geofence radius scaling round-trip accurately', () => {
    const world = picker.latLngToWorld(11.016842, 76.955814, 17);
    const back = picker.worldToLatLng(world.x, world.y, 17);
    assert.ok(Math.abs(back.lat - 11.016842) < 1e-6);
    assert.ok(Math.abs(back.lng - 76.955814) < 1e-6);

    const radiusPx = picker.geofenceRadiusPx(100, 11.016842, 17);
    assert.ok(radiusPx > 75 && radiusPx < 95, `Expected ~85 px for 100 m at z=17, got ${radiusPx}`);
    assert.equal(picker.geofenceRadiusPx(0, 11.016842, 17), 0);
    assert.equal(picker.formatRadius(150), '150 m');
    assert.equal(picker.formatRadius(2500), '2.5 km');
});
