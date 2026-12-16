document.querySelectorAll('[data-lead-location]').forEach((location) => {
    const button = location.querySelector('button');
    const status = location.querySelector('[role="status"]');
    const form = location.closest('form');
    if (!navigator.geolocation) {
        button.disabled = true;
        status.textContent = 'Location is unavailable on this device. You can enter a location description.';
        return;
    }
    button.addEventListener('click', () => {
        button.disabled = true;
        status.textContent = 'Requesting your location…';
        navigator.geolocation.getCurrentPosition(
            ({ coords }) => {
                form.elements.latitude.value = coords.latitude.toFixed(6);
                form.elements.longitude.value = coords.longitude.toFixed(6);
                status.textContent = 'Location captured.';
                button.disabled = false;
            },
            () => {
                status.textContent = 'Location could not be captured. You can enter a location description.';
                button.disabled = false;
            },
            { timeout: 10000, maximumAge: 0 },
        );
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

document.querySelectorAll('[data-plate-scan]').forEach((scan) => {
    const form = scan.closest('form');
    const photo = scan.querySelector('input[type=file]');
    const button = scan.querySelector('button');
    const status = scan.querySelector('[role=status]');
    button.addEventListener('click', async () => {
        if (!photo.files.length) {
            status.textContent = 'Take a photo or select a plate image first.';
            return;
        }
        const data = new FormData();
        data.append('photo', photo.files[0]);
        data.append('_token', form.elements._token.value);
        button.disabled = true;
        status.textContent = 'Reading the plate…';
        try {
            const response = await fetch(scan.dataset.plateScan, {
                method: 'POST',
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
                body: data,
            });
            const result = await response.json();
            if (!response.ok) {
                status.textContent = result.message || 'Enter the registration number manually.';
                return;
            }
            const regInput = form.elements['driver_vehicle_details[registration_number]'];
            regInput.value = result.data.registration_number;
            regInput.dispatchEvent(new Event('change', { bubbles: true }));
            const vehicle = result.data.vehicle || {};
            const populatedKeys = Object.keys(vehicle);
            populatedKeys.forEach((key) => {
                if (key === 'brand') {
                    const brandField = form.elements['driver_vehicle_details[brand]'];
                    if (!brandField) return;
                    if (brandField.tagName === 'SELECT') {
                        const match = Array.from(brandField.options).some((opt) => opt.value === vehicle.brand);
                        if (match) {
                            brandField.value = vehicle.brand;
                            brandField.dispatchEvent(new Event('change', { bubbles: true }));
                        } else if (Array.from(brandField.options).some((opt) => opt.value === '__other__')) {
                            brandField.value = '__other__';
                            brandField.dispatchEvent(new Event('change', { bubbles: true }));
                            const otherInput = form.elements['driver_vehicle_details[brand_other]'];
                            if (otherInput && !otherInput.value) otherInput.value = vehicle.brand;
                        }
                    } else if (!brandField.value) {
                        brandField.value = vehicle.brand;
                    }
                    return;
                }
                const target = form.elements[`driver_vehicle_details[${key}]`];
                if (target && !target.value) {
                    target.value = String(vehicle[key]);
                }
            });
            status.textContent = populatedKeys.length > 0
                ? 'Plate read and available vehicle details prefilled. Review and edit if needed.'
                : 'Plate read. Please check the registration number.';
        } catch {
            status.textContent = 'Could not read the plate. Enter the registration number manually.';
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
