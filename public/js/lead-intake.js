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
            form.elements['driver_vehicle_details[registration_number]'].value = result.data.registration_number;
            status.textContent = 'Plate read. Please check the registration number.';
        } catch {
            status.textContent = 'Could not read the plate. Enter the registration number manually.';
        } finally {
            button.disabled = false;
        }
    });
});
