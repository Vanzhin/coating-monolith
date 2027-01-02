const placeholder = '00000000-0000-0000-0000-000000000000';
const fields = ['country', 'cityType', 'city', 'streetType', 'street', 'house', 'enterprise', 'latitude', 'longitude'];

export function refreshLocationCardActions(card) {
    const menu = card?.querySelector?.('.address-card__menu');
    const trigger = card?.querySelector?.('.address-card__more');
    if (!menu || !trigger) return;
    trigger.hidden = !menu.querySelector('.address-card__action:not([hidden]):not(:disabled)');
}

export function updateLocationRouteState(card, screen) {
    const id = card.dataset.locationCardId ?? '';
    const inRoutes = id !== '' && (screen?.dataset.routeLocationIds ?? '').split(',').includes(id);
    const add = card.querySelector('[data-role="route-add"]');
    const remove = card.querySelector('[data-role="route-remove"]');
    const status = card.querySelector('[data-role="route-status"]');
    if (add) add.hidden = !id || inRoutes;
    if (remove) {
        remove.hidden = !id || !inRoutes;
    }
    if (status) {
        status.hidden = !id;
        status.setAttribute('aria-pressed', String(inRoutes));
        const label = inRoutes ? 'В моих адресах' : 'Не в моих адресах';
        status.setAttribute('aria-label', label);
        status.title = label;
        const icon = status.querySelector('i');
        icon?.classList.toggle('bi-star', !inRoutes);
        icon?.classList.toggle('bi-star-fill', inRoutes);
    }
    refreshLocationCardActions(card);
}

export function updateLocationCard(card, location, screen) {
    if (!card) return;
    const id = String(location?.locationId ?? location?.id ?? '');
    card.dataset.locationCardId = id;
    const edit = card.querySelector('[data-role="location-edit"]');
    const add = card.querySelector('[data-role="route-add"]');
    const remove = card.querySelector('[data-role="route-remove"]');
    updateLocationRouteState(card, screen);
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
        add.dataset.routeId = id;
        add.dataset.routeProof = location?.locationProof ?? location?.approvalProof ?? '';
    }
    if (remove) {
        remove.dataset.bsLocationId = id;
        if (id) remove.dataset.bsUrl = remove.dataset.deleteUrlTemplate.replace(placeholder, encodeURIComponent(id));
    }
    for (const field of fields) {
        const suffix = field.charAt(0).toUpperCase() + field.slice(1);
        if (edit) edit.dataset[`location${suffix}`] = location?.[field] ?? '';
        if (add) add.dataset[`route${suffix}`] = location?.[field] ?? '';
    }
    refreshLocationCardActions(card);
}
