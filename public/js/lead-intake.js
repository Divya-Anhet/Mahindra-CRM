document.querySelectorAll('[data-lead-location]').forEach((location) => {
    const button = location.querySelector('button');
    const status = location.querySelector('[role="status"]');
    const form = location.closest('form');
    if (!navigator.geolocation) {
        button.disabled = true;
        status.textContent = 'Location is unavailable on this device. You can enter a location description.';
        return;
    }

    const requestPosition = (options) => new Promise((resolve, reject) => {
        navigator.geolocation.getCurrentPosition(resolve, reject, options);
    });

    button.addEventListener('click', async () => {
        button.disabled = true;
        status.textContent = 'Requesting your location…';
        try {
            let position;
            try {
                position = await requestPosition({ enableHighAccuracy: true, timeout: 12000, maximumAge: 30000 });
            } catch (error) {
                if (error && error.code === 1) {
                    throw error;
                }
                status.textContent = 'Refining location…';
                position = await requestPosition({ enableHighAccuracy: false, timeout: 15000, maximumAge: 60000 });
            }
            form.elements.latitude.value = position.coords.latitude.toFixed(6);
            form.elements.longitude.value = position.coords.longitude.toFixed(6);
            status.textContent = 'Location captured.';
        } catch (error) {
            if (error && error.code === 1) {
                status.textContent = 'Location permission was denied. Allow location access in your browser/device settings or enter a location description.';
            } else {
                status.textContent = 'Location could not be captured. You can enter a location description.';
            }
        } finally {
            button.disabled = false;
        }
    });
});

document.querySelectorAll('[data-brand-select]').forEach((group) => {
    const select = group.querySelector('select');
    const otherWrap = group.querySelector('[data-brand-other]');
    if (!select || !otherWrap) return;
    const otherInput = otherWrap.querySelector('input');
    const sync = () => {
        const isOther = select.value === '__other__';
        otherWrap.hidden = !isOther;
        if (otherInput) {
            otherInput.disabled = !isOther;
        }
    };
    select.addEventListener('change', sync);
    sync();
});

async function preparePlateUploadFile(file) {
    if (!file || typeof document === 'undefined') {
        return file;
    }

    const maxDimension = 1800;
    const maxUncompressedBytes = 750 * 1024;

    try {
        let bitmap = null;
        if (typeof createImageBitmap === 'function') {
            bitmap = await createImageBitmap(file, { imageOrientation: 'from-image' });
        }
        if (!bitmap) {
            return file;
        }

        try {
            const width = bitmap.width;
            const height = bitmap.height;
            if (width <= 0 || height <= 0) {
                return file;
            }
            if (file.size <= maxUncompressedBytes && width <= maxDimension && height <= maxDimension) {
                return file;
            }

            const scale = Math.min(1, maxDimension / Math.max(width, height));
            const targetW = Math.max(1, Math.round(width * scale));
            const targetH = Math.max(1, Math.round(height * scale));
            const canvas = document.createElement('canvas');
            canvas.width = targetW;
            canvas.height = targetH;
            const ctx = canvas.getContext('2d');
            if (!ctx) {
                return file;
            }
            ctx.drawImage(bitmap, 0, 0, targetW, targetH);

            const blob = await new Promise((resolve) => canvas.toBlob(resolve, 'image/jpeg', 0.92));
            if (!blob || blob.size === 0) {
                return file;
            }

            return new File([blob], 'plate.jpg', { type: 'image/jpeg', lastModified: Date.now() });
        } finally {
            bitmap.close();
        }
    } catch {
        return file;
    }
}

const vehiclePrefills = new WeakMap();

function normalizeVehicleRegistration(value) {
    return value.toUpperCase().replace(/[\s-]+/g, '');
}

