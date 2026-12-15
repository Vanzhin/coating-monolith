const placeholder = '00000000-0000-0000-0000-000000000000';
const fields = ['country', 'cityType', 'city', 'street', 'house', 'enterprise', 'latitude', 'longitude'];

export function updateLocationCard(card, location, screen) {
    if (!card) return;
    const id = String(location?.locationId ?? location?.id ?? '');
    card.dataset.locationCardId = id;
    const inRoutes = id !== '' && (screen?.dataset.routeLocationIds ?? '').split(',').includes(id);
    const badge = card.querySelector('[data-role="route-badge"]');
    const edit = card.querySelector('[data-role="location-edit"]');
    const add = card.querySelector('[data-role="route-add"]');
    const remove = card.querySelector('[data-role="route-remove"]');
    if (badge) badge.hidden = !inRoutes;
    if (edit) {
        let permissions = {};
        try { permissions = { ...JSON.parse(screen?.dataset.locationPermissions || '{}') }; } catch { /* Нет подтверждённых прав. */ }
        if (id && typeof location?.canEdit === 'boolean' && screen?.dataset) {
            permissions[id] = location.canEdit;
            screen.dataset.locationPermissions = JSON.stringify(permissions);
        }
        const canEdit = Boolean(id && permissions[id] === true);
        edit.hidden = !canEdit;
        edit.dataset.locationId = id;
        edit.dataset.locationCanEdit = String(canEdit);
        edit.dataset.locationProof = location?.locationProof ?? location?.approvalProof ?? '';
        if (id) {
            edit.dataset.updateUrl = edit.dataset.updateUrlTemplate.replace(placeholder, encodeURIComponent(id));
        }
    }
    if (add) {
        add.hidden = !id || inRoutes;
        add.dataset.routeId = id;
        add.dataset.routeProof = location?.locationProof ?? location?.approvalProof ?? '';
    }
    if (remove) {
        remove.hidden = !id || !inRoutes;
        remove.dataset.bsLocationId = id;
        remove.dataset.bsSnapshot = screen?.dataset.destinationCurrentSignature ?? '';
        if (id) remove.dataset.bsUrl = remove.dataset.deleteUrlTemplate.replace(placeholder, encodeURIComponent(id));
    }
    for (const field of fields) {
        const suffix = field.charAt(0).toUpperCase() + field.slice(1);
        if (edit) edit.dataset[`location${suffix}`] = location?.[field] ?? '';
        if (add) add.dataset[`route${suffix}`] = location?.[field] ?? '';
    }
}
