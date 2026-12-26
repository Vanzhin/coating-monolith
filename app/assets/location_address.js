// Only changes to these address parts invalidate the coordinates; enterprise is independent.
export const addressParts = ['country', 'cityType', 'city', 'streetType', 'street', 'house'];
export const coordinateParts = ['latitude', 'longitude'];

const streetAbbreviations = { street: 'ул.', avenue: 'просп.', lane: 'пер.', passage: 'пр.', square: 'пл.', highway: 'ш.', boulevard: 'б-р', alley: 'ал.', tract: 'тракт' };

export function formatStreet(street, streetType) {
    const name = (street || '').trim();
    const prefix = streetAbbreviations[streetType];
    if (!name || !prefix || name.toLocaleLowerCase('ru').startsWith(`${prefix} `)) return name;
    return `${prefix} ${name}`;
}

export function clearCoordinatesOnAddressChange(controller, target) {
    if (!addressParts.some(field => controller[`${field}Target`] === target)) return;
    for (const field of coordinateParts) {
        const hasTarget = `has${field.charAt(0).toUpperCase() + field.slice(1)}Target`;
        if (controller[hasTarget]) controller[`${field}Target`].value = '';
    }
}