function prefillVehicleFields(form, vehicle) {
    const registration = form.elements['driver_vehicle_details[registration_number]'];
    const brandField = form.elements['driver_vehicle_details[brand]'];
    const otherInput = form.elements['driver_vehicle_details[brand_other]'];
    if (!vehiclePrefills.has(form)) {
        const state = { registration: normalizeVehicleRegistration(registration.value), fields: new Map() };
        vehiclePrefills.set(form, state);
        const clearPreviousPrefill = () => {
            const current = normalizeVehicleRegistration(registration.value);
            if (state.registration === current) return;
            for (const [field, value] of state.fields) {
                if (field.value === value) {
                    field.value = '';
                    field.dispatchEvent(new Event('change', { bubbles: true }));
                }
            }
            state.fields.clear();
            state.registration = current;
        };
        registration.addEventListener('input', clearPreviousPrefill);
        registration.addEventListener('change', clearPreviousPrefill);
        form.addEventListener('input', (event) => {
            state.fields.delete(event.target);
            if (event.target === brandField || event.target === otherInput) {
                state.fields.delete(brandField);
                state.fields.delete(otherInput);
            }
        });
    }
    const state = vehiclePrefills.get(form);
    const fill = (field, value) => {
        field.value = String(value);
        state.fields.set(field, field.value);
    };
    if (vehicle.brand && brandField && !brandField.value) {
        if (brandField.tagName === 'SELECT') {
            if (Array.from(brandField.options).some((opt) => opt.value === vehicle.brand)) {
                fill(brandField, vehicle.brand);
                brandField.dispatchEvent(new Event('change', { bubbles: true }));
            } else if (Array.from(brandField.options).some((opt) => opt.value === '__other__')) {
                fill(brandField, '__other__');
                brandField.dispatchEvent(new Event('change', { bubbles: true }));
                if (otherInput && !otherInput.value) {
                    fill(otherInput, vehicle.brand);
                }
            }
        } else {
            fill(brandField, vehicle.brand);
        }
    }
    for (const key of ['fuel_type', 'vehicle_age', 'usage']) {
        const target = form.elements[`driver_vehicle_details[${key}]`];
        if (target && !target.value && vehicle[key] != null) {
            fill(target, vehicle[key]);
        }
    }
}

function vehicleLookupMessage(data, plateRead = false) {
    const prefix = plateRead ? 'Plate read. ' : '';
    switch (data.vahan_status) {
        case 'sandbox_found':
            return prefix + 'Sandbox test data only. Review the editable fields.';
        case 'found':
            return prefix + 'Vehicle details received. Review and edit the fields as needed.';
        case 'consent_required':
            return prefix + 'You can allow a vehicle lookup or enter the details manually.';
        case 'not_found':
            return prefix + 'No vehicle details found. Please enter the details manually.';
        case 'rate_limited':
            return prefix + 'Vehicle lookup is busy. Try again later or enter the details manually.';
        case 'invalid_plate':
            return prefix + 'Check the registration number and try again.';
        case 'disabled':
            return prefix + 'Please check the registration number and enter vehicle details manually.';
        default:
            return prefix + 'Vehicle lookup is unavailable. Please enter the details manually.';
    }
}

document.querySelectorAll('[data-plate-scan]').forEach((scan) => {
    const form = scan.closest('form');
    const photo = scan.querySelector('input[type=file]');
    const button = scan.querySelector('button');
    const status = scan.querySelector('[role=status]');
    const regInput = form.elements['driver_vehicle_details[registration_number]'];
    const consent = form.querySelector('[data-vehicle-lookup-consent]');
    button.addEventListener('click', async () => {
        if (!photo.files.length) {
            status.textContent = 'Take a photo or select a plate image first.';
            return;
        }
        button.disabled = true;
        const originalPhoto = photo.files[0];
        const originalRegistration = regInput.value;
        status.textContent = 'Reading the plate…';
        try {
            const uploadFile = await preparePlateUploadFile(originalPhoto);
            const data = new FormData();
            data.append('photo', uploadFile, uploadFile.name || 'plate.jpg');
            data.append('_token', form.elements._token.value);
            const lookupAllowed = consent?.checked;
            if (lookupAllowed) {
                data.append('vehicle_lookup_consent', '1');
            }

            const response = await fetch(scan.dataset.plateScan, {
                method: 'POST',
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
                body: data,
            });
            if (response.status === 413) {
                status.textContent = 'The photo is too large. Try a closer photo or enter the registration number manually.';
                return;
            }
            const rawText = await response.text();
            let result = null;
            try {
                result = rawText ? JSON.parse(rawText) : null;
            } catch {
                result = null;
            }
            if (!response.ok || !result?.data?.registration_number) {
                status.textContent = result?.message || 'Enter the registration number manually.';
                return;
            }
            if (photo.files[0] !== originalPhoto || regInput.value !== originalRegistration) {
                status.textContent = 'Plate photo or registration changed. Check your entries before reading again.';
                return;
            }
            regInput.value = result.data.registration_number;
            regInput.dispatchEvent(new Event('change', { bubbles: true }));
            if (lookupAllowed && !consent.checked) {
                status.textContent = 'Plate read. Please enter vehicle details manually.';
                return;
            }
            prefillVehicleFields(form, result.data.vehicle || {});
            status.textContent = vehicleLookupMessage(result.data, true);
        } catch {
            status.textContent = 'Could not read the plate. Enter the registration number manually.';
        } finally {
            button.disabled = false;
        }
    });
});

