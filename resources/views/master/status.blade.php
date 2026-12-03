<x-ui.select name="active" label="Status">
    <option value="1" @selected((string) old('active', (int) $active) === '1')>Active</option>
    <option value="0" @selected((string) old('active', (int) $active) === '0')>Inactive</option>
</x-ui.select>