document.querySelectorAll('[data-vehicle-lookup]').forEach((box) => {
    const form = box.closest('form');
    const input = form.elements['driver_vehicle_details[registration_number]'];
    const consent = box.querySelector('[data-vehicle-lookup-consent]');
    const button = box.querySelector('button');
    const status = box.querySelector('[role=status]');

    button.addEventListener('click', async () => {
        const registration = input.value.trim();
        if (!registration || !consent.checked) {
            status.textContent = 'Enter a registration number and allow the optional lookup first.';
            return;
        }
        button.disabled = true;
        status.textContent = 'Looking up vehicle details…';
        try {
            const data = new FormData();
            data.append('_token', form.elements._token.value);
            data.append('registration_number', registration);
            data.append('vehicle_lookup_consent', '1');
            const response = await fetch(box.dataset.vehicleLookup, {
                method: 'POST',
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
                body: data,
            });
            const result = await response.json();
            if (!response.ok || !result?.data) {
                status.textContent = response.status === 429
                    ? 'Vehicle lookup is busy. Try again later or enter the details manually.'
                    : 'Vehicle lookup is unavailable. Please enter the details manually.';
                return;
            }
            if (input.value.trim() !== registration || !consent.checked) {
                status.textContent = 'Registration or permission changed. Check your entries before looking up again.';
                return;
            }
            prefillVehicleFields(form, result.data.vehicle || {});
            status.textContent = vehicleLookupMessage(result.data);
        } catch {
            status.textContent = 'Vehicle lookup is unavailable. Please enter the details manually.';
        } finally {
            button.disabled = false;
        }
    });
});

document.querySelectorAll('[data-plate-check]').forEach((box) => {
    const form = box.closest('form');
    const regInput = form?.elements['driver_vehicle_details[registration_number]'];
    const notice = box.querySelector('[role="status"]');
    if (!regInput || !notice) return;
    let lastChecked = '';
    const checkPlate = async () => {
        const value = regInput.value.trim();
        if (value === '') {
            lastChecked = '';
            notice.textContent = '';
            notice.hidden = true;
            return;
        }
        const normalized = value.toUpperCase().replace(/[\s-]+/g, '');
        if (normalized === lastChecked) return;
        lastChecked = normalized;
        try {
            const data = new FormData();
            data.append('registration_number', value);
            data.append('_token', form.elements._token.value);
            const response = await fetch(box.dataset.plateCheck, {
                method: 'POST',
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
                body: data,
            });
            if (!response.ok) return;
            const payload = await response.json();
            if (payload?.data?.duplicate) {
                notice.textContent = 'Note: This registration number already appears on an existing enquiry. You can still submit if another driver uses this vehicle.';
                notice.hidden = false;
            } else {
                notice.textContent = '';
                notice.hidden = true;
            }
        } catch {
            // Non-blocking warning must never prevent registration.
        }
    };
    regInput.addEventListener('blur', checkPlate);
    regInput.addEventListener('change', checkPlate);
});
